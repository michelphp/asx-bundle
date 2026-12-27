<?php

namespace Michel\AsxBundle\DependencyInjection;

use Michel\AsxBundle\AsxActionHandler;
use Michel\AsxBundle\AsxActionListener;
use Michel\AsxBundle\AsxActions;
use Michel\AsxBundle\AsxApiGateway;
use Michel\AsxBundle\AsxExceptionListener;
use Michel\AsxBundle\AsxGateway;
use Michel\AsxBundle\AsxRenderer;
use Michel\AsxBundle\AsxSqliteHandler;
use Michel\AsxBundle\AsxTwigExtension;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

final class AsxExtension extends Extension
{
    private const HANDLERS = ['sqlite' => AsxSqliteHandler::class];

    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $web = $config['web'];
        $api = $config['api'];

        $container->setParameter('asx.path', $web['path']);
        $container->setParameter('asx.start_route', $web['start_route']);
        $container->setParameter('asx.messages', $web['messages']);
        $container->setParameter('asx.access.ips', $web['access']['ips']);
        $container->setParameter('asx.entries', $web['entries']);

        // Kept while the security is off: Symfony refuses an env variable (path...) that nothing uses
        $container->setParameter('asx.security.options', $web['security']['options']);

        $container->setParameter('asx.api.path', $api['path']);
        $container->setParameter('asx.api.key', $api['key']);
        $container->setParameter('asx.api.ips', $api['ips']);

        // asx.web.security: chosen here only. Null: off, as without tokens
        $isSecured = $web['security']['enabled'];
        $actions = $isSecured ? new Reference(AsxActions::class) : null;
        $container->register(AsxActions::class, AsxActions::class)
            ->setArguments([new Reference('request_stack'), $isSecured ? $this->loadSecurity($web['security'], $container) : null]);

        $container->register(AsxTwigExtension::class, AsxTwigExtension::class)
            ->setArguments([new Reference(AsxActions::class)])
            ->addTag('twig.extension');

        $container->register(AsxApiGateway::class, AsxApiGateway::class)
            ->setArguments(['%asx.api.path%', '%asx.api.key%', '%asx.api.ips%']);

        // Public: the Kernel gets it from the container, before the routing
        $container->register(AsxGateway::class, AsxGateway::class)
            ->setPublic(true)
            ->setArguments(['%asx.path%', '%asx.start_route%', '%asx.messages%', '%kernel.debug%', '%asx.access.ips%', '%asx.entries%', new Reference(AsxApiGateway::class), $actions]);

        $container->register(AsxRenderer::class, AsxRenderer::class)
            ->setArguments([new Reference('twig'), new Reference('request_stack'), '%asx.path%', $actions]);

        // Before the router (32) and the firewall (8)
        $container->register(AsxExceptionListener::class, AsxExceptionListener::class)
            ->addTag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onKernelRequest', 'priority' => 256]);
    }

    // The handler is created when a token is read or stored, not at each request
    private function loadSecurity(array $config, ContainerBuilder $container): ServiceClosureArgument
    {
        $class = self::HANDLERS[$config['handler']] ?? $config['handler'];
        if (!is_string($class) || !is_subclass_of($class, AsxActionHandler::class)) {
            throw new InvalidConfigurationException(sprintf('Unknown handler "%s" for asx.web.security, expected: "%s", or a class that implements %s.',
                is_string($class) ? $class : get_debug_type($class), implode('", "', array_keys(self::HANDLERS)), AsxActionHandler::class));
        }
        $options = $config['options'];
        if ($class === AsxSqliteHandler::class) {
            $options += ['path' => '%kernel.project_dir%/var/asxcontext.db'];
            // Wrong option or missing extension: refused now, not at the first token. It opens nothing.
            // The handlers of the application are not created here: theirs may connect to a server
            new AsxSqliteHandler($options);
        }
        $container->register(AsxActionHandler::class, $class)->setArguments([$options]);
        $handler = new ServiceClosureArgument(new Reference(AsxActionHandler::class));

        $container->register(AsxActionListener::class, AsxActionListener::class)
            ->setArguments([$handler, new Reference(AsxActions::class), $config['lifetime'], $config['guest_lifetime']])
            ->addTag('kernel.event_listener', ['event' => 'kernel.controller_arguments', 'method' => 'onKernelControllerArguments', 'priority' => AsxActionListener::CHECK_PRIORITY])
            ->addTag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'onKernelResponse', 'priority' => AsxActionListener::STORE_PRIORITY]);

        return $handler;
    }
}
