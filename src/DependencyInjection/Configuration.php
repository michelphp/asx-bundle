<?php

namespace Michel\AsxBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('asx');
        $treeBuilder->getRootNode()
            ->children()
            ->append($this->web())
            ->append($this->api())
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
            ->info('Route of the first page')
            ->defaultValue('/')
            ->end()

            ->arrayNode('entries')
            ->info('Other URLs serving a first page on GET, URL => start route (e.g. /admin: /admin). '
                .'The Kernel must hand them to the gateway; any other method on them answers 404.')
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

    // For the other applications
    private function api(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('api'))->getRootNode();
        $node
            ->addDefaultsIfNotSet()
            ->children()
            ->scalarNode('path')
            ->info('The only URL of the API, e.g. /api; its routes are the ones under /api/. Null: no API')
            ->defaultNull()
            ->validate()
            ->ifTrue(fn ($path) => $path !== null && (!is_string($path) || !preg_match('~^(/[A-Za-z0-9_-]+)+$~', $path)))
            ->thenInvalid('The API path must start with a slash, without a final one, e.g. /api; got %s.')
            ->end()
            ->end()

            ->scalarNode('key')
            ->info('Key expected in the X-API-Key header. Empty: nobody enters')
            ->defaultValue('')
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

            ->validate()
            ->ifTrue(fn ($api) => $api['path'] !== null && $api['key'] === '')
            ->thenInvalid('asx.api.key is required with asx.api.path.')
            ->end()
        ;

        return $node;
    }
}
