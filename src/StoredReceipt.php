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

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * An immutable, replayable response. Body size is measured in bytes and headers keep separate values.
 */
final readonly class StoredReceipt
{
    /**
     * Create a receipt from trusted response data or validate one just read from storage.
     *
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public string $reason = '',
        public string $protocol = '1.1',
    ) {
        if (!self::cacheable($status) || preg_match('/[\r\n]/', $reason) || !preg_match('/\A\d+(?:\.\d+)?\z/', $protocol)) {
            throw new \InvalidArgumentException('Invalid response metadata.');
        }
        foreach ($headers as $name => $values) {
            self::validateField($name, $values);
        }
    }

    /** Exclude temporary refusal and server failure even if a handler supplies a small body. */
    private static function cacheable(int $status): bool
    {
        return $status >= 200 && $status <= 499 && $status !== 409 && $status !== 429;
    }

    /**
     * Enforce the fixed exclusions on all stores, including direct callers of complete().
     *
     * @param array<array-key, string> $values
     */
    private static function validateField(string $name, array $values): void
    {
        if (!HeaderPolicy::allowed($name) || !array_is_list($values) || !$values) {
            throw new \InvalidArgumentException('Invalid receipt header.');
        }
        foreach ($values as $value) {
            if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException('Invalid header value.');
            }
        }
    }

    /** Capture a bounded copy without consuming the response returned to the first caller. */
    public static function capture(ResponseInterface $response, IdempotencyConfig $config): ?self
    {
        if (!self::cacheable($response->getStatusCode())) {
            return null;
        }
        $body = self::copy($response->getBody(), $config->maxBodyBytes);
        if ($body === null) {
            return null;
        }

        return new self(
            $response->getStatusCode(),
            HeaderPolicy::capture($response, $config),
            $body,
            $response->getReasonPhrase(),
            $response->getProtocolVersion(),
        );
    }

    /** A stream may lack a known size or return short chunks. Read at most one extra byte. */
    private static function copy(StreamInterface $stream, int $limit): ?string
    {
        if (!$stream->isSeekable() || !$stream->isReadable()) {
            return null;
        }
        $stream->rewind();
        $body = '';
        try {
            while (!$stream->eof()) {
                $body .= BodyReader::read($stream, min(8192, $limit + 1 - \strlen($body)));
                if (\strlen($body) > $limit) {
                    return null;
                }
            }

            return $body;
        } finally {
            $stream->rewind();
        }
    }

    /** Rebuild a fresh, rewound response under the current header policy. */
    public function replay(ResponseFactoryInterface $factory, IdempotencyConfig $config): ResponseInterface
    {
        $response = $factory->createResponse($this->status, $this->reason)->withProtocolVersion($this->protocol);
        foreach ($this->headers as $name => $values) {
            if (\in_array(strtolower($name), $config->replayHeaders, true)) {
                $response = $response->withHeader($name, $values);
            }
        }
        $stream = $response->getBody();
        if ($stream->write($this->body) !== \strlen($this->body)) {
            throw new \RuntimeException('Incomplete receipt write.');
        }
        $stream->rewind();

        return $response->withHeader('Idempotency-Replayed', 'true');
    }
}
