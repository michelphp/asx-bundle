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

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new TwigBundle(),
            new AsxBundle(),
        ];
    }

    // The Kernel of the application, as the documentation shows it
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        if ($type !== self::MAIN_REQUEST || str_starts_with($request->getPathInfo(), '/api/')) {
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
        // security off: Symfony refuses to build a container with an env variable that nothing uses
        $container->extension('asx', ['web' => ['security' => ['enabled' => false, 'options' => ['path' => '%env(ASX_UNUSED_DATABASE)%']], 'path' => '/app', 'start_route' => '/', 'messages' => [404 => 'Not here.'],
            'access' => ['ips' => ['/private' => ['10.0.0.0/8']]],
            'entries' => ['/second' => '/detail', '/sso' => '/sso']]]);
        $container->services()
            ->set(TestController::class)
            ->autowire()
            ->public()
            ->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('home', '/')->controller([TestController::class, 'home']);
        $routes->add('detail', '/detail')->controller([TestController::class, 'detail']);
        $routes->add('save', '/save')->controller([TestController::class, 'save'])->methods(['POST']);
        $routes->add('private', '/private')->controller([TestController::class, 'home']);
        $routes->add('go', '/go')->controller([TestController::class, 'go']);
        $routes->add('sso', '/sso')->controller([TestController::class, 'sso']);
        $routes->add('export', '/export')->controller([TestController::class, 'export']);
        $routes->add('ping', '/api/ping')->controller([TestController::class, 'ping']);
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return __DIR__.'/var/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return __DIR__.'/var/log';
    }
}
