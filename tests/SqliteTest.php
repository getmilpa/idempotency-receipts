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

namespace Milpa\IdempotencyReceipts\Tests;

use Milpa\IdempotencyReceipts\ReceiptCodec;
use Milpa\IdempotencyReceipts\ReceiptEntry;
use Milpa\IdempotencyReceipts\SqliteIdempotencyStore;
use Milpa\IdempotencyReceipts\StoredReceipt;
use PHPUnit\Framework\Attributes\TestWith;

/** Observe real writer exclusion, transaction recovery and durable state. */
final class SqliteTest extends TempCase
{
    private function open(): \PDO
    {
        $pdo = new \PDO('sqlite:' . $this->file);
        $pdo->exec('PRAGMA busy_timeout = 0');

        return $pdo;
    }

    /** Both the directory and the PDO handle are lazy. */
    public function testLazyAndPersistent(): void
    {
        $clock = new ManualClock();
        $first = new SqliteIdempotencyStore($this->file, $clock, 'select');
        $pdo = new \ReflectionProperty($first, 'pdo');
        self::assertNull($pdo->getValue($first));
        self::assertDirectoryDoesNotExist($this->folder);
        $token = $first->claim('k', 'f', 5)->claimToken ?? throw new \LogicException();
        self::assertInstanceOf(\PDO::class, $pdo->getValue($first));
        self::assertFileExists($this->file);
        $second = new SqliteIdempotencyStore($this->file, $clock, 'select');
        self::assertSame(5, $second->claim('k', 'f', 10)->retryAfter);
        $other = new SqliteIdempotencyStore($this->file, $clock, 'other');
        self::assertNotNull($other->claim('k', 'f', 5)->claimToken);
        $result = new StoredReceipt(200, [], "\0\xff");
        self::assertTrue($second->complete('k', $token, $result, 60));
        unset($first, $second);
        $reopened = new SqliteIdempotencyStore($this->file, $clock, 'select');
        self::assertEquals($result, $reopened->claim('k', 'f', 4)->receipt);
    }

    /** A second connection probes the writer lock at the first clock read, before any DML. */
    public function testWriterReservedBeforeRead(): void
    {
        $clock = new ManualClock();
        $store = new SqliteIdempotencyStore($this->file, $clock, busyTimeoutMs: 17);
        $store->claim('other', 'f', 4);
        $contender = $this->open();
        $observations = [];
        $clock->observe = static function () use ($contender, &$observations): void {
            try {
                $contender->exec('BEGIN IMMEDIATE');
                $contender->exec('ROLLBACK');
                $observations[] = 0;
            } catch (\PDOException $e) {
                $observations[] = $e->errorInfo[1] ?? -1;
            }
        };
        $token = $store->claim('key', 'f', 4)->claimToken ?? throw new \LogicException();
        $store->release('key', $token);
        self::assertSame([5, 5], $observations);
        $handle = (new \ReflectionProperty($store, 'pdo'))->getValue($store);
        self::assertSame(17, $handle->query('PRAGMA busy_timeout')->fetchColumn());
        $contender->exec('BEGIN IMMEDIATE');
        $contender->exec('ROLLBACK');
    }

    /** A busy database never grants a speculative claim. */
    public function testBusyThenRetry(): void
    {
        $store = new SqliteIdempotencyStore($this->file, busyTimeoutMs: 0);
        $store->claim('a', 'input', 20);
        $other = $this->open();
        $other->exec('BEGIN IMMEDIATE');
        try {
            $store->claim('b', 'input', 20);
            self::fail('Unexpected writer.');
        } catch (\PDOException $e) {
            self::assertSame(5, $e->errorInfo[1] ?? null);
        } finally {
            $other->exec('ROLLBACK');
        }
        self::assertNotNull($store->claim('b', 'input', 20)->claimToken);
    }

    /** Even a trigger that aborts the entire transaction leaves the previous state readable. */
    #[TestWith(["ROLLBACK, 'cancelled'", \PDOException::class])]
    #[TestWith(['IGNORE', \RuntimeException::class])]
    public function testFailedWriteRollsBack(string $action, string $error): void
    {
        $store = new SqliteIdempotencyStore($this->file);
        $token = $store->claim('k', 'input', 60)->claimToken ?? throw new \LogicException();
        $other = $this->open();
        $other->exec("CREATE TRIGGER cancel BEFORE UPDATE ON idempotency_receipts BEGIN SELECT RAISE($action); END");
        try {
            $store->complete('k', $token, new StoredReceipt(200, [], 'done'), 5);
            self::fail('Failure was reported as a success.');
        } catch (\RuntimeException $e) {
            self::assertSame($error, $e::class);
        }
        $other->exec('DROP TRIGGER cancel');
        self::assertTrue($store->release('k', $token));
    }

    /** Unusable parents fail without leaving a receipt. */
    public function testCannotCreateDirectory(): void
    {
        mkdir($this->folder);
        touch($this->file);
        $store = new SqliteIdempotencyStore($this->file . '/sub/data');
        $this->expectException(\RuntimeException::class);
        $store->claim('key', 'hash', 5);
    }

    /** Reject relative names, DSNs, traversal, unsafe identifiers and invalid timeouts. */
    #[TestWith([''])]
    #[TestWith([':memory:'])]
    #[TestWith(['file:test'])]
    #[TestWith(['relative/db'])]
    #[TestWith(['/../outside'])]
    #[TestWith(['/tmp/./a'])]
    #[TestWith(['/tmp/../a'])]
    #[TestWith(['/tmp/'])]
    #[TestWith(["/tmp/a\0x"])]
    #[TestWith(['//tmp/x'])]
    #[TestWith(['/x', 'sqlite_tables'])]
    #[TestWith(['/x', 'a b'])]
    #[TestWith(['/x', 'a"b'])]
    #[TestWith(['/x', 't', -1])]
    #[TestWith(['/x', 't', 2147483648])]
    public function testInvalidOptions(string $path, string $table = 't', int $timeout = 0): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SqliteIdempotencyStore($path, table: $table, busyTimeoutMs: $timeout);
    }

    /** An invalid row cannot masquerade as either live or complete. */
    public function testInvalidRecordState(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        new ReceiptEntry('hash', 42, null, null);
    }

    /** Storage formats must be exact even for binary response data. */
    #[TestWith(['{}'])]
    #[TestWith(['[200,"x","","","1.1"]'])]
    #[TestWith(['[200,{"ETag":"bad"},"","","1.1"]'])]
    #[TestWith(['[200,[],"%%%","","1.1"]'])]
    #[TestWith(['[200,[],"YQ","","1.1"]'])]
    public function testInvalidPayload(string $raw): void
    {
        $this->expectException(\UnexpectedValueException::class);
        ReceiptCodec::decode($raw);
    }
}
