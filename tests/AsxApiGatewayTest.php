<?php

namespace Test\Michel\AsxBundle;

use Michel\AsxBundle\AsxApiClient;
use Michel\AsxBundle\AsxApiException;
use Michel\AsxBundle\AsxApiGateway;
use Michel\AsxBundle\DependencyInjection\Configuration;
use Michel\UniTester\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Test\Michel\AsxBundle\Fixtures\ApiTestKernel;
use Test\Michel\AsxBundle\Fixtures\ApiTestServer;
use Test\Michel\AsxBundle\Fixtures\TestKernel;

final class AsxApiGatewayTest extends TestCase
{
    private const KEY = 'test-key';

    private ApiTestKernel $kernel;

    protected function setUp(): void
    {
        $_SERVER['ASX_TEST_KEY'] = $_ENV['ASX_TEST_KEY'] = self::KEY;
        $_SERVER['ASX_TEST_IPS'] = $_ENV['ASX_TEST_IPS'] = '';
        $this->kernel = new ApiTestKernel('test', true);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    protected function execute(): void
    {
        $this->testKeyIsRequired();
        $this->testIps();
        $this->testOnlyTheApiRoutesAreReached();
        $this->testScreensNeverReachTheApi();
        $this->testRouteLetThroughByTheKernel();
        $this->testControllerReceivesJsonWithoutCookieNorKey();
        $this->testAnswers();
        $this->testInvalidEnvelope();
        $this->testDisabledByDefault();
        $this->testConfiguration();
        $this->testClient();
    }

    private function testKeyIsRequired(): void
    {
        foreach (['', 'wrong', self::KEY.' '] as $key) {
            $this->assertError(401, 'unauthorized', $this->call(['route' => '/service/show'], ['HTTP_X_API_KEY' => $key]));
        }
        $this->assertStrictEquals(200, $this->call(['route' => '/service/show'])->getStatusCode());

        // Key missing from the configuration: nobody enters
        $empty = new AsxApiGateway('/service', '', '');
        $refused = $empty->handle(Request::create('/service', 'POST', [], [], [], ['HTTP_X_API_KEY' => ''], '{}'), fn () => new Response('reached'));
        $this->assertStrictEquals(401, $refused->getStatusCode());
    }

    private function testIps(): void
    {
        $status = static function (array|string $ips, string $ip): int {
            $request = Request::create('/service', 'POST', [], [], [], ['HTTP_X_API_KEY' => self::KEY, 'REMOTE_ADDR' => $ip], '{"v":1,"route":"/service/show"}');

            return (new AsxApiGateway('/service', self::KEY, $ips))->handle($request, fn () => new Response('{}', 200, ['Content-Type' => 'application/json']))->getStatusCode();
        };
        foreach (['', ' ', '[]', []] as $open) {
            $this->assertStrictEquals(200, $status($open, '203.0.113.9'));
        }
        foreach (['["10.0.0.5","10.1.0.0/16"]', '10.0.0.5, 10.1.0.0/16', ['10.0.0.5', '10.1.0.0/16']] as $list) {
            $this->assertStrictEquals(200, $status($list, '10.0.0.5'));
            $this->assertStrictEquals(200, $status($list, '10.1.2.3'));
            $this->assertStrictEquals(403, $status($list, '203.0.113.9'));
        }
        // Malformed list: never open
        try {
            $status('["10.0.0.5"', '203.0.113.9');
            throw new \LogicException('malformed list accepted');
        } catch (\JsonException) {
        }
    }

    private function testOnlyTheApiRoutesAreReached(): void
    {
        foreach (['/screen', '/services', '/', '/service', '/%73ervice', '/service/unknown'] as $route) {
            $this->assertError(404, 'not_found', $this->call(['route' => $route]));
        }
        // Direct access: as any other URL
        $direct = $this->kernel->handle(Request::create('/service/show', 'GET', [], [], [], ['HTTP_X_API_KEY' => self::KEY]));
        $this->assertStrictEquals(404, $direct->getStatusCode());
        $this->assertStrictEquals(405, $this->kernel->handle(Request::create('/service', 'GET', [], [], [], ['HTTP_X_API_KEY' => self::KEY]))->getStatusCode());
    }

    // Called at its own URL, an API route answers 404, except the exact path let through by the Kernel
    private function testRouteLetThroughByTheKernel(): void
    {
        $status = fn (string $path): int => $this->kernel->handle(Request::create($path, 'POST', [], [], [], [], '{"traces":[]}'))->getStatusCode();
        $this->assertStrictEquals(201, $status('/service/trace'));
        foreach (['/service/created', '/service/tr%61ce', '/%73ervice/created', '/service/trace/x', '/screen'] as $path) {
            $this->assertStrictEquals(404, $status($path));
        }
    }

    private function testScreensNeverReachTheApi(): void
    {
        // "/to-api" redirects to the API
        foreach (['/service/show', '/%73ervice/show', '/service%2Fshow', '/service', '/to-api'] as $route) {
            $body = json_encode(['v' => 1, 'route' => $route, 'method' => 'GET', 'query' => [], 'data' => [], 'layout' => null, 'blocks' => []]);
            $response = $this->kernel->handle(Request::create('/asx', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => self::KEY], $body));
            $this->assertStrictEquals(404, json_decode($response->getContent(), true)['status']);
        }
    }

    private function testControllerReceivesJsonWithoutCookieNorKey(): void
    {
        $response = $this->call(['route' => '/service/show', 'method' => 'put', 'query' => ['page' => 2], 'data' => ['name' => 'Zoé', 'price' => 10.0, 'tags' => []]],
            ['REMOTE_ADDR' => '10.0.0.5'], ['session' => 'user']);
        $data = json_decode($response->getContent(), true)['data'];

        $this->assertStrictEquals('PUT', $data['method']);
        $this->assertStrictEquals(['page' => '2'], $data['query']);
        $this->assertStrictEquals(['name' => 'Zoé', 'price' => 10.0, 'tags' => []], json_decode($data['body'], true));
        $this->assertStrictEquals([], $data['cookies']);
        $this->assertNull($data['key']);
        $this->assertStrictEquals('10.0.0.5', $data['ip']);
        $this->assertStrictEquals([], $response->headers->getCookies());
    }

    private function testAnswers(): void
    {
        $created = $this->call(['route' => '/service/created', 'method' => 'POST']);
        $this->assertStrictEquals(201, $created->getStatusCode());
        $this->assertStrictEquals(['v' => 1, 'status' => 201, 'data' => ['id' => 1], 'error' => null], json_decode($created->getContent(), true));
        $this->assertStringContains((string) $created->headers->get('Cache-Control'), 'no-store');

        $error = $this->assertError(422, 'invalid_data', $this->call(['route' => '/service/invalid']));
        $this->assertStrictEquals('Invalid data', $error['message']);
        $this->assertStrictEquals(['name' => 'required'], $error['details']['errors']);

        $this->assertError(404, 'not_found', $this->call(['route' => '/service/missing']));
        $this->assertStrictEquals(200, $this->call(['route' => '/service/empty'])->getStatusCode());
        $this->assertError(500, 'server_error', $this->call(['route' => '/service/html']));
        $this->assertError(500, 'server_error', $this->call(['route' => '/service/redirect']));

        $file = $this->call(['route' => '/service/file']);
        $this->assertStrictEquals('%PDF', $file->getContent());
        $this->assertStrictEquals('application/pdf', $file->headers->get('Content-Type'));
        $this->assertStrictEquals([], $file->headers->getCookies());
    }

    private function testInvalidEnvelope(): void
    {
        foreach ([['v' => 2], ['route' => 'https://example.com/'], ['route' => '//service/show'], ['route' => '/service/show?a=1'], ['route' => 1],
            ['method' => 'TRACE'], ['method' => []], ['query' => 'a'], ['data' => 'a']] as $change) {
            $this->assertError(400, 'bad_request', $this->call($change + ['route' => '/service/show']));
        }
    }

    // Without asx.api, an application keeps serving /api/ itself
    private function testDisabledByDefault(): void
    {
        $gateway = new AsxApiGateway(null, '', []);
        $this->assertTrue(!$gateway->supports(Request::create('/api', 'POST')) && !$gateway->isApiRoute('/api/users'));

        $kernel = new TestKernel('test', true);
        $kernel->boot();
        $this->assertNull($kernel->getContainer()->getParameter('asx.api.path'));
        $kernel->shutdown();
    }

    private function testConfiguration(): void
    {
        $process = static fn (array $api): array => (new Processor())->processConfiguration(new Configuration(), [['api' => $api]])['api'];
        $this->assertEquals([Configuration::SINGLE => ['path' => '/internal/api', 'key' => 'k', 'ips' => []]], $process(['path' => '/internal/api', 'key' => 'k']));
        foreach ([['path' => 'api', 'key' => 'k'], ['path' => '/api/', 'key' => 'k'], ['path' => '/', 'key' => 'k'], ['path' => '/api'], ['path' => '/api', 'key' => 'k', 'ips' => 1]] as $invalid) {
            try {
                $process($invalid);
                throw new \LogicException('accepted: '.json_encode($invalid));
            } catch (InvalidConfigurationException) {
            }
        }
    }

    // The client and the gateway together
    // Real calls: the server runs ApiTestKernel
    private function testClient(): void
    {
        $server = new ApiTestServer();
        $url = $server->url.'/service';
        $client = new AsxApiClient($url, self::KEY);

        $shown = $client->call('PUT', '/service/show', ['page' => 1], ['name' => 'Zoé', 'price' => 10.0, 'tags' => []]);
        $this->assertStrictEquals('PUT', $shown['method']);
        $this->assertStrictEquals(['page' => '1'], $shown['query']);
        $this->assertStrictEquals(['name' => 'Zoé', 'price' => 10.0, 'tags' => []], json_decode($shown['body'], true));
        $this->assertStrictEquals('%PDF', $client->call('GET', '/service/file'));

        $refused = $this->refusal($client, '/service/invalid');
        $this->assertStrictEquals(422, $refused->status);
        $this->assertStrictEquals('invalid_data', $refused->errorCode);
        $this->assertStrictEquals(['name' => 'required'], $refused->details['errors']);
        $this->assertStrictEquals(401, $this->refusal(new AsxApiClient($url, 'wrong'), '/service/show')->status);

        // An error page, then a redirect to the API: never followed, the key would leave with it
        foreach (['/bad-gateway' => 502, '/moved' => 307] as $path => $status) {
            $refused = $this->refusal(new AsxApiClient($server->url.$path, self::KEY), '/service/show');
            $this->assertStrictEquals('invalid_answer', $refused->errorCode);
            $this->assertStrictEquals($status, $refused->status);
        }

        // Data that JSON cannot hold, then a server that is down
        $refused = $this->refusal($client, '/service/show', ['name' => "\xFF"]);
        $this->assertStrictEquals('unreachable', $refused->errorCode);
        $server->stop();
        $refused = $this->refusal($client, '/service/show');
        $this->assertStrictEquals('unreachable', $refused->errorCode);
        $this->assertStrictEquals(0, $refused->status);
        $this->assertTrue(!str_contains($refused->getMessage(), self::KEY));
    }

    private function refusal(AsxApiClient $client, string $route, array $data = []): AsxApiException
    {
        try {
            $client->call('GET', $route, [], $data);
        } catch (AsxApiException $e) {
            return $e;
        }

        throw new \LogicException('not refused: '.$route);
    }

    private function assertError(int $status, string $code, Response $response): array
    {
        $body = json_decode($response->getContent(), true);
        $this->assertStrictEquals($status, $response->getStatusCode());
        $this->assertStrictEquals($status, $body['status']);
        $this->assertStrictEquals($code, $body['error']['code']);
        $this->assertNull($body['data']);

        return $body['error'];
    }

    private function call(array $envelope, array $server = [], array $cookies = []): Response
    {
        $server += ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => self::KEY];

        return $this->kernel->handle(Request::create('/service', 'POST', [], $cookies, [], $server, json_encode($envelope + ['v' => 1], JSON_PRESERVE_ZERO_FRACTION)));
    }
}
