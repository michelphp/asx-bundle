<?php

namespace Michel\AsxBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('asx');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
            ->scalarNode('path')
            ->info('The only URL of the application (the site root is the same)')
            ->defaultValue('/asx')
            ->validate()
            ->ifTrue(fn ($path) => !is_string($path) || !preg_match('~^/[^/?#\s][^?#\s]*$~', $path))
            ->thenInvalid('The path must start with a slash, without query string, e.g. /asx; got %s.')
            ->end()
            ->end()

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

        return $treeBuilder;
    }
}
