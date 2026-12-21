# Contributing to Milpa Idempotency Receipts

Use PHP 8.3 or later, PDO SQLite and Xdebug for coverage.
Install the hooks with `git config core.hooksPath .githooks`.

```sh
composer install
vendor/bin/php-cs-fixer fix --dry-run --diff
vendor/bin/phpstan analyse
XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=build/clover.xml
php tools/coverage-floor.php build/clover.xml 98
php tools/validate-docblocks.php
php tools/verify-attribution.php
bash scripts/ci/run-gates.sh
```

Exercise both stores with a controlled clock. Check the state left behind
after each failure. Preserve the zero-access path for unrelated requests.
Keep examples independent of application domains and use disposable files.

Contributions are licensed under the [Apache License 2.0](LICENSE).
Copyright 2026 Rodrigo Vicente - TeamX Agency.
