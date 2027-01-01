<?php

namespace Test\Michel\AsxBundle;

use Michel\AsxBundle\AsxActions;
use Michel\AsxBundle\AsxGateway;
use Michel\AsxBundle\AsxRenderer;
use Michel\AsxBundle\AsxTwigExtension;
use Michel\UniTester\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Test\Michel\AsxBundle\Fixtures\TestKernel;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AsxActionsTest extends TestCase
{
    private const TOKEN = '[A-Za-z0-9_-]{22}';

    private RequestStack $stack;

    protected function setUp(): void
    {
    }

    protected function tearDown(): void
    {
    }

    protected function execute(): void
    {
        $this->testNumbers();
        $this->testInvalidActions();
        $this->testSubRequestSharesTheContext();
        $this->testNothingAfterTheEnd();
        $this->testAttributes();
        $this->testAttributesWithoutSecurity();
        $this->testAttributesInDebug();
        $this->testRenderer();
        $this->testFunctionsAreRegistered();
    }

    private function testNumbers(): void
    {
        $actions = $this->actions();
        $first = $actions->create('/client/12');
        $this->assertTrue(preg_match('~^'.self::TOKEN.'\.0$~D', $first) === 1);
        $context = substr($first, 0, -2);

        $this->assertStrictEquals($context.'.1', $actions->create('/client/12', 'delete'));
        // Same action: same number. Another parameter: another action
        $this->assertStrictEquals($first, $actions->create('/client/12'));
        $this->assertStrictEquals($context.'.2', $actions->create('/client/12', 'GET', ['page' => 2]));
        $this->assertStrictEquals($context.'.3', $actions->create('/client/12', 'POST', [], ['id' => 1], false));

        $this->assertStrictEquals(['context' => $context, 'actions' => [
            // Default values are not stored
            ['route' => '/client/12'],
            ['route' => '/client/12', 'method' => 'DELETE'],
            ['route' => '/client/12', 'query' => ['page' => 2]],
            ['route' => '/client/12', 'method' => 'POST', 'data' => ['id' => 1], 'once' => false],
        ]], $actions->take($this->stack->getMainRequest()));

        // Another request: another context
        $this->assertTrue(!str_starts_with($this->actions()->create('/client/12'), $context));
    }

    private function testInvalidActions(): void
    {
        foreach ([['client'], ['//evil.com'], ['https://evil.com/'], ['/a?b=1'], ['/a#b'], ["/a\n"], [''], ['/a', 'TRACE']] as $arguments) {
            $this->assertThrows(\InvalidArgumentException::class, fn () => $this->actions()->create(...$arguments));
        }
    }

    private function testSubRequestSharesTheContext(): void
    {
        $actions = $this->actions();
        $main = $actions->create('/a');
        $this->stack->push(Request::create('/embedded'));
        $embedded = $actions->create('/b');
        $this->stack->pop();

        $this->assertStrictEquals(substr($main, 0, -1).'1', $embedded);
        $this->assertStrictEquals(2, count($actions->take($this->stack->getMainRequest())['actions']));
    }

    private function testNothingAfterTheEnd(): void
    {
        $actions = $this->actions();
        $this->assertNull($actions->take($this->stack->getMainRequest()));
        $this->assertThrows(\LogicException::class, fn () => $actions->create('/a'));

        // Command, email: no request
        $actions = $this->actions();
        $this->stack->pop();
        $this->assertThrows(\LogicException::class, fn () => $actions->create('/a'));
    }

    private function testAttributes(): void
    {
        $actions = $this->actions();
        $expected = [
            // [call, method written for the client, stored]
            ["asx_action('/client/12')", '', ['/client/12', 'GET', [], [], false]],
            ["asx_action('/client', 'GET', {page: 2})", '', ['/client', 'GET', ['page' => 2], [], false]],
            ["asx_action('/cart', 'POST', {id: 12})", 'data-method="POST"', ['/cart', 'POST', [], ['id' => 12], true]],
            ["asx_action('/cart/more', 'POST', {id: 12}, {once: false})", 'data-method="POST"', ['/cart/more', 'POST', [], ['id' => 12], false]],
            ["asx_form('/save', 'POST', {tab: 1})", 'data-method="POST"', ['/save', 'POST', ['tab' => 1], [], true]],
            ["asx_form('/search')", 'data-method="GET"', ['/search', 'GET', [], [], false]],
            ["asx_src('/doc/1')", '', ['/doc/1', 'GET', [], [], false]],
        ];
        foreach ($expected as $i => [$call, $method]) {
            // Neither route nor parameter in the page
            $attribute = str_starts_with($call, 'asx_src') ? 'data-asx-src' : 'data-route';
            $this->assertTrue(preg_match('~^'.$attribute.'="'.self::TOKEN.'\.'.$i.'"'.($method === '' ? '' : ' '.$method).'$~D', $this->html($actions, $call)) === 1);
        }
        $this->assertStrictEquals(array_column($expected, 2), array_map(fn (array $stored): array => array_values(AsxActions::read($stored)), $actions->take($this->stack->getMainRequest())['actions']));

        foreach (["{onec: false}", "{once: 'no'}"] as $options) {
            $this->assertThrows(\Throwable::class, fn () => $this->html($this->actions(), "asx_action('/a', 'POST', {}, $options)"));
        }
    }

    private function testAttributesWithoutSecurity(): void
    {
        $expected = [
            "asx_action('/client/12')" => 'data-route="/client/12"',
            "asx_action('/client/12', 'post')" => 'data-route="/client/12" data-method="POST"',
            "asx_action('/client', 'GET', {page: 2})" => 'data-route="/client" data-params="{&quot;page&quot;:2}"',
            "asx_action('/cart', 'POST', {id: 12}, {once: false})" => 'data-route="/cart" data-method="POST" data-params="{&quot;id&quot;:12}"',
            "asx_form('/save', 'POST')" => 'data-route="/save" data-method="POST"',
            "asx_form('/search')" => 'data-route="/search" data-method="GET"',
            "asx_src('/doc/1', {page: 1})" => 'data-asx-src="/doc/1" data-params="{&quot;page&quot;:1}"',
            // Nothing leaves the attribute
            "asx_action('/\"><script>', 'GET', {a: '\"\\'><b>'})" => 'data-route="/&quot;&gt;&lt;script&gt;" data-params="{&quot;a&quot;:&quot;\&quot;&#039;&gt;&lt;b&gt;&quot;}"',
        ];
        foreach ($expected as $call => $html) {
            $this->assertStrictEquals($html, $this->html(new AsxActions(new RequestStack(), null), $call));
        }
    }

    private function testAttributesInDebug(): void
    {
        $expected = [
            "asx_action('/client', 'GET', {page: 2})" => '/client?page=2',
            // Never the data of a POST
            "asx_action('/cart', 'POST', {id: 12})" => '/cart',
            "asx_form('/save', 'POST', {tab: 1})" => '/save?tab=1',
            "asx_src('/doc/1')" => '/doc/1',
        ];
        // With and without security
        foreach ([$this->actions(), new AsxActions(new RequestStack(), null)] as $actions) {
            foreach ($expected as $call => $shown) {
                $this->assertStringContains($this->html($actions, $call, true), ' data-asx-debug="'.$shown.'"');
            }
        }
    }

    private function testRenderer(): void
    {
        // Security off: the screen gives its path
        $request = Request::create('/client');
        $request->attributes->set(AsxGateway::ATTRIBUTE, true);
        $actions = $this->actions($request);
        $twig = $this->twig($actions, ['page' => '{% block asx_layout %}app{% endblock %}{% block layout %}{% endblock %}']);
        $this->assertStrictEquals('/client', (new AsxRenderer($twig, $this->stack, '/asx'))->render('page')->getEnvelope()['route']);

        // On: a token
        // [method, status, query of the request, route given to show the screen again]
        foreach ([['GET', 200, ['page' => '2'], ['/client', 'GET', ['page' => '2'], [], false]],
            ['POST', 200, ['page' => '2'], ['/client', 'GET', [], [], false]],
            ['POST', 422, [], null]] as [$method, $status, $query, $expected]) {
            $request = Request::create('/client?'.http_build_query($query), $method);
            $request->attributes->set(AsxGateway::ATTRIBUTE, true);
            $actions = $this->actions($request);
            $twig = $this->twig($actions, ['page' => '{% block asx_layout %}app{% endblock %}{% block layout %}[{{ asx_route }}]{% endblock %}']);

            $envelope = (new AsxRenderer($twig, $this->stack, '/asx', $actions))->render('page', [], null, ['main'], $status)->getEnvelope();
            $this->assertStrictEquals('['.$envelope['route'].']', $envelope['blocks']['layout']);
            $given = $actions->take($request);
            if ($expected === null) {
                $this->assertNull($envelope['route']);
                $this->assertNull($given);
            } else {
                $this->assertStrictEquals($given['context'].'.0', $envelope['route']);
                $this->assertStrictEquals($expected, array_values(AsxActions::read($given['actions'][0])));
            }
        }
    }

    private function testFunctionsAreRegistered(): void
    {
        $kernel = new TestKernel('test', true);
        $kernel->boot();
        $twig = $kernel->getContainer()->get('test.service_container')->get('twig');
        $this->assertStrictEquals('<a data-route="/client/12" data-asx-debug="/client/12">', $twig->createTemplate("<a {{ asx_action('/client/12') }}>")->render());
        $kernel->shutdown();
    }

    private function actions(?Request $request = null): AsxActions
    {
        $this->stack = new RequestStack();
        $this->stack->push($request ?? Request::create('/'));

        return new AsxActions($this->stack, fn () => throw new \LogicException('Nothing is stored while the page is rendered.'));
    }

    private function twig(AsxActions $actions, array $templates, bool $debug = false): Environment
    {
        $twig = new Environment(new ArrayLoader($templates), ['autoescape' => 'html', 'strict_variables' => true]);
        $twig->addExtension(new AsxTwigExtension($actions, $debug));

        return $twig;
    }

    private function html(AsxActions $actions, string $call, bool $debug = false): string
    {
        return $this->twig($actions, ['t' => '{{ '.$call.' }}'], $debug)->render('t');
    }

    private function assertThrows(string $class, \Closure $call): void
    {
        try {
            $call();
        } catch (\Throwable $e) {
            $this->assertTrue($e instanceof $class);

            return;
        }
        throw new \RuntimeException('Nothing thrown, expected '.$class);
    }
}
