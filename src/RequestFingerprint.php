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

use Psr\Http\Message\ServerRequestInterface;

/**
 * Hash the request representation without retaining the key, principal or request body in the store.
 */
final readonly class RequestFingerprint
{
    /** A lookup key and an independent digest of the request using it. */
    private function __construct(public string $key, public string $digest)
    {
    }

    /** Frame every variable-length component, then stream the body as the final field. */
    public static function from(ServerRequestInterface $request, string $key, string $scope = ''): self
    {
        $uri = $request->getUri();
        $identity = self::prefix([$scope, $key]);
        $input = self::prefix([$scope, $request->getMethod(), $uri->getPath(), $uri->getQuery()]);
        $body = $request->getBody();
        if (!$body->isSeekable() || !$body->isReadable()) {
            throw new \RuntimeException('A readable, seekable request body is required.');
        }

        $body->rewind();
        try {
            while (!$body->eof()) {
                hash_update($input, BodyReader::read($body, 8192));
            }
        } finally {
            $body->rewind();
        }

        return new self(hash_final($identity), hash_final($input));
    }

    /**
     * Use byte lengths so separators inside a component are immaterial.
     *
     * @param list<string> $fields
     */
    private static function prefix(array $fields): \HashContext
    {
        $hash = hash_init('sha256');
        foreach ($fields as $field) {
            hash_update($hash, \strlen($field) . ':' . $field);
        }

        return $hash;
    }
}
