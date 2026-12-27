<?php

namespace Test\Michel\AsxBundle;

use Michel\AsxBundle\AsxActionHandler;
use Michel\AsxBundle\AsxActions;
use Michel\AsxBundle\AsxGateway;
use Michel\AsxBundle\AsxSqliteHandler;
use Michel\UniTester\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Test\Michel\AsxBundle\Fixtures\ActionMiddleware;
use Test\Michel\AsxBundle\Fixtures\ActionTestKernel;

final class AsxActionListenerTest extends TestCase
{
    private const LISTENERS = ['request', 'firewall', 'controller event', 'arguments event'];

    private string $directory;
    private AsxSqliteHandler $handler;
    private ActionTestKernel $kernel;
    // Cookies of the browser
    private array $cookies = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/asx_'.bin2hex(random_bytes(8));
        $_SERVER['ASX_TEST_DATABASE'] = $_ENV['ASX_TEST_DATABASE'] = $this->directory.'/asxcontext.db';
        $this->handler = new AsxSqliteHandler(['path' => $this->directory.'/asxcontext.db']);
        $this->kernel = new ActionTestKernel('test', false);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        unset($this->handler, $this->kernel);
        gc_collect_cycles();
        array_map('unlink', glob($this->directory.'/*'));
        rmdir($this->directory);
    }

    protected function execute(): void
    {
        foreach (['testNothingIsStoredWithoutToken', 'testActionsAreStoredForTheSession', 'testCheckComesAfterTheListenersOfTheApplication', 'testRefusedByTheApplicationIsNotUsed', 'testOtherSessionIsRefused',
            'testOnce', 'testReleaseAfterARefusal', 'testGuest', 'testLoginAndLogout', 'testLifetimes', 'testRedirectReplayedByTheClient', 'testRequestWithoutAction'] as $test) {
            $this->cookies = [];
            $this->$test();
        }
    }

    // First test: the file does not exist yet
    private function testNothingIsStoredWithoutToken(): void
    {
        $this->assertStrictEquals(200, $this->send('/pay')->getStatusCode());
        $this->assertTrue(!file_exists($this->directory));
    }

    private function testActionsAreStoredForTheSession(): void
    {
        [$link] = $this->links($response = $this->send('/login'));

        $found = $this->handler->find($this->id($link));
        $this->assertStrictEquals(AsxActionHandler::SESSION, $found['kind']);
        // The session of Symfony, only hashed
        $this->assertStrictEquals(hash('sha256', $this->cookies['MOCKSESSID']), $found['fingerprint']);
        $this->assertStrictEquals([['route' => '/page'], ['route' => '/pay', 'method' => 'POST']], $found['actions']);
        $this->assertStringContains((string) $response->headers->get('Cache-Control'), 'no-store');
    }

    private function testCheckComesAfterTheListenersOfTheApplication(): void
    {
        [, $pay] = $this->links($this->send('/login'));
        $this->assertStrictEquals(200, $this->send('/pay', $pay)->getStatusCode());
        $this->assertStrictEquals([...self::LISTENERS, 'controller'], ActionMiddleware::$ran);

        // Refused by ASX: every listener has run, not the controller
        $this->assertStrictEquals(409, $this->send('/pay', $pay)->getStatusCode());
        $this->assertStrictEquals(self::LISTENERS, ActionMiddleware::$ran);
    }

    private function testRefusedByTheApplicationIsNotUsed(): void
    {
        [, $pay] = $this->links($this->send('/login'));
        // Answered by a firewall, then refused by a listener of the application: ASX has nothing to say
        $this->assertStrictEquals('answered by the firewall', $this->send('/firewall', $pay)->getContent());
        $this->assertStrictEquals(['request', 'firewall'], ActionMiddleware::$ran);
        $this->assertStrictEquals(403, $this->send('/forbidden', $pay)->getStatusCode());

        $this->assertStrictEquals(200, $this->send('/pay', $pay)->getStatusCode());
    }

    private function testOtherSessionIsRefused(): void
    {
        [$link, $pay] = $this->links($this->send('/login'));
        $bob = $this->cookies;

        // Eve, a visitor without session, then a session that does not exist
        $this->cookies = [];
        $this->send('/login');
        foreach ([$this->cookies, [], ['MOCKSESSID' => 'unknown']] as $cookies) {
            foreach (['/page' => $link, '/pay' => $pay] as $path => $action) {
                $this->cookies = $cookies;
                $this->assertStrictEquals(410, $this->send($path, $action)->getStatusCode());
                $this->assertTrue(!in_array('controller', ActionMiddleware::$ran, true));
            }
        }

        // Nothing was used in the meantime
        $this->cookies = $bob;
        $this->assertStrictEquals(200, $this->send('/pay', $pay)->getStatusCode());
        $this->assertStrictEquals(200, $this->send('/page', $link)->getStatusCode());
    }

    private function testOnce(): void
    {
        [$link, $pay] = $this->links($this->send('/login'));
        foreach ([200, 409, 409] as $status) {
            $this->assertStrictEquals($status, $this->send('/pay', $pay)->getStatusCode());
        }
        foreach ([200, 200] as $status) {
            $this->assertStrictEquals($status, $this->send('/page', $link)->getStatusCode());
        }
    }

    private function testReleaseAfterARefusal(): void
    {
        // 4xx, in the envelope or by an exception: can be sent again
        foreach (['/invalid' => 200, '/missing' => 404] as $path => $status) {
            [, $pay] = $this->links($this->send('/login'));
            $this->assertStrictEquals($status, $this->send($path, $pay)->getStatusCode());
            $this->assertStrictEquals($status, $this->send($path, $pay)->getStatusCode());
            $this->assertTrue(in_array('controller', ActionMiddleware::$ran, true));
        }

        // 5xx: something may have been done
        [, $pay] = $this->links($this->send('/login'));
        $this->assertStrictEquals(500, $this->send('/broken', $pay)->getStatusCode());
        $this->assertStrictEquals(409, $this->send('/broken', $pay)->getStatusCode());
    }

    private function testGuest(): void
    {
        [$link, $pay] = $this->links($this->send('/page'));
        $this->assertStrictEquals([], $this->cookies);
        $found = $this->handler->find($this->id($link));
        $this->assertStrictEquals(AsxActionHandler::GUEST, $found['kind']);

        // Next screens: same owner
        [$next] = $this->links($this->send('/page', $link));
        $this->assertStrictEquals($found['owner'], $this->handler->find($this->id($next))['owner']);

        // With a session: read, never change
        $this->send('/login');
        $this->assertStrictEquals(200, $this->send('/page', $link)->getStatusCode());
        $this->assertStrictEquals(410, $this->send('/pay', $pay)->getStatusCode());
        $this->cookies = [];
        $this->assertStrictEquals(200, $this->send('/pay', $pay)->getStatusCode());
    }

    private function testLoginAndLogout(): void
    {
        [$first] = $this->links($this->send('/login'));
        // New id of session: the page received with it works, the old one does not
        [$second] = $this->links($this->send('/login', $first));
        $this->assertStrictEquals(200, $this->send('/page', $second)->getStatusCode());
        $this->assertNull($this->handler->find($this->id($first)));

        [$guest] = $this->links($this->send('/logout', $second));
        $this->assertStrictEquals([], $this->cookies);
        $this->assertStrictEquals(AsxActionHandler::GUEST, $this->handler->find($this->id($guest))['kind']);
        $this->assertNull($this->handler->find($this->id($second)));
        $this->assertStrictEquals(200, $this->send('/page', $guest)->getStatusCode());
    }

    private function testLifetimes(): void
    {
        // First visit, without session: short, whether the page opens one or not
        foreach (['/page', '/login'] as $path) {
            $this->cookies = [];
            [$link] = $this->links($this->send($path));
            $this->assertExpires(900, $link);
            // First action: the visitor is there
            $this->send('/page', $link);
            $this->assertExpires(7200, $link);
        }
        // Session already there
        [$link] = $this->links($this->send('/page'));
        $this->assertExpires(7200, $link);
    }

    private function testRedirectReplayedByTheClient(): void
    {
        $this->send('/login');
        $envelope = json_decode($this->send('/replay')->getContent(), true);

        $this->assertStrictEquals(['route', 'method', 'query', 'data'], array_keys($envelope['redirect']));
        $this->assertStrictEquals([['route' => '/page', 'query' => ['page' => 2]]], $this->handler->find($this->id($envelope['redirect']['route']))['actions']);
    }

    // First page, or path let through by the Kernel
    private function testRequestWithoutAction(): void
    {
        $this->assertStrictEquals(200, $this->send('/pay')->getStatusCode());
        $this->assertStrictEquals([...self::LISTENERS, 'controller'], ActionMiddleware::$ran);
    }

    // Sends a request with the cookies of the browser, as the gateway does for the action
    private function send(string $path, ?string $action = null): Response
    {
        $method = 'GET';
        $attribute = null;
        if ($action !== null) {
            $number = (int) substr($action, strpos($action, '.') + 1);
            $found = $this->handler->find($this->id($action));
            $read = AsxActions::read($found['actions'][$number]);
            $method = $read['method'];
            $attribute = ['context' => $this->id($action), 'number' => $number, 'once' => $read['once']] + $found;
        }
        $request = Request::create($path, $method, [], $this->cookies);
        $request->attributes->set(AsxGateway::ACTION_ATTRIBUTE, $attribute);

        // A request, a kernel: nothing is kept in memory
        $this->kernel->shutdown();
        $response = $this->kernel->handle($request);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = $cookie->getValue();
            }
        }

        return $response;
    }

    private function links(Response $response): array
    {
        return explode(' ', $response->getContent());
    }

    private function id(string $action): string
    {
        return hash('sha256', strstr($action, '.', true));
    }

    private function assertExpires(int $seconds, string $action): void
    {
        $statement = (new \PDO('sqlite:'.$this->directory.'/asxcontext.db'))->prepare('SELECT o.expires_at FROM asx_owner o JOIN asx_context c ON c.owner = o.id WHERE c.id = ?');
        $statement->execute([$this->id($action)]);
        $this->assertTrue(abs($statement->fetchColumn() - time() - $seconds) <= 5);
    }
}
