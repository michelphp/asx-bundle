/**
 * Client of the ASX protocol: the only network entry point of the application. No dependency.
 * GET <path> without body = first page, rendered in full as HTML.
 * Then every request is a POST on <path>, the real route travels in the body.
 * No HTTP redirect: the server always answers with the envelope below.
 * <path> is read from <body data-asx-path="/asx"> (AsxRenderer gives it as asx_path).
 *
 * Request (JSON body):
 *   { v: 1, route: "/client/12", method: "GET", query: {}, data: {}, layout: "app", blocks: ["layout", "main"] }
 *   blocks = [data-block] present in the page: the server sends back only those to replace (master-detail)
 *   With files: multipart, JSON envelope in the "_asx" field, files under their own name.
 *
 * Response (HTTP 200, except transport failure):
 *   {
 *     v: 1,
 *     status: 200,                         // business status, modelled on HTTP (200, 403, 404, 422, 500…)
 *     route: "/client/12",                 // logical route displayed (history)
 *     title: "Client 12",                  // title of the tab
 *     layout: "app",                       // layout displayed (body data-asx-layout)
 *     blocks: { main: "<html>" },          // innerHTML of [data-block="main"]
 *     redirect: { route, method, query, data } | null, // internal redirect, replayed here; { url } = other site, opened by the browser
 *     messages: [{ type: "success|error|warning|info", text }],
 *     errors: { "client[name]": ["message"] }, // form errors ("" = global)
 *     data: {},                            // raw data (JS components)
 *     events: [{ name, detail }]           // CustomEvent dispatched after rendering
 *   }
 *   Response that is not JSON = file to download (Content-Disposition).
 *
 * Events dispatched on document:
 *   asx:loading (detail: true|false), asx:message (detail: message), asx:render (detail: response),
 *   asx:error (detail: { status, messages, profiler, route }): server failure (status >= 400 except 422) or network (0)
 *
 * Markup:
 *   <a data-route="/client/12">…</a>                    GET navigation
 *   <button data-route="/client/12/delete" data-method="POST" data-confirm="Delete?">
 *   <form data-route="/client/save" method="post">…</form>
 *   data-params='{"page":2}' : query (GET) or data (other methods)
 *   data-history="none" : out of the browser history (modal, picker), on the link or the form
 *   data-asx-target="_blank" | "#preview" : file answered "Content-Disposition: inline" shown in a new tab or in the element
 *     (img, iframe, embed, object) instead of being downloaded ("attachment" is always downloaded)
 *   <img data-asx-src="/document/12/preview"> : file loaded through the protocol when the element is rendered (no public URL)
 */
export default class Asx {

    static endpoint = '/asx';
    static version = 1;
    static maxRedirects = 5;
    static timeout = 30000;
    static loaderDelay = 150;
    // Messages of the client itself, to translate if needed
    static messages = {
        timeout: 'The server does not answer.',
        network: 'Communication error with the server.',
        redirects: 'Too many redirects.',
    };
    // Confirmation of data-confirm: (text, element, submitter) => Promise<boolean>; can be replaced by a modal.
    // element: the form (submit) or the clicked element; submitter: the submit button, if any.
    static confirm = (text) => Promise.resolve(window.confirm(text));

    // GET navigation in progress, aborted by the next one
    static #navigation = null;
    static #pending = 0;
    // Blob URL shown by each element (data-asx-src, data-asx-target), freed when replaced
    static #objectUrls = new WeakMap();
    static #loaderTimer = null;

    /**
     * Binds the listeners. The first page comes already rendered by GET <path> (without body):
     * its logical route is read from <body data-asx-route="…"> to initialize the history.
     */
    static start() {
        Asx.endpoint = document.body.dataset.asxPath || Asx.endpoint;
        document.addEventListener('click', Asx.#onClick);
        document.addEventListener('submit', Asx.#onSubmit);
        window.addEventListener('popstate', Asx.#onPopState);
        Asx.#loadSources(document);

        const route = document.body.dataset.asxRoute;
        // Plain link to the URL already shown: the browser keeps the state of the last screen, but the user asked for the start page
        if (history.state?.route && performance.getEntriesByType('navigation')[0]?.type === 'navigate') {
            history.replaceState(null, '');
        }
        const previous = history.state;

        // Reload (F5): the start page is served, go back to the screen the user was on
        if (previous?.route && previous.route !== route) {
            return Asx.send({route: previous.route, method: 'GET', query: previous.query ?? {}, data: {}}, {history: 'replace'})
                .then((payload) => {
                    // Screen refused (deleted, forbidden...): forgotten, the start page stays
                    if (payload?.status >= 400 && !payload.route) {
                        history.replaceState({route, query: {}}, '', location.pathname);
                    }
                    return payload;
                });
        }

        if (route) {
            history.replaceState({route, query: {}}, '', location.pathname);
        }
    }

    /**
     * Navigates to a logical route.
     */
    static navigate(route, query = {}) {
        return Asx.send({route, method: 'GET', query, data: {}});
    }

    /**
     * Submits a form through the protocol.
     */
    static async submit(form, submitter = null) {
        // Before any await: a tab can only be opened during the click
        const target = Asx.#target(submitter?.dataset.asxTarget ?? form.dataset.asxTarget);
        const confirmText = submitter?.dataset.confirm ?? form.dataset.confirm;
        if (confirmText && !(await Asx.confirm(confirmText, form, submitter))) {
            Asx.#closeTab(target);
            return null;
        }

        const route = submitter?.dataset.route ?? form.dataset.route;
        const method = (submitter?.dataset.method ?? form.dataset.method ?? form.getAttribute('method') ?? 'GET').toUpperCase();
        const formData = new FormData(form, submitter);
        const fields = Asx.#toObject(formData);
        const files = [...formData].filter(([, value]) => value instanceof File && value.size > 0);
        // Query string of the action (data-params): kept, the fields win on a GET
        const params = JSON.parse(submitter?.dataset.params ?? form.dataset.params ?? '{}');

        const request = method === 'GET'
            ? {route, method, query: {...params, ...fields}, data: {}}
            : {route, method, query: params, data: fields, files};

        form.setAttribute('aria-busy', 'true');
        if (submitter) {
            submitter.disabled = true;
            submitter.setAttribute('aria-busy', 'true');
        }

        try {
            return await Asx.send(request, {form, history: form.dataset.history ?? 'push', target});
        } finally {
            form.removeAttribute('aria-busy');
            if (submitter) {
                submitter.disabled = false;
                submitter.removeAttribute('aria-busy');
            }
        }
    }

    /**
     * Sends an ASX request and applies the response.
     * request null = start.
     * options.history: push (default), replace or none.
     * options.data: true = data call (JSON API): the payload is returned as it is,
     * nothing rendered, no history, no error notification, the navigation in progress is kept.
     */
    static async send(request, options = {}) {
        const settings = {history: 'push', redirects: 0, form: null, target: null, data: false, ...options};
        // A file loaded into a target (data-asx-src, data-asx-target) does not replace the navigation in progress
        const isNavigation = (request === null || request.method === 'GET') && settings.target === null && !settings.data;
        const controller = new AbortController();

        if (isNavigation) {
            Asx.#navigation?.abort('replaced');
            Asx.#navigation = controller;
        }

        const timer = setTimeout(() => controller.abort('timeout'), Asx.timeout);
        Asx.#loading(true);

        try {
            const response = await fetch(Asx.#url(request), {
                method: 'POST',
                headers: Asx.#headers(request),
                body: Asx.#encode(request),
                signal: controller.signal,
                credentials: 'same-origin',
                // Any HTTP redirect is a protocol error
                redirect: 'error',
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const type = response.headers.get('Content-Type') ?? '';
            if (!type.includes('application/json')) {
                await Asx.#file(response, settings.target);
                return null;
            }

            const payload = await response.json();
            if (payload.v !== Asx.version) {
                throw new Error(`Unexpected protocol version: ${payload.v}`);
            }

            // File expected in a target, the server answered with an envelope (refused, not found...): reported, the page stays
            if (settings.target !== null) {
                // Other site: opened in the tab already open for the answer
                if (payload.redirect?.url && !(settings.target instanceof Element)) {
                    settings.target.location.href = payload.redirect.url;
                    return payload;
                }
                Asx.#closeTab(settings.target);
                if (payload.status >= 400) {
                    Asx.#error(payload.status, payload.messages ?? [], payload.debug?.profiler ?? null, request);
                }
                return payload;
            }

            // Data call: the caller reads payload.status and payload.data
            if (settings.data) {
                return payload;
            }

            return await Asx.#apply(payload, request, settings);
        } catch (error) {
            // Navigation replaced by another one: nothing to report
            if (controller.signal.aborted && controller.signal.reason === 'replaced') {
                return null;
            }

            Asx.#closeTab(settings.target);
            // Transport failure (network, timeout, unreadable response): status 0
            console.error('ASX:', error);
            Asx.#error(0, [{
                type: 'error',
                text: controller.signal.reason === 'timeout' ? Asx.messages.timeout : Asx.messages.network,
            }], null, request);

            return null;
        } finally {
            clearTimeout(timer);
            Asx.#loading(false);
            if (Asx.#navigation === controller) {
                Asx.#navigation = null;
            }
        }
    }

    /**
     * Applies a response: internal redirect or rendering.
     */
    static async #apply(payload, request, settings) {
        // Failure (except 422: form errors shown on the fields): asx:error, never silent.
        // Also logged in the console with the profiler link (dev).
        if (payload.status >= 400 && payload.status !== 422) {
            console.warn(`ASX: ${request?.method ?? 'GET'} ${request?.route ?? '(start)'} → ${payload.status}`, payload.messages, payload.debug?.profiler ?? '');
            Asx.#error(payload.status, payload.messages ?? [], payload.debug?.profiler ?? null, request);
        } else {
            Asx.#notify(payload.messages ?? []);
        }

        // Redirect to another site (SSO, payment...): the browser leaves the application
        if (payload.redirect?.url) {
            window.location.assign(payload.redirect.url);
            return payload;
        }

        if (payload.redirect) {
            if (settings.redirects >= Asx.maxRedirects) {
                Asx.#notify([{type: 'error', text: Asx.messages.redirects}]);
                return payload;
            }

            const next = {method: 'GET', query: {}, data: {}, ...payload.redirect};

            return Asx.send(next, {...settings, form: null, redirects: settings.redirects + 1});
        }

        if (payload.title) {
            document.title = payload.title;
        }

        if (payload.layout) {
            document.body.dataset.asxLayout = payload.layout;
        }

        Asx.#render(payload.blocks ?? {});

        if (settings.form) {
            Asx.#showErrors(settings.form, payload.errors ?? {});
        }

        // History (the URL never changes): screen reached by a GET, or new screen reached after a POST
        // (the server followed the redirect); a POST that shows the same screen again (errors) is not added
        const isNavigation = request === null || request.method === 'GET';
        const isNewScreen = payload.route && payload.route !== history.state?.route;
        if (payload.route && settings.history !== 'none' && (isNavigation || isNewScreen)) {
            const state = {route: payload.route, query: isNavigation ? (request?.query ?? {}) : {}};
            if (settings.history === 'replace') {
                history.replaceState(state, '', location.pathname);
            } else {
                history.pushState(state, '', location.pathname);
            }
        }

        document.dispatchEvent(new CustomEvent('asx:render', {detail: payload}));
        for (const event of payload.events ?? []) {
            document.dispatchEvent(new CustomEvent(event.name, {detail: event.detail ?? null}));
        }

        return payload;
    }

    /**
     * Replaces the content of each received block (server rendering).
     * The focused field in a replaced block gets the focus back in the new content (same id, else same name),
     * with what the user typed meanwhile and the caret: typing goes on during a search or a recalculation.
     */
    static #render(blocks) {
        const active = document.activeElement;
        const selector = active?.id ? `#${CSS.escape(active.id)}` : (active?.name ? `[name="${CSS.escape(active.name)}"]` : null);
        const typing = Asx.#isTyping(active) ? {value: active.value, start: active.selectionStart, end: active.selectionEnd} : null;
        for (const [name, html] of Object.entries(blocks)) {
            const targets = document.querySelectorAll(`[data-block="${CSS.escape(name)}"]`);
            if (targets.length === 0) {
                console.warn(`ASX: block not found "${name}"`);
            }
            targets.forEach((target) => {
                const focused = selector !== null && target.contains(active);
                target.innerHTML = html;
                Asx.#loadSources(target);
                if (!focused) {
                    return;
                }
                const field = target.querySelector(selector);
                field?.focus();
                if (typing && Asx.#isTyping(field)) {
                    field.value = typing.value;
                    field.setSelectionRange(typing.start, typing.end);
                }
            });
        }
    }

    // Text field the user types in (not a checkbox, a list or a file)
    static #isTyping(element) {
        return element instanceof HTMLTextAreaElement
            || (element instanceof HTMLInputElement && ['text', 'search', 'email', 'tel', 'url', 'password'].includes(element.type));
    }

    /**
     * Shows the validation errors on the fields: aria-invalid + <small class="asx-error"> after the field.
     */
    static #showErrors(form, errors) {
        form.querySelectorAll('[aria-invalid]').forEach((field) => field.removeAttribute('aria-invalid'));
        form.querySelectorAll('small.asx-error').forEach((small) => small.remove());

        for (const [name, messages] of Object.entries(errors)) {
            const list = Array.isArray(messages) ? messages : [messages];
            if (name === '') {
                Asx.#notify(list.map((text) => ({type: 'error', text})));
                continue;
            }

            let field = form.elements.namedItem(name);
            if (field instanceof RadioNodeList) {
                field = field[0];
            }
            if (!field) {
                Asx.#notify(list.map((text) => ({type: 'error', text})));
                continue;
            }

            field.setAttribute('aria-invalid', 'true');
            const small = document.createElement('small');
            small.className = 'asx-error';
            small.textContent = list.join(' ');
            field.insertAdjacentElement('afterend', small);
        }
    }

    static async #onClick(event) {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }

        const element = event.target.closest('[data-route]');
        // Forms and their submit buttons go through the submit event
        if (!element || element.tagName === 'FORM' || (element.form && element.type === 'submit')) {
            return;
        }

        event.preventDefault();
        // Before any await: a tab can only be opened during the click
        const target = Asx.#target(element.dataset.asxTarget);

        if (element.dataset.confirm && !(await Asx.confirm(element.dataset.confirm, element, null))) {
            Asx.#closeTab(target);
            return;
        }

        const method = (element.dataset.method ?? 'GET').toUpperCase();
        const params = element.dataset.params ? JSON.parse(element.dataset.params) : {};

        Asx.send(method === 'GET'
            ? {route: element.dataset.route, method, query: params, data: {}}
            : {route: element.dataset.route, method, query: {}, data: params}, {history: element.dataset.history ?? 'push', target});
    }

    static #onSubmit(event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-route')) {
            return;
        }

        event.preventDefault();
        Asx.submit(form, event.submitter);
    }

    static #onPopState(event) {
        if (!event.state?.route) {
            return;
        }

        Asx.send({route: event.state.route, method: 'GET', query: event.state.query ?? {}, data: {}}, {history: 'none'});
    }

    /**
     * URL of the request. In debug, the route and the query are added to read them in the network tab:
     * /asx?_asxdebug=GET /client/12&tab=orders. Display only: the server reads the envelope, never this URL.
     * Debug = the page holds data-asx-debug (asx_action() in Twig). The data of a POST is never added: URLs are kept in logs.
     */
    static #url(request) {
        if (request === null || !document.querySelector('[data-asx-debug]')) {
            return Asx.endpoint;
        }

        const name = CSS.escape(request.route ?? '');
        const source = document.querySelector(`[data-route="${name}"][data-asx-debug], [data-asx-src="${name}"][data-asx-debug]`);
        const [route, search] = (source?.dataset.asxDebug ?? request.route ?? '').split('?');
        const params = new URLSearchParams(search);
        const add = (key, value) => {
            if (value !== null && typeof value === 'object') {
                Object.entries(value).forEach(([child, item]) => add(`${key}[${child}]`, item));
            } else {
                params.set(key, value ?? '');
            }
        };
        Object.entries(request.query ?? {}).forEach(([key, value]) => add(key, value));
        // Symfony reads it in the URL of a POST
        params.delete('_method');

        const debug = new URLSearchParams({_asxdebug: `${request.method ?? 'GET'} ${route}`});
        return `${Asx.endpoint}?${[debug, params].filter(String).join('&').replaceAll('%2F', '/')}`;
    }

    static #headers(request) {
        const headers = {'Accept': 'application/json'};
        if (request !== null && !(request.files?.length)) {
            headers['Content-Type'] = 'application/json';
        }

        return headers;
    }

    /**
     * Body of the request: empty (start), JSON, or multipart with files.
     */
    static #encode(request) {
        if (request === null) {
            return undefined;
        }

        const {files = [], ...envelope} = request;
        // layout: layout displayed, the server sends the whole "layout" block if the screen changes it
        const body = {
            v: Asx.version,
            layout: document.body.dataset.asxLayout ?? null,
            blocks: [...document.querySelectorAll('[data-block]')].map((block) => block.dataset.block),
            ...envelope,
        };

        if (files.length === 0) {
            return JSON.stringify(body);
        }

        const multipart = new FormData();
        multipart.append('_asx', JSON.stringify(body));
        files.forEach(([name, file]) => multipart.append(name, file));

        return multipart;
    }

    /**
     * FormData → nested object, same rules as PHP: a[b][c], a[] → array.
     */
    static #toObject(formData) {
        const result = {};

        for (const [name, value] of formData) {
            if (value instanceof File) {
                continue;
            }

            const keys = name.replace(/]/g, '').split('[');
            let node = result;
            let key = keys[0];

            for (let i = 1; i <= keys.length; i++) {
                if (key === '') {
                    key = Array.isArray(node) ? node.length : Object.keys(node).length;
                }
                if (i === keys.length) {
                    node[key] = value;
                    break;
                }

                node[key] ??= keys[i] === '' ? [] : {};
                node = node[key];
                key = keys[i];
            }
        }

        return result;
    }

    /**
     * data-asx-target of a link or a form: "_blank" = new tab, opened now (during the click), else a selector
     * of the element showing the file (img, iframe, embed, object). null without data-asx-target.
     */
    static #target(value) {
        if (!value) {
            return null;
        }
        if (value === '_blank') {
            const tab = window.open('', '_blank');
            if (tab) {
                tab.opener = null;
            }
            return tab;
        }

        return document.querySelector(value);
    }

    // Tab opened for nothing (cancelled, envelope instead of a file): closed
    static #closeTab(target) {
        if (target && !(target instanceof Element)) {
            target.close();
        }
    }

    /**
     * Elements whose file is loaded through the protocol, without a public URL:
     *   <img data-asx-src="/document/12/preview" data-params='{"page":1}'>
     */
    static #loadSources(root) {
        root.querySelectorAll('[data-asx-src]').forEach((element) => {
            const query = element.dataset.params ? JSON.parse(element.dataset.params) : {};
            Asx.send({route: element.dataset.asxSrc, method: 'GET', query, data: {}}, {history: 'none', target: element});
        });
    }

    /**
     * File received: Content-Disposition "attachment" (or no target) = download;
     * "inline" with a target = shown in it (new tab, or src of the element).
     */
    static async #file(response, target) {
        const disposition = response.headers.get('Content-Disposition') ?? '';
        if (target === null || /^\s*attachment/i.test(disposition)) {
            Asx.#closeTab(target);
            return Asx.#download(response);
        }

        const url = URL.createObjectURL(await response.blob());
        if (!(target instanceof Element)) {
            target.location.href = url;
            return;
        }

        // Blob of the previous file shown in this element: freed
        const previous = Asx.#objectUrls.get(target);
        if (previous) {
            URL.revokeObjectURL(previous);
        }
        Asx.#objectUrls.set(target, url);
        if (target instanceof HTMLObjectElement) {
            target.data = url;
        } else {
            target.src = url;
        }
    }

    static async #download(response) {
        const blob = await response.blob();
        const disposition = response.headers.get('Content-Disposition') ?? '';
        const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition);
        const url = URL.createObjectURL(blob);

        const link = document.createElement('a');
        link.href = url;
        link.download = match ? decodeURIComponent(match[1]) : 'document';
        document.body.append(link);
        link.click();
        link.remove();

        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    /**
     * Loading indicator: shown after a short delay, to avoid flickering.
     */
    static #loading(active) {
        Asx.#pending += active ? 1 : -1;

        if (active && Asx.#pending === 1) {
            Asx.#loaderTimer = setTimeout(() => {
                document.documentElement.setAttribute('aria-busy', 'true');
                document.dispatchEvent(new CustomEvent('asx:loading', {detail: true}));
            }, Asx.loaderDelay);
        }

        if (!active && Asx.#pending === 0) {
            clearTimeout(Asx.#loaderTimer);
            document.documentElement.removeAttribute('aria-busy');
            document.dispatchEvent(new CustomEvent('asx:loading', {detail: false}));
        }
    }

    // Request failure: detail = { status (0 = network failure), messages, profiler (dev), route }
    static #error(status, messages, profiler, request) {
        document.dispatchEvent(new CustomEvent('asx:error', {
            detail: {status, messages, profiler, route: request?.route ?? null},
        }));
    }

    static #notify(messages) {
        messages.forEach((message) => {
            document.dispatchEvent(new CustomEvent('asx:message', {detail: message}));
        });
    }
}
