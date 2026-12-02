<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Security;

use Exception;
use RuntimeException;
use SQLite3;
use SQLite3Result;
use SQLite3Stmt;

/**
 * The module's own SQLite database: tokens, rate-limit counters, audit trail.
 *
 * It is a separate file, so API bookkeeping never competes with click writes,
 * and it lives in the tracker's runtime-state directory (tmp/), which is not
 * served over HTTP and is skipped by backups, restores and updates. Restoring
 * an old backup therefore can never bring a revoked token back to life.
 */
final class Storage
{
    public const FILE_NAME = 'mgmtapi.db';
    private const SCHEMA_VERSION = 1;

    private ?SQLite3 $connection = null;

    public function __construct(private readonly string $path)
    {
    }

    public static function pathFor(string $trackerRoot): string
    {
        return rtrim($trackerRoot, '/\\') . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . self::FILE_NAME;
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Creates the database file and schema. Called from the CLI only. */
    public function initialize(): void
    {
        $this->open(true);
    }

    /**
     * @param array<string, int|string|null> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        $result = $this->run($sql, $params);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();
        return $rows;
    }

    /**
     * @param array<string, int|string|null> $params
     * @return int number of changed rows
     */
    public function execute(string $sql, array $params = []): int
    {
        $this->run($sql, $params)->finalize();
        return $this->open()->changes();
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $db = $this->open();
        try {
            $db->exec('BEGIN IMMEDIATE');
        } catch (Exception $exception) {
            throw new RuntimeException('Management API storage is busy: ' . $exception->getMessage(), 0, $exception);
        }
        try {
            $result = $callback();
            $db->exec('COMMIT');
            return $result;
        } catch (\Throwable $exception) {
            try {
                $db->exec('ROLLBACK');
            } catch (Exception) {
                // Nothing left to roll back; the original failure is what matters.
            }
            throw $exception;
        }
    }

    /** @param array<string, int|string|null> $params */
    private function run(string $sql, array $params): SQLite3Result
    {
        $db = $this->open();
        try {
            $statement = $db->prepare($sql);
            if (!$statement instanceof SQLite3Stmt) {
                throw new RuntimeException($db->lastErrorMsg());
            }
            foreach ($params as $name => $value) {
                $type = match (true) {
                    $value === null => SQLITE3_NULL,
                    is_int($value) => SQLITE3_INTEGER,
                    default => SQLITE3_TEXT,
                };
                $statement->bindValue(':' . ltrim($name, ':'), $value, $type);
            }
            $result = $statement->execute();
            if (!$result instanceof SQLite3Result) {
                throw new RuntimeException($db->lastErrorMsg());
            }
            return $result;
        } catch (Exception $exception) {
            throw new RuntimeException('Management API storage query failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    private function open(bool $create = false): SQLite3
    {
        if ($this->connection !== null) {
            return $this->connection;
        }
        if (!$create && !$this->exists()) {
            throw new RuntimeException('Management API storage has not been initialised');
        }

        $isNew = !$this->exists();
        if ($isNew && !is_dir(dirname($this->path)) && !mkdir(dirname($this->path), 0775, true) && !is_dir(dirname($this->path))) {
            throw new RuntimeException('Management API storage directory could not be created');
        }
        $db = new SQLite3($this->path, $create ? SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE : SQLITE3_OPEN_READWRITE);
        $db->enableExceptions(true);
        $db->busyTimeout(3000);
        $db->exec('PRAGMA foreign_keys = ON');
        $this->connection = $db;

        if ($isNew) {
            @chmod($this->path, 0660);
            $this->matchTrackerOwnership();
        }
        $this->migrate($db);
        return $db;
    }

    private function migrate(SQLite3 $db): void
    {
        $version = (int)$db->querySingle('PRAGMA user_version');
        if ($version >= self::SCHEMA_VERSION) {
            return;
        }
        $db->exec('BEGIN IMMEDIATE');
        $db->exec(
            'CREATE TABLE IF NOT EXISTS tokens (
                id TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                secret_hash TEXT NOT NULL,
                scopes TEXT NOT NULL,
                allowed_ips TEXT NOT NULL DEFAULT \'[]\',
                created_at INTEGER NOT NULL,
                expires_at INTEGER,
                last_used_at INTEGER,
                last_used_ip TEXT,
                revoked_at INTEGER
            )'
        );
        $db->exec(
            'CREATE TABLE IF NOT EXISTS rate_limits (
                bucket TEXT PRIMARY KEY,
                window_start INTEGER NOT NULL,
                hits INTEGER NOT NULL
            )'
        );
        $db->exec(
            'CREATE TABLE IF NOT EXISTS audit (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                time INTEGER NOT NULL,
                request_id TEXT NOT NULL,
                token_id TEXT,
                ip TEXT NOT NULL,
                method TEXT NOT NULL,
                path TEXT NOT NULL,
                status INTEGER NOT NULL,
                detail TEXT
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS audit_time ON audit (time)');
        $db->exec(
            'CREATE TABLE IF NOT EXISTS cleanup_previews (
                token_id TEXT PRIMARY KEY,
                preview_hash TEXT NOT NULL,
                selection_digest TEXT NOT NULL,
                expires_at INTEGER NOT NULL
            )'
        );
        $db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
        $db->exec('COMMIT');
    }

    /**
     * When the CLI runs as root the new file would be unwritable for the web
     * server, so hand it to whoever owns the tracker database.
     */
    private function matchTrackerOwnership(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $databases = glob(dirname($this->path, 2) . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR . '*.db') ?: [];
        $reference = $databases[0] ?? dirname($this->path);
        $owner = @fileowner($reference);
        $group = @filegroup($reference);
        if ($owner !== false && $owner !== 0) {
            @chown($this->path, $owner);
        }
        if ($group !== false && $group !== 0) {
            @chgrp($this->path, $group);
        }
    }
}
