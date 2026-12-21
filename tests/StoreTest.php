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

use Milpa\IdempotencyReceipts\ClaimOutcome;
use Milpa\IdempotencyReceipts\IdempotencyStoreInterface;
use Milpa\IdempotencyReceipts\InMemoryIdempotencyStore;
use Milpa\IdempotencyReceipts\SqliteIdempotencyStore;
use Milpa\IdempotencyReceipts\StoredReceipt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** Execute the same public state transitions at the same timestamps on both backends. */
final class StoreTest extends TempCase
{
    private ManualClock $clock;
    private StoredReceipt $receipt;

    /** {@inheritDoc} */
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new ManualClock();
        $this->receipt = new StoredReceipt(201, ['X-Tag' => ['a', "b\xef"]], "raw\0\xff", 'Done', '2');
    }

    /**
     * Run each test independently of previous state.
     *
     * @return iterable<string, array{bool}>
     */
    public static function backends(): iterable
    {
        yield 'memory' => [false];
        yield 'sqlite' => [true];
    }

    private function store(bool $sqlite): IdempotencyStoreInterface
    {
        return $sqlite ? new SqliteIdempotencyStore($this->file, $this->clock) : new InMemoryIdempotencyStore($this->clock);
    }

    private function acquire(IdempotencyStoreInterface $store, string $input = 'a'): string
    {
        $outcome = $store->claim('key', $input, 10);
        self::assertFalse($outcome->isConflict());
        self::assertNull($outcome->receipt);
        self::assertNull($outcome->retryAfter);

        return $outcome->claimToken ?? throw new \LogicException('Expected a lease.');
    }

    /** The clock starts the receipt TTL at completion, independently of the earlier claim. */
    #[DataProvider('backends')]
    public function testLeaseAndReceiptBoundaries(bool $sqlite): void
    {
        $store = $this->store($sqlite);
        $token = $this->acquire($store);
        $this->clock->instant = 109;
        self::assertTrue($store->claim('key', 'changed', 10)->isConflict());
        $pending = $store->claim('key', 'a', 20);
        self::assertSame(1, $pending->retryAfter);
        self::assertNull($pending->claimToken);
        self::assertTrue($store->complete('key', $token, $this->receipt, 30));
        $this->clock->instant = 138;
        self::assertEquals($this->receipt, $store->claim('key', 'a', 10)->receipt);
        self::assertTrue($store->claim('key', 'b', 10)->isConflict());
        self::assertFalse($store->release('key', $token));
        self::assertFalse($store->complete('key', $token, $this->receipt, 5));
        $this->clock->instant = 139;
        self::assertNotSame($token, $this->acquire($store, 'b'));
    }

    /** A timed-out owner cannot complete over its successor, even with the original payload. */
    #[DataProvider('backends')]
    public function testStaleCompletion(bool $sqlite): void
    {
        $store = $this->store($sqlite);
        $expired = $this->acquire($store);
        $this->clock->instant = 110;
        self::assertFalse($store->complete('key', $expired, $this->receipt, 20));
        $new = $this->acquire($store);
        self::assertNotSame($expired, $new);
        self::assertFalse($store->complete('key', $expired, $this->receipt, 20));
        self::assertSame(10, $store->claim('key', 'a', 1)->retryAfter);
        self::assertTrue($store->complete('key', $new, $this->receipt, 9));
    }

    /** Releasing an old generation never removes the current one. */
    #[DataProvider('backends')]
    public function testStaleRelease(bool $sqlite): void
    {
        $store = $this->store($sqlite);
        $stale = $this->acquire($store);
        $this->clock->instant += 10;
        $current = $this->acquire($store, 'new');
        self::assertFalse($store->release('key', $stale));
        self::assertSame(10, $store->claim('key', 'new', 1)->retryAfter);
        self::assertTrue($store->release('key', $current));
        self::assertFalse($store->release('key', $current));
        self::assertNotSame($current, $this->acquire($store));
    }

    /** Durations are checked before touching storage, even for non-HTTP callers. */
    #[DataProvider('backends')]
    public function testInvalidDuration(bool $sqlite): void
    {
        $store = $this->store($sqlite);
        $this->expectException(\InvalidArgumentException::class);
        $store->claim('key', 'input', 0);
    }

    /** The owner can recover after passing an invalid TTL. */
    #[DataProvider('backends')]
    public function testInvalidCompletionPreservesLease(bool $sqlite): void
    {
        $store = $this->store($sqlite);
        $owner = $this->acquire($store);
        try {
            $store->complete('key', $owner, $this->receipt, -1);
            self::fail('Accepted an invalid TTL.');
        } catch (\InvalidArgumentException) {
            self::assertTrue($store->release('key', $owner));
        }
    }

    /** Invalid outcomes cannot be constructed by a third-party backend. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testInvalidOutcome(bool $empty): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $empty ? ClaimOutcome::acquired('') : ClaimOutcome::inFlight(0);
    }

    /** The default clock gives a positive retry delay on an immediate duplicate. */
    public function testDefaultClock(): void
    {
        $store = new InMemoryIdempotencyStore();
        $this->acquire($store);
        self::assertGreaterThan(0, $store->claim('key', 'a', 1)->retryAfter);
    }
}
