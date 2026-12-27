<?php

namespace Michel\AsxBundle;

use Michel\Lock\Handler\FlockHandler;
use Michel\Lock\Locker;

// Actions stored in one SQLite file, by PDO (extension pdo_sqlite). Options: path.
// The file and its tables are created at the first use. One server, local disk only.
final class AsxSqliteHandler implements AsxActionHandler
{
    // Format of the tables. To change it, also rename a table or a column: the error of SQLite
    // on the old file is what creates the tables again (the open links then expire)
    private const VERSION = 1;
    // Contexts kept by owner; beyond, the least recently used ones leave
    private const MAX_CONTEXTS = 1000;
    private const TRIMMED = 100;
    // Error code of SQLite: unable to open database file
    private const CANNOT_OPEN = 14;
    // Same: attempt to write a readonly database
    private const READ_ONLY = 8;
    // Same: database is locked
    private const BUSY = 5;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE asx_owner (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL,
            fingerprint TEXT NOT NULL,
            expires_at INTEGER NOT NULL
        );
        CREATE UNIQUE INDEX asx_owner_session ON asx_owner (fingerprint) WHERE kind = 'session';
        CREATE INDEX asx_owner_expires ON asx_owner (expires_at);
        CREATE TABLE asx_context (
            id TEXT PRIMARY KEY,
            owner INTEGER NOT NULL REFERENCES asx_owner (id) ON DELETE CASCADE,
            actions TEXT NOT NULL,
            used_at INTEGER NOT NULL
        );
        CREATE INDEX asx_context_owner ON asx_context (owner, used_at);
        CREATE TABLE asx_used (
            context TEXT NOT NULL REFERENCES asx_context (id) ON DELETE CASCADE,
            action INTEGER NOT NULL,
            PRIMARY KEY (context, action)
        );
        SQL;

    private readonly string $path;
    private ?\PDO $pdo = null;

    public function __construct(array $options)
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new \LogicException('The sqlite handler of asx.web.security needs the PHP extension pdo_sqlite.');
        }
        if (($unknown = array_diff(array_keys($options), ['path'])) !== []) {
            throw new \InvalidArgumentException(sprintf('Unknown option "%s" for the sqlite handler of asx.web.security, expected: path.', implode('", "', $unknown)));
        }
        if (!is_string($options['path'] ?? null) || $options['path'] === '') {
            throw new \InvalidArgumentException('The sqlite handler of asx.web.security needs the option "path", the path of its file.');
        }
        $this->path = $options['path'];
    }

    public function save(string $context, string $kind, string $fingerprint, array $actions, int $expiresAt, ?int $owner = null): void
    {
        $json = json_encode($actions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        $this->transaction(function () use ($context, $kind, $fingerprint, $json, $expiresAt, $owner): void {
            $now = time();
            if ($kind === self::SESSION) {
                // An expired session does not come back with its old contexts
                $this->execute('DELETE FROM asx_owner WHERE kind = ? AND fingerprint = ? AND expires_at <= ?', [$kind, $fingerprint, $now]);
                $found = $this->execute('SELECT id FROM asx_owner WHERE kind = ? AND fingerprint = ?', [$kind, $fingerprint]);
            } else {
                $found = $this->execute('SELECT id FROM asx_owner WHERE id = ? AND kind = ? AND fingerprint = ? AND expires_at > ?', [$owner, $kind, $fingerprint, $now]);
            }

            $id = $found->fetchColumn();
            $found->closeCursor();
            if ($id === false) {
                $this->execute('INSERT INTO asx_owner (kind, fingerprint, expires_at) VALUES (?, ?, ?)', [$kind, $fingerprint, $expiresAt]);
                $id = $this->connect()->lastInsertId();
            } else {
                $this->execute('UPDATE asx_owner SET expires_at = MAX(expires_at, ?) WHERE id = ?', [$expiresAt, $id]);
            }

            $this->execute('INSERT INTO asx_context (id, owner, actions, used_at) VALUES (?, ?, ?, ?)', [$context, $id, $json, $now]);
            if ((int) $this->execute('SELECT COUNT(*) FROM asx_context WHERE owner = ?', [$id])->fetchColumn() > self::MAX_CONTEXTS) {
                $this->execute('DELETE FROM asx_context WHERE rowid IN (SELECT rowid FROM asx_context WHERE owner = ? ORDER BY used_at, rowid LIMIT '.self::TRIMMED.')', [$id]);
            }
        });
    }

    public function find(string $context): ?array
    {
        $row = $this->run('SELECT o.id AS owner, o.kind, o.fingerprint, c.actions FROM asx_context c JOIN asx_owner o ON o.id = c.owner
            WHERE c.id = ? AND o.expires_at > ?', [$context, time()])->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return ['owner' => (int) $row['owner'], 'actions' => json_decode($row['actions'], true, 512, JSON_THROW_ON_ERROR)] + $row;
    }

    public function touch(string $context, int $expiresAt): void
    {
        $this->transaction(function () use ($context, $expiresAt): void {
            $now = time();
            $this->execute('UPDATE asx_context SET used_at = ? WHERE id = ?', [$now, $context]);
            $this->execute('UPDATE asx_owner SET expires_at = MAX(expires_at, ?) WHERE id = (SELECT owner FROM asx_context WHERE id = ?) AND expires_at > ?', [$expiresAt, $context, $now]);
        });
    }

    public function claim(string $context, int $action): bool
    {
        // The primary key decides: one single statement, so one single winner. Unknown or expired context: nothing inserted
        return $this->run('INSERT OR IGNORE INTO asx_used (context, action)
            SELECT c.id, CAST(? AS INTEGER) FROM asx_context c JOIN asx_owner o ON o.id = c.owner WHERE c.id = ? AND o.expires_at > ?', [$action, $context, time()])->rowCount() === 1;
    }

    public function release(string $context, int $action): void
    {
        $this->run('DELETE FROM asx_used WHERE context = ? AND action = ?', [$context, $action]);
    }

    public function forget(string $fingerprint): void
    {
        $this->run('DELETE FROM asx_owner WHERE kind = ? AND fingerprint = ?', [self::SESSION, $fingerprint]);
    }

    public function purge(): void
    {
        // Contexts and used actions follow (ON DELETE CASCADE)
        $this->run('DELETE FROM asx_owner WHERE expires_at <= ?', [time()]);
    }

    // One statement, out of a transaction
    private function run(string $sql, array $values = []): \PDOStatement
    {
        return $this->withTables(fn () => $this->execute($sql, $values));
    }

    private function transaction(\Closure $work): void
    {
        $this->withTables(fn () => $this->commit($this->connect(), $work));
    }

    // Nothing is checked beforehand: the tables are created again only when SQLite says they are not the expected ones
    // (file of another version of the bundle, empty file made by hand)
    private function withTables(\Closure $work): mixed
    {
        try {
            try {
                return $work();
            } catch (\PDOException $e) {
                if (!preg_match('~no such (table|column)|has no column~', $e->getMessage())) {
                    throw $e;
                }
                $this->alone(function (): void {
                    $pdo = $this->connect();
                    // Empty file (touch): no other process has put the tables yet
                    if ((int) $pdo->query('PRAGMA page_count')->fetchColumn() === 0) {
                        $this->useWal($pdo);
                    }
                    $this->replaceTables($pdo);
                });

                return $work();
            }
        } catch (\PDOException $e) {
            if ($this->isError($e, self::READ_ONLY)) {
                throw new \RuntimeException(sprintf('The user of PHP cannot write in "%s" of asx.web.security.', $this->path), 0, $e);
            }
            throw $e;
        }
    }

    // Readers do not wait for the writer. Kept in the file.
    // SQLite does not wait by itself here: the processes that have just found no table let the file go at once
    private function useWal(\PDO $pdo): void
    {
        $end = microtime(true) + 5;
        while (true) {
            try {
                $pdo->exec('PRAGMA journal_mode = WAL');

                return;
            } catch (\PDOException $e) {
                if (!$this->isError($e, self::BUSY) || microtime(true) > $end) {
                    throw $e;
                }
                usleep(5000);
            }
        }
    }

    // The low byte: the rest is a detail of the same error
    private function isError(\PDOException $e, int $code): bool
    {
        return ((int) ($e->errorInfo[1] ?? $e->getCode()) & 0xFF) === $code;
    }

    private function execute(string $sql, array $values): \PDOStatement
    {
        $statement = $this->connect()->prepare($sql);
        foreach (array_values($values) as $i => $value) {
            $statement->bindValue($i + 1, $value, is_int($value) ? \PDO::PARAM_INT : ($value === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR));
        }
        $statement->execute();

        return $statement;
    }

    // IMMEDIATE: waits for the other writers now, instead of failing at the first write
    private function commit(\PDO $pdo, \Closure $work): void
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $work();
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\PDOException) {
                // Already rolled back by SQLite (disk full...): the first error is the one to show
            }
            throw $e;
        }
    }

    private function connect(): \PDO
    {
        // Opened without checking that the file exists: missing, SQLite refuses. Only the very first use creates it
        return $this->pdo ??= $this->open($this->path) ?? $this->alone(function (): \PDO {
            // Another process may have created it while this one was waiting
            if (($pdo = $this->open($this->path)) !== null) {
                return $pdo;
            }
            if (is_file($this->path)) {
                throw new \RuntimeException(sprintf('"%s" of asx.web.security exists but the user of PHP cannot open it.', $this->path));
            }
            $this->create();

            return $this->open($this->path) ?? throw new \RuntimeException(sprintf('Cannot open "%s" of asx.web.security.', $this->path));
        });
    }

    // null: no file, or not allowed to open it
    private function open(string $path): ?\PDO
    {
        // PHP 8.4 moved these constants
        [$flags, $readWrite] = class_exists(\Pdo\Sqlite::class)
            ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS, \Pdo\Sqlite::OPEN_READWRITE]
            : [\PDO::SQLITE_ATTR_OPEN_FLAGS, \PDO::SQLITE_OPEN_READWRITE];
        try {
            $pdo = new \PDO('sqlite:'.$path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, $flags => $readWrite]);
        } catch (\PDOException $e) {
            if ($this->isError($e, self::CANNOT_OPEN)) {
                return null;
            }
            throw $e;
        }
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA synchronous = NORMAL');

        return $pdo;
    }

    // One process at a time creates or changes the tables, the others wait
    private function alone(\Closure $work): mixed
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create the directory "%s" of asx.web.security.', $directory));
        }
        $locker = new Locker(new FlockHandler($directory));
        $key = 'asx_'.hash('sha256', basename($this->path));
        if (!$locker->lock($key, true)) {
            throw new \RuntimeException(sprintf('Cannot lock the directory "%s" of asx.web.security.', $directory));
        }
        try {
            return $work();
        } finally {
            $locker->unlock($key);
        }
    }

    // Prepared aside, then put in place at once: nobody ever opens a file without its tables
    private function create(): void
    {
        $new = $this->path.'.new';
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            // Left by a process killed at this point
            if (is_file($new.$suffix)) {
                unlink($new.$suffix);
            }
        }
        // Before SQLite writes in it: readable by the user of PHP only, as the files SQLite adds next to it
        touch($new);
        chmod($new, 0600);

        $pdo = $this->open($new);
        $this->useWal($pdo);
        $this->replaceTables($pdo);
        // Closed: SQLite puts everything in the file
        unset($pdo);

        if (!rename($new, $this->path)) {
            throw new \RuntimeException(sprintf('Cannot create "%s" for asx.web.security.', $this->path));
        }
    }

    private function replaceTables(\PDO $pdo): void
    {
        $this->commit($pdo, function () use ($pdo): void {
            // Another process may have done it while this one was waiting
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() === self::VERSION) {
                return;
            }
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'")->fetchAll(\PDO::FETCH_COLUMN);
            if (array_diff($tables, ['asx_owner', 'asx_context', 'asx_used']) !== []) {
                throw new \LogicException(sprintf('"%s" is the database of something else: asx.web.security needs its own file.', $this->path));
            }
            $pdo->exec('DROP TABLE IF EXISTS asx_used; DROP TABLE IF EXISTS asx_context; DROP TABLE IF EXISTS asx_owner;');
            $pdo->exec(self::SCHEMA);
            $pdo->exec('PRAGMA user_version = '.self::VERSION);
        });
    }
}
