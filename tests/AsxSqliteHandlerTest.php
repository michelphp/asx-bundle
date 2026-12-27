<?php

namespace Test\Michel\AsxBundle;

use Composer\Autoload\ClassLoader;
use Michel\AsxBundle\AsxActionHandler;
use Michel\AsxBundle\AsxSqliteHandler;
use Michel\UniTester\TestCase;

final class AsxSqliteHandlerTest extends TestCase
{
    private const ACTIONS = [
        ['route' => '/mission/18', 'query' => ['tri' => 'été']],
        ['route' => '/mission/18/valider', 'method' => 'POST', 'data' => ['prix' => 10.0]],
    ];

    private string $directory;
    private string $path;
    private AsxSqliteHandler $handler;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/asx_'.bin2hex(random_bytes(8));
        $this->reset();
    }

    protected function tearDown(): void
    {
        unset($this->handler);
        gc_collect_cycles();
        foreach (glob($this->directory.'/*/*') as $file) {
            unlink($file);
        }
        foreach (glob($this->directory.'/*') as $directory) {
            rmdir($directory);
        }
        rmdir($this->directory);
    }

    protected function execute(): void
    {
        foreach (['testOptions', 'testNothingIsCreatedBeforeTheFirstUse', 'testSaveAndFind', 'testExpiration', 'testTouchExtendsTheWholeSession',
            'testClaimOnce', 'testUsedActionStaysUsedAfterAnExtension', 'testForgetAndPurge', 'testOwners', 'testOldContextsLeave', 'testOtherDatabaseIsRefused',
            'testOldFormatIsCreatedAgain', 'testEmptyOrUnfinishedFile', 'testFileOfAnotherUser', 'testCreatedOnce', 'testManyProcesses'] as $test) {
            $this->reset();
            $this->$test();
        }
    }

    // A new file for each test
    private function reset(): void
    {
        $this->path = $this->directory.'/'.bin2hex(random_bytes(4)).'/asxcontext.db';
        $this->handler = new AsxSqliteHandler(['path' => $this->path]);
    }

    private function testOptions(): void
    {
        foreach ([[], ['path' => ''], ['path' => 1], ['path' => $this->path, 'dsn' => 'x']] as $options) {
            try {
                new AsxSqliteHandler($options);
                throw new \LogicException('accepted: '.json_encode($options));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    private function testNothingIsCreatedBeforeTheFirstUse(): void
    {
        $this->assertTrue(!file_exists(dirname($this->path)));
        $this->assertNull($this->handler->find('unknown'));
        $this->assertTrue(is_file($this->path));
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertStrictEquals(0600, fileperms($this->path) & 0777);
        }
    }

    private function testSaveAndFind(): void
    {
        $this->session('a', 'bob', 60);

        $found = $this->handler->find('a');
        $this->assertStrictEquals(self::ACTIONS, $found['actions']);
        $this->assertStrictEquals(AsxActionHandler::SESSION, $found['kind']);
        $this->assertStrictEquals('bob', $found['fingerprint']);

        // Another request, so another connection
        $this->assertEquals($found, (new AsxSqliteHandler(['path' => $this->path]))->find('a'));
        $this->assertNull($this->handler->find('b'));
    }

    private function testExpiration(): void
    {
        $this->session('a', 'bob', 0);

        $this->assertNull($this->handler->find('a'));
        $this->assertTrue(!$this->handler->claim('a', 1));
        // Never comes back: neither by an extension, nor with a new screen of the same session
        $this->handler->touch('a', time() + 60);
        $this->assertNull($this->handler->find('a'));
        $this->session('b', 'bob', 60);
        $this->assertNull($this->handler->find('a'));
        $this->assertTrue($this->handler->find('b') !== null);
    }

    private function testTouchExtendsTheWholeSession(): void
    {
        $this->session('menu', 'bob', 5);
        $this->session('list', 'bob', 5);
        $this->session('eve', 'eve', 5);
        $this->handler->touch('list', time() + 60);
        // Never shorter
        $this->handler->touch('list', time() + 1);
        $this->later(6);

        $this->assertTrue($this->handler->find('menu') !== null);
        $this->assertTrue($this->handler->find('list') !== null);
        $this->assertNull($this->handler->find('eve'));
    }

    private function testClaimOnce(): void
    {
        $this->session('a', 'bob', 60);
        $this->session('b', 'bob', 60);

        $this->assertTrue($this->handler->claim('a', 1));
        $this->assertTrue(!$this->handler->claim('a', 1));
        $this->assertTrue($this->handler->claim('a', 0));
        $this->assertTrue($this->handler->claim('b', 1));
        $this->assertTrue(!$this->handler->claim('unknown', 1));

        $this->handler->release('a', 1);
        $this->assertTrue($this->handler->claim('a', 1));
        $this->assertTrue(!$this->handler->claim('a', 0));
    }

    private function testUsedActionStaysUsedAfterAnExtension(): void
    {
        $this->session('a', 'bob', 5);
        $this->assertTrue($this->handler->claim('a', 1));
        $this->handler->touch('a', time() + 60);
        $this->later(6);
        $this->handler->purge();

        $this->assertTrue($this->handler->find('a') !== null);
        $this->assertTrue(!$this->handler->claim('a', 1));
    }

    private function testForgetAndPurge(): void
    {
        $this->session('a', 'bob', 60);
        $this->session('b', 'eve', 60);
        $this->session('c', 'old', 0);
        $this->handler->claim('a', 1);
        $this->handler->claim('b', 1);

        $this->handler->purge();
        $this->assertStrictEquals([2, 2, 2], $this->count());
        $this->handler->forget('bob');
        $this->assertNull($this->handler->find('a'));
        $this->assertTrue($this->handler->find('b') !== null);
        // Contexts and used actions leave with their owner
        $this->assertStrictEquals([1, 1, 1], $this->count());
    }

    private function testOwners(): void
    {
        // One owner by guest, one by start of the API, even with the same key
        foreach ([AsxActionHandler::GUEST => '', AsxActionHandler::API => 'key'] as $kind => $fingerprint) {
            $this->handler->save($kind.'1', $kind, $fingerprint, self::ACTIONS, time() + 60);
            $this->handler->save($kind.'2', $kind, $fingerprint, self::ACTIONS, time() + 60);
            $owner = $this->handler->find($kind.'1')['owner'];
            $this->assertTrue($owner !== $this->handler->find($kind.'2')['owner']);

            $this->handler->save($kind.'3', $kind, $fingerprint, self::ACTIONS, time() + 60, $owner);
            $this->assertStrictEquals($owner, $this->handler->find($kind.'3')['owner']);
        }

        // The owner of someone else is not taken
        $this->handler->save('other', AsxActionHandler::API, 'other key', self::ACTIONS, time() + 60, $owner);
        $this->assertTrue($owner !== $this->handler->find('other')['owner']);
        // Two screens of one session: one owner
        $this->session('a', 'bob', 60);
        $this->session('b', 'bob', 60);
        $this->assertStrictEquals($this->handler->find('a')['owner'], $this->handler->find('b')['owner']);
    }

    private function testOldContextsLeave(): void
    {
        $this->session('menu', 'bob', 60);
        $this->session('eve', 'eve', 60);
        for ($i = 0; $i < 999; $i++) {
            $this->session('c'.$i, 'bob', 60);
        }
        $this->assertTrue($this->handler->find('menu') !== null);
        // Used later than all the others: kept
        (new \PDO('sqlite:'.$this->path))->exec("UPDATE asx_context SET used_at = used_at - 10 WHERE id <> 'menu'");
        $this->handler->touch('menu', time() + 60);
        $this->session('last', 'bob', 60);

        $this->assertStrictEquals(902, $this->count()[1]);
        foreach (['menu', 'last', 'eve', 'c100'] as $kept) {
            $this->assertTrue($this->handler->find($kept) !== null);
        }
        foreach (['c0', 'c99'] as $gone) {
            $this->assertNull($this->handler->find($gone));
        }
    }

    private function testOtherDatabaseIsRefused(): void
    {
        mkdir(dirname($this->path), 0700, true);
        $other = new \PDO('sqlite:'.$this->path);
        $other->exec("CREATE TABLE client (name TEXT); INSERT INTO client VALUES ('Zoé'); PRAGMA user_version = 7");
        try {
            $this->handler->find('a');
            throw new \RuntimeException('database of the application accepted');
        } catch (\LogicException) {
        }
        $this->assertStrictEquals('Zoé', $other->query('SELECT name FROM client')->fetchColumn());
        $this->assertStrictEquals(7, (int) $other->query('PRAGMA user_version')->fetchColumn());
        $this->assertStrictEquals('delete', $other->query('PRAGMA journal_mode')->fetchColumn());
    }

    private function testOldFormatIsCreatedAgain(): void
    {
        $this->session('a', 'bob', 60);
        (new \PDO('sqlite:'.$this->path))->exec('ALTER TABLE asx_context RENAME COLUMN used_at TO old; PRAGMA user_version = 99');

        $handler = new AsxSqliteHandler(['path' => $this->path]);
        $handler->save('b', AsxActionHandler::GUEST, '', self::ACTIONS, time() + 60);
        $this->assertTrue($handler->find('b') !== null);
        $this->assertNull($handler->find('a'));
    }

    private function testEmptyOrUnfinishedFile(): void
    {
        // Empty file made by hand, and what a process killed during the creation leaves
        mkdir(dirname($this->path), 0700, true);
        touch($this->path);
        $this->assertNull($this->handler->find('a'));
        $this->session('a', 'bob', 60);
        $this->assertTrue($this->handler->find('a') !== null);
        // Same file as the one the handler creates
        $this->assertStrictEquals('wal', (new \PDO('sqlite:'.$this->path))->query('PRAGMA journal_mode')->fetchColumn());

        $this->reset();
        mkdir(dirname($this->path), 0700, true);
        file_put_contents($this->path.'.new', 'unfinished');
        $this->session('a', 'bob', 60);
        $this->assertTrue($this->handler->find('a') !== null);
        $this->assertTrue(!file_exists($this->path.'.new'));
    }

    // Made by the developer, not writable by the user of PHP
    private function testFileOfAnotherUser(): void
    {
        mkdir(dirname($this->path), 0700, true);
        touch($this->path);
        chmod($this->path, 0444);
        if (is_writable($this->path)) {
            // root writes everywhere
            return;
        }
        try {
            $this->session('a', 'bob', 60);
            $message = 'accepted';
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        } finally {
            chmod($this->path, 0600);
        }
        $this->assertStringContains($message, 'The user of PHP cannot write in "'.$this->path.'"');
    }

    // Once created, the file is opened directly: neither lock nor check
    private function testCreatedOnce(): void
    {
        $this->session('a', 'bob', 60);
        $this->assertStrictEquals('wal', (new \PDO('sqlite:'.$this->path))->query('PRAGMA journal_mode')->fetchColumn());
        $locks = glob(dirname($this->path).'/*.lock');
        $this->assertStrictEquals(1, count($locks));
        unlink($locks[0]);

        $next = new AsxSqliteHandler(['path' => $this->path]);
        $this->assertTrue($next->find('a') !== null);
        $next->touch('a', time() + 120);
        $this->assertStrictEquals([], glob(dirname($this->path).'/*.lock'));
    }

    private function testManyProcesses(): void
    {
        // The file does not exist yet: created by all of them at once
        $this->assertStrictEquals(8, array_sum($this->processes('')));
        $this->assertStrictEquals([8, 8, 0], $this->count());

        // The file exists, without its tables
        for ($i = 0; $i < 3; $i++) {
            $this->reset();
            mkdir(dirname($this->path), 0700, true);
            touch($this->path);
            $this->assertStrictEquals(8, array_sum($this->processes('')));
            $this->assertStrictEquals([8, 8, 0], $this->count());
            $this->assertStrictEquals('wal', (new \PDO('sqlite:'.$this->path))->query('PRAGMA journal_mode')->fetchColumn());
        }

        // The same action, at the same time: one winner
        for ($i = 0; $i < 3; $i++) {
            $this->session('pay'.$i, 'bob', 60);
            $this->assertStrictEquals(1, array_sum($this->processes('pay'.$i)));
        }
    }

    // Runs claim.php 8 times at once, returns what each process printed
    private function processes(string $context): array
    {
        // The dependencies come from the same vendor as in this process
        $vendor = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2);
        $running = [];
        $start = microtime(true) + 1;
        for ($i = 0; $i < 8; $i++) {
            $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/claim.php', $this->path, $context, (string) $start, $vendor], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $running[] = [$process, $pipes];
        }

        $printed = [];
        foreach ($running as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            if (proc_close($process) !== 0 || !in_array($output, ['0', '1'], true)) {
                throw new \RuntimeException('claim.php failed: '.$output.$error);
            }
            $printed[] = (int) $output;
        }

        return $printed;
    }

    private function session(string $context, string $fingerprint, int $seconds): void
    {
        $this->handler->save($context, AsxActionHandler::SESSION, $fingerprint, self::ACTIONS, time() + $seconds);
    }

    // Same as waiting that long
    private function later(int $seconds): void
    {
        (new \PDO('sqlite:'.$this->path))->exec('UPDATE asx_owner SET expires_at = expires_at - '.$seconds);
    }

    // Rows of asx_owner, asx_context and asx_used
    private function count(): array
    {
        $pdo = new \PDO('sqlite:'.$this->path);

        return array_map(fn (string $table): int => (int) $pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn(), ['asx_owner', 'asx_context', 'asx_used']);
    }
}
