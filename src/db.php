<?php
declare(strict_types=1);

const MIGRATIONS = [
    1 => <<<'SQL'
        CREATE TABLE capsules (
          id                  TEXT PRIMARY KEY,
          sender_email        TEXT NOT NULL,
          recipient_email     TEXT NOT NULL,
          body_encrypted      BLOB NOT NULL,
          key_id              TEXT NOT NULL,
          deliver_on          TEXT NOT NULL,
          status              TEXT NOT NULL CHECK (status IN
                              ('pending','sealed','sending','sent','failed')),
          attempts            INTEGER NOT NULL DEFAULT 0,
          next_attempt_at     TEXT,
          sending_since       TEXT,
          last_reminded_at    TEXT,
          created_at          TEXT NOT NULL,
          sealed_at           TEXT,
          sent_at             TEXT,
          failed_at           TEXT,
          failure_notified_at TEXT
        );
        CREATE INDEX capsules_due ON capsules (status, deliver_on);
        CREATE INDEX capsules_sender ON capsules (sender_email);

        CREATE TABLE sessions (
          token_hash    TEXT PRIMARY KEY,
          email         TEXT NOT NULL,
          last_seen_at  TEXT NOT NULL,
          created_at    TEXT NOT NULL
        );
        CREATE INDEX sessions_email ON sessions (email);

        CREATE TABLE codes (
          id            TEXT PRIMARY KEY,
          email         TEXT NOT NULL,
          code_hash     TEXT NOT NULL,
          purpose       TEXT NOT NULL CHECK (purpose IN
                        ('seal','login','change_approve','change_verify')),
          capsule_id    TEXT REFERENCES capsules(id) ON DELETE CASCADE,
          session_hash  TEXT REFERENCES sessions(token_hash) ON DELETE CASCADE,
          new_email     TEXT,
          attempts      INTEGER NOT NULL DEFAULT 0,
          expires_at    TEXT NOT NULL,
          used_at       TEXT,
          created_at    TEXT NOT NULL
        );
        CREATE INDEX codes_email ON codes (email, purpose);
        CREATE INDEX codes_capsule ON codes (capsule_id);
        CREATE INDEX codes_session ON codes (session_hash);

        CREATE TABLE rate_events (
          key_hash    TEXT NOT NULL,
          action      TEXT NOT NULL,
          created_at  TEXT NOT NULL
        );
        CREATE INDEX rate_events_key ON rate_events (key_hash, action, created_at);
        CREATE INDEX rate_events_age ON rate_events (created_at);

        CREATE TABLE recipient_blocks (
          email_hash  TEXT PRIMARY KEY,
          created_at  TEXT NOT NULL
        );

        CREATE TABLE block_tokens (
          token_hash  TEXT PRIMARY KEY,
          email_hash  TEXT NOT NULL,
          created_at  TEXT NOT NULL
        );
        SQL,
];

function open_db(string $path, int $flags = Pdo\Sqlite::OPEN_READWRITE): PDO
{
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        Pdo\Sqlite::ATTR_OPEN_FLAGS => $flags,
    ]);
    $db->exec('PRAGMA busy_timeout = 10000');
    $db->exec('PRAGMA foreign_keys = ON');
    if ($flags !== Pdo\Sqlite::OPEN_READONLY) {
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA synchronous = FULL');
        // Cancelled letters are overwritten, not just unlinked from the file.
        $db->exec('PRAGMA secure_delete = ON');
    }
    return $db;
}

function run(PDO $db, string $sql, array $params = []): int
{
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->rowCount();
}

/** @return list<array<string,mixed>> */
function rows(PDO $db, string $sql, array $params = []): array
{
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

function row(PDO $db, string $sql, array $params = []): ?array
{
    return rows($db, $sql, $params)[0] ?? null;
}

function tx(PDO $db, callable $work): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        try {
            $db->exec('ROLLBACK');
        } catch (PDOException) {
            // SQLite may already have rolled back; keep the original error.
        }
        throw $e;
    }
}

/** Returns false without running $work when $wait is false and the lock is taken. */
function with_lock(Config $config, string $name, bool $wait, callable $work): bool
{
    $file = fopen("{$config->dataDir}/$name.lock", 'c');
    if (!flock($file, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
        fclose($file);
        return false;
    }
    try {
        $work();
        return true;
    } finally {
        flock($file, LOCK_UN);
        fclose($file);
    }
}

function schema_version(PDO $db): int
{
    if (row($db, "SELECT 1 AS found FROM sqlite_master WHERE type = 'table' AND name = 'meta'") === null) {
        return 0;
    }
    return (int) (row($db, "SELECT value FROM meta WHERE key = 'schema_version'")['value'] ?? 0);
}

function migrate(Config $config, array $migrations = MIGRATIONS): void
{
    with_lock($config, 'migrate', true, static function () use ($config, $migrations): void {
        $db = open_db($config->dbPath(), Pdo\Sqlite::OPEN_READWRITE | Pdo\Sqlite::OPEN_CREATE);
        $current = schema_version($db);
        $target = max(array_keys($migrations));
        // Compare keys first: a wrong key must not lead to any change.
        if ($current > 0) {
            verify_keys($config, $db);
        }
        if ($current > 0 && $current < $target) {
            backup_database($config, $db);
        }
        foreach ($migrations as $version => $sql) {
            if ($version <= $current) {
                continue;
            }
            tx($db, static function () use ($db, $sql, $version): void {
                $db->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
                $db->exec($sql);
                set_meta($db, 'schema_version', (string) $version);
            });
        }
        register_keys($config, $db);
    });
}

function set_meta(PDO $db, string $key, string $value): void
{
    run($db, 'INSERT INTO meta (key, value) VALUES (?, ?)
              ON CONFLICT (key) DO UPDATE SET value = excluded.value', [$key, $value]);
}

function is_healthy(PDO $db): bool
{
    // ">=": during a rolling update the old container sees the newer schema.
    if (schema_version($db) < max(array_keys(MIGRATIONS))) {
        return false;
    }
    set_meta($db, 'health', gmdate('c'));
    return true;
}

/** Safe when two processes create the same directory at once. */
function ensure_dir(string $dir): void
{
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException("Klasör oluşturulamadı: $dir");
    }
}

/** Consistent copy of a live database; never copy app.sqlite directly. */
function backup_database(Config $config, PDO $db): string
{
    $dir = $config->dataDir . '/backups';
    ensure_dir($dir);
    $target = $dir . '/app-' . gmdate('Ymd-His') . '.sqlite';
    with_lock($config, 'backup', true, static function () use ($config, $db, $dir, $target): void {
        $temp = $dir . '/backup.tmp';
        if (is_file($temp)) {
            unlink($temp);
        }
        $db->exec('VACUUM INTO ' . $db->quote($temp));
        $copy = open_db($temp, Pdo\Sqlite::OPEN_READONLY);
        $check = row($copy, 'PRAGMA integrity_check')['integrity_check'] ?? '';
        $copy = null;
        if ($check !== 'ok') {
            throw new RuntimeException('Yedek bütünlük denetiminden geçmedi.');
        }
        rename($temp, $target);
        $all = glob($dir . '/app-*.sqlite');
        sort($all);
        foreach (array_slice($all, 0, -$config->backupKeep) as $old) {
            unlink($old);
        }
    });
    return $target;
}

/** Opens a backup read-only and decrypts every letter. Returns how many were readable. */
function check_backup(Config $config, string $file): int
{
    $db = open_db($file, Pdo\Sqlite::OPEN_READONLY);
    if ((row($db, 'PRAGMA integrity_check')['integrity_check'] ?? '') !== 'ok') {
        throw new RuntimeException('Yedek bütünlük denetiminden geçmedi.');
    }
    verify_keys($config, $db);
    $count = 0;
    foreach (rows($db, 'SELECT id FROM capsules') as ['id' => $id]) {
        decrypt_body($config, row($db, 'SELECT * FROM capsules WHERE id = ?', [$id]));
        $count++;
    }
    return $count;
}
