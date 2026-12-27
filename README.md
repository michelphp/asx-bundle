# AsxBundle

A Symfony application behind a single URL: the browser only talks to `/asx`, the real route travels in the request body, Twig renders the blocks that change, a dependency-free ES module swaps them in the page.

PHP 8.1+ · Symfony 5.4, 6, 7

📖 **[Documentation](https://michelphp.github.io/asx-bundle/docs.html)**

## Install

```bash
composer require michel/asx-bundle
```

```php
// config/bundles.php
return [
    // ...
    Michel\AsxBundle\AsxBundle::class => ['all' => true],
];
```

```php
// src/Kernel.php
public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
{
    // Your own paths, served out of the protocol: webhooks, links sent by email...
    if ($type !== self::MAIN_REQUEST || str_starts_with($request->getPathInfo(), '/webhook/')) {
        return parent::handle($request, $type, $catch);
    }

    $this->boot();

    return $this->getContainer()->get(AsxGateway::class)
        ->handle($request, fn (Request $fake): Response => parent::handle($fake, $type, $catch));
}
```

```twig
{# templates/base.html.twig #}
<body data-asx-path="{{ asx_path }}" data-asx-route="{{ asx_route }}" data-asx-layout="{% block asx_layout %}none{% endblock %}">
    <div data-block="layout">{% block layout %}{% endblock %}</div>
</body>
```

```js
// assets/app.js
import Asx from '../vendor/michel/asx-bundle/assets/asx.js';

Asx.start();
```

## Configuration

```yaml
# config/packages/asx.yaml (optional)
asx:
  # Pages, for the browser
  web:
    path: /asx
    start_route: /
    entries:
      /admin: /admin
    access:
      ips:
        /admin: '%env(json:ADMIN_IPS)%'
    messages:
      404: 'Écran introuvable.'
  # Storage of asx_action(), see "Hidden routes"
  actions:
    handler: sqlite
    options:
      path: '%kernel.project_dir%/var/asxcontext.db'
    lifetime: 7200
    guest_lifetime: 900
  # Calls of other applications, see "API mode"
  api:
    path: /api
    key: '%env(API_KEY)%'
    ips: '%env(API_TRUSTED_IPS)%'
```

Version 2 moved the page options from `asx` to `asx.web`. Nothing else changes for them.

| Option        | Default | Description                                                        |
|---------------|---------|--------------------------------------------------------------------|
| `web.path` | `/asx`  | The only URL of the application (`/` serves the same first page)  |
| `web.start_route` | `/`     | Route rendered on the first page                                   |
| `web.messages` | English | Message shown for an HTTP error status, replacing the default one  |
| `web.entries` | none    | Other URLs serving a first page on GET, URL => start route (e.g. `/admin: /admin`) |
| `web.access.ips` | none    | Route prefixes reserved to some client IPs or CIDR (404 for the others) |
| `actions.handler` | `sqlite` | Storage of `asx_action()`: `sqlite`, or your class implementing `AsxActionHandler` |
| `actions.options` | `path: var/asxcontext.db` | Options of the handler |
| `actions.lifetime` | `7200` | Seconds without activity before the tokens of a session expire |
| `actions.guest_lifetime` | `900` | Same, for a visitor who arrives without session, until the first action |
| `api.path`    | none    | API mode: the only URL of the API, e.g. `/api` (see below)            |
| `api.key`     | none    | Key expected from the callers, required with `api.path`            |
| `api.ips`     | none    | IPs or CIDR allowed to call the API; empty: every IP, the key is still required |

### `entries`: key and value

Each entry reads `URL opened by the browser: route rendered as the first page`.

- **Key**: the URL typed or bookmarked (`GET` only). Without an entry, that URL answers 404 like every URL other than `path` and `/`.
- **Value**: the route the gateway renders behind it, exactly like `start_route` for `/`. After this first page, everything goes through `path`.

Both are often the same, because the entry shows its own page:

```yaml
entries:
  /admin: /admin            # GET /admin shows the /admin route
  /login: /login            # GET /login shows the login page (e.g. after a firewall redirect)
  /dashboard: /admin/stats  # GET /dashboard opens straight on /admin/stats
```

The browser keeps the URL it opened; the route only decides what is rendered.

## Hidden routes (optional)

`data-route="/client/12"` shows the route in the HTML. With `asx_action()`, the page holds a token instead; the route, the method and the parameters stay on the server, in SQLite:

```twig
<a {{ asx_action('/client/12') }}>Client 12</a>
<button {{ asx_action('/client/12/delete', 'POST') }} data-confirm="Delete?">Delete</button>
<button {{ asx_action('/cart/add', 'POST', {id: 12}, {once: false}) }}>+1</button>
<form {{ asx_form('/client/save', 'POST') }}>...</form>
<img {{ asx_src('/document/12/preview') }}>
```

```html
<a data-route="kX82hdQ0cVnW3mB7sLr5Yg.0">Client 12</a>
```

In PHP: `AsxResponse::redirect($actions->create('/client/12'))`, with the service `Michel\AsxBundle\AsxActions`.

- A token only works in the session it was given to (410 otherwise), until `lifetime` without activity.
- A `GET` can be repeated. The other methods run once (409 the second time), except with `{once: false}`. After a 4xx (invalid form), it can be sent again.
- The parameters given to the function cannot be changed by the browser.
- Nothing to switch on: without any `asx_action()`, nothing is stored. The `sqlite` handler needs `pdo_sqlite`, and a local disk (one server).

**It is up to you to write every route this way.** A route in clear is still accepted: `asx_action()` hides a route, it does not forbid it. Someone who guesses `/client/13` can send it, so keep checking the rights in your controllers and your firewall.

## API mode (optional)

ASX is made for screens. The calls of other applications have their own entry, off by default: one URL, one key, checked once for every route.

```yaml
# config/packages/asx.yaml
asx:
  api:
    path: /api                       # any path you want
    key: '%env(API_KEY)%'            # empty: nobody enters
    ips: '%env(API_TRUSTED_IPS)%'    # list, JSON list or comma-separated; empty: every IP
```

Nothing to add in your Kernel: `AsxGateway` handles both.

Your controllers stay normal Symfony routes under `<api.path>/`. They are only reached through `POST <api.path>`:

```
POST /api
X-API-Key: ...
{ "v": 1, "route": "/api/users/12", "method": "PUT", "query": {}, "data": { "active": false } }

200  { "v": 1, "status": 200, "data": { "id": 12 }, "error": null }
404  { "v": 1, "status": 404, "data": null, "error": { "code": "not_found", "message": "...", "details": null } }
```

| | Pages (`web.path`) | API (`api.path`) |
|---|---|---|
| Access | your firewall, session | key and IP, before Symfony |
| Cookies | sent both ways | never |
| `data` | form fields | JSON body: `$request->toArray()` |
| HTTP status | always 200 | the real one |
| Redirect | followed; another site is opened by the browser | error 500 |
| Routes reached | all but the API ones | only the ones under `api.path` |

A file (PDF, export...) is sent as it is. Called at its own URL, an API route answers 404. Do not let `/api/` through in your Kernel: its routes would answer without the key. For a caller that cannot send the envelope, let its exact path through (`$request->getPathInfo() === '/api/trace'`): that route then checks its caller itself. The firewall still sees each call: let `^/api/` through, the gateway already checked it.

From another application (needs `michel/httpclient`):

```php
$client = new AsxApiClient('https://other.app/api', $key);
$user = $client->call('PUT', '/api/users/12', data: ['active' => false]);   // AsxApiException if refused
```

## What you get

- `Michel\AsxBundle\AsxGateway`: the single entry point, called by your Kernel. Every other URL answers 404, the profiler is let through in debug.
- `Michel\AsxBundle\AsxApiGateway`: the rules of the API mode, called by `AsxGateway`, `Michel\AsxBundle\AsxApiClient`: its PHP client.
- `Michel\AsxBundle\AsxRenderer`: `$asx->render($template, $context, $title, $blocks)` renders the full page, or only the blocks the client needs.
- `Michel\AsxBundle\AsxResponse`: the JSON envelope (`redirect`, `data`, `failure`, `withMessage`, `withErrors`, `withEvent`).
- `Michel\AsxBundle\AsxActions`: the tokens, behind `asx_action()`, `asx_form()` and `asx_src()`.
- `assets/asx.js`: the client, one ES module without dependency.

## Tests

```bash
php vendor/bin/unitester tests
```

## Status

Alpha. Issues: [github.com/michelphp/asx-bundle/issues](https://github.com/michelphp/asx-bundle/issues)

## License

MPL-2.0
