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
    // Your own paths, served out of the protocol: API, webhooks...
    if ($type !== self::MAIN_REQUEST || str_starts_with($request->getPathInfo(), '/api/')) {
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
  path: /asx
  start_route: /
  entries:
    /admin: /admin
  access:
    ips:
      /admin: '%env(json:ADMIN_IPS)%'
  messages:
    404: 'Écran introuvable.'
```

| Option        | Default | Description                                                        |
|---------------|---------|--------------------------------------------------------------------|
| `path`        | `/asx`  | The only URL of the application (`/` serves the same first page)  |
| `start_route` | `/`     | Route rendered on the first page                                   |
| `messages`    | English | Message shown for an HTTP error status, replacing the default one  |
| `entries`     | none    | Other URLs serving a first page on GET, URL => start route (e.g. `/admin: /admin`) |
| `access.ips`  | none    | Route prefixes reserved to some client IPs or CIDR (404 for the others) |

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

## What you get

- `Michel\AsxBundle\AsxGateway`: the single entry point, called by your Kernel. Every other URL answers 404, the profiler is let through in debug.
- `Michel\AsxBundle\AsxRenderer`: `$asx->render($template, $context, $title, $blocks)` renders the full page, or only the blocks the client needs.
- `Michel\AsxBundle\AsxResponse`: the JSON envelope (`redirect`, `data`, `failure`, `withMessage`, `withErrors`, `withEvent`).
- `assets/asx.js`: the client, one ES module without dependency.

## Tests

```bash
php vendor/bin/unitester tests
```

## Status

Alpha. Issues: [github.com/michelphp/asx-bundle/issues](https://github.com/michelphp/asx-bundle/issues)

## License

MPL-2.0
