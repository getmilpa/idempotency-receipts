---
name: idempotency-receipts
description: Reserve scoped HTTP requests and replay matching responses with opt-in PSR-15 middleware.
---

# Using milpa/idempotency-receipts

Composer autoloads the library. Omit it from plugin requirements.

1. Choose exact paths and a trusted principal scope after authorization.
2. In `Milpa\IdempotencyReceipts` use `new IdempotencyConfig(paths: [$path])`.
3. Use `new SqliteIdempotencyStore($absoluteFile)` across local processes or share one `InMemoryIdempotencyStore` in a single process.
4. Mount `new IdempotencyMiddleware($config, $store, $responseFactory, $scope)`. Supply a PSR-17 response factory and a resolver from the request to a nonempty scope.
5. Send one `Idempotency-Key` with each opted-in request. Keep the original bytes when retrying.

An active request returns 409 with `Retry-After`. A changed request returns 422.
A store failure returns an empty 503 with `Retry-After` and `Cache-Control: no-store`.
Set `busyRetryAfterSeconds` on the policy to change the delay from one second.
Use `SqliteIdempotencyStore::fromPdo($pdo)` for an idle SQLite handle. Sharing a
handle keeps handler work and receipt transitions in separate transactions.
A completed repeat carries `Idempotency-Replayed`. Other paths pass through.
Use a complete path, for example `/<path>`. Replace the placeholder with the exact URI path.
Keep the lease longer than the operation. Protect external effects separately.

Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency.
