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

use Milpa\IdempotencyReceipts\IdempotencyConfig;
use Milpa\IdempotencyReceipts\IdempotencyMiddleware;
use Milpa\IdempotencyReceipts\InMemoryIdempotencyStore;
use Milpa\IdempotencyReceipts\SqliteIdempotencyStore;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Mount receipts around one PSR-15 handler without a middleware dispatcher.
 * Use an absolute file path for persistence or explicitly request ':memory:' for local use.
 *
 * @param callable(ServerRequestInterface): ?string $scope
 */
return static function (
    RequestHandlerInterface $handler,
    IdempotencyConfig $config,
    ResponseFactoryInterface $responses,
    string $storage,
    callable $scope,
    ?ClockInterface $clock = null,
): RequestHandlerInterface {
    $store = $storage === ':memory:'
        ? new InMemoryIdempotencyStore($clock)
        : new SqliteIdempotencyStore($storage, $clock);
    $middleware = new IdempotencyMiddleware($config, $store, $responses, $scope);

    return new class ($middleware, $handler) implements RequestHandlerInterface {
        /** Retain one middleware and its store for the handler's lifetime. */
        public function __construct(
            private readonly IdempotencyMiddleware $middleware,
            private readonly RequestHandlerInterface $next,
        ) {
        }

        /** {@inheritDoc} */
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return $this->middleware->process($request, $this->next);
        }
    };
};
