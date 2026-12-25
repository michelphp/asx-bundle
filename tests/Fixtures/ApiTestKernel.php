<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Michel\AsxBundle\AsxBundle;
use Michel\AsxBundle\AsxGateway;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// An application with its screens behind /asx and its API behind /service
final class ApiTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TwigBundle(), new AsxBundle()];
    }

    // The Kernel of the application, as the documentation shows it
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        // "/service/" forgotten here on purpose: the bundle must close it
        if ($type !== self::MAIN_REQUEST || str_starts_with($request->getPathInfo(), '/service/')) {
            return parent::handle($request, $type, $catch);
        }

        $this->boot();

        return $this->getContainer()->get(AsxGateway::class)
            ->handle($request, fn (Request $fake): Response => parent::handle($fake, $type, $catch));
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'test', 'test' => true]);
        $container->extension('twig', ['default_path' => __DIR__.'/templates']);
        $container->extension('asx', [
            'web' => ['path' => '/asx'],
            'api' => ['path' => '/service', 'key' => '%env(ASX_TEST_KEY)%', 'ips' => '%env(ASX_TEST_IPS)%', 'direct' => ['/service/trace', '/hook']],
        ]);
        $container->services()->set(ApiController::class)->public()->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('show', '/service/show')->controller([ApiController::class, 'show']);
        foreach (['created', 'invalid', 'missing', 'empty', 'html', 'redirect', 'file'] as $name) {
            $routes->add($name, '/service/'.$name)->controller([ApiController::class, $name]);
        }
        $routes->add('trace', '/service/trace')->controller([ApiController::class, 'created'])->methods(['POST']);
        // Not let through by the Kernel
        $routes->add('hook', '/hook')->controller([ApiController::class, 'created'])->methods(['POST']);
        $routes->add('screen', '/screen')->controller([ApiController::class, 'screen']);
        // Same first letters as the API, but a screen
        $routes->add('services', '/services')->controller([ApiController::class, 'screen']);
        $routes->add('to_api', '/to-api')->controller([ApiController::class, 'toApi']);
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return __DIR__.'/var/cache/api_'.$this->environment;
    }

    public function getLogDir(): string
    {
        return __DIR__.'/var/log';
    }
}
