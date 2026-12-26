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

use Milpa\IdempotencyReceipts\IdempotencyConfig;
use Milpa\IdempotencyReceipts\SqliteIdempotencyStore;
use Milpa\IdempotencyReceipts\StoredReceipt;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;

/** Run HTTP reservations and retries through real SQLite handles supplied by the caller. */
final class SharedPdoTest extends HttpCase
{
    private static function scalar(\PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $statement);

        return $statement->fetchColumn();
    }

    /** Cover contention before schema creation and after the first committed transition. */
    #[TestWith([false], 'cold store')]
    #[TestWith([true], 'initialized store')]
    public function testWriterLockReturnsAnEmpty503ThenAllowsSuccessAndReplay(bool $initialized): void
    {
        mkdir($this->folder);
        $owner = new \PDO('sqlite:' . $this->file);
        $pdo = new \PDO('sqlite:' . $this->file, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
        $store = SqliteIdempotencyStore::fromPdo($pdo, $this->clock, busyTimeoutMs: 0);
        $middleware = $this->middleware(store: $store);
        if ($initialized) {
            $store->claim('other', 'other', 10);
        }

        $owner->exec('BEGIN IMMEDIATE');
        try {
            $blocked = $middleware->process($this->request(), $this->handler);
            self::assertSame(503, $blocked->getStatusCode());
            self::assertSame(['1'], $blocked->getHeader('Retry-After'));
            self::assertSame(['no-store'], $blocked->getHeader('Cache-Control'));
            self::assertSame('', (string) $blocked->getBody());
            self::assertSame(0, $this->handler->calls);
            self::assertSame(0, self::scalar($pdo, 'PRAGMA busy_timeout'));
            self::assertSame(\PDO::ERRMODE_SILENT, $pdo->getAttribute(\PDO::ATTR_ERRMODE));
        } finally {
            $owner->exec('ROLLBACK');
        }

        $first = $middleware->process($this->request(), $this->handler);
        self::assertSame(201, $first->getStatusCode());
        self::assertFalse($first->hasHeader('Retry-After'));
        $replay = $middleware->process($this->request(), $this->handler);
        self::assertSame(201, $replay->getStatusCode());
        self::assertSame('true', $replay->getHeaderLine('Idempotency-Replayed'));
        self::assertSame('1', (string) $replay->getBody());
        self::assertSame(1, $this->handler->calls);
        self::assertSame(\PDO::ERRMODE_SILENT, $pdo->getAttribute(\PDO::ATTR_ERRMODE));
        self::assertSame(1, self::scalar($owner, 'SELECT COUNT(receipt) FROM idempotency_receipts'));
    }

    /** The handler runs outside the store transaction, so a second writer can block its final transition. */
    #[TestWith([201], 'completion')]
    #[TestWith([500], 'release')]
    public function testLockAfterTheHandlerCannotLeakItsResponse(int $status): void
    {
        mkdir($this->folder);
        $owner = new \PDO('sqlite:' . $this->file);
        $pdo = new \PDO('sqlite:' . $this->file);
        $store = SqliteIdempotencyStore::fromPdo($pdo, busyTimeoutMs: 0);
        $middleware = $this->middleware(new IdempotencyConfig(['/action'], busyRetryAfterSeconds: 6), $store);
        $handler = new Handler(static function () use ($owner, $status): Response {
            $owner->exec('BEGIN IMMEDIATE');

            return new Response($status, [], 'private data');
        });

        try {
            $response = $middleware->process($this->request(), $handler);
            self::assertSame(1, $handler->calls);
            self::assertSame(503, $response->getStatusCode());
            self::assertSame(['6'], $response->getHeader('Retry-After'));
            self::assertSame(['no-store'], $response->getHeader('Cache-Control'));
            self::assertSame('', (string) $response->getBody());
        } finally {
            $owner->exec('ROLLBACK');
        }
        self::assertSame(0, self::scalar($pdo, 'SELECT COUNT(receipt) FROM idempotency_receipts'));
    }

    /** The configured timeout and fetch settings belong to the caller. */
    public function testSharedSettingsAndClockSurviveEachTransition(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('PRAGMA busy_timeout = 37');
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        $pdo->setAttribute(\PDO::ATTR_CASE, \PDO::CASE_UPPER);
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        $pdo->exec('CREATE TEMP TABLE "select" (unrelated INTEGER)');
        $store = SqliteIdempotencyStore::fromPdo($pdo, $this->clock, 'select');
        $claim = $store->claim('k', 'f', 10);
        $token = $claim->claimToken ?? throw new \LogicException();
        $this->clock->instant += 3;
        self::assertSame(7, $store->claim('k', 'f', 10)->retryAfter);
        $receipt = new StoredReceipt(201, [], 'saved');
        self::assertTrue($store->complete('k', $token, $receipt, 60));
        $other = SqliteIdempotencyStore::fromPdo($pdo, $this->clock, 'select');
        self::assertEquals($receipt, $other->claim('k', 'f', 10)->receipt);
        self::assertSame('1', self::scalar($pdo, 'SELECT COUNT(*) FROM main."select"'));
        self::assertSame('0', self::scalar($pdo, 'SELECT COUNT(*) FROM temp."select"'));
        self::assertSame('37', self::scalar($pdo, 'PRAGMA busy_timeout'));
        self::assertSame(\PDO::FETCH_OBJ, $pdo->getAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE));
        self::assertSame(\PDO::CASE_UPPER, $pdo->getAttribute(\PDO::ATTR_CASE));
        self::assertTrue((bool) $pdo->getAttribute(\PDO::ATTR_STRINGIFY_FETCHES));
    }

    /** A failed BEGIN must never commit or roll back work owned by the caller. */
    #[TestWith([false], 'PDO transaction')]
    #[TestWith([true], 'manual reservation')]
    public function testCallerRetainsTransactionOwnership(bool $manual): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $store = SqliteIdempotencyStore::fromPdo($pdo);
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $manual ? $pdo->exec('BEGIN IMMEDIATE') : $pdo->beginTransaction();
        $pdo->exec('INSERT INTO orders DEFAULT VALUES');

        $response = $this->middleware(store: $store)->process($this->request(), $this->handler);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame(0, $this->handler->calls);
        self::assertSame(1, self::scalar($pdo, 'SELECT COUNT(*) FROM orders'));
        self::assertSame(0, self::scalar($pdo, "SELECT COUNT(*) FROM sqlite_master WHERE name = 'idempotency_receipts'"));
        $manual ? $pdo->exec('ROLLBACK') : $pdo->rollBack();
        self::assertSame(0, self::scalar($pdo, 'SELECT COUNT(*) FROM orders'));
        self::assertNotNull($store->claim('k', 'f', 10)->claimToken);
    }

    public function testNullTimeoutPreservesTheFileStoreDefault(): void
    {
        $store = new SqliteIdempotencyStore(path: $this->file, busyTimeoutMs: null);
        $store->claim('k', 'f', 10);
        $pdo = (new \ReflectionProperty($store, 'pdo'))->getValue($store);
        self::assertInstanceOf(\PDO::class, $pdo);
        self::assertSame(1000, self::scalar($pdo, 'PRAGMA busy_timeout'));
    }

    public function testNonSqliteDriverIsRejectedBeforeUse(): void
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')->willReturn('pgsql');
        $this->expectException(\InvalidArgumentException::class);
        SqliteIdempotencyStore::fromPdo($pdo);
    }
}
