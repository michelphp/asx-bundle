<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Michel\AsxBundle\AsxBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// An application with sessions and the tokens of asx_action(), and the listeners a developer could have
final class ActionTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TwigBundle(), new AsxBundle()];
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'test', 'test' => true, 'session' => ['storage_factory_id' => 'session.storage.factory.mock_file']]);
        $container->extension('twig', ['default_path' => __DIR__.'/templates']);

        $container->extension('asx', ['web' => ['security' => ['options' => ['path' => '%env(ASX_TEST_DATABASE)%']]]]);

        $services = $container->services();
        $services->set(ActionController::class)->autowire()->public()->tag('controller.service_arguments');

        $services->set(ActionMiddleware::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onRequest', 'priority' => 200])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onFirewall', 'priority' => 8])
            ->tag('kernel.event_listener', ['event' => 'kernel.controller', 'method' => 'onController', 'priority' => -500])
            ->tag('kernel.event_listener', ['event' => 'kernel.controller_arguments', 'method' => 'onArguments', 'priority' => -500]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['page', 'login', 'logout', 'pay', 'invalid', 'broken', 'missing', 'replay', 'firewall', 'forbidden'] as $name) {
            $routes->add($name, '/'.$name)->controller([ActionController::class, $name]);
        }
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return __DIR__.'/var/cache/action_'.$this->environment;
    }

    public function getLogDir(): string
    {
        return __DIR__.'/var/log';
    }
}
