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
 * Shared lease transitions. Only the synchronization and data representation vary by store.
 *
 * @internal
 */
abstract class ReceiptStore implements IdempotencyStoreInterface
{
    /** Use Unix seconds from the supplied clock or the host. */
    public function __construct(private readonly ?ClockInterface $clock = null)
    {
    }

    /** {@inheritDoc} */
    final public function claim(string $key, string $fingerprint, int $leaseSeconds): ClaimOutcome
    {
        self::checkDuration($leaseSeconds);

        return $this->atomic(function () use ($key, $fingerprint, $leaseSeconds): ClaimOutcome {
            $now = $this->now();
            $entry = $this->lookup($key, $now);
            if ($entry === null) {
                $token = bin2hex(random_bytes(32));
                $this->save($key, new ReceiptEntry($fingerprint, $now + $leaseSeconds, $token, null));

                return ClaimOutcome::acquired($token);
            }
            if ($entry->fingerprint !== $fingerprint) {
                return ClaimOutcome::conflict();
            }

            return $entry->receipt === null
                ? ClaimOutcome::inFlight($entry->expiresAt - $now)
                : ClaimOutcome::completed($entry->receipt);
        });
    }

    /** {@inheritDoc} */
    final public function complete(string $key, string $claimToken, StoredReceipt $receipt, int $ttlSeconds): bool
    {
        self::checkDuration($ttlSeconds);

        return $this->finish($key, $claimToken, $receipt, $ttlSeconds);
    }

    /** {@inheritDoc} */
    final public function release(string $key, string $claimToken): bool
    {
        return $this->finish($key, $claimToken, null, 0);
    }

    /** Compare and change while holding the same lock that protected the read. */
    private function finish(string $key, string $claimToken, ?StoredReceipt $receipt, int $ttl): bool
    {
        return $this->atomic(function () use ($key, $claimToken, $receipt, $ttl): bool {
            $now = $this->now();
            $entry = $this->lookup($key, $now);
            if ($entry === null || $entry->token !== $claimToken) {
                return false;
            }
            $this->save($key, $receipt === null ? null : new ReceiptEntry($entry->fingerprint, $now + $ttl, null, $receipt));

            return true;
        });
    }

    /** Validate durations even for callers outside the HTTP adapter. */
    private static function checkDuration(int $seconds): void
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('Duration must be positive.');
        }
    }

    /** Sample once per transition, after acquiring any writer lock. */
    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
    }

    /**
     * Run one transition to completion or roll it back.
     *
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    abstract protected function atomic(\Closure $operation): mixed;

    /** Drop expired entries, including those expiring exactly now, then find the key. */
    abstract protected function lookup(string $key, int $now): ?ReceiptEntry;

    /** Replace one entry or delete it after a successful release. */
    abstract protected function save(string $key, ?ReceiptEntry $entry): void;
}
