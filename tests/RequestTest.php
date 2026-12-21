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
use Milpa\IdempotencyReceipts\RequestFingerprint;
use Milpa\IdempotencyReceipts\SqliteIdempotencyStore;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/** Check the boundary before allowing a request to reach the store or a handler. */
final class RequestTest extends HttpCase
{
    /** Unrelated methods and paths bypass before resolving a scope or opening storage. */
    #[TestWith(['GET', '/ping'])]
    #[TestWith(['GET', '/action'])]
    #[TestWith(['POST', '/action/sub'])]
    #[TestWith(['POST', '/action2'])]
    #[TestWith(['DELETE', '/action'])]
    public function testBypass(string $method, string $path): void
    {
        $store = new SqliteIdempotencyStore($this->file);
        $middleware = new IdempotencyMiddleware(
            new IdempotencyConfig(['/action']),
            $store,
            $this->factory,
            static fn () => throw new \LogicException('Unexpected scope lookup.'),
        );
        $expected = new Response(200, ['X-App' => 'ok'], 'pong');
        $handler = new Handler(static fn () => $expected);
        $actual = $middleware->process(new ServerRequest($method, $path, ['Idempotency-Key' => 'abc']), $handler);
        self::assertSame($expected, $actual);
        self::assertSame(1, $handler->calls);
        self::assertNull((new \ReflectionProperty($store, 'pdo'))->getValue($store));
        self::assertDirectoryDoesNotExist($this->folder);
    }

    /**
     * Supply raw PSR values, including invalid bytes a normal message constructor might reject first.
     *
     * @param list<string> $values
     */
    #[TestWith([[]])]
    #[TestWith([['']])]
    #[TestWith([[' a']])]
    #[TestWith([['a b']])]
    #[TestWith([['a ']])]
    #[TestWith([["a\r\nb"]], 'crlf')]
    #[TestWith([["a\0b"]])]
    #[TestWith([["a\tb"]])]
    #[TestWith([["a\x7f"]])]
    #[TestWith([["\xc3\x89"]])]
    #[TestWith([['a,b']])]
    #[TestWith([['a', 'b']], 'different')]
    #[TestWith([['same', 'same']])]
    public function testInvalidKey(array $values): void
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getUri')->willReturn(new Uri('/action'));
        $request->method('getHeader')->willReturn($values);
        $request->method('getBody')->willReturn($this->factory->createStream('content'));
        $store = $this->createMock(IdempotencyStoreInterface::class);
        $store->expects(self::never())->method('claim');
        $response = $this->middleware(store: $store)->process($request, $this->handler);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->handler->calls);
    }

    /** Exactly 128 bytes are accepted. An excessive key cannot create storage. */
    public function testKeyLimit(): void
    {
        $middleware = $this->middleware(store: new SqliteIdempotencyStore($this->file));
        $key = str_repeat('a', 128);
        self::assertSame(400, $middleware->process($this->request(key: $key . 'x'), $this->handler)->getStatusCode());
        self::assertFileDoesNotExist($this->file);
        self::assertSame(201, $middleware->process($this->request(key: $key), $this->handler)->getStatusCode());
    }

    /** Explicit opt-out only permits an absent key. A present value must still validate. */
    public function testOptionalKey(): void
    {
        $config = new IdempotencyConfig(['/action'], ['DELETE'], 'X-Once', 5, false);
        $middleware = $this->middleware($config);
        $request = new ServerRequest('DELETE', '/action');
        self::assertSame(201, $middleware->process($request, $this->handler)->getStatusCode());
        $bad = $request->withHeader('X-Once', '123456');
        self::assertSame(400, $middleware->process($bad, $this->handler)->getStatusCode());
        $ok = $request->withHeader('x-once', '12345');
        $middleware->process($ok, $this->handler);
        self::assertSame('true', $middleware->process($ok, $this->handler)->getHeaderLine('Idempotency-Replayed'));
        self::assertSame(2, $this->handler->calls);
    }

    /** Matching keys in independent authenticated scopes do not disclose each other's data. */
    public function testScopes(): void
    {
        $middleware = new IdempotencyMiddleware(
            new IdempotencyConfig(['/action']),
            new InMemoryIdempotencyStore(),
            $this->factory,
            static fn (ServerRequestInterface $r): ?string => $r->getAttribute('scope'),
        );
        $first = $this->request()->withAttribute('scope', 'first');
        $second = $first->withAttribute('scope', 'second');
        self::assertSame(403, $middleware->process($this->request(), $this->handler)->getStatusCode());
        self::assertSame(403, $middleware->process($first->withAttribute('scope', ' '), $this->handler)->getStatusCode());
        self::assertSame('1', (string) $middleware->process($first, $this->handler)->getBody());
        self::assertSame('2', (string) $middleware->process($second, $this->handler)->getBody());
        self::assertSame('1', (string) $middleware->process($first, $this->handler)->getBody());
        self::assertSame(2, $this->handler->calls);
    }

    /** No URI normalization, parameter sorting, text conversion or ambiguous concatenation. */
    public function testFingerprintFrame(): void
    {
        $input = $this->request("A\0\xff")->withUri(new Uri('/a%2Fb?q=2&q=1'));
        $a = RequestFingerprint::from($input, 'yz', 'x');
        $b = RequestFingerprint::from($input, 'z', 'xy');
        self::assertSame(hash('sha256', '1:x2:yz'), $a->key);
        self::assertSame(hash('sha256', "1:x4:POST6:/a%2Fb7:q=2&q=1A\0\xff"), $a->digest);
        self::assertNotSame($a->key, $b->key);
        self::assertNotSame($a->digest, $b->digest);
        $again = RequestFingerprint::from($input, 'yz', 'x');
        self::assertEquals($a, $again);
    }

    /** Reading a multi-chunk body must leave every byte available at the handler boundary. */
    public function testRequestRewound(): void
    {
        $bytes = str_repeat("a\0\xef", 9000);
        $request = $this->request($bytes);
        $request->getBody()->seek(25);
        $handler = new Handler(static function (ServerRequestInterface $request) use ($bytes): Response {
            self::assertSame(0, $request->getBody()->tell());
            self::assertSame($bytes, $request->getBody()->getContents());

            return new Response();
        });
        $middleware = $this->middleware();
        $middleware->process($request, $handler);
        self::assertSame('true', $middleware->process($request, $handler)->getHeaderLine('Idempotency-Replayed'));
        self::assertSame(1, $handler->calls);
    }

    /** Unreadable or stalled streams are refused before doing work. */
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testRequestStreamFailure(bool $seekable, bool $readable): void
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('isSeekable')->willReturn($seekable);
        $stream->method('isReadable')->willReturn($readable);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willReturn('');
        $response = $this->middleware()->process($this->request()->withBody($stream), $this->handler);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->handler->calls);
    }
}
