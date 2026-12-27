<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

// Tokens: the page holds "kX82hd....1" instead of a route, the real one stays on the server.
//   $actions->create('/client/12')             link
//   $actions->create('/client/12', 'DELETE')   runs only once
// All the actions of one answer share one random context; they are stored together at the end of the request.
// asx.web.security off: gives the route back, nothing is stored.
final class AsxActions
{
    // What create() gives: context and number
    public const PATTERN = '~^[A-Za-z0-9_-]{22}\.\d{1,6}$~D';

    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    // Absolute path, neither host, scheme nor query
    private const ROUTE = '~^/(?!/)[^\s?#]*$~D';

    // Attribute of the main request: actions given so far, false once they are stored
    private const ATTRIBUTE = '_asx_actions';

    /**
     * @param (\Closure(): AsxActionHandler)|null $handler null: asx.web.security off
     */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly ?\Closure $handler,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->handler !== null;
    }

    /**
     * @param array     $query fixed by the server: the client can add values, not replace these
     * @param array     $data  same, for the methods other than GET
     * @param bool|null $once  runs only once; default: every method but GET
     */
    public function create(string $route, string $method = 'GET', array $query = [], array $data = [], ?bool $once = null): string
    {
        $method = strtoupper($method);
        if (!preg_match(self::ROUTE, $route)) {
            throw new \InvalidArgumentException(sprintf('Invalid ASX route "%s": absolute path expected, without host nor query (give the query as parameters).', $route));
        }
        if (!in_array($method, self::METHODS, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid method "%s" for the ASX route "%s".', $method, $route));
        }

        if (!$this->isEnabled()) {
            return $route;
        }

        // Main request: a controller embedded in the page shares its context
        $request = $this->requestStack->getMainRequest()
            ?? throw new \LogicException(sprintf('No request to give the action "%s" to: a command or an email needs a real URL.', $route));
        $given = $request->attributes->get(self::ATTRIBUTE);
        if ($given === false) {
            throw new \LogicException(sprintf('Too late to give the action "%s": the response is already sent (streamed response?).', $route));
        }
        if ($given === null) {
            // 128 random bits: nothing to guess, nothing to decrypt. An object: not copied for each link
            $given = (object) ['context' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='), 'actions' => []];
            $request->attributes->set(self::ATTRIBUTE, $given);
        }

        $action = ['route' => $route, 'method' => $method, 'query' => $query, 'data' => $data, 'once' => $once ?? $method !== 'GET'];
        // Same action twice in the page: same number, so an action that runs once runs once for both
        $key = serialize($action);
        $given->actions[$key] ??= ['number' => count($given->actions)] + $action;

        return $given->context.'.'.$given->actions[$key]['number'];
    }

    /**
     * Action of a token, null if unknown or expired. AsxActionListener checks the session, just before the controller.
     *
     * @return array{context: string, number: int, owner: int, kind: string, fingerprint: string, route: string, method: string, query: array, data: array, once: bool}|null
     */
    public function find(string $token): ?array
    {
        [$context, $number] = explode('.', $token);
        $context = hash('sha256', $context);
        $found = ($this->handler)()->find($context);
        if ($found === null || $found['kind'] === AsxActionHandler::API || !isset($found['actions'][(int) $number])) {
            return null;
        }

        return ['context' => $context, 'number' => (int) $number, 'owner' => $found['owner'], 'kind' => $found['kind'], 'fingerprint' => $found['fingerprint']]
            + self::read($found['actions'][(int) $number]);
    }

    /**
     * Actions given during this request, to store: only what differs from the default values (see read()).
     * Nothing can be given afterwards.
     *
     * @return array{context: string, actions: array[]}|null null: none
     */
    public function take(Request $request): ?array
    {
        $given = $request->attributes->get(self::ATTRIBUTE);
        $request->attributes->set(self::ATTRIBUTE, false);
        if (!is_object($given)) {
            return null;
        }

        return ['context' => $given->context, 'actions' => array_map(static function (array $action): array {
            $stored = ['route' => $action['route']];
            foreach (['method', 'query', 'data', 'once'] as $field) {
                if ($action[$field] !== self::read($stored)[$field]) {
                    $stored[$field] = $action[$field];
                }
            }

            return $stored;
        }, array_values($given->actions))];
    }

    /**
     * Stored action with its default values: GET, no parameter, and once for every method but GET.
     *
     * @return array{route: string, method: string, query: array, data: array, once: bool}
     */
    public static function read(array $stored): array
    {
        $method = $stored['method'] ?? 'GET';

        return ['route' => $stored['route'], 'method' => $method, 'query' => $stored['query'] ?? [], 'data' => $stored['data'] ?? [], 'once' => $stored['once'] ?? $method !== 'GET'];
    }
}
