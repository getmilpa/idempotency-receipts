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

use Psr\Clock\ClockInterface;

/** Deterministic second boundaries with an optional observation when time is sampled. */
final class ManualClock implements ClockInterface
{
    public int $instant = 100;

    /** @var (\Closure(): void)|null */
    public ?\Closure $observe = null;

    /** {@inheritDoc} */
    public function now(): \DateTimeImmutable
    {
        if ($this->observe !== null) {
            ($this->observe)();
        }

        return new \DateTimeImmutable('@' . $this->instant);
    }
}
