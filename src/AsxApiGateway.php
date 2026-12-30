<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

// API mode (asx.api): the calls of other applications go through one URL, protected here once for all.
//   POST <asx.api.path> → body = envelope { v, route, method, query, data }, key in the X-API-Key header
//   Only the routes under <asx.api.path>/ are reached. Neither cookie, nor session, nor redirect: the API is not a screen.
//   Response { v, status, data, error }, with the real HTTP status, or the file for a download.
// One object per access of asx.api, each with its URL. Without key, the access reaches the screens instead (mobile application):
// AsxGateway then runs its own protocol, and only asks here for the IP.
// Called by AsxGateway: the Kernel does not change. Without asx.api, this mode does not exist.
final class AsxApiGateway
{
    public const KEY_HEADER = 'X-API-Key';

    // Error codes, read by the calling program
    private const CODES = [
        400 => 'bad_request',
        401 => 'unauthorized',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        422 => 'invalid_data',
        500 => 'server_error',
        503 => 'unavailable',
    ];
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * @param string|null     $path the only URL of the API, e.g. /api; null: no API
     * @param string|null     $key  key expected from the callers; empty: nobody enters; null: no key, reaches the screens and not the routes under $path
     * @param string|string[] $ips  IPs or CIDR allowed: list, JSON list or comma-separated; empty: every IP, the key is still required
     * @param string[]        $others  URLs under $path that belong to another access: their routes are not reached from here
     */
    public function __construct(
        private readonly ?string $path,
        private readonly ?string $key,
        private readonly array|string $ips,
        private readonly array $others = [],
    ) {
    }

    // Is this request for the API?
    public function supports(Request $request): bool
    {
        return $this->path !== null && $request->getPathInfo() === $this->path;
    }

    public function hasScreens(): bool
    {
        return $this->key === null;
    }

    // Key and IP; null: the request may enter
    public function refuse(Request $request): ?HttpException
    {
        if (!$this->isIpAllowed($request)) {
            return new HttpException(403, 'IP not allowed.');
        }
        if ($this->key !== null && ($this->key === '' || !hash_equals($this->key, (string) $request->headers->get(self::KEY_HEADER)))) {
            return new HttpException(401, 'Missing or invalid key.');
        }

        return null;
    }

    // Route reserved to the API, whatever the way it is written: the Symfony router decodes the path
    public function isApiRoute(string $route): bool
    {
        if ($this->path === null) {
            return false;
        }
        $route = rawurldecode($route);

        // Without key, only the URL itself: "/mobile/login" may be a screen
        return $route === $this->path || (!$this->hasScreens() && str_starts_with($route, $this->path.'/'));
    }

    private function isOther(string $route): bool
    {
        $route = rawurldecode($route);
        foreach ($this->others as $path) {
            if ($route === $path || str_starts_with($route, $path.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \Closure(Request): Response $symfony normal Symfony handling of a main request (parent::handle of the Kernel)
     */
    public function handle(Request $request, \Closure $symfony): Response
    {
        $refusal = $this->refuse($request);
        if ($refusal !== null) {
            return $this->error($refusal->getStatusCode(), $refusal->getMessage());
        }
        if (!$request->isMethod('POST')) {
            return $this->error(405, 'POST only.');
        }

        $envelope = $this->decode($request);
        if ($envelope === null) {
            return $this->error(400, 'Invalid envelope.');
        }
        if (!$this->isApiRoute($envelope['route']) || rawurldecode($envelope['route']) === $this->path || $this->isOther($envelope['route'])) {
            return $this->error(404, 'Route not found.');
        }

        return $this->convert($symfony($this->forge($request, $envelope)));
    }

    private function isIpAllowed(Request $request): bool
    {
        $ips = $this->ips;
        if (is_string($ips)) {
            $ips = trim($ips);
            if ($ips === '') {
                return true;
            }
            if ($ips[0] === '[') {
                // Malformed list: exception, never an open door
                $ips = json_decode($ips, true, 2, JSON_THROW_ON_ERROR);
            } else {
                $ips = array_map('trim', explode(',', $ips));
            }
        }
        if ($ips === []) {
            return true;
        }
        $ip = $request->getClientIp();

        return $ip !== null && IpUtils::checkIp($ip, $ips);
    }

    private function decode(Request $request): ?array
    {
        try {
            $envelope = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($envelope) || ($envelope['v'] ?? null) !== AsxResponse::VERSION) {
            return null;
        }

        $route = $envelope['route'] ?? null;
        $method = $envelope['method'] ?? 'GET';
        $query = $envelope['query'] ?? [];
        $data = $envelope['data'] ?? [];
        // Absolute path, neither host nor scheme
        if (!is_string($route) || !preg_match('~^/(?!/)[^\s?#]*$~', $route)) {
            return null;
        }
        if (!is_string($method) || !in_array(strtoupper($method), self::METHODS, true)) {
            return null;
        }
        if (!is_array($query) || !is_array($data)) {
            return null;
        }

        return ['route' => $route, 'method' => strtoupper($method), 'query' => $query, 'data' => $data];
    }

    // Fake request: real route and method, data as JSON. The IP and the headers are kept, without the cookies nor the key.
    private function forge(Request $request, array $envelope): Request
    {
        $server = $request->server->all();
        unset($server['HTTP_COOKIE'], $server['HTTP_X_API_KEY'], $server['CONTENT_LENGTH'], $server['HTTP_CONTENT_LENGTH'], $server['HTTP_CONTENT_TYPE']);
        $server['CONTENT_TYPE'] = 'application/json';
        $server['HTTP_ACCEPT'] = 'application/json';

        $uri = $envelope['route'];
        if ($envelope['query'] !== []) {
            $uri .= '?'.http_build_query($envelope['query']);
        }
        $content = null;
        if ($envelope['method'] !== 'GET') {
            $content = json_encode($envelope['data'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }

        return Request::create($uri, $envelope['method'], [], [], [], $server, $content);
    }

    private function convert(Response $response): Response
    {
        $status = $response->getStatusCode();
        $type = (string) $response->headers->get('Content-Type');

        if ($response->isRedirection()) {
            return $this->error(500, 'Unexpected redirect.');
        }

        $body = null;
        if (str_contains($type, 'json')) {
            $body = json_decode((string) $response->getContent(), true);
        }
        if ($status >= 400) {
            $message = Response::$statusTexts[$status] ?? 'Error '.$status;
            foreach (['detail', 'message', 'error_message'] as $field) {
                if (is_array($body) && is_string($body[$field] ?? null) && $body[$field] !== '') {
                    $message = $body[$field];
                    break;
                }
            }

            return $this->error($status, $message, $body);
        }
        if (str_contains($type, 'json')) {
            return $this->json($status, $body, null);
        }
        if ($status === 204) {
            return $this->json(200, null, null);
        }
        if ($type === '' || str_starts_with($type, 'text/html')) {
            return $this->error(500, 'The route did not answer in JSON.');
        }

        // File (PDF, export...): sent as it is
        $response->headers->remove('Set-Cookie');

        return $response;
    }

    // details: whole answer of the controller, e.g. the invalid fields
    private function error(int $status, string $message, mixed $details = null): JsonResponse
    {
        return $this->json($status, null, [
            'code' => self::CODES[$status] ?? 'http_'.$status,
            'message' => $message,
            'details' => $details,
        ]);
    }

    private function json(int $status, mixed $data, ?array $error): JsonResponse
    {
        $response = new JsonResponse(['v' => AsxResponse::VERSION, 'status' => $status, 'data' => $data, 'error' => $error], $status);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
