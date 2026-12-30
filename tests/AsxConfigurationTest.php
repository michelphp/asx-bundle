<?php

namespace Test\Michel\AsxBundle;

use Michel\AsxBundle\AsxActionHandler;
use Michel\AsxBundle\AsxActionListener;
use Michel\AsxBundle\AsxActions;
use Michel\AsxBundle\AsxGateway;
use Michel\AsxBundle\AsxSqliteHandler;
use Michel\AsxBundle\DependencyInjection\AsxExtension;
use Michel\UniTester\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Test\Michel\AsxBundle\Fixtures\MemoryHandler;

// asx.web.security: what is registered, and what is refused when the container is built
final class AsxConfigurationTest extends TestCase
{
    protected function setUp(): void
    {
    }

    protected function tearDown(): void
    {
    }

    protected function execute(): void
    {
        $this->testOffByDefault();
        $this->testSqliteByDefault();
        $this->testValues();
        $this->testHandlerOfTheApplication();
        $this->testRefused();
        $this->testStartRoutes();
    }

    private function testOffByDefault(): void
    {
        // Off: its options are not checked
        foreach ([[], ['web' => ['security' => false]], ['web' => ['security' => ['enabled' => false, 'handler' => 'unknown']]]] as $config) {
            $container = $this->load($config);
            $this->assertTrue(!$container->hasDefinition(AsxActionHandler::class));
            $this->assertTrue(!$container->hasDefinition(AsxActionListener::class));
            $this->assertNull($container->getDefinition(AsxGateway::class)->getArgument(7));
            $this->assertNull($container->getDefinition(AsxActions::class)->getArgument(1));
        }
    }

    private function testSqliteByDefault(): void
    {
        $container = $this->load(['web' => ['security' => true]]);
        $handler = $container->getDefinition(AsxActionHandler::class);
        $this->assertStrictEquals(AsxSqliteHandler::class, $handler->getClass());
        $this->assertStrictEquals([['path' => '%kernel.project_dir%/var/asxcontext.db']], $handler->getArguments());

        $listener = $container->getDefinition(AsxActionListener::class);
        $this->assertStrictEquals([7200, 900], array_slice($listener->getArguments(), 2));
        $this->assertStrictEquals(['kernel.controller_arguments' => -1000, 'kernel.response' => -900],
            array_column($listener->getTag('kernel.event_listener'), 'priority', 'event'));

        $this->assertStrictEquals(AsxActions::class, (string) $container->getDefinition(AsxGateway::class)->getArgument(7));
    }

    private function testValues(): void
    {
        $container = $this->load(['web' => ['security' => ['options' => ['path' => '/data/asx.db'], 'lifetime' => 60, 'guest_lifetime' => 30]]]);
        $this->assertStrictEquals([['path' => '/data/asx.db']], $container->getDefinition(AsxActionHandler::class)->getArguments());
        $this->assertStrictEquals([60, 30], array_slice($container->getDefinition(AsxActionListener::class)->getArguments(), 2));
    }

    private function testHandlerOfTheApplication(): void
    {
        MemoryHandler::$created = 0;
        $container = $this->load(['web' => ['security' => ['handler' => MemoryHandler::class, 'options' => ['some-dsn' => 'x']]]]);
        $handler = $container->getDefinition(AsxActionHandler::class);
        // Its options are its own, given as they are written
        $this->assertStrictEquals([MemoryHandler::class, [['some-dsn' => 'x']]], [$handler->getClass(), $handler->getArguments()]);
        // Not created while the container is built: it could connect to a server
        $this->assertStrictEquals(0, MemoryHandler::$created);
    }

    private function testRefused(): void
    {
        foreach ([
            'Unknown handler "mysql"' => ['handler' => 'mysql'],
            'Unknown handler "stdClass"' => ['handler' => \stdClass::class],
            'Unknown option "dsn"' => ['options' => ['dsn' => 'x']],
            'needs the option "path"' => ['options' => ['path' => '']],
            'lifetime' => ['lifetime' => 0],
            'guest_lifetime' => ['guest_lifetime' => 0],
            'Unrecognized option "database"' => ['database' => 'x'],
        ] as $expected => $actions) {
            try {
                $this->load(['web' => ['security' => $actions]]);
                $message = 'accepted';
            } catch (InvalidConfigurationException|\InvalidArgumentException $e) {
                $message = $e->getMessage();
            }
            $this->assertStringContains($message, $expected);
        }
    }

    private function testStartRoutes(): void
    {
        $read = function (array $web): array {
            $container = $this->load(['web' => $web]);

            return [$container->getParameter('asx.start_route'), $container->getParameter('asx.entries')];
        };
        // List, then with another URL
        $this->assertStrictEquals(['/', ['/admin' => '/admin', '/my-page' => '/my-page']], $read(['start_routes' => ['/', '/admin', '/my-page']]));
        $this->assertStrictEquals(['/home', ['/dashboard' => '/admin/stats']], $read(['start_routes' => ['/' => '/home', '/dashboard' => '/admin/stats']]));
        $this->assertStrictEquals(['/', ['/admin' => '/admin']], $read(['start_routes' => ['/admin']]));
        $this->assertStrictEquals(['/', []], $read(['start_routes' => []]));
        // Prefix with a dash: kept as it is written, or its restriction would protect nothing
        $this->assertStrictEquals(['/my-admin' => ['10.0.0.0/8']], $this->load(['web' => ['access' => ['ips' => ['/my-admin' => ['10.0.0.0/8']]]]])->getParameter('asx.access.ips'));
        // As before
        $this->assertStrictEquals(['/home', ['/admin' => '/admin']], $read(['start_route' => '/home', 'entries' => ['/admin' => '/admin']]));
        $this->assertStrictEquals(['/', []], $read([]));

        foreach ([['start_routes' => ['admin']], ['start_routes' => ['//host']], ['start_routes' => ['/a?b=1']], ['start_routes' => ['admin' => '/admin']], ['start_routes' => [['/admin']]],
            ['start_routes' => ['/'], 'start_route' => '/'], ['start_routes' => ['/'], 'entries' => ['/admin' => '/admin']]] as $web) {
            try {
                $read($web);
                $message = 'accepted: '.json_encode($web);
            } catch (InvalidConfigurationException $e) {
                $message = $e->getMessage();
            }
            $this->assertStringContains($message, 'asx.web.start_routes');
        }
    }

    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new AsxExtension())->load([$config], $container);

        return $container;
    }
}
