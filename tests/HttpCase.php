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

use Milpa\IdempotencyReceipts\IdempotencyConfig;
use Milpa\IdempotencyReceipts\IdempotencyMiddleware;
use Milpa\IdempotencyReceipts\IdempotencyStoreInterface;
use Milpa\IdempotencyReceipts\InMemoryIdempotencyStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;

/** Shared HTTP fixtures for the opt-in route and one untrusted request body. */
abstract class HttpCase extends TempCase
{
    protected ManualClock $clock;
    protected Handler $handler;
    protected Psr17Factory $factory;

    /** {@inheritDoc} */
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new ManualClock();
        $this->handler = new Handler();
        $this->factory = new Psr17Factory();
    }

    protected function request(string $body = 'input', string $key = 'key'): ServerRequestInterface
    {
        return new ServerRequest('POST', '/action', ['Idempotency-Key' => $key], $body);
    }

    protected function middleware(?IdempotencyConfig $config = null, ?IdempotencyStoreInterface $store = null): IdempotencyMiddleware
    {
        return new IdempotencyMiddleware(
            $config ?? new IdempotencyConfig(['/action']),
            $store ?? new InMemoryIdempotencyStore($this->clock),
            $this->factory,
        );
    }
}
