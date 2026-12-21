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
 * Exactly one of a fresh claim token, a completed receipt, a retry delay or a fingerprint conflict.
 */
final readonly class ClaimOutcome
{
    /**
     * Use the named constructors to keep the alternatives disjoint.
     */
    private function __construct(
        public ?string $claimToken = null,
        public ?StoredReceipt $receipt = null,
        public ?int $retryAfter = null,
    ) {
    }

    /** The caller owns a new lease. */
    public static function acquired(string $token): self
    {
        if ($token === '') {
            throw new \InvalidArgumentException('Missing lease token.');
        }

        return new self(claimToken: $token);
    }

    /** Return a previously committed result. */
    public static function completed(StoredReceipt $receipt): self
    {
        return new self(receipt: $receipt);
    }

    /** Another writer owns the key for the remaining seconds. */
    public static function inFlight(int $seconds): self
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('Invalid retry delay.');
        }

        return new self(retryAfter: $seconds);
    }

    /** The live key belongs to a different request. */
    public static function conflict(): self
    {
        return new self();
    }

    /** True only for a key reused with different input. */
    public function isConflict(): bool
    {
        return $this->claimToken === null && $this->receipt === null && $this->retryAfter === null;
    }
}
