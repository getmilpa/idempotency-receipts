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
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 replay after authorization. The application selects the paths and trusted caller scope.
 */
final readonly class IdempotencyMiddleware implements MiddlewareInterface
{
    /** @var (\Closure(ServerRequestInterface): ?string)|null */
    private ?\Closure $scope;

    /**
     * Omit the resolver only for a deliberately shared key space.
     *
     * @param (callable(ServerRequestInterface): ?string)|null $scope
     */
    public function __construct(
        private IdempotencyConfig $config,
        private IdempotencyStoreInterface $store,
        private ResponseFactoryInterface $responses,
        ?callable $scope = null,
    ) {
        $this->scope = $scope === null ? null : \Closure::fromCallable($scope);
    }

    /** Bypass unrelated messages before reading credentials, streams or storage. */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->config->matches($request->getMethod(), $request->getUri()->getPath())) {
            return $handler->handle($request);
        }
        $keys = $request->getHeader($this->config->header);
        if ($keys === [] && !$this->config->requireKey && !$request->hasHeader($this->config->header)) {
            return $handler->handle($request);
        }
        if (\count($keys) !== 1 || !$this->config->validKey($keys[0])) {
            return $this->error(400);
        }

        $scope = $this->resolveScope($request);
        if ($scope === null) {
            return $this->error(403);
        }

        return $this->reserve($request, $handler, $keys[0], $scope);
    }

    /** Missing authorization context cannot silently select the shared scope. */
    private function resolveScope(ServerRequestInterface $request): ?string
    {
        if ($this->scope === null) {
            return '';
        }
        $scope = ($this->scope)($request);

        return $scope === null || trim($scope) === '' ? null : $scope;
    }

    /** An input read failure cannot reserve a key. A store failure cannot authorize work. */
    private function reserve(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        string $key,
        string $scope,
    ): ResponseInterface {
        try {
            $input = RequestFingerprint::from($request, $key, $scope);
        } catch (\RuntimeException) {
            return $this->error(400);
        }

        try {
            $outcome = $this->store->claim($input->key, $input->digest, $this->config->leaseSeconds);
            if ($outcome->claimToken === null) {
                return $this->refusalOrReplay($outcome);
            }
        } catch (\Throwable) {
            return $this->error(503);
        }

        return $this->execute($request, $handler, $input->key, $outcome->claimToken);
    }

    /** Resolve each alternative that prevents another execution. */
    private function refusalOrReplay(ClaimOutcome $outcome): ResponseInterface
    {
        if ($outcome->isConflict()) {
            return $this->error(422);
        }
        if ($outcome->retryAfter !== null) {
            return $this->error(409)->withHeader('Retry-After', (string) $outcome->retryAfter);
        }

        return $outcome->receipt?->replay($this->responses, $this->config) ?? $this->error(503);
    }

    /** Run outside the store transaction. Preserve the original handler error after cleanup. */
    private function execute(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        string $key,
        string $token,
    ): ResponseInterface {
        try {
            $response = $handler->handle($request);
            $receipt = StoredReceipt::capture($response, $this->config);
        } catch (\Throwable $failure) {
            try {
                $this->store->release($key, $token);
            } catch (\Throwable) {
                throw new \RuntimeException('Reservation cleanup failed after a handler error.', 0, $failure);
            }

            throw $failure;
        }

        try {
            $done = $receipt === null
                ? $this->store->release($key, $token)
                : $this->store->complete($key, $token, $receipt, $this->config->ttlSeconds);
        } catch (\Throwable) {
            return $this->error(503);
        }

        return $done ? $response : $this->error(503);
    }

    /** No application body or store error details escape on a middleware refusal. */
    private function error(int $code): ResponseInterface
    {
        $response = $this->responses->createResponse($code)->withHeader('Cache-Control', 'no-store');

        return $code === 503
            ? $response->withHeader('Retry-After', (string) $this->config->busyRetryAfterSeconds)
            : $response;
    }
}
