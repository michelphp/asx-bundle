<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Entry point of the application, called by the Kernel for each main request:
//   GET <path> without body → first page, rendered in full (HTML)
//   POST <path of asx.api>      → call of another application, see AsxApiGateway; without key, same protocol as POST <path>, see enter()
//   POST <path>             → body = envelope { v, route, method, query, data, layout, blocks };
//                             fake request passed to the Symfony router, response converted to an AsxResponse
// asx.web.security ($actions): the route of the envelope must be a token of asx_action(). The route, method and parameters
// stored for it are used, and a path is refused.
// Symfony redirects inside the application are followed on the server: the client receives the final screen.
// A redirect to another site is given to the client, which opens it.
// Any other URL answers 404, except the profiler in debug. The paths served outside the protocol
// (API, webhooks...) are let through by the Kernel, before it calls the gateway.
final class AsxGateway
{
    // Attribute of the fake request: response expected as a JSON envelope (blocks), not as a full page
    public const ATTRIBUTE = '_asx';
    // Attribute of the fake request: layout displayed by the client
    public const LAYOUT_ATTRIBUTE = '_asx_layout';
    // Attribute of the fake request: [data-block] present in the client's page
    public const BLOCKS_ATTRIBUTE = '_asx_blocks';
    // Attribute of the fake request: action of the token sent by the client, checked by AsxActionListener
    // { context, number, owner, kind, fingerprint, route, method, query, data, once }
    public const ACTION_ATTRIBUTE = '_asx_action';
    // Same action, on the fake requests that follow its redirect
    public const ORIGIN_ATTRIBUTE = '_asx_origin';
    // Attribute of the fake request: name of the access of asx.api that received the call (the ones without key), null for the browser.
    // The client cannot write it: the application may rely on it to recognize the caller
    public const API_ATTRIBUTE = '_asx_api';
    // Attribute of a refused request: HTTP exception thrown by AsxExceptionListener, inside Symfony
    // (error page, profiler and logs of Symfony, as for any other error)
    public const EXCEPTION_ATTRIBUTE = '_asx_exception';

    // Messages shown to the user for the Symfony HTTP errors (the technical detail stays in the profiler)
    public const MESSAGES = [
        400 => 'Invalid request.',
        401 => 'Session expired, please log in again.',
        403 => 'Access denied to this screen.',
        404 => 'Screen not found.',
        405 => 'Action not allowed on this screen.',
        500 => 'The server encountered an error.',
        503 => 'Service temporarily unavailable.',
    ];

    // Same, with asx.web.security
    private const TOKEN_MESSAGES = [
        409 => 'Action already done, or no longer possible.',
        410 => 'This page has expired, please open it again.',
    ];

    // Redirects followed before giving up
    private const MAX_REDIRECTS = 5;
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    // Dev tools, in debug only
    private const DEBUG_PATHS = '#^/(_profiler|_wdt)(/|$)#';

    private readonly array $messages;
    /** @var AsxApiGateway[] by name */
    private readonly array $apis;

    /**
     * @param string             $path       the only URL of the application, e.g. /asx (the site root is the same)
     * @param string             $startRoute route of the first page
     * @param array<int, string> $messages   messages of the HTTP errors, replacing MESSAGES status by status
     * @param array<string, string[]|string> $allowedIps route prefix => client IPs or CIDR allowed (404 for the others)
     * @param array<string, string> $entries other URLs serving a first page (GET only), URL => start route
     * @param array<string, AsxApiGateway>|AsxApiGateway|null $apis the accesses of asx.api, by name; their routes are never reached from a screen
     * @param AsxActions|null $actions asx.web.security: reads the tokens, the paths are refused; null: off, only paths are accepted
     */
    public function __construct(
        private readonly string $path,
        private readonly string $startRoute,
        array $messages,
        private readonly bool $debug,
        private readonly array $allowedIps = [],
        private readonly array $entries = [],
        array|AsxApiGateway|null $apis = null,
        private readonly ?AsxActions $actions = null,
    ) {
        $this->messages = array_replace(self::MESSAGES, $actions === null ? [] : self::TOKEN_MESSAGES, $messages);
        $this->apis = is_array($apis) ? $apis : array_filter(['api' => $apis]);
    }

    /**
     * @param \Closure(Request): Response $symfony normal Symfony handling of a main request (parent::handle of the Kernel)
     */
    public function handle(Request $request, \Closure $symfony): Response
    {
        // Calls of other applications: their own rules, nothing to add in the Kernel
        foreach ($this->apis as $name => $api) {
            if ($api->supports($request)) {
                return $api->hasScreens() ? $this->enter((string) $name, $api, $request, $symfony) : $api->handle($request, $symfony);
            }
        }

        $path = $request->getPathInfo();
        // Other entry (e.g. /admin): its own first page, then the same protocol on path
        if (isset($this->entries[$path]) && $request->isMethod('GET')) {
            return $this->start($request, $symfony, $this->entries[$path]);
        }
        if ($path !== '/' && $path !== $this->path) {
            if ($this->debug && preg_match(self::DEBUG_PATHS, $path)) {
                return $symfony($request);
            }
            return $this->refuse($request, $symfony, new NotFoundHttpException(sprintf('No ASX entry point for "%s".', $path)));
        }

        if ($request->isMethod('GET') || ($request->isMethod('POST') && $this->isEmpty($request))) {
            return $this->start($request, $symfony);
        }
        if ($request->isMethod('POST')) {
            return $this->dispatch($request, $symfony);
        }

        return $this->refuse($request, $symfony, new MethodNotAllowedHttpException(['GET', 'POST']));
    }

    // Access of asx.api without key, e.g. a mobile application: the screens, called by a program and not by a page.
    // Without page there is no token: the routes are in clear. The ones of the API and of access.ips are never reached.
    private function enter(string $name, AsxApiGateway $api, Request $request, \Closure $symfony): Response
    {
        $request->attributes->set(self::API_ATTRIBUTE, $name);
        $refusal = $api->refuse($request);
        if ($refusal === null && !$request->isMethod('POST')) {
            $refusal = new MethodNotAllowedHttpException(['POST']);
        }

        return $refusal === null ? $this->dispatch($request, $symfony) : $this->toEnvelope($this->refuse($request, $symfony, $refusal));
    }

    private function isFromApi(Request $request): bool
    {
        return $request->attributes->get(self::API_ATTRIBUTE) !== null;
    }

    private function isApiRoute(string $route): bool
    {
        foreach ($this->apis as $api) {
            if ($api->isApiRoute($route)) {
                return true;
            }
        }

        return false;
    }

    // Refused request: handled by Symfony, which throws the exception (AsxExceptionListener) before the router and the firewall
    private function refuse(Request $request, \Closure $symfony, HttpExceptionInterface $exception): Response
    {
        $request->attributes->set(self::EXCEPTION_ATTRIBUTE, $exception);

        return $symfony($request);
    }

    // First page: full rendering
    private function start(Request $request, \Closure $symfony, ?string $route = null): Response
    {
        $fake = $this->forge($request, $route ?? $this->startRoute, 'GET', [], [], [], []);
        [$response, $cookies] = $this->follow($request, $fake, $symfony, false, []);

        return $response === null
            ? $this->refuse($request, $symfony, new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, 'Too many redirects.'))
            : $this->withCookies($response, $cookies);
    }

    // Application request: envelope decoded, fake request routed, response converted to an envelope
    private function dispatch(Request $request, \Closure $symfony): Response
    {
        $envelope = $this->decode($request);
        if ($envelope === null) {
            return $this->toEnvelope($this->refuse($request, $symfony, new BadRequestHttpException('Invalid ASX envelope.')));
        }
        $action = null;
        if ($this->actions !== null && !$this->isFromApi($request)) {
            if (!preg_match(AsxActions::PATTERN, $envelope['route'])) {
                return $this->toEnvelope($this->refuse($request, $symfony, new BadRequestHttpException(sprintf('Route "%s" refused by asx.web.security: write it with asx_action().', $envelope['route']))));
            }
            $action = $this->actions->find($envelope['route']);
            if ($action === null) {
                return $this->toEnvelope($this->refuse($request, $symfony, new GoneHttpException('Unknown or expired ASX token.')));
            }
            $envelope = $this->applyAction($action, $envelope);
        }

        // State of the client's page: layout and displayed blocks
        $client = ['layout' => $envelope['layout'], 'blocks' => $envelope['blocks']];
        $fake = $this->forge($request, $envelope['route'], $envelope['method'], $envelope['query'], $envelope['data'],
            $request->files->all(), [], true, $client);
        $fake->attributes->set(self::ACTION_ATTRIBUTE, $action);
        [$response, $cookies] = $this->follow($request, $fake, $symfony, true, $client);

        return $response === null
            ? $this->toEnvelope($this->refuse($request, $symfony, new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, 'Too many redirects.')))
            : $this->withCookies($this->toEnvelope($response), $cookies);
    }

    // Route, method and parameters of the server; the client only adds its own values
    private function applyAction(array $action, array $envelope): array
    {
        $data = $envelope['data'];
        // Names as PHP reads them in a URL: "id[0]" or " id" would replace the "id" of the server
        parse_str(http_build_query($envelope['query']), $query);
        // Symfony would run another method
        unset($query['_method'], $data['_method']);
        // In both: Request::get() reads the query before the data
        $fixed = $action['query'] + $action['data'];

        return [
            'route' => $action['route'],
            'method' => $action['method'],
            'query' => $action['query'] + array_diff_key($query, $fixed),
            'data' => $action['data'] + array_diff_key($data, $fixed),
        ] + $envelope;
    }

    // Runs the fake request and follows the Symfony redirects here (login, after a POST...):
    // the client receives the final screen, in a single round trip.
    // Returns [final response, or null after too many redirects; cookies set on the way]
    private function follow(Request $request, Request $fake, \Closure $symfony, bool $partial, array $client): array
    {
        $cookies = [];
        $action = $fake->attributes->get(self::ACTION_ATTRIBUTE);

        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            // The API has its own entry, with its key
            if ($this->isApiRoute($fake->getPathInfo())) {
                return [$this->refuse($request, $symfony, new NotFoundHttpException(sprintf('ASX route "%s" reserved to the API (asx.api).', $fake->getPathInfo()))), $cookies];
            }

            // Every route reached (start, envelope, redirect) is checked against access.ips
            if (!$this->isAllowed($request, $fake->getPathInfo())) {
                return [$this->refuse($request, $symfony, new NotFoundHttpException(sprintf('ASX route "%s" reserved to other IPs (access.ips).', $fake->getPathInfo()))), $cookies];
            }

            $response = $symfony($fake);

            // Cookies set on the way (session...): sent with the next requests and to the browser
            foreach ($response->headers->getCookies() as $cookie) {
                $cookies[$cookie->getName()] = $cookie;
            }

            $target = $response->isRedirection() ? $this->target($request, $response) : null;
            if ($target === null) {
                return [$response, $cookies];
            }

            $fake = $this->forge($request, $target[0], 'GET', $target[1], [], [], $cookies, $partial, $client);
            $fake->attributes->set(self::ORIGIN_ATTRIBUTE, $action);
        }

        return [null, $cookies];
    }

    // Envelope read as JSON, or from the "_asx" field in multipart (files); null if invalid
    private function decode(Request $request): ?array
    {
        $raw = str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data')
            ? $request->request->get('_asx')
            : $request->getContent();

        try {
            $envelope = json_decode((string) $raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($envelope) || ($envelope['v'] ?? null) !== AsxResponse::VERSION) {
            return null;
        }

        $route = $envelope['route'] ?? null;
        $method = strtoupper((string) ($envelope['method'] ?? 'GET'));
        $query = $envelope['query'] ?? [];
        $data = $envelope['data'] ?? [];
        $layout = $envelope['layout'] ?? null;
        $blocks = $envelope['blocks'] ?? [];

        // Internal route only: absolute path, neither host nor scheme, never the gateway itself
        $isToken = $this->actions !== null && !$this->isFromApi($request) && is_string($route) && preg_match(AsxActions::PATTERN, $route);
        if (!is_string($route) || (!$isToken && !preg_match('~^/(?!/)[^\s?#]*$~', $route)) || $route === $this->path) {
            return null;
        }
        if (!in_array($method, self::METHODS, true) || !is_array($query) || !is_array($data)) {
            return null;
        }
        if ($layout !== null && !is_string($layout)) {
            return null;
        }
        if (!is_array($blocks) || !array_is_list($blocks) || array_filter($blocks, 'is_string') !== $blocks) {
            return null;
        }

        return ['route' => $route, 'method' => $method, 'query' => $query, 'data' => $data, 'layout' => $layout, 'blocks' => $blocks];
    }

    // Fake request: same client (cookies, headers, IP), real route and real method
    private function forge(Request $request, string $route, string $method, array $query, array $data, array $files,
        array $cookies, bool $partial = false, array $client = []): Request
    {
        $server = $request->server->all();
        unset($server['CONTENT_TYPE'], $server['CONTENT_LENGTH'], $server['HTTP_CONTENT_TYPE'], $server['HTTP_CONTENT_LENGTH']);

        $cookieValues = $request->cookies->all();
        foreach ($cookies as $name => $cookie) {
            // Cookie removed on the way (logout...): absent from the next request
            if ($cookie->getValue() === null || $cookie->isCleared()) {
                unset($cookieValues[$name]);
            } else {
                $cookieValues[$name] = $cookie->getValue();
            }
        }

        $uri = $query === [] ? $route : $route.'?'.http_build_query($query);
        $fake = Request::create($uri, $method, $method === 'GET' ? [] : $data, $cookieValues, $method === 'GET' ? [] : $files, $server);
        $fake->attributes->set(self::ATTRIBUTE, $partial);
        $fake->attributes->set(self::LAYOUT_ATTRIBUTE, $client['layout'] ?? null);
        $fake->attributes->set(self::BLOCKS_ATTRIBUTE, $client['blocks'] ?? []);
        $fake->attributes->set(self::API_ATTRIBUTE, $request->attributes->get(self::API_ATTRIBUTE));

        return $fake;
    }

    // Any Symfony response brought back to the protocol (except files, sent as they are)
    private function toEnvelope(Response $response): Response
    {
        if ($response instanceof AsxResponse) {
            return $this->withDebugInfo($response, $response);
        }

        // Internal redirects were already followed (follow): only redirects out of the application remain
        $type = (string) $response->headers->get('Content-Type');
        $location = (string) $response->headers->get('Location');

        if ($response->isRedirection() && preg_match('~^(https?:)?//~i', $location)) {
            // Other site: opened by the client (http and https only: "javascript:" would run in the page)
            $envelope = new AsxResponse(['redirect' => ['url' => $location]]);
        } elseif ($response->isRedirection()) {
            $envelope = AsxResponse::failure(Response::HTTP_INTERNAL_SERVER_ERROR, 'Redirect out of the application.');
        } elseif (str_contains($type, 'json')) {
            $envelope = AsxResponse::data(json_decode((string) $response->getContent(), true), $response->getStatusCode());
        } elseif ($response->getStatusCode() >= 400) {
            $status = $response->getStatusCode();
            $envelope = AsxResponse::failure($status, $this->messages[$status] ?? 'Error '.$status.'.');
        } elseif ($type === '' || str_starts_with($type, 'text/html')) {
            $envelope = AsxResponse::failure(Response::HTTP_INTERNAL_SERVER_ERROR, 'Response out of the ASX protocol.');
        } else {
            // File (PDF, export...): downloaded as it is by the client
            return $response;
        }

        return $this->withDebugInfo($response, $envelope);
    }

    // Target of a Symfony redirect: [route, query], null if out of the application
    private function target(Request $request, Response $response): ?array
    {
        $location = (string) $response->headers->get('Location');
        $parts = parse_url($location);
        if ($location === '' || $parts === false) {
            return null;
        }
        if (isset($parts['scheme']) || isset($parts['host'])) {
            // Absolute URL: followed only on the host of the request (a path of another site may exist here too)
            $scheme = strtolower($parts['scheme'] ?? $request->getScheme());
            $host = strtolower($parts['host'] ?? '');
            if (isset($parts['port']) && $parts['port'] !== (['http' => 80, 'https' => 443][$scheme] ?? null)) {
                $host .= ':'.$parts['port'];
            }
            if ($host !== $request->getHttpHost()) {
                return null;
            }
        }

        $query = [];
        parse_str($parts['query'] ?? '', $query);

        return [$parts['path'] ?? '/', $query];
    }

    private function withCookies(Response $response, array $cookies): Response
    {
        foreach ($cookies as $cookie) {
            $response->headers->setCookie($cookie);
        }
        return $response;
    }

    // In dev: link to the profiler of the fake request, to debug from the browser console
    private function withDebugInfo(Response $source, Response $envelope): Response
    {
        if ($this->debug && $envelope instanceof AsxResponse && $source->headers->has('X-Debug-Token-Link')) {
            $envelope->withDebug(['profiler' => $source->headers->get('X-Debug-Token-Link')]);
        }
        return $envelope;
    }

    // Client IP (Request::getClientIp: framework.trusted_proxies) allowed for the route, by prefix of access.ips.
    // From an access of asx.api: never
    private function isAllowed(Request $request, string $route): bool
    {
        // The Symfony router decodes the path: "/%61dmin" is "/admin"
        $route = rawurldecode($route);
        foreach ($this->allowedIps as $prefix => $ips) {
            $prefix = rtrim($prefix, '/');
            if ($route === $prefix || str_starts_with($route, $prefix.'/')) {
                $ip = $request->getClientIp();
                if ($this->isFromApi($request) || $ip === null || !IpUtils::checkIp($ip, (array) $ips)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function isEmpty(Request $request): bool
    {
        return $request->getContent() === '' && $request->request->count() === 0 && $request->files->count() === 0;
    }
}
