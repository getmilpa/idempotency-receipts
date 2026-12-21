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

use PHPUnit\Framework\TestCase;

/** Each test gets a private path. No directory is created before a real write. */
abstract class TempCase extends TestCase
{
    protected string $folder;
    protected string $file;

    /** {@inheritDoc} */
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/receipt-' . bin2hex(random_bytes(12));
        $this->file = $this->folder . '/store.sqlite';
    }

    /** {@inheritDoc} */
    protected function tearDown(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
    }
}
