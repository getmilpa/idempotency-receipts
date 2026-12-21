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
 * One process and one shared instance. All transitions run synchronously.
 */
final class InMemoryIdempotencyStore extends ReceiptStore
{
    /** @var array<string, ReceiptEntry> */
    private array $entries = [];

    /** {@inheritDoc} */
    protected function atomic(\Closure $operation): mixed
    {
        return $operation();
    }

    /** {@inheritDoc} */
    protected function lookup(string $key, int $now): ?ReceiptEntry
    {
        foreach ($this->entries as $id => $entry) {
            if ($entry->expiresAt <= $now) {
                unset($this->entries[$id]);
            }
        }

        return $this->entries[$key] ?? null;
    }

    /** {@inheritDoc} */
    protected function save(string $key, ?ReceiptEntry $entry): void
    {
        if ($entry === null) {
            unset($this->entries[$key]);

            return;
        }
        $this->entries[$key] = $entry;
    }
}
