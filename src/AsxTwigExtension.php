<?php

namespace Michel\AsxBundle;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

// Attributes of the elements driven by assets/asx.js:
//   <a {{ asx_action('/client/12') }}>
//   <button {{ asx_action('/client/12/delete', 'POST') }}>
//   <button {{ asx_action('/cart/add', 'POST', {id: 12}, {once: false}) }}>
//   <form {{ asx_form('/client/save', 'POST') }}>          also on a submit button with its own route
//   <img {{ asx_src('/document/12/preview') }}>
// asx.web.security off: the route, as written by hand. On: a token, and the parameters stay on the server. The method is
// written in both: the client needs it, the server uses the one it stored.
// In debug, data-asx-debug holds the real route and its query: asx.js shows them in the URL of the request, nothing reads them.
final class AsxTwigExtension extends AbstractExtension
{
    public function __construct(private readonly AsxActions $actions, private readonly bool $debug = false)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('asx_action', $this->action(...), ['is_safe' => ['html']]),
            new TwigFunction('asx_form', $this->form(...), ['is_safe' => ['html']]),
            new TwigFunction('asx_src', $this->src(...), ['is_safe' => ['html']]),
        ];
    }

    // Link or button. $params: query of a GET, data of the other methods
    public function action(string $route, string $method = 'GET', array $params = [], array $options = []): string
    {
        $isGet = strtoupper($method) === 'GET';
        $action = $this->actions->create($route, $method, $isGet ? $params : [], $isGet ? [] : $params, $this->once($options));

        return $this->attributes(['data-route' => $action, 'data-method' => $isGet ? null : strtoupper($method)] + $this->debug($route, $isGet ? $params : []), $params);
    }

    // Form or submit button. $params: query, whatever the method; the fields are the data
    public function form(string $route, string $method = 'GET', array $params = [], array $options = []): string
    {
        $action = $this->actions->create($route, $method, $params, [], $this->once($options));

        // Always written: a submit button does not take the method of its form
        return $this->attributes(['data-route' => $action, 'data-method' => strtoupper($method)] + $this->debug($route, $params), $params);
    }

    // Image, iframe...: file loaded by the client when the element is rendered
    public function src(string $route, array $query = []): string
    {
        return $this->attributes(['data-asx-src' => $this->actions->create($route, 'GET', $query)] + $this->debug($route, $query), $query);
    }

    // The data of a POST is never shown: URLs are kept in logs
    private function debug(string $route, array $query): array
    {
        return $this->debug ? ['data-asx-debug' => $route.($query === [] ? '' : '?'.http_build_query($query))] : [];
    }

    private function once(array $options): ?bool
    {
        if (array_diff(array_keys($options), ['once']) !== [] || !is_bool($options['once'] ?? true)) {
            throw new \InvalidArgumentException('Invalid ASX options, expected: {once: true} or {once: false}.');
        }

        return $options['once'] ?? null;
    }

    private function attributes(array $attributes, array $params): string
    {
        if ($params !== [] && !$this->actions->isEnabled()) {
            // (object): a list stays an object, the client reads names
            $attributes['data-params'] = json_encode((object) $params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }
        $html = [];
        foreach ($attributes as $name => $value) {
            if ($value === null) {
                continue;
            }
            $html[] = $name.'="'.htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';
        }

        return implode(' ', $html);
    }
}
