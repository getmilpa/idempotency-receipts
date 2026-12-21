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

use Psr\Http\Message\ResponseInterface;

/**
 * Filter response fields at capture time. The Connection field can nominate further local fields.
 *
 * @internal
 */
final class HeaderPolicy
{
    /** @var list<string> Fields with credentials, connection scope, framing or middleware ownership. */
    private const EXCLUDED = [
        'set-cookie', 'set-cookie2', 'cookie', 'authorization', 'www-authenticate',
        'connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'proxy-connection',
        'te', 'trailer', 'transfer-encoding', 'upgrade', 'content-length', 'idempotency-replayed',
    ];

    /** Allow only unambiguous names outside the forbidden set. */
    public static function allowed(string $name): bool
    {
        return preg_match('/\A[a-z][a-z0-9-]*\z/i', $name) === 1 && !\in_array(strtolower($name), self::EXCLUDED, true);
    }

    /**
     * Reject ambiguous or unsafe allowlists during configuration.
     *
     * @param list<string> $headers
     *
     * @return list<string>
     */
    public static function names(array $headers): array
    {
        $names = [];
        foreach ($headers as $header) {
            if (!self::allowed($header)) {
                throw new \InvalidArgumentException('Unsafe replay header.');
            }
            $names[] = strtolower($header);
        }

        return $names;
    }

    /**
     * Retain field names, order and separate values exactly as the response exposes them.
     *
     * @return array<string, list<string>>
     */
    public static function capture(ResponseInterface $response, IdempotencyConfig $config): array
    {
        $local = array_map(trim(...), explode(',', strtolower($response->getHeaderLine('Connection'))));
        $keep = array_diff($config->replayHeaders, $local);
        $result = [];
        foreach ($response->getHeaders() as $name => $values) {
            if (\in_array(strtolower($name), $keep, true)) {
                $result[$name] = array_values($values);
            }
        }

        return $result;
    }
}
