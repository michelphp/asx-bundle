<?php

namespace Michel\AsxBundle;

// Actions stored in one SQLite file, by PDO (extension pdo_sqlite). Options: path.
// The file and its tables are created at the first use. One server, local disk only.
final class AsxSqliteHandler implements AsxActionHandler
{
    // Format of the tables: when it changes, they are created again and the open links expire
    private const VERSION = 1;
    // Contexts kept by owner; beyond, the least recently used ones leave
    private const MAX_CONTEXTS = 1000;
    private const TRIMMED = 100;
    // Error code of SQLite: database locked by another process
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
            user TEXT NOT NULL,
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
            throw new \LogicException('The sqlite handler of asx.actions needs the PHP extension pdo_sqlite.');
        }
        if (($unknown = array_diff(array_keys($options), ['path'])) !== []) {
            throw new \InvalidArgumentException(sprintf('Unknown option "%s" for the sqlite handler of asx.actions, expected: path.', implode('", "', $unknown)));
        }
        if (!is_string($options['path'] ?? null) || $options['path'] === '') {
            throw new \InvalidArgumentException('The sqlite handler of asx.actions needs the option "path", the path of its file.');
        }
        $this->path = $options['path'];
    }

    public function save(string $context, string $kind, string $fingerprint, string $user, array $actions, int $expiresAt, ?int $owner = null): void
    {
        $json = json_encode($actions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        $this->transaction($this->connect(), function () use ($context, $kind, $fingerprint, $user, $json, $expiresAt, $owner): void {
            $now = time();
            if ($kind === self::SESSION) {
                // An expired session does not come back with its old contexts
                $this->run('DELETE FROM asx_owner WHERE kind = ? AND fingerprint = ? AND expires_at <= ?', [$kind, $fingerprint, $now]);
                $found = $this->run('SELECT id FROM asx_owner WHERE kind = ? AND fingerprint = ?', [$kind, $fingerprint]);
            } else {
                $found = $this->run('SELECT id FROM asx_owner WHERE id = ? AND kind = ? AND fingerprint = ? AND expires_at > ?', [$owner, $kind, $fingerprint, $now]);
            }

            $id = $found->fetchColumn();
            $found->closeCursor();
            if ($id === false) {
                $this->run('INSERT INTO asx_owner (kind, fingerprint, expires_at) VALUES (?, ?, ?)', [$kind, $fingerprint, $expiresAt]);
                $id = $this->pdo->lastInsertId();
            } else {
                $this->run('UPDATE asx_owner SET expires_at = MAX(expires_at, ?) WHERE id = ?', [$expiresAt, $id]);
            }

            $this->run('INSERT INTO asx_context (id, owner, user, actions, used_at) VALUES (?, ?, ?, ?, ?)', [$context, $id, $user, $json, $now]);
            if ((int) $this->run('SELECT COUNT(*) FROM asx_context WHERE owner = ?', [$id])->fetchColumn() > self::MAX_CONTEXTS) {
                $this->run('DELETE FROM asx_context WHERE rowid IN (SELECT rowid FROM asx_context WHERE owner = ? ORDER BY used_at, rowid LIMIT '.self::TRIMMED.')', [$id]);
            }
        });
    }

    public function find(string $context): ?array
    {
        $row = $this->run('SELECT o.id AS owner, o.kind, o.fingerprint, c.user, c.actions FROM asx_context c JOIN asx_owner o ON o.id = c.owner
            WHERE c.id = ? AND o.expires_at > ?', [$context, time()])->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return ['owner' => (int) $row['owner'], 'actions' => json_decode($row['actions'], true, 512, JSON_THROW_ON_ERROR)] + $row;
    }

    public function touch(string $context, int $expiresAt): void
    {
        $this->transaction($this->connect(), function () use ($context, $expiresAt): void {
            $now = time();
            $this->run('UPDATE asx_context SET used_at = ? WHERE id = ?', [$now, $context]);
            $this->run('UPDATE asx_owner SET expires_at = MAX(expires_at, ?) WHERE id = (SELECT owner FROM asx_context WHERE id = ?) AND expires_at > ?', [$expiresAt, $context, $now]);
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

    private function run(string $sql, array $values = []): \PDOStatement
    {
        $statement = $this->connect()->prepare($sql);
        foreach (array_values($values) as $i => $value) {
            $statement->bindValue($i + 1, $value, is_int($value) ? \PDO::PARAM_INT : ($value === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR));
        }
        $statement->execute();

        return $statement;
    }

    // IMMEDIATE: waits for the other writers now, instead of failing at the first write
    private function transaction(\PDO $pdo, \Closure $work): void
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
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create the directory "%s" of asx.actions.', $directory));
        }
        // Created before SQLite does: readable by the user of PHP only, as the files SQLite adds next to it
        if (!is_file($this->path) && ($file = @fopen($this->path, 'x')) !== false) {
            fclose($file);
            chmod($this->path, 0600);
        }

        $pdo = new \PDO('sqlite:'.$this->path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        if ($this->version($pdo) !== self::VERSION) {
            $this->create($pdo);
        }
        $pdo->exec('PRAGMA synchronous = NORMAL');

        return $this->pdo = $pdo;
    }

    private function create(\PDO $pdo): void
    {
        // Before any change
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'")->fetchAll(\PDO::FETCH_COLUMN);
        if (array_diff($tables, ['asx_owner', 'asx_context', 'asx_used']) !== []) {
            throw new \LogicException(sprintf('"%s" is the database of something else: asx.actions needs its own file.', $this->path));
        }

        // Readers do not wait for the writer. Kept in the file, so asked once.
        // SQLite does not apply busy_timeout here: several processes may create the file at the same time
        for ($deadline = microtime(true) + 5; ; usleep(10_000)) {
            try {
                $pdo->exec('PRAGMA journal_mode = WAL');
                break;
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== self::BUSY || microtime(true) > $deadline) {
                    throw $e;
                }
            }
        }

        $this->transaction($pdo, function () use ($pdo): void {
            // Another process may have created the tables while this one was waiting
            if ($this->version($pdo) === self::VERSION) {
                return;
            }
            $pdo->exec('DROP TABLE IF EXISTS asx_used; DROP TABLE IF EXISTS asx_context; DROP TABLE IF EXISTS asx_owner;');
            $pdo->exec(self::SCHEMA);
            $pdo->exec('PRAGMA user_version = '.self::VERSION);
        });
    }

    private function version(\PDO $pdo): int
    {
        return (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    }
}
