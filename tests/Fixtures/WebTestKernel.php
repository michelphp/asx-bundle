<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Michel\AsxBundle\AsxBundle;
use Michel\AsxBundle\AsxGateway;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

// A whole application with asx_action(): gateway, sessions, and the firewall of Symfony
final class WebTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TwigBundle(), new SecurityBundle(), new AsxBundle()];
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        if ($type !== self::MAIN_REQUEST) {
            return parent::handle($request, $type, $catch);
        }
        $this->boot();

        return $this->getContainer()->get(AsxGateway::class)
            ->handle($request, fn (Request $fake): Response => parent::handle($fake, $type, $catch));
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'test', 'test' => true, 'http_method_override' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file']]);
        $container->extension('twig', ['default_path' => __DIR__.'/templates']);
        $container->extension('security', [
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
            'providers' => ['users' => ['memory' => ['users' => [
                'bob' => ['password' => 'bob', 'roles' => ['ROLE_USER']],
                'eve' => ['password' => 'eve', 'roles' => ['ROLE_USER']],
            ]]]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'users',
                'form_login' => ['login_path' => '/login', 'check_path' => '/login', 'default_target_path' => '/missions'],
                'logout' => ['path' => '/logout', 'target' => '/']]],
            'access_control' => [['path' => '^/missions', 'roles' => 'ROLE_USER']],
        ]);
        $container->extension('asx', [
            'web' => ['security' => ['options' => ['path' => '%env(ASX_TEST_DATABASE)%']], 'start_routes' => ['/', '/login'], 'access' => ['ips' => ['/private' => ['10.0.0.0/8']]]],
            'api' => [
                'programs' => ['path' => '/api', 'key' => 'secret'],
                'partner' => ['path' => '/api/partner', 'key' => 'other'],
                'phone' => ['path' => '/api/phone'],
                'tablet' => ['path' => '/tablet', 'ips' => ['10.0.0.0/8']],
            ],
        ]);

        $services = $container->services();
        $services->set(WebController::class)->autowire()->public()->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('home', '/')->controller([WebController::class, 'home']);
        $routes->add('login', '/login')->controller([WebController::class, 'login']);
        $routes->add('logout', '/logout');
        $routes->add('missions', '/missions')->controller([WebController::class, 'missions']);
        $routes->add('show', '/missions/show')->controller([WebController::class, 'show'])->methods(['GET', 'POST']);
        $routes->add('delete', '/missions/show')->controller([WebController::class, 'delete'])->methods(['DELETE']);
        $routes->add('save', '/missions/save')->controller([WebController::class, 'save'])->methods(['POST']);
        $routes->add('screen', '/missions/screen')->controller([WebController::class, 'screen']);
        $routes->add('sso', '/sso')->controller([WebController::class, 'sso']);
        $routes->add('export', '/missions/export')->controller([WebController::class, 'export']);
        // No check at all, and never displayed
        $routes->add('admin', '/admin')->controller([WebController::class, 'show']);
        $routes->add('private', '/private')->controller([WebController::class, 'show']);
        $routes->add('api', '/api/users')->controller([WebController::class, 'show']);
        $routes->add('partner', '/api/partner/users')->controller([WebController::class, 'show']);
        $routes->add('tablet', '/tablet/login')->controller([WebController::class, 'show']);
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return __DIR__.'/var/cache/web_'.$this->environment;
    }

    public function getLogDir(): string
    {
        return __DIR__.'/var/log';
    }
}
