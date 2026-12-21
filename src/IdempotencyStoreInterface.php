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

/**
 * Atomic reservations for an opaque scoped key. Durations are positive whole seconds.
 * Implementations read the clock inside the critical section and throw on storage failure.
 */
interface IdempotencyStoreInterface
{
    /**
     * Reserve a fresh key or describe its current owner without exposing another writer's token.
     */
    public function claim(string $key, string $fingerprint, int $leaseSeconds): ClaimOutcome;

    /**
     * Replace a live reservation with a receipt. A stale owner gets false and changes nothing.
     */
    public function complete(string $key, string $claimToken, StoredReceipt $receipt, int $ttlSeconds): bool;

    /**
     * Discard this writer's live reservation. A stale owner gets false.
     */
    public function release(string $key, string $claimToken): bool;
}
