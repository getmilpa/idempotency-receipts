<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa Idempotency Receipts

Reserve a scoped request key before a mutating HTTP handler runs. A matching
retry receives the stored response. A conflicting retry never reaches the
handler while a reservation or receipt is live.

This is an opt-in PSR-15 library for PHP 8.3 and later. Composer loads its
classes. It has no plugin registration, global hooks or startup work.
SQLite requires `ext-pdo_sqlite`. The in-memory store needs only one process
and a shared instance.

## Mount after authentication and authorization

Supply an existing PSR-17 response factory. Resolve the scope from trusted
application state. Include the tenant, principal and any representation
variant that must be isolated. Run authorization on **every** request,
including repeats. Use a private directory outside the document root.

```php
use Milpa\IdempotencyReceipts\IdempotencyConfig;
use Milpa\IdempotencyReceipts\IdempotencyMiddleware;
use Milpa\IdempotencyReceipts\SqliteIdempotencyStore;
use Psr\Http\Message\ServerRequestInterface;

$scope = static function (ServerRequestInterface $request): ?string {
    $id = $request->getAttribute('authorizedScope');

    return is_string($id) ? $id : null;
};

$policy = new IdempotencyConfig(paths: [$path], ttlSeconds: 86400, leaseSeconds: 60);
$store = new SqliteIdempotencyStore($absoluteFile);
$middleware = new IdempotencyMiddleware($policy, $store, $responseFactory, $scope);
$response = $middleware->process($request, $handler);
```

A missing or blank scope from a configured resolver returns 403. Omitting
the resolver deliberately shares one key space. To mount around a single
PSR-15 handler, the optional factory returns a request handler directly.

```php
$mount = require $vendor . '/milpa/idempotency-receipts/config/handler.php';
$wrapped = $mount($handler, $policy, $responseFactory, $absoluteFile, $scope);
$response = $wrapped->handle($request);
```

For a single process, use `new InMemoryIdempotencyStore()` or pass the
explicit string `':memory:'` as the factory's storage argument. Keep the
same instance for every request that should share a receipt.

## Request and response rules

Paths match the encoded URI path exactly. POST, PUT and PATCH are selected
by default. You may explicitly select DELETE. Unrelated requests pass
through before any scope lookup, body read, key validation or store access.

| Selected request | Result |
| --- | --- |
| Missing, empty, repeated or invalid key | 400 before the store and handler |
| Unreadable or non-seekable request body | 400 before acquiring a lease |
| First request or expired key | Reserve, run the handler, then complete or release |
| Same scope and key with changed input | 422 without a handler call |
| Identical request in flight | 409 with remaining seconds in `Retry-After` |
| Identical completed request | Stored response and `Idempotency-Replayed: true` |
| Storage failure or lost ownership during completion or release | Empty 503 with `Retry-After` and `Cache-Control: no-store` |

Set `busyRetryAfterSeconds` on `IdempotencyConfig` to change the storage
failure delay (default `1`, minimum `1`). An in-flight 409 keeps the remaining
lease time. The middleware preserves the application's own 503 response
when releasing its claim succeeds.

Each `Idempotency-Key` is one to 128 visible ASCII bytes. Commas and
whitespace are rejected. Validation applies to the values exposed by PSR-7.
Configure the HTTP ingress to preserve repeated values or reject ambiguous
input before normalization. With `requireKey: false`, only an absent header
bypasses the check. `header` and `maxKeyLength` can narrow the local policy.

The lookup key hashes the scope and key. A separate SHA-256 digest frames
the scope, method, path and raw query with byte lengths and then streams
the exact body. The request is rewound before use. The application must
bind any relevant content types or other request headers into its scope.

Statuses 200 through 499 are eligible except 409 and 429. The default
`maxBodyBytes` is 65,536. A successful capture preserves status, reason,
protocol, raw bytes and allowed header values. The default replay fields
are `Content-Type`, `Content-Language`, `ETag` and `Location`. Set
`replayHeaders` explicitly for other representations. Avoid personalized
or short-lived data. Cookies, connection fields, credentials and framing
headers are excluded. The first response retains its original headers.

Excluded status codes, streaming or excessive responses, and handler
exceptions release the claim. A handler exception propagates after cleanup.
A storage failure during that cleanup chains the handler error. Keep
responses replayable if retrying the effect would be unsafe.

## Storage contract

Both stores accept a PSR-20 `ClockInterface`. A claim reserves the key for
`leaseSeconds` and yields a fresh token. Only the live owner can `complete`
or `release`. A completed receipt lives for `ttlSeconds` from completion.
Both intervals end at the exact expiry second. Each operation removes
expired entries. SQLite uses `BEGIN IMMEDIATE` for each state transition,
with a default `busyTimeoutMs` of 1,000 for a file-backed store.

To reuse an existing SQLite connection, call
`SqliteIdempotencyStore::fromPdo($pdo, $clock, busyTimeoutMs: 0)`. The clock
is optional. A null timeout preserves the handle's configured timeout.
An explicit value in milliseconds applies to the handle on first use.
Zero fails immediately on a competing writer.

Give the store an idle connection. Each transition opens its own transaction.
An active caller transaction prevents the transition and remains under the
caller's control. The handler still runs outside the store transaction.
For a business write that must commit with its JSON receipt, use
`Milpa\Sql\SqliteIdempotentLedger` from `milpa/sql` on that connection.

Use one local file for all participating workers on a host. Choose a lease
longer than the maximum handler runtime. Effects can recur after timeout,
a crash between the effect and storing its receipt, a storage failure, or
expiry. Protect external effects separately and coordinate multiple hosts
with an appropriate shared implementation of `IdempotencyStoreInterface`.

See [the test and contribution guide](CONTRIBUTING.md) and the
[Apache-2.0 license](LICENSE).

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=idempotency-receipts)**.
