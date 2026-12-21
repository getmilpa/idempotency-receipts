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

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Count invocations independently of the status returned to the caller. */
final class Handler implements RequestHandlerInterface
{
    public int $calls = 0;

    /** @param (\Closure(ServerRequestInterface, int): ResponseInterface)|null $run */
    public function __construct(private readonly ?\Closure $run = null)
    {
    }

    /** {@inheritDoc} */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        ++$this->calls;

        return $this->run === null ? new Response(201, [], (string) $this->calls) : ($this->run)($request, $this->calls);
    }
}
