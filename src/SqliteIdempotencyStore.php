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
 * Cross-process receipts in a private local SQLite file. Construction performs no I/O.
 */
final class SqliteIdempotencyStore extends ReceiptStore
{
    private ?\PDO $pdo = null;

    /** Use an absolute file name under a trusted directory and an unqualified identifier. */
    public function __construct(
        private readonly string $path,
        ?ClockInterface $clock = null,
        private readonly string $table = 'idempotency_receipts',
        private readonly int $busyTimeoutMs = 1000,
    ) {
        parent::__construct($clock);
        if (!str_starts_with($path, '/') || trim($path) !== $path || preg_match('~[\x00-\x1f\x7f]|//|/\.{1,2}(?:/|$)|/$~D', $path)) {
            throw new \InvalidArgumentException('An absolute SQLite file path is required.');
        }
        if (!preg_match('/\A(?!sqlite_)[a-z_][a-z0-9_]{0,62}\z/i', $table)) {
            throw new \InvalidArgumentException('Invalid SQLite table name.');
        }
        if ($busyTimeoutMs < 0 || $busyTimeoutMs > 2147483647) {
            throw new \InvalidArgumentException('Invalid SQLite busy timeout.');
        }
    }

    /** Open once per instance. A competing process may create the same directory first. */
    private function connection(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $parent = \dirname($this->path);
        if (!is_dir($parent) && !@mkdir($parent, 0o700, true) && !is_dir($parent)) {
            throw new \RuntimeException('Cannot create the receipt directory.');
        }

        $db = new \PDO('sqlite:' . $this->path, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = ' . $this->busyTimeoutMs);
        $db->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS "{$this->table}" (
                id TEXT PRIMARY KEY NOT NULL,
                fingerprint TEXT NOT NULL,
                expires_at INTEGER NOT NULL CHECK (typeof(expires_at) = 'integer'),
                token TEXT,
                receipt TEXT,
                CHECK ((token IS NULL) <> (receipt IS NULL))
            ) WITHOUT ROWID
            SQL);
        $db->exec("CREATE INDEX IF NOT EXISTS \"{$this->table}_expiry\" ON \"{$this->table}\"(expires_at)");

        return $this->pdo = $db;
    }

    /** {@inheritDoc} */
    protected function atomic(\Closure $operation): mixed
    {
        $db = $this->connection();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation();
            $db->exec('COMMIT');

            return $result;
        } catch (\Throwable $failure) {
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException) {
                // A trigger may have already rolled back the transaction. Discard an uncertain handle.
                $this->pdo = null;
            }

            throw $failure;
        }
    }

    /** {@inheritDoc} */
    protected function lookup(string $key, int $now): ?ReceiptEntry
    {
        $db = $this->connection();
        $db->prepare("DELETE FROM \"{$this->table}\" WHERE expires_at <= ?")->execute([$now]);
        $select = $db->prepare("SELECT fingerprint, expires_at, token, receipt FROM \"{$this->table}\" WHERE id = ?");
        $select->execute([$key]);
        $row = $select->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return new ReceiptEntry(
            $row['fingerprint'],
            $row['expires_at'],
            $row['token'],
            $row['receipt'] === null ? null : ReceiptCodec::decode($row['receipt']),
        );
    }

    /** {@inheritDoc} */
    protected function save(string $key, ?ReceiptEntry $entry): void
    {
        $db = $this->connection();
        if ($entry === null) {
            $delete = $db->prepare("DELETE FROM \"{$this->table}\" WHERE id = ?");
            $delete->execute([$key]);
            self::checkWrite($delete);

            return;
        }
        $statement = $db->prepare(<<<SQL
            INSERT INTO "{$this->table}" (id, fingerprint, expires_at, token, receipt)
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
