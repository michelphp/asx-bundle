<?php

namespace Test\Michel\AsxBundle;

use Michel\AsxBundle\AsxGateway;
use Michel\AsxBundle\AsxRenderer;
use Michel\UniTester\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Test\Michel\AsxBundle\Fixtures\TestKernel;

final class AsxGatewayTest extends TestCase
{
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $this->kernel = new TestKernel('test', true);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    protected function execute(): void
    {
        $this->testServicesAreWired();
        $this->testTokenIsRefusedWithoutSecurity();
        $this->testFirstPageIsFullHtml();
        $this->testRootIsTheSameAsThePath();
        $this->testOtherUrlsAnswerNotFound();
        $this->testOtherMethodsAreNotAllowed();
        $this->testKernelLetsItsOwnPathsThrough();
        $this->testSameLayoutSendsTheRequestedBlocks();
        $this->testOtherLayoutSendsTheWholeLayout();
        $this->testMissingBlockSendsMain();
        $this->testRedirectIsFollowedOnTheServer();
        $this->testRedirectToAnotherHostIsNotFollowed();
        $this->testFormErrors();
        $this->testConfiguredMessage();
        $this->testDefaultMessage();
        $this->testInvalidEnvelope();
        $this->testFileIsSentAsItIs();
        $this->testRendererOutsideTheGatewayRendersTheFullPage();
        $this->testRestrictedRouteNeedsAnAllowedIp();
        $this->testEntryServesItsOwnFirstPage();
    }

    private function testEntryServesItsOwnFirstPage(): void
    {
        $response = $this->kernel->handle(Request::create('/second'));
        $this->assertStrictEquals(200, $response->getStatusCode());
        $this->assertStringContains($response->getContent(), 'data-asx-route="/detail"');
        // Then the protocol goes through path
        $this->assertStringContains($response->getContent(), 'data-asx-path="/app"');

        // GET only: an envelope goes to path
        $this->assertStrictEquals(404, $this->kernel->handle(Request::create('/second', 'POST', [], [], [], [], '{}'))->getStatusCode());
    }

    private function testRestrictedRouteNeedsAnAllowedIp(): void
    {
        $envelope = json_encode(['v' => 1, 'route' => '/private', 'method' => 'GET', 'query' => [], 'data' => [], 'layout' => null, 'blocks' => []]);
        $send = fn (string $ip, string $body): array => json_decode($this->kernel->handle(Request::create('/app', 'POST', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip], $body))->getContent(), true);

        // Unknown for the other IPs, as any other URL
        $refused = $send('127.0.0.1', $envelope);
        $this->assertStrictEquals(404, $refused['status']);
        $this->assertStrictEquals('Not here.', $refused['messages'][0]['text']);

        $allowed = $send('10.1.2.3', $envelope);
        $this->assertStrictEquals(200, $allowed['status']);
        $this->assertStrictEquals('/private', $allowed['route']);

        // Encoded path: decoded by the Symfony router, so also by the IP check
        $encoded = str_replace('\/private', '\/%70rivate', $envelope);
        $this->assertStrictEquals(404, $send('203.0.113.9', $encoded)['status']);
        $this->assertStrictEquals(200, $send('10.1.2.3', $encoded)['status']);
    }

    private function testTokenIsRefusedWithoutSecurity(): void
    {
        $response = $this->kernel->handle(Request::create('/app', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['v' => 1, 'route' => str_repeat('A', 22).'.0'])));
        $this->assertStrictEquals(400, json_decode($response->getContent(), true)['status']);
    }

    private function testServicesAreWired(): void
    {
        $this->kernel->boot();
        $container = $this->kernel->getContainer();

        $this->assertInstanceOf(AsxGateway::class, $container->get(AsxGateway::class));
        $this->assertStrictEquals('/app', $container->getParameter('asx.path'));
        $this->assertStrictEquals('/', $container->getParameter('asx.start_route'));
        $this->assertStrictEquals([404 => 'Not here.'], $container->getParameter('asx.messages'));
    }

    private function testFirstPageIsFullHtml(): void
    {
        $response = $this->kernel->handle(Request::create('/app'));

        $this->assertStrictEquals(200, $response->getStatusCode());
        $this->assertStringContains($response->getContent(), 'data-asx-path="/app"');
        $this->assertStringContains($response->getContent(), 'data-asx-route="/"');
        $this->assertStringContains($response->getContent(), 'data-asx-layout="app"');
    }

    private function testRootIsTheSameAsThePath(): void
    {
        $response = $this->kernel->handle(Request::create('/'));

        $this->assertStringContains($response->getContent(), 'data-asx-route="/"');
    }

    private function testOtherUrlsAnswerNotFound(): void
    {
        $this->assertStrictEquals(404, $this->kernel->handle(Request::create('/asx'))->getStatusCode());

        // Error page of Symfony, not an empty response of the gateway
        $response = $this->kernel->handle(Request::create('/detail'));
        $this->assertStrictEquals(404, $response->getStatusCode());
        $this->assertStringContains($response->getContent(), 'No ASX entry point for');
    }

    private function testOtherMethodsAreNotAllowed(): void
    {
        $response = $this->kernel->handle(Request::create('/app', 'PUT'));

        $this->assertStrictEquals(405, $response->getStatusCode());
        $this->assertStrictEquals('GET, POST', $response->headers->get('Allow'));
    }

    private function testKernelLetsItsOwnPathsThrough(): void
    {
        $response = $this->kernel->handle(Request::create('/api/ping'));

        $this->assertStrictEquals('{"pong":true}', $response->getContent());
    }

    private function testSameLayoutSendsTheRequestedBlocks(): void
    {
        $envelope = $this->send(['route' => '/', 'layout' => 'app', 'blocks' => ['layout', 'main']]);

        $this->assertStrictEquals(200, $envelope['status']);
        $this->assertStrictEquals('/', $envelope['route']);
        $this->assertStrictEquals('Home', $envelope['title']);
        $this->assertStrictEquals(['main'], array_keys($envelope['blocks']));
    }

    private function testOtherLayoutSendsTheWholeLayout(): void
    {
        $envelope = $this->send(['route' => '/', 'layout' => 'none', 'blocks' => ['layout']]);

        $this->assertStrictEquals(['layout'], array_keys($envelope['blocks']));
    }

    private function testMissingBlockSendsMain(): void
    {
        $envelope = $this->send(['route' => '/detail', 'layout' => 'app', 'blocks' => ['layout', 'main']]);
        $this->assertStrictEquals(['main'], array_keys($envelope['blocks']));

        $envelope = $this->send(['route' => '/detail', 'layout' => 'app', 'blocks' => ['layout', 'main', 'detail']]);
        $this->assertStrictEquals(['detail'], array_keys($envelope['blocks']));
    }

    private function testRedirectIsFollowedOnTheServer(): void
    {
        $envelope = $this->send(['route' => '/save', 'method' => 'POST', 'data' => ['name' => 'Paris'], 'layout' => 'app', 'blocks' => ['layout', 'main', 'detail']]);

        $this->assertStrictEquals(200, $envelope['status']);
        $this->assertStrictEquals('/detail', $envelope['route']);
        $this->assertNull($envelope['redirect']);
    }

    private function testRedirectToAnotherHostIsNotFollowed(): void
    {
        $go = fn (string $to): array => $this->send(['route' => '/go', 'query' => ['to' => $to]]);

        // Other site: opened by the client. "/detail" exists here too, never run in its place
        foreach (['https://sso.example/detail', '//sso.example/detail?a=1&b[]=2#top', 'http://localhost.sso.example/detail', 'http://localhost:8080/detail'] as $to) {
            $envelope = $go($to);
            $this->assertStrictEquals(200, $envelope['status']);
            $this->assertStrictEquals(['url' => $to], $envelope['redirect']);
            $this->assertNull($envelope['route']);
        }

        // Neither http nor https: it would run in the page
        foreach (['javascript:alert(1)', 'mailto:detail'] as $to) {
            $envelope = $go($to);
            $this->assertStrictEquals(500, $envelope['status']);
            $this->assertNull($envelope['redirect']);
        }

        // Same host, absolute (Symfony firewall) or not: followed
        foreach (['/detail', 'http://localhost/detail', 'http://LOCALHOST:80/detail', 'https://localhost/detail', '//localhost/detail'] as $to) {
            $envelope = $go($to);
            $this->assertStrictEquals(200, $envelope['status']);
            $this->assertStrictEquals('/detail', $envelope['route']);
        }

        // First page: the browser goes to the other site by itself
        $response = $this->kernel->handle(Request::create('/sso'));
        $this->assertStrictEquals(302, $response->getStatusCode());
        $this->assertStrictEquals('https://sso.example/detail?x=1', $response->headers->get('Location'));
    }

    private function testFormErrors(): void
    {
        $envelope = $this->send(['route' => '/save', 'method' => 'POST', 'data' => ['name' => ''], 'layout' => 'app', 'blocks' => ['layout', 'main']]);

        $this->assertStrictEquals(422, $envelope['status']);
        $this->assertStrictEquals(['name' => ['Required.']], $envelope['errors']);
    }

    private function testConfiguredMessage(): void
    {
        $envelope = $this->send(['route' => '/missing']);

        $this->assertStrictEquals(404, $envelope['status']);
        $this->assertStrictEquals([['type' => 'error', 'text' => 'Not here.']], $envelope['messages']);
    }

    private function testDefaultMessage(): void
    {
        $envelope = $this->send(['route' => '/save', 'method' => 'GET']);

        $this->assertStrictEquals(405, $envelope['status']);
        $this->assertStrictEquals([['type' => 'error', 'text' => AsxGateway::MESSAGES[405]]], $envelope['messages']);
    }

    private function testInvalidEnvelope(): void
    {
        $this->assertStrictEquals(400, $this->send(['route' => 'https://example.com/'])['status']);
        $this->assertStrictEquals(400, $this->send(['route' => '/app'])['status']);
        $this->assertStrictEquals(400, $this->send(['route' => '/', 'v' => 2])['status']);
    }

    private function testFileIsSentAsItIs(): void
    {
        $response = $this->post(['route' => '/export']);

        $this->assertStringStartsWith($response->headers->get('Content-Type'), 'text/csv');
        $this->assertStrictEquals("a;b\n", $response->getContent());
    }

    private function testRendererOutsideTheGatewayRendersTheFullPage(): void
    {
        $this->kernel->boot();
        $renderer = $this->kernel->getContainer()->get('test.service_container')->get(AsxRenderer::class);

        $this->assertStringContains($renderer->render('home.html.twig')->getContent(), '<!DOCTYPE html>');
    }

    private function send(array $envelope): array
    {
        $response = $this->post($envelope);
        $this->assertStrictEquals(200, $response->getStatusCode());
        $this->assertStrictEquals('application/json', $response->headers->get('Content-Type'));

        return json_decode($response->getContent(), true);
    }

    private function post(array $envelope): Response
    {
        $envelope += ['v' => 1, 'method' => 'GET', 'query' => [], 'data' => [], 'layout' => null, 'blocks' => []];
        $request = Request::create('/app', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($envelope));

        return $this->kernel->handle($request);
    }
}
