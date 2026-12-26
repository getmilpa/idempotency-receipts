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
 * Opt into exact URI paths and explicit mutating methods. Times are in seconds, sizes in bytes.
 */
final readonly class IdempotencyConfig
{
    /** @var list<string> Lowercase field names eligible for replay. */
    public array $replayHeaders;

    /**
     * Configure one middleware. Use separate instances for different route policies.
     *
     * @param list<string> $paths
     * @param list<string> $methods
     * @param list<string> $replayHeaders
     */
    public function __construct(
        private array $paths,
        private array $methods = ['POST', 'PUT', 'PATCH'],
        public string $header = 'Idempotency-Key',
        private int $maxKeyLength = 128,
        public bool $requireKey = true,
        public int $ttlSeconds = 86400,
        public int $leaseSeconds = 60,
        public int $maxBodyBytes = 65536,
        array $replayHeaders = ['Content-Type', 'Content-Language', 'ETag', 'Location'],
        public int $busyRetryAfterSeconds = 1,
    ) {
        self::validateRoutes($paths, $methods);
        if (!HeaderPolicy::allowed($header) || $maxKeyLength < 1 || $maxKeyLength > 128) {
            throw new \InvalidArgumentException('Invalid key policy.');
        }
        if ($busyRetryAfterSeconds < 1) {
            throw new \InvalidArgumentException('The storage retry delay must be at least one second.');
        }
        foreach ([$ttlSeconds, $leaseSeconds, $maxBodyBytes] as $limit) {
            if ($limit < 1 || $limit > 2147483647) {
                throw new \InvalidArgumentException('Invalid duration or body limit.');
            }
        }
        $this->replayHeaders = HeaderPolicy::names($replayHeaders);
    }

    /** Match the PSR-7 method and encoded path exactly. */
    public function matches(string $method, string $path): bool
    {
        return \in_array($method, $this->methods, true) && \in_array($path, $this->paths, true);
    }

    /** Validate a single field value, including combined header lines. */
    public function validKey(string $value): bool
    {
        return \strlen($value) <= $this->maxKeyLength && preg_match('/\A[\x21-\x2b\x2d-\x7e]+\z/', $value) === 1;
    }

    /**
     * Require explicit path and method lists. Safe methods can never be opted in.
     *
     * @param array<array-key, string> $paths
     * @param array<array-key, string> $methods
     */
    private static function validateRoutes(array $paths, array $methods): void
    {
        if (!$paths || !$methods || !array_is_list($paths) || !array_is_list($methods)) {
            throw new \InvalidArgumentException('Expected non-empty path and method lists.');
        }
        foreach ($paths as $path) {
            if (!preg_match('~\A/[^\x00-\x20\x7f?#]*\z~', $path)) {
                throw new \InvalidArgumentException('Expected an exact absolute path.');
            }
        }
        foreach ($methods as $method) {
            if (!\in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                throw new \InvalidArgumentException('Unsupported method.');
            }
        }
    }
}
