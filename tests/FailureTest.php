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

use Milpa\IdempotencyReceipts\ClaimOutcome;
use Milpa\IdempotencyReceipts\IdempotencyConfig;
use Milpa\IdempotencyReceipts\IdempotencyMiddleware;
use Milpa\IdempotencyReceipts\IdempotencyStoreInterface;
use Milpa\IdempotencyReceipts\InMemoryIdempotencyStore;
use Milpa\IdempotencyReceipts\SqliteIdempotencyStore;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/** Separate handler failures, infrastructure failures and lost ownership. */
final class FailureTest extends HttpCase
{
    private static function assertUnavailable(ResponseInterface $response, string $delay = '1'): void
    {
        self::assertSame(503, $response->getStatusCode());
        self::assertSame([$delay], $response->getHeader('Retry-After'));
        self::assertSame(['no-store'], $response->getHeader('Cache-Control'));
        self::assertSame('', (string) $response->getBody());
        self::assertStringNotContainsString('private detail', $response->getReasonPhrase());
        foreach ($response->getHeaders() as $values) {
            self::assertStringNotContainsString('private detail', implode(',', $values));
        }
    }

    /** Successful cleanup leaves a handler's own response and retry policy intact. */
    public function testApplicationUnavailablePassesThrough(): void
    {
        $response = new Response(503, ['Retry-After' => '19'], 'application response');
        $handler = new Handler(static fn () => $response);
        self::assertSame($response, $this->middleware()->process($this->request(), $handler));
    }

    /** An exception releases its claim immediately for a new attempt. */
    public function testHandlerException(): void
    {
        $middleware = $this->middleware(store: new SqliteIdempotencyStore($this->file));
        $failure = new \DomainException('expected');
        $handler = new Handler(static fn () => throw $failure);
        try {
            $middleware->process($this->request(), $handler);
            self::fail('Handler exception was swallowed.');
        } catch (\DomainException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame(201, $middleware->process($this->request(), $this->handler)->getStatusCode());
    }

    /** A response copy failure also releases ownership. */
    public function testResponseReadFailure(): void
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(true);
        $stream->method('isReadable')->willReturn(true);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willReturn('');
        $handler = new Handler(static fn () => (new Response())->withBody($stream));
        $middleware = $this->middleware();
        try {
            $middleware->process($this->request(), $handler);
            self::fail('A partial response was accepted.');
        } catch (\RuntimeException $e) {
            self::assertSame('Body stream stalled.', $e->getMessage());
        }
        self::assertSame(201, $middleware->process($this->request(), $this->handler)->getStatusCode());
    }

    /** Rejections from the backend are never treated as permission to run. */
    public function testStorageUnavailable(): void
    {
        $store = $this->createStub(IdempotencyStoreInterface::class);
        $store->method('claim')->willThrowException(new \RuntimeException('private detail'));
        $response = $this->middleware(store: $store)->process($this->request(), $this->handler);
        self::assertUnavailable($response);
        self::assertSame(0, $this->handler->calls);
    }

    /** A corrupted persisted result cannot fall through to an execution. */
    public function testInvalidStorage(): void
    {
        $middleware = $this->middleware(store: new SqliteIdempotencyStore($this->file));
        $middleware->process($this->request(), $this->handler);
        $outside = new \PDO('sqlite:' . $this->file);
        $outside->exec("UPDATE idempotency_receipts SET receipt = 'corrupt'");
        self::assertUnavailable($middleware->process($this->request(), $this->handler));
        self::assertSame(1, $this->handler->calls);
        $row = $outside->query('SELECT receipt FROM idempotency_receipts');
        if ($row === false) {
            self::fail('Could not inspect receipt.');
        }
        self::assertSame('corrupt', $row->fetchColumn());
    }

    /** A lost write or release cannot be acknowledged as a durable result. */
    #[TestWith(['complete', 200])]
    #[TestWith(['release', 500])]
    public function testCommitFailure(string $method, int $status): void
    {
        $backend = $this->createMock(IdempotencyStoreInterface::class);
        $backend->expects(self::once())->method('claim')->willReturn(ClaimOutcome::acquired('mine'));
        $backend->expects(self::once())->method($method)->willThrowException(new \RuntimeException('private detail'));
        $handler = new Handler(static fn () => new Response($status, ['X-Internal' => 'hidden'], 'application data'));
        $policy = new IdempotencyConfig(['/action'], busyRetryAfterSeconds: 7);
        $output = $this->middleware($policy, $backend)->process($this->request(), $handler);
        self::assertUnavailable($output, '7');
        self::assertFalse($output->hasHeader('X-Internal'));
        self::assertSame(1, $handler->calls);
    }

    /** A simultaneous cleanup failure must keep the original exception reachable. */
    public function testReleaseErrorPreservesCause(): void
    {
        $backend = $this->createStub(IdempotencyStoreInterface::class);
        $backend->method('claim')->willReturn(ClaimOutcome::acquired('token'));
        $backend->method('release')->willThrowException(new \RuntimeException());
        $error = new \DomainException();
        $handler = new Handler(static fn () => throw $error);
        try {
            $this->middleware(store: $backend)->process($this->request(), $handler);
            self::fail('Expected a cleanup failure.');
        } catch (\RuntimeException $e) {
            self::assertSame($error, $e->getPrevious());
        }
    }

    /** If a successor finishes first, its response survives the late handler. */
    #[TestWith([200])]
    #[TestWith([500])]
    public function testExpiredDuringExecution(int $status): void
    {
        $middleware = $this->middleware(new IdempotencyConfig(['/action'], leaseSeconds: 1));
        $slow = new Handler(function () use ($middleware, $status): Response {
            ++$this->clock->instant;
            $middleware->process($this->request(), $this->handler);

            return new Response($status, [], 'late');
        });
        self::assertUnavailable($middleware->process($this->request(), $slow));
        $winner = $middleware->process($this->request(), $this->handler);
        self::assertSame('true', $winner->getHeaderLine('Idempotency-Replayed'));
        self::assertSame('1', (string) $winner->getBody());
        self::assertSame(1, $this->handler->calls);
    }

    /** A short write during replay must fail closed. */
    public function testIncompleteReplay(): void
    {
        $store = new InMemoryIdempotencyStore();
        $this->middleware(store: $store)->process($this->request(), $this->handler);
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('write')->willReturn(0);
        $factory = $this->createStub(ResponseFactoryInterface::class);
        $factory->method('createResponse')->willReturn((new Response())->withBody($stream), new Response(503));
        $middleware = new IdempotencyMiddleware(new IdempotencyConfig(['/action']), $store, $factory);
        self::assertUnavailable($middleware->process($this->request(), $this->handler));
        self::assertSame(1, $this->handler->calls);
    }
}
