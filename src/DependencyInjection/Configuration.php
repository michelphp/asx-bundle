<?php

namespace Michel\AsxBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

final class Configuration implements ConfigurationInterface
{
    // Name of the only access, when asx.api is written without names: { path, key, ips }
    public const SINGLE = '_api';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('asx');
        $treeBuilder->getRootNode()
            ->children()
            ->append($this->web())
            ->append($this->api())
            ->end()

            ->validate()
            ->ifTrue(function ($asx) {
                $paths = array_filter([...array_values(array_column($asx['api'], 'path')), $asx['web']['path'], ...array_keys($asx['web']['entries'])]);

                return count($paths) !== count(array_unique($paths));
            })
            ->thenInvalid('The same URL is used twice in asx: each path of asx.api, asx.web.path and each URL of asx.web.entries must be different.')
            ->end()
        ;

        return $treeBuilder;
    }

    // security: true, or its options
    private function security(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('security'))->getRootNode();
        $node
            ->info('Only the tokens given by asx_action() are accepted from the browser: a route in clear is refused')
            ->canBeEnabled()
            ->children()
            ->scalarNode('handler')
            ->info('Where the actions are stored: sqlite, or a class that implements AsxActionHandler')
            ->defaultValue('sqlite')
            ->cannotBeEmpty()
            ->end()

            ->arrayNode('options')
            ->info('Options of the handler. sqlite: path, the file (default: %kernel.project_dir%/var/asxcontext.db)')
            ->normalizeKeys(false)
            ->useAttributeAsKey('name')
            ->variablePrototype()->end()
            ->end()

            ->integerNode('lifetime')
            ->info('Seconds without activity before the links of a session expire')
            ->min(1)
            ->defaultValue(7200)
            ->end()

            ->integerNode('guest_lifetime')
            ->info('Same, for a visitor who arrives without session and has not done anything yet')
            ->min(1)
            ->defaultValue(900)
            ->end()
            ->end()
        ;

        return $node;
    }

    // For the browser
    private function web(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('web'))->getRootNode();
        $node
            ->info('start_routes: the pages that can be opened in the browser, [/, /admin]. With an alias: { /: /, /support: /admin }')
            ->beforeNormalization()
            ->ifTrue(fn ($web) => is_array($web) && array_key_exists('start_routes', $web))
            ->then($this->readStartRoutes(...))
            ->end()
            ->addDefaultsIfNotSet()
            ->children()
            ->scalarNode('path')
            ->info('The only URL of the application (the site root is the same)')
            ->defaultValue('/asx')
            ->validate()
            ->ifTrue(fn ($path) => !is_string($path) || !preg_match('~^/[^/?#\s][^?#\s]*$~', $path))
            ->thenInvalid('The path must start with a slash, without query string, e.g. /asx; got %s.')
            ->end()
            ->end()

            ->append($this->security())

            ->scalarNode('start_route')
            ->info('Route of the first page. Former way to write the "/" of start_routes')
            ->defaultValue('/')
            ->end()

            ->arrayNode('entries')
            ->info('Former way to write the other start_routes. Other URLs serving a first page on GET, URL => start route (e.g. /admin: /admin). '
                .'The Kernel must hand them to the gateway; any other method on them answers 404.')
            // Symfony would read "/my-page" as "/my_page"
            ->normalizeKeys(false)
            ->useAttributeAsKey('url')
            ->scalarPrototype()->end()
            ->end()

            ->arrayNode('access')
            ->info('Access restrictions of the routes, one key per mode')
            ->addDefaultsIfNotSet()
            ->children()
            ->arrayNode('ips')
            ->info('Routes reserved to some client IPs, by prefix (e.g. /admin: ["10.0.0.0/8"]), 404 for the others. '
                .'The IP is the one of Request::getClientIp(): set framework.trusted_proxies behind a proxy.')
            ->normalizeKeys(false)
            ->useAttributeAsKey('prefix')
            ->variablePrototype()->end()
            ->end()
            ->end()
            ->end()

            ->arrayNode('messages')
            ->info('Messages shown for the HTTP errors, by status (e.g. 403: "Access denied.")')
            ->useAttributeAsKey('status')
            ->scalarPrototype()->end()
            ->end()
            ->end()
        ;

        return $node;
    }

    // start_routes: list of routes, or URL => route. Read as start_route (the one of "/") and entries (the others)
    private function readStartRoutes(array $web): array
    {
        if (isset($web['start_route']) || isset($web['entries'])) {
            throw new InvalidConfigurationException('asx.web.start_routes replaces start_route and entries: keep only start_routes.');
        }
        $entries = [];
        foreach ((array) $web['start_routes'] as $url => $route) {
            $url = is_int($url) ? $route : $url;
            foreach ([$url, $route] as $path) {
                if (!is_string($path) || !preg_match('~^/([^/?#\s][^?#\s]*)?$~', $path)) {
                    throw new InvalidConfigurationException(sprintf('asx.web.start_routes: each URL and each route must start with a slash, without query string, e.g. /admin; got %s.', json_encode($path, JSON_UNESCAPED_SLASHES)));
                }
            }
            $entries[$url] = $route;
        }
        unset($web['start_routes']);
        if (isset($entries['/'])) {
            $web['start_route'] = $entries['/'];
            unset($entries['/']);
        }

        return ['entries' => $entries] + $web;
    }

    // For the other applications: name => access
    private function api(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('api'))->getRootNode();
        $node
            ->info('The accesses of the other applications, one URL each, with the name you want. Only one: { path, key, ips } without name')

            ->beforeNormalization()
            ->ifTrue(fn ($api) => is_array($api) && array_intersect_key($api, ['path' => 1, 'key' => 1, 'ips' => 1]) !== [])
            ->then(fn ($api) => [self::SINGLE => $api])
            ->end()

            ->normalizeKeys(false)
            ->useAttributeAsKey('name')
            ->arrayPrototype()
            ->children()
            ->scalarNode('path')
            ->info('The only URL of this access, e.g. /api; its routes are the ones under /api/')
            ->defaultNull()
            ->validate()
            ->ifTrue(fn ($path) => $path !== null && (!is_string($path) || !preg_match('~^(/[A-Za-z0-9_-]+)+$~', $path)))
            ->thenInvalid('The API path must start with a slash, without a final one, e.g. /api; got %s.')
            ->end()
            ->end()

            ->scalarNode('key')
            ->info('Key expected in the X-API-Key header: reaches the routes under path. Empty: nobody enters. '
                .'Not given: reaches the screens in ASX protocol, routes in clear (mobile application), and the application checks the caller')
            ->defaultNull()
            ->validate()
            ->ifTrue(fn ($key) => is_bool($key))
            ->thenInvalid('The API key must be a string; got %s. Without key, remove the line.')
            ->end()
            ->end()

            ->variableNode('ips')
            ->info('IPs or CIDR allowed to call the API: list, JSON list or comma-separated. Empty: every IP, the key is still required')
            ->defaultValue([])
            ->validate()
            ->ifTrue(fn ($ips) => !is_array($ips) && !is_string($ips))
            ->thenInvalid('The API IPs must be a list or a string; got %s.')
            ->end()
            ->end()
            ->end()
            ->end()

            ->validate()
            ->ifTrue(fn ($api) => isset($api[self::SINGLE]['path']) && in_array($api[self::SINGLE]['key'], [null, ''], true))
            ->thenInvalid('asx.api.key is required with asx.api.path.')
            ->end()

            ->validate()
            ->ifTrue(fn ($api) => array_filter(array_diff_key($api, [self::SINGLE => 1]), fn ($access) => $access['path'] === null) !== [])
            ->thenInvalid('Each access of asx.api needs a path; got %s.')
            ->end()

            ->validate()
            ->ifTrue(fn ($api) => array_filter($api, fn ($access) => $access['path'] !== null && $access['key'] === '') !== [])
            ->thenInvalid('Empty key in asx.api: nobody could enter. Without key, remove the line.')
            ->end()
        ;

        return $node;
    }
}
