<?php

/**
 * This file is part of milpa/idempotency-receipts.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/idempotency-receipts
 */

declare(strict_types=1);

namespace Milpa\IdempotencyReceipts;

use Psr\Clock\ClockInterface;

/**
 * SQLite receipts in a private local file or on a caller-supplied SQLite handle.
 * The first state transition opens the file and creates the schema if needed.
 */
final class SqliteIdempotencyStore extends ReceiptStore
{
    private ?\PDO $pdo = null;

    private bool $initialized = false;

    private readonly string|\PDO $database;

    private readonly ?int $busyTimeoutMs;

    /** Supply an absolute file name or an existing SQLite handle and a simple table name. */
    public function __construct(
        string|\PDO $path,
        ?ClockInterface $clock = null,
        private readonly string $table = 'idempotency_receipts',
        ?int $busyTimeoutMs = null,
    ) {
        parent::__construct($clock);
        if ($path instanceof \PDO) {
            if ($path->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                throw new \InvalidArgumentException('The receipt store requires a SQLite handle.');
            }
        } elseif (!str_starts_with($path, '/') || trim($path) !== $path || preg_match('~[\x00-\x1f\x7f]|//|/\.{1,2}(?:/|$)|/$~D', $path)) {
            throw new \InvalidArgumentException('An absolute SQLite file path is required.');
        }
        if (!preg_match('/\A(?!sqlite_)[a-z_][a-z0-9_]{0,62}\z/i', $table)) {
            throw new \InvalidArgumentException('Invalid SQLite table name.');
        }
        if ($busyTimeoutMs !== null && ($busyTimeoutMs < 0 || $busyTimeoutMs > 2147483647)) {
            throw new \InvalidArgumentException('Invalid SQLite busy timeout.');
        }

        $this->database = $path;
        $this->busyTimeoutMs = $busyTimeoutMs ?? (\is_string($path) ? 1000 : null);
    }

    /** Share a SQLite connection. A null timeout keeps its existing busy handler unchanged. */
    public static function fromPdo(
        \PDO $pdo,
        ?ClockInterface $clock = null,
        string $table = 'idempotency_receipts',
        ?int $busyTimeoutMs = null,
    ): self {
        return new self($pdo, $clock, $table, $busyTimeoutMs);
    }

    /** Open once per instance. A competing process may create the same directory first. */
    private function connection(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        if ($this->database instanceof \PDO) {
            return $this->pdo = $this->database;
        }

        $parent = \dirname($this->database);
        if (!is_dir($parent) && !@mkdir($parent, 0o700, true) && !is_dir($parent)) {
            throw new \RuntimeException('Cannot create the receipt directory.');
        }

        return $this->pdo = new \PDO('sqlite:' . $this->database, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /** Create the schema only after acquiring our own writer reservation. */
    private function createSchema(\PDO $db): void
    {
        $db->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS main."{$this->table}" (
                id TEXT PRIMARY KEY NOT NULL,
                fingerprint TEXT NOT NULL,
                expires_at INTEGER NOT NULL CHECK (typeof(expires_at) = 'integer'),
                token TEXT,
                receipt TEXT,
                CHECK ((token IS NULL) <> (receipt IS NULL))
            ) WITHOUT ROWID
            SQL);
        $db->exec("CREATE INDEX IF NOT EXISTS main.\"{$this->table}_expiry\" ON \"{$this->table}\"(expires_at)");
    }

    /** {@inheritDoc} */
    protected function atomic(\Closure $operation): mixed
    {
        $db = $this->connection();
        $mode = $db->getAttribute(\PDO::ATTR_ERRMODE);
        if ($mode !== \PDO::ERRMODE_EXCEPTION) {
            $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        }

        try {
            return $this->transition($db, $operation);
        } finally {
            if ($mode !== \PDO::ERRMODE_EXCEPTION) {
                $db->setAttribute(\PDO::ATTR_ERRMODE, $mode);
            }
        }
    }

    /**
     * BEGIN stays outside the rollback guard. An existing caller transaction must stay
     * untouched even when PDO does not report a manually opened BEGIN IMMEDIATE.
     *
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    private function transition(\PDO $db, \Closure $operation): mixed
    {
        if (!$this->initialized && $this->busyTimeoutMs !== null) {
            $db->exec('PRAGMA busy_timeout = ' . $this->busyTimeoutMs);
        }
        $db->exec('BEGIN IMMEDIATE');
        try {
            if (!$this->initialized) {
                $this->createSchema($db);
            }
            $result = $operation();
            $db->exec('COMMIT');
            $this->initialized = true;

            return $result;
        } catch (\Throwable $failure) {
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException) {
                // A trigger may have already rolled back the transaction and schema.
                $this->pdo = null;
                $this->initialized = false;
            }

            throw $failure;
        }
    }

    /** {@inheritDoc} */
    protected function lookup(string $key, int $now): ?ReceiptEntry
    {
        $db = $this->connection();
        $db->prepare("DELETE FROM main.\"{$this->table}\" WHERE expires_at <= ?")->execute([$now]);
        $select = $db->prepare("SELECT fingerprint, expires_at, token, receipt FROM main.\"{$this->table}\" WHERE id = ?");
        $select->execute([$key]);
        $row = $select->fetch(\PDO::FETCH_NUM);
        if ($row === false) {
            return null;
        }

        return new ReceiptEntry(
            $row[0],
            (int) $row[1],
            $row[2],
            $row[3] === null ? null : ReceiptCodec::decode($row[3]),
        );
    }

    /** {@inheritDoc} */
    protected function save(string $key, ?ReceiptEntry $entry): void
    {
        $db = $this->connection();
        if ($entry === null) {
            $delete = $db->prepare("DELETE FROM main.\"{$this->table}\" WHERE id = ?");
            $delete->execute([$key]);
            self::checkWrite($delete);

            return;
        }
        $statement = $db->prepare(<<<SQL
            INSERT INTO main."{$this->table}" (id, fingerprint, expires_at, token, receipt)
            VALUES (?, ?, ?, ?, ?)
            ON CONFLICT(id) DO UPDATE SET fingerprint = excluded.fingerprint,
                expires_at = excluded.expires_at, token = excluded.token, receipt = excluded.receipt
            SQL);
        $statement->execute([
            $key,
            $entry->fingerprint,
            $entry->expiresAt,
            $entry->token,
            $entry->receipt === null ? null : ReceiptCodec::encode($entry->receipt),
        ]);
        self::checkWrite($statement);
    }

    /** Fail closed if a trigger silently cancels the write. */
    private static function checkWrite(\PDOStatement $statement): void
    {
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Receipt write did not take effect.');
        }
    }
}
