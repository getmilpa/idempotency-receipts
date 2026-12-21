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
 * Internal snapshot of one live reservation or one completed receipt.
 *
 * @internal
 */
final readonly class ReceiptEntry
{
    /** The token disappears when the receipt is written. */
    public function __construct(
        public string $fingerprint,
        public int $expiresAt,
        public ?string $token,
        public ?StoredReceipt $receipt,
    ) {
        if (($token === null) === ($receipt === null) || $token === '') {
            throw new \UnexpectedValueException('Invalid reservation state.');
        }
    }
}
