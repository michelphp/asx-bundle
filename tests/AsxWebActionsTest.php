<?php

namespace Test\Michel\AsxBundle;

use Michel\AsxBundle\AsxActionHandler;
use Michel\AsxBundle\AsxActions;
use Michel\AsxBundle\AsxSqliteHandler;
use Michel\UniTester\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Test\Michel\AsxBundle\Fixtures\WebController;
use Test\Michel\AsxBundle\Fixtures\WebTestKernel;

// asx_action() from the browser to the controller: gateway, firewall of Symfony, sessions
final class AsxWebActionsTest extends TestCase
{
    private string $directory;
    private AsxSqliteHandler $handler;
    private WebTestKernel $kernel;
    // Cookies of the browser
    private array $cookies = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/asx_'.bin2hex(random_bytes(8));
        $_SERVER['ASX_TEST_DATABASE'] = $_ENV['ASX_TEST_DATABASE'] = $this->directory.'/asxcontext.db';
        $this->handler = new AsxSqliteHandler(['path' => $this->directory.'/asxcontext.db']);
        $this->kernel = new WebTestKernel('test', false);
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
        foreach (['testNoRouteOfAnActionReachesTheClient', 'testPathStillWorks', 'testInvalidToken', 'testUnknownExpiredOrOtherSession', 'testLoginAndLogoutOfSymfony', 'testAccessControlOfSymfony',
            'testOnce', 'testFieldsOfAForm', 'testParametersOfTheServer', 'testMethodOfTheServer', 'testRedirects', 'testFiles', 'testOtherRestrictionsStillApply'] as $test) {
            $this->cookies = [];
            WebController::$ran = [];
            $this->$test();
        }
    }

    private function testNoRouteOfAnActionReachesTheClient(): void
    {
        $page = $this->start();
        $missions = $this->login();
        $texts = [$page, json_encode($missions, JSON_UNESCAPED_SLASHES),
            json_encode($this->send($this->link($missions, 'save'), ['method' => 'POST', 'data' => ['name' => '']]), JSON_UNESCAPED_SLASHES)];
        foreach ($texts as $text) {
            foreach (['/missions/save', '/missions/export', '/logout', '/private', 'data-params'] as $hidden) {
                $this->assertTrue(!str_contains($text, $hidden));
            }
        }

        // The page knows how to show itself again
        $this->assertStringContains($page, 'data-asx-route="/"');
        $this->assertTrue(preg_match(AsxActions::PATTERN, $missions['route']) === 1);
        $this->assertStrictEquals(1, $missions['v']);
        $this->assertStrictEquals('missions', $this->send($missions['route'])['title']);
        // Refused form: no new screen
        $refused = $this->send($this->link($missions, 'save'), ['data' => ['name' => '']]);
        $this->assertStrictEquals([422, null], [$refused['status'], $refused['route']]);
    }

    // Route written by hand: as before, with or without tokens in the page
    private function testPathStillWorks(): void
    {
        $this->login();
        $page = $this->send('/missions', ['query' => ['page' => 3]]);
        $this->assertStrictEquals([200, '/missions'], [$page['status'], $page['route']]);
        $this->assertStrictEquals('POST', $this->send('/missions/show', ['method' => 'POST'])['data']['method']);
        // Its method and its values are the ones of the client, and it can be sent again
        foreach ([1, 2] as $id) {
            $this->assertStrictEquals(['id' => $id], $this->send('/missions/show', ['method' => 'POST', 'data' => ['id' => $id]])['data']['data']);
        }
        $saved = $this->send('/missions/save', ['method' => 'POST', 'data' => ['name' => 'a']]);
        $this->assertStrictEquals(['missions', '/missions'], [$saved['title'], $saved['route']]);
        $this->assertStrictEquals(404, $this->send('/unknown')['status']);
    }

    private function testInvalidToken(): void
    {
        $show = $this->link($this->login(), 'show');
        WebController::$ran = [];
        foreach ([$show."\n", ' '.$show, $show.'/', $show.'.1', [$show], 'missions', strstr($show, '.', true), null] as $route) {
            $this->assertStrictEquals(400, $this->post(['v' => 1, 'route' => $route])['status']);
        }
        $this->assertStrictEquals([], WebController::$ran);
    }

    private function testUnknownExpiredOrOtherSession(): void
    {
        $page = $this->login();
        [$show, $again] = [$this->link($page, 'show'), $this->link($page, 'again')];
        $bob = $this->cookies;
        WebController::$ran = [];

        [$context] = explode('.', $show);
        foreach ([$context.'.99', str_repeat('A', 22).'.0', strrev($context).'.0'] as $unknown) {
            $this->assertStrictEquals(410, $this->send($unknown)['status']);
        }

        // Eve is logged in, with the same rights
        $this->cookies = [];
        $this->login('eve');
        WebController::$ran = [];
        foreach ([$show, $again] as $action) {
            $refused = $this->send($action);
            $this->assertStrictEquals([410, 'This page has expired, please open it again.'], [$refused['status'], $refused['messages'][0]['text']]);
        }
        $this->assertStrictEquals([], WebController::$ran);

        $this->cookies = $bob;
        $this->assertStrictEquals(200, $this->send($show)['status']);
        (new \PDO('sqlite:'.$this->directory.'/asxcontext.db'))->exec('UPDATE asx_owner SET expires_at = '.(time() - 1));
        WebController::$ran = [];
        $this->assertStrictEquals(410, $this->send($show)['status']);
        $this->assertStrictEquals([], WebController::$ran);
    }

    private function testLoginAndLogoutOfSymfony(): void
    {
        $login = $this->link($this->start(), 'login');
        // Wrong password: the form comes back, and works
        $failed = $this->send($login, ['data' => ['_username' => 'bob', '_password' => 'wrong']]);
        $this->assertStrictEquals('login', $failed['title']);
        $page = $this->send($this->link($failed, 'login'), ['data' => ['_username' => 'bob', '_password' => 'bob']]);
        $this->assertStrictEquals([200, 'missions'], [$page['status'], $page['title']]);
        // The application asked for "main": ASX does not add the layout
        $this->assertStrictEquals(['main'], array_keys($page['blocks']));

        $show = $this->link($page, 'show');
        $this->assertStrictEquals(200, $this->send($show)['status']);
        $bob = $this->cookies;
        $this->assertStrictEquals('home', $this->send($this->link($page, 'logout'))['title']);
        $this->assertStrictEquals('login', $this->send($show)['title']);
        // The old cookie is not a session anymore
        $this->cookies = $bob;
        $this->assertStrictEquals('login', $this->send($show)['title']);
        $this->assertTrue(!in_array('delete', WebController::$ran, true));
    }

    // Visitor: the firewall keeps the first word, then opens the screen asked for
    private function testAccessControlOfSymfony(): void
    {
        $menu = $this->link($this->start(), 'menu');
        $asked = $this->send($menu);
        $this->assertStrictEquals('login', $asked['title']);
        $this->assertStrictEquals('missions', $this->send($this->link($asked, 'login'), ['data' => ['_username' => 'bob', '_password' => 'bob']])['title']);
    }

    private function testOnce(): void
    {
        $page = $this->login();
        WebController::$ran = [];
        $save = $this->link($page, 'save');
        // Refused, corrected, sent, sent twice
        $this->assertStrictEquals(422, $this->send($save, ['data' => ['name' => '']])['status']);
        $this->assertStrictEquals(200, $this->send($save, ['data' => ['name' => 'a']])['status']);
        $again = $this->send($save, ['data' => ['name' => 'a']]);
        $this->assertStrictEquals([409, 'Action already done, or no longer possible.'], [$again['status'], $again['messages'][0]['text']]);
        $this->assertStrictEquals(1, count(array_keys(WebController::$ran, 'save', true)));

        // {once: false}, and a link
        foreach (['again', 'show'] as $name) {
            $this->assertStrictEquals(200, $this->send($this->link($page, $name))['status']);
            $this->assertStrictEquals(200, $this->send($this->link($page, $name))['status']);
        }
    }

    private function testFieldsOfAForm(): void
    {
        $page = $this->login();
        $search = $this->send($this->link($page, 'search'), ['query' => ['name' => 'a&b', 'tags' => ['x', 'y'], 'page' => 2]]);
        $this->assertStrictEquals('GET', $search['data']['method']);
        $this->assertStrictEquals([], $search['data']['data']);
        $this->assertStrictEquals(['name' => 'a&b', 'page' => '2', 'sort' => 'name', 'tags' => ['x', 'y']], $this->sorted($search['data']['query']));

        $post = $this->send($this->link($page, 'again'), ['data' => ['name' => 'a']]);
        $this->assertStrictEquals([[], ['id' => 12, 'name' => 'a']], [$post['data']['query'], $this->sorted($post['data']['data'])]);
    }

    private function testParametersOfTheServer(): void
    {
        $page = $this->login();
        // Every way to write "id", in the query and in the data
        foreach (['id', 'id[0]', 'id[a][b]', ' id', "id\0"] as $name) {
            foreach (['query', 'data'] as $place) {
                $shown = $this->send($this->link($page, 'show'), [$place => [$name => 99]]);
                $this->assertStrictEquals('12', $shown['data']['query']['id']);

                $posted = $this->send($this->link($page, 'again'), [$place => [$name => 99]]);
                $this->assertStrictEquals(12, $posted['data']['data']['id']);
                // Request::get() reads the query first
                $this->assertTrue(!isset($posted['data']['query']['id']));
            }
        }
    }

    private function testMethodOfTheServer(): void
    {
        $again = $this->link($this->login(), 'again');
        WebController::$ran = [];
        foreach ([['method' => 'DELETE'], ['method' => 'GET'], ['data' => ['_method' => 'DELETE']], ['query' => ['_method' => 'DELETE']], ['query' => [' _method' => 'DELETE']]] as $fields) {
            $this->assertStrictEquals('POST', $this->send($again, $fields)['data']['method']);
        }
        // Header: read by Symfony on /asx itself, which only takes GET and POST
        $this->assertStrictEquals(405, $this->request(['v' => 1, 'route' => $again], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE'])->getStatusCode());
        $this->assertTrue(!in_array('delete', WebController::$ran, true));
    }

    private function testRedirects(): void
    {
        $sso = $this->send($this->link($this->start(), 'sso'));
        $this->assertStrictEquals(['url' => 'https://sso.example/login'], $sso['redirect']);

        // Followed on the server; F5 shows the final screen, with its query
        $page = $this->login();
        $saved = $this->send($this->link($page, 'save'), ['data' => ['name' => 'a']]);
        $this->assertStrictEquals('missions', $saved['title']);
        [$context, $number] = explode('.', $saved['route']);
        $this->assertStrictEquals(['route' => '/missions', 'query' => ['page' => '2']], $this->handler->find(hash('sha256', $context))['actions'][(int) $number]);
    }

    private function testFiles(): void
    {
        $page = $this->login();
        $response = $this->request(['v' => 1, 'route' => $this->link($page, 'export')]);
        $this->assertStrictEquals("a;b\n", $response->getContent());

        // Upload: envelope in the field "_asx"
        $request = Request::create('/asx', 'POST', ['_asx' => json_encode(['v' => 1, 'route' => $this->link($page, 'again')])], $this->cookies,
            ['photo' => new UploadedFile(__FILE__, 'photo.txt', null, null, true)], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        $this->assertStrictEquals(['photo'], json_decode($this->browse($request)->getContent(), true)['data']['files']);
    }

    private function testOtherRestrictionsStillApply(): void
    {
        $page = $this->login();
        WebController::$ran = [];
        $this->assertStrictEquals(404, $this->send($this->link($page, 'private'))['status']);
        $this->assertStrictEquals(200, $this->send($this->link($page, 'private'), [], ['REMOTE_ADDR' => '10.1.2.3'])['status']);
        $this->assertStrictEquals(404, $this->send($this->link($page, 'api'))['status']);
        $this->assertStrictEquals(['show'], WebController::$ran);

        // Action given by the API
        $this->handler->save(hash('sha256', str_repeat('B', 22)), AsxActionHandler::API, hash('sha256', 'secret'), [['route' => '/admin']], time() + 60);
        $this->assertStrictEquals(410, $this->send(str_repeat('B', 22).'.0')['status']);
        $this->assertStrictEquals(['show'], WebController::$ran);
    }

    private function start(): string
    {
        return $this->browse(Request::create('/asx', 'GET', [], $this->cookies))->getContent();
    }

    private function login(string $user = 'bob'): array
    {
        return $this->send($this->link($this->start(), 'login'), ['data' => ['_username' => $user, '_password' => $user]]);
    }

    // What assets/asx.js sends for an action
    private function send(string $action, array $fields = [], array $server = []): array
    {
        return $this->post(['v' => 1, 'route' => $action] + $fields + ['query' => [], 'data' => [], 'layout' => 'app', 'blocks' => ['layout', 'main']], $server);
    }

    private function post(array $envelope, array $server = []): array
    {
        return json_decode($this->request($envelope, $server)->getContent(), true);
    }

    private function request(array $envelope, array $server = []): Response
    {
        return $this->browse(Request::create('/asx', 'POST', [], $this->cookies, [], $server + ['CONTENT_TYPE' => 'application/json'], json_encode($envelope)));
    }

    private function browse(Request $request): Response
    {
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

    // Action of the link, button or form with this text
    private function link(array|string $page, string $text): string
    {
        $html = is_string($page) ? $page : implode('', $page['blocks']);
        if (!preg_match('~data-route="([^"]+)"(?: data-method="[A-Z]+")?>(<button>)?'.$text.'<~', $html, $found)) {
            throw new \RuntimeException(sprintf('No "%s" in: %s', $text, $html));
        }

        return $found[1];
    }

    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
