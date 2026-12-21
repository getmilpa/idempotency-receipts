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
 * Binary-safe representation of a receipt in SQLite. Decode data only, never PHP objects.
 *
 * @internal
 */
final class ReceiptCodec
{
    /** Preserve raw body, reason and header bytes even when they are not valid UTF-8. */
    public static function encode(StoredReceipt $receipt): string
    {
        $headers = [];
        foreach ($receipt->headers as $name => $values) {
            $headers[$name] = array_map(base64_encode(...), $values);
        }

        return json_encode([
            $receipt->status,
            $headers,
            base64_encode($receipt->body),
            base64_encode($receipt->reason),
            $receipt->protocol,
        ], \JSON_THROW_ON_ERROR);
    }

    /** Reject malformed or truncated persisted data. */
    public static function decode(string $json): StoredReceipt
    {
        $fields = json_decode($json, true, 8, \JSON_THROW_ON_ERROR);
        if (!\is_array($fields) || !array_is_list($fields) || \count($fields) !== 5 || !\is_array($fields[1])) {
            throw new \UnexpectedValueException('Invalid receipt record.');
        }
        [$status, $encoded, $body, $reason, $protocol] = $fields;
        $headers = [];
        foreach ($encoded as $name => $values) {
            if (!\is_string($name) || !\is_array($values) || !array_is_list($values)) {
                throw new \UnexpectedValueException('Invalid receipt headers.');
            }
            $headers[$name] = array_map(self::bytes(...), $values);
        }

        return new StoredReceipt($status, $headers, self::bytes($body), self::bytes($reason), $protocol);
    }

    /** Only a canonical encoding can be trusted as an exact copy. */
    private static function bytes(string $encoded): string
    {
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || base64_encode($bytes) !== $encoded) {
            throw new \UnexpectedValueException('Invalid receipt bytes.');
        }

        return $bytes;
    }
}
