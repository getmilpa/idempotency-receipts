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
use Milpa\IdempotencyReceipts\InMemoryIdempotencyStore;
use Milpa\IdempotencyReceipts\RequestFingerprint;
use Milpa\IdempotencyReceipts\SqliteIdempotencyStore;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/** Observable responses and effects before and after a repeat request. */
final class ReplayTest extends HttpCase
{
    /** Preserve body, reason, protocol and all values of explicitly selected headers. */
    public function testExactResponse(): void
    {
        $body = str_repeat("\xff\0", 8193);
        $headers = ['Content-Type' => ['application/octet-stream'], 'X-Tag' => ['first', 'second']];
        $handler = new Handler(static function () use ($headers, $body): Response {
            $out = new Response(202, $headers, null, '2', 'Queued');
            $out->getBody()->write($body);

            return $out;
        });
        $config = new IdempotencyConfig(['/action'], maxBodyBytes: \strlen($body), replayHeaders: ['content-type', 'X-Tag']);
        $request = $this->request();
        $first = $this->middleware($config, new SqliteIdempotencyStore($this->file))->process($request, $handler);
        self::assertSame(0, $first->getBody()->tell());
        self::assertSame($body, $first->getBody()->getContents());
        self::assertFalse($first->hasHeader('Idempotency-Replayed'));
        $again = $this->middleware($config, new SqliteIdempotencyStore($this->file))->process($request, $handler);
        self::assertSame(202, $again->getStatusCode());
        self::assertSame('Queued', $again->getReasonPhrase());
        self::assertSame('2', $again->getProtocolVersion());
        self::assertSame($body, $again->getBody()->getContents());
        self::assertSame($headers + ['Idempotency-Replayed' => ['true']], $again->getHeaders());
        self::assertSame(1, $handler->calls);
    }

    /** Never persist cookies, hop-by-hop fields, nominated fields or arbitrary app headers. */
    public function testSafeHeadersOnly(): void
    {
        $response = new Response(201, [
            'sEt-CoOkIe' => ['x=one', 'y=two'],
            'Keep-Alive' => 'timeout=2',
            'Connection' => ['keep-alive, LoCAtion', 'ETag'],
            'Transfer-Encoding' => 'chunked',
            'Trailer' => 'Expires',
            'Location' => '/local',
            'ETag' => 'private',
            'X-App' => 'internal',
            'Content-Type' => 'text/plain',
        ], 'created');
        $handler = new Handler(static fn () => $response);
        $store = new InMemoryIdempotencyStore();
        $request = $this->request();
        $middleware = $this->middleware(store: $store);
        self::assertSame($response, $middleware->process($request, $handler));
        $input = RequestFingerprint::from($request, 'key');
        $stored = $store->claim($input->key, $input->digest, 1)->receipt;
        self::assertSame(['Content-Type' => ['text/plain']], $stored?->headers);
        $again = $middleware->process($request, $handler);
        self::assertSame(['Content-Type' => ['text/plain'], 'Idempotency-Replayed' => ['true']], $again->getHeaders());
        $strict = new IdempotencyConfig(['/action'], replayHeaders: []);
        $filtered = $this->middleware($strict, $store)->process($request, $handler);
        self::assertSame(['Idempotency-Replayed' => ['true']], $filtered->getHeaders());
        self::assertSame(1, $handler->calls);
    }

    /** A changed field cannot read or overwrite the original response. */
    #[TestWith(['POST', '/a?x=1&y=2', 'input '])]
    #[TestWith(['POST', '/a?y=2&x=1', 'input'])]
    #[TestWith(['POST', '/a?x=1&y=%32', 'input'])]
    #[TestWith(['POST', '/b?x=1&y=2', 'input'])]
    #[TestWith(['PATCH', '/a?x=1&y=2', 'input'])]
    #[TestWith(['PUT', '/a?x=1&y=2', 'input'])]
    public function testFingerprintConflict(string $method, string $uri, string $body): void
    {
        $middleware = $this->middleware(new IdempotencyConfig(['/a', '/b']));
        $headers = ['Idempotency-Key' => 'one'];
        $original = new ServerRequest('POST', '/a?x=1&y=2', $headers, 'input');
        $changed = new ServerRequest($method, $uri, $headers, $body);
        $middleware->process($original, $this->handler);
        $response = $middleware->process($changed, $this->handler);
        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Retry-After'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('', (string) $response->getBody());
        self::assertSame('1', (string) $middleware->process($original, $this->handler)->getBody());
        self::assertSame(1, $this->handler->calls);
    }

    /** An in-flight claim has no response yet and a mismatched payload has priority. */
    public function testInFlight(): void
    {
        $middleware = $this->middleware(new IdempotencyConfig(['/action'], leaseSeconds: 6, busyRetryAfterSeconds: 9));
        $handler = new Handler(function () use ($middleware): Response {
            $this->clock->instant += 2;
            $pending = $middleware->process($this->request(), $this->handler);
            self::assertSame(409, $pending->getStatusCode());
            self::assertSame('4', $pending->getHeaderLine('Retry-After'));
            self::assertSame(422, $middleware->process($this->request('other'), $this->handler)->getStatusCode());

            return new Response();
        });
        self::assertSame(200, $middleware->process($this->request(), $handler)->getStatusCode());
        self::assertSame(0, $this->handler->calls);
    }

    /** Crossing the TTL starts a fresh attempt. */
    public function testExpiredReplay(): void
    {
        $middleware = $this->middleware(new IdempotencyConfig(['/action'], ttlSeconds: 2));
        $request = $this->request();
        $middleware->process($request, $this->handler);
        ++$this->clock->instant;
        self::assertSame('true', $middleware->process($request, $this->handler)->getHeaderLine('Idempotency-Replayed'));
        ++$this->clock->instant;
        $again = $middleware->process($request, $this->handler);
        self::assertFalse($again->hasHeader('Idempotency-Replayed'));
        self::assertSame('2', (string) $again->getBody());
    }

    /** HTTP status alone does not distinguish a replay from a second invocation. */
    #[TestWith([200, true])]
    #[TestWith([204, true])]
    #[TestWith([301, true])]
    #[TestWith([400, true])]
    #[TestWith([409, false])]
    #[TestWith([422, true])]
    #[TestWith([429, false])]
    #[TestWith([499, true])]
    #[TestWith([500, false], 'server-error')]
    #[TestWith([503, false])]
    #[TestWith([199, false])]
    public function testStatusPolicy(int $status, bool $cacheable): void
    {
        $middleware = $this->middleware();
        $handler = new Handler(static fn () => new Response($status));
        $middleware->process($this->request(), $handler);
        $response = $middleware->process($this->request(), $handler);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($cacheable, $response->hasHeader('Idempotency-Replayed'));
        self::assertSame($cacheable ? 1 : 2, $handler->calls);
    }

    /** An extra byte prevents caching, returns the complete original response and clears the claim. */
    public function testTooLarge(): void
    {
        $middleware = $this->middleware(new IdempotencyConfig(['/action'], maxBodyBytes: 4));
        $handler = new Handler(static fn () => new Response(200, [], '12345'));
        $out = $middleware->process($this->request(), $handler);
        self::assertSame('12345', $out->getBody()->getContents());
        self::assertSame(201, $middleware->process($this->request(), $this->handler)->getStatusCode());
    }

    /** Streaming responses pass through unconsumed. */
    public function testUnseekableResponse(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(false);
        $stream->expects(self::never())->method('read');
        $response = (new Response())->withBody($stream);
        $handler = new Handler(static fn (): ResponseInterface => $response);
        $middleware = $this->middleware();
        self::assertSame($response, $middleware->process($this->request(), $handler));
        self::assertSame(201, $middleware->process($this->request(), $this->handler)->getStatusCode());
    }
}
