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

use Psr\Http\Message\StreamInterface;

/**
 * Guard both request hashing and bounded response copying against a stalled stream.
 *
 * @internal
 */
final class BodyReader
{
    /** An empty read is valid only at the end of the stream. */
    public static function read(StreamInterface $stream, int $length): string
    {
        $bytes = $stream->read($length);
        if ($bytes === '' && !$stream->eof()) {
            throw new \RuntimeException('Body stream stalled.');
        }

        return $bytes;
    }
}
