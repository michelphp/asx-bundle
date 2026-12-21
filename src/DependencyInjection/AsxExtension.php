<?php

namespace Michel\AsxBundle\DependencyInjection;

use Michel\AsxBundle\AsxExceptionListener;
use Michel\AsxBundle\AsxGateway;
use Michel\AsxBundle\AsxRenderer;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

final class AsxExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);

        $container->setParameter('asx.path', $config['path']);
        $container->setParameter('asx.start_route', $config['start_route']);
        $container->setParameter('asx.messages', $config['messages']);
        $container->setParameter('asx.access.ips', $config['access']['ips']);
        $container->setParameter('asx.entries', $config['entries']);

        // Public: the Kernel gets it from the container, before the routing
        $container->register(AsxGateway::class, AsxGateway::class)
            ->setPublic(true)
            ->setArguments(['%asx.path%', '%asx.start_route%', '%asx.messages%', '%kernel.debug%', '%asx.access.ips%', '%asx.entries%']);

        $container->register(AsxRenderer::class, AsxRenderer::class)
            ->setArguments([new Reference('twig'), new Reference('request_stack'), '%asx.path%']);

        // Before the router (32) and the firewall (8)
        $container->register(AsxExceptionListener::class, AsxExceptionListener::class)
            ->addTag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onKernelRequest', 'priority' => 256]);
    }
}
