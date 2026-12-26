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
use Milpa\IdempotencyReceipts\StoredReceipt;
use PHPUnit\Framework\Attributes\TestWith;

/** Validate configuration, stored data and the standalone handler adapter. */
final class PolicyTest extends HttpCase
{
    /**
     * No invalid option silently changes the selected routes or the state lifetime.
     *
     * @param array<string, mixed> $options
     */
    #[TestWith([['paths' => []]])]
    #[TestWith([['paths' => ['relative']]])]
    #[TestWith([['paths' => ['/action?x']]])]
    #[TestWith([['methods' => []]])]
    #[TestWith([['methods' => ['GET']]])]
    #[TestWith([['header' => 'bad name']])]
    #[TestWith([['maxKeyLength' => 0]])]
    #[TestWith([['maxKeyLength' => 129]])]
    #[TestWith([['leaseSeconds' => -1]])]
    #[TestWith([['ttlSeconds' => 0]])]
    #[TestWith([['busyRetryAfterSeconds' => 0]])]
    #[TestWith([['busyRetryAfterSeconds' => -1]])]
    #[TestWith([['maxBodyBytes' => 0]])]
    #[TestWith([['replayHeaders' => ['SET-COOKIE']]])]
    #[TestWith([['replayHeaders' => ['Connection']]])]
    #[TestWith([['replayHeaders' => ['Content-Length']]])]
    #[TestWith([['replayHeaders' => ['Transfer-Encoding']]])]
    public function testRejectedConfig(array $options): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new IdempotencyConfig(...($options + ['paths' => ['/action']]));
    }

    /**
     * Direct receipt construction enforces the same invariants as HTTP capture.
     *
     * @param array<string, list<string>> $headers
     */
    #[TestWith([500, []])]
    #[TestWith([200, ['Set-Cookie' => ['key=value']]])]
    #[TestWith([200, ['Proxy-Authorization' => ['value']]])]
    #[TestWith([200, ['X-Tag' => []]])]
    #[TestWith([200, ['Content-Type' => ["bad\r\nvalue"]]])]
    #[TestWith([200, [], "ok\nbad"])]
    #[TestWith([200, [], '', 'broken'])]
    public function testRejectedReceipt(int $status, array $headers, string $reason = '', string $protocol = '1.1'): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StoredReceipt($status, $headers, '', $reason, $protocol);
    }

    /** The standalone adapter retains a store and respects the explicitly supplied clock. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testMountedHandler(bool $persistent): void
    {
        $mount = require \dirname(__DIR__) . '/config/handler.php';
        $handler = $mount(
            $this->handler,
            new IdempotencyConfig(['/action'], ttlSeconds: 1),
            $this->factory,
            $persistent ? $this->file : ':memory:',
            static fn () => 'scope',
            $this->clock,
        );
        self::assertDirectoryDoesNotExist($this->folder);
        self::assertSame(201, $handler->handle($this->request())->getStatusCode());
        self::assertSame($persistent, is_file($this->file));
        self::assertSame('true', $handler->handle($this->request())->getHeaderLine('Idempotency-Replayed'));
        ++$this->clock->instant;
        self::assertSame('2', (string) $handler->handle($this->request())->getBody());
    }
}
