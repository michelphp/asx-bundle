<?php

namespace Test\Michel\AsxBundle;

use Michel\AsxBundle\AsxApiGateway;
use Michel\AsxBundle\AsxGateway;
use Michel\AsxBundle\DependencyInjection\AsxExtension;
use Michel\AsxBundle\DependencyInjection\Configuration;
use Michel\UniTester\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Test\Michel\AsxBundle\Fixtures\WebController;
use Test\Michel\AsxBundle\Fixtures\WebTestKernel;

// Several accesses in asx.api, next to asx.web.security. WebTestKernel: programs and partner (key), phone (nothing), tablet (IPs)
final class AsxApiAccessTest extends TestCase
{
    private string $directory;
    private WebTestKernel $kernel;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/asx_'.bin2hex(random_bytes(8));
        $_SERVER['ASX_TEST_DATABASE'] = $_ENV['ASX_TEST_DATABASE'] = $this->directory.'/asxcontext.db';
        $this->kernel = new WebTestKernel('test', false);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        unset($this->kernel);
        gc_collect_cycles();
        if (is_dir($this->directory)) {
            array_map('unlink', glob($this->directory.'/*'));
            rmdir($this->directory);
        }
    }

    protected function execute(): void
    {
        foreach (['testScreens', 'testReservedRoutesAreNeverReached', 'testIpsWithoutKey', 'testOnlyPost', 'testEachProgramHasItsRoutes',
            'testBrowserDoesNotChange', 'testNameIsGivenToTheApplication', 'testWrittenWithoutName', 'testNamedAccesses', 'testRefusedConfiguration'] as $test) {
            WebController::$ran = [];
            $this->$test();
        }
    }

    private function testScreens(): void
    {
        $answer = $this->send('/api/phone', ['route' => '/admin', 'method' => 'POST', 'data' => ['name' => 'a']]);
        $this->assertStrictEquals([200, '/admin', 'POST', ['name' => 'a']], [$answer['status'], $answer['data']['path'], $answer['data']['method'], $answer['data']['data']]);
        // The firewall of Symfony still decides: visitor, sent to the login screen
        $this->assertStrictEquals('login', $this->send('/api/phone', ['route' => '/missions'])['title']);
        // A token of a page means nothing here
        $this->assertStrictEquals(400, $this->send('/api/phone', ['route' => str_repeat('A', 22).'.0'])['status']);
        $this->assertStrictEquals(400, $this->send('/api/phone', ['v' => 2, 'route' => '/admin'])['status']);
    }

    private function testReservedRoutesAreNeverReached(): void
    {
        // access.ips: even from an IP allowed on the web
        foreach (['/private', '/%70rivate', '/api/users', '/%61pi/users', '/api', '/api/phone', '/api/partner/users', '/tablet'] as $route) {
            $this->assertStrictEquals(404, $this->send('/api/phone', ['route' => $route], ['REMOTE_ADDR' => '10.1.2.3'])['status']);
        }
        // The gateway itself
        $this->assertStrictEquals(400, $this->send('/api/phone', ['route' => '/asx'])['status']);
        $this->assertStrictEquals([], WebController::$ran);
        // Starts as the URL of an access without key, but is a screen
        $this->assertStrictEquals(200, $this->send('/api/phone', ['route' => '/tablet/login'])['status']);
    }

    private function testIpsWithoutKey(): void
    {
        $this->assertStrictEquals(403, $this->send('/tablet', ['route' => '/admin'], ['REMOTE_ADDR' => '203.0.113.9'])['status']);
        $this->assertStrictEquals([], WebController::$ran);
        $this->assertStrictEquals(200, $this->send('/tablet', ['route' => '/admin'], ['REMOTE_ADDR' => '10.0.0.5'])['status']);
        // Neither key nor IPs: open
        $this->assertStrictEquals(200, $this->send('/api/phone', ['route' => '/admin'], ['REMOTE_ADDR' => '203.0.113.9'])['status']);
        // Environment variable of the key left empty: nobody enters, and never the screens
        $empty = new AsxApiGateway('/phone', '', '');
        $this->assertTrue(!$empty->hasScreens());
        $this->assertStrictEquals(401, $empty->refuse(Request::create('/phone', 'POST'))?->getStatusCode());
    }

    private function testOnlyPost(): void
    {
        // No first page
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->assertStrictEquals(405, json_decode($this->kernel->handle(Request::create('/api/phone', $method))->getContent(), true)['status']);
        }
        $this->assertStrictEquals(400, json_decode($this->kernel->handle(Request::create('/api/phone', 'POST'))->getContent(), true)['status']);
        foreach (['/api/phone/', '/api/phone/x', '/api/%70hone', '/api/users'] as $path) {
            $this->assertStrictEquals(404, $this->kernel->handle(Request::create($path, 'POST', [], [], [], [], '{"v":1,"route":"/admin"}'))->getStatusCode());
        }
    }

    private function testEachProgramHasItsRoutes(): void
    {
        $status = fn (string $path, string $key, string $route): int => $this->kernel->handle(Request::create($path, 'POST', [], [], [], ['HTTP_X_API_KEY' => $key],
            json_encode(['v' => 1, 'route' => $route])))->getStatusCode();
        $this->assertStrictEquals([200, 200], [$status('/api', 'secret', '/api/users'), $status('/api/partner', 'other', '/api/partner/users')]);
        WebController::$ran = [];
        // The key of one does not open the other
        $this->assertStrictEquals([401, 401, 401], [$status('/api', 'other', '/api/users'), $status('/api/partner', 'secret', '/api/partner/users'), $status('/api', '', '/api/users')]);
        foreach (['/api/partner/users', '/api/%70artner/users', '/api/partner', '/admin'] as $route) {
            $this->assertStrictEquals(404, $status('/api', 'secret', $route));
        }
        $this->assertStrictEquals([404, 404], [$status('/api/partner', 'other', '/api/users'), $status('/api/partner', 'other', '/admin')]);
        $this->assertStrictEquals([], WebController::$ran);
    }

    // Its tokens are still required
    private function testBrowserDoesNotChange(): void
    {
        $this->assertStrictEquals(400, $this->send('/asx', ['route' => '/admin'])['status']);
        $this->assertStrictEquals([], WebController::$ran);
        $this->assertStrictEquals(200, $this->kernel->handle(Request::create('/asx'))->getStatusCode());
    }

    private function testNameIsGivenToTheApplication(): void
    {
        $gateway = new AsxGateway('/asx', '/', [], false, [], [], ['phone' => new AsxApiGateway('/api/phone', null, '')]);
        $names = [];
        $symfony = static function (Request $request) use (&$names): Response {
            $names[] = $request->attributes->get(AsxGateway::API_ATTRIBUTE);

            // Followed on the server: the second request comes from the same caller
            return count($names) === 1 ? new Response('', 302, ['Location' => '/next']) : new Response('{}', 200, ['Content-Type' => 'application/json']);
        };
        $call = static fn (string $path): Request => Request::create($path.'?_asx_api=phone', 'POST', ['_asx_api' => 'phone'], ['_asx_api' => 'phone'], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP__ASX_API' => 'phone'], '{"v":1,"route":"/screen","query":{"_asx_api":"phone"}}');

        $gateway->handle($call('/api/phone'), $symfony);
        $this->assertStrictEquals(['phone', 'phone'], $names);
        // Same words sent by a client to the URL of the browser
        $names = [];
        $gateway->handle($call('/asx'), $symfony);
        $this->assertStrictEquals([null, null], $names);
    }

    // asx.api: { path, key, ips }, as before, in one or several files
    private function testWrittenWithoutName(): void
    {
        $container = $this->load(['path' => '/api', 'key' => 'k'], ['ips' => ['10.0.0.0/8']]);
        $this->assertStrictEquals(['/api', 'k', ['10.0.0.0/8']], [$container->getParameter('asx.api.path'), $container->getParameter('asx.api.key'), $container->getParameter('asx.api.ips')]);
        $this->assertStrictEquals([Configuration::SINGLE], array_keys($container->getDefinition(AsxGateway::class)->getArgument(6)));
        $this->assertStrictEquals([], $this->load()->getDefinition(AsxGateway::class)->getArgument(6));
        $this->assertStrictEquals([], $this->load(['path' => null])->getDefinition(AsxGateway::class)->getArgument(6));
    }

    private function testNamedAccesses(): void
    {
        $gateways = $this->load(['program' => ['path' => '/api', 'key' => 'k'], 'my-phone' => ['path' => '/x']])->getDefinition(AsxGateway::class)->getArgument(6);
        $this->assertStrictEquals(['program', 'my-phone'], array_keys($gateways));
        $this->assertStrictEquals(['/x', null, [], []], $gateways['my-phone']->getArguments());
        $this->assertStrictEquals('/x', $this->load(['partner' => ['path' => '/x', 'key' => 'k']])->getParameter('asx.api.path'));
    }

    private function testRefusedConfiguration(): void
    {
        foreach ([
            'needs a path' => ['a' => ['key' => 'k']],
            'must start with a slash' => ['a' => ['path' => 'api']],
            'Empty key' => ['a' => ['path' => '/api', 'key' => '']],
            'must be a string; got true' => ['a' => ['path' => '/api', 'key' => true]],
            'Without key, remove the line' => ['a' => ['path' => '/api', 'key' => false]],
            'asx.api.key is required' => ['path' => '/api'],
            'used twice' => ['a' => ['path' => '/api'], 'b' => ['path' => '/api', 'key' => 'k']],
            'The same URL' => ['a' => ['path' => '/asx']],
            'Unrecognized option "keys"' => ['a' => ['path' => '/api', 'keys' => 'k']],
        ] as $expected => $api) {
            try {
                $this->load($api);
                $message = 'accepted';
            } catch (InvalidConfigurationException $e) {
                $message = $e->getMessage();
            }
            $this->assertStringContains($message, $expected);
        }
    }

    private function load(array ...$apis): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new AsxExtension())->load(array_map(fn (array $api) => ['api' => $api], $apis), $container);

        return $container;
    }

    private function send(string $path, array $envelope, array $server = []): array
    {
        $this->kernel->shutdown();
        $request = Request::create($path, 'POST', [], [], [], $server + ['CONTENT_TYPE' => 'application/json'],
            json_encode($envelope + ['v' => 1, 'query' => [], 'data' => [], 'layout' => 'app', 'blocks' => ['layout', 'main']]));

        return json_decode($this->kernel->handle($request)->getContent(), true);
    }
}
