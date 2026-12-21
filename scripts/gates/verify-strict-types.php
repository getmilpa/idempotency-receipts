<?php

/**
 * This file is part of the Milpa Greenhouse — the framework's native house.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/greenhouse
 */

declare(strict_types=1);

/**
 * verify-strict-types.php — every live PHP file in this house declares `strict_types=1`.
 *
 *   php scripts/gates/verify-strict-types.php [--root=DIR]
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * CONTRIBUTING.md states that every PHP file declares `strict_types=1`, while the family's
 * `.php-cs-fixer.dist.php` intentionally does not enable `declare_strict_types` and does not scan
 * `scripts/`. Rather than diverging from the family cs-fixer standard, this dedicated gate enforces
 * the rule across every live PHP directory (src/, tests/, scripts/{gates,security,ci}/, tools/,
 * bin/, config/, public/) while leaving frozen historical harnesses under `scripts/lab/` untouched
 * (greenhouse decisions/0644, step 2 of decisions/0637).
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — every scanned PHP file declares `strict_types=1`;
 *   1 — at least one file omits it, or zero PHP files were found (vacuous green);
 *   2 — the root is unreadable or an option is unknown.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that every live PHP file in this house declares strict_types=1
 * @fires      pre-commit
 * @refuses    yes
 * @subject-in this-house
 * @enforces   php-strict-types
 * @control    php-strict-types EveryLivePhpFileDeclaresStrictTypesTest::testAPhpFileMissingStrictTypesIsRefused
 */
const STRICT_SCAN_DIRS = [
    'src',
    'tests',
    'scripts/gates',
    'scripts/security',
    'scripts/ci',
    'tools',
    'bin',
    'config',
    'public',
];

const STRICT_USAGE = "usage: php scripts/gates/verify-strict-types.php [--root=DIR]\n";
const STRICT_KNOWN_OPTIONS = ['root'];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, STRICT_KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-strict-types: unknown argument {$argument}\n" . STRICT_USAGE);

        exit(2);
    }

    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

$root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');
if ($root === '' || ! is_dir($root)) {
    fwrite(\STDERR, "verify-strict-types: no readable root at {$root}\n");

    exit(2);
}

/**
 * True when PHP source carries an executable `declare(strict_types=1);` statement (never fooled by
 * comments or strings, and never truncated by a long file docblock).
 */
function hasStrictTypes(string $source): bool
{
    $tokens = token_get_all($source);
    $count = \count($tokens);
    for ($i = 0; $i < $count; ++$i) {
        if (! \is_array($tokens[$i]) || $tokens[$i][0] !== \T_DECLARE) {
            continue;
        }
        $buf = '';
        for ($j = $i + 1; $j < $count; ++$j) {
            $tok = $tokens[$j];
            if (\is_array($tok)) {
                if (\in_array($tok[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                    continue;
                }
                $buf .= $tok[1];
            } else {
                $buf .= $tok;
                if ($tok === ';') {
                    break;
                }
            }
        }
        if (strtolower($buf) === '(strict_types=1);') {
            return true;
        }
    }

    return false;
}

$checked = 0;
$missing = [];

foreach (STRICT_SCAN_DIRS as $dir) {
    $fullDir = $root . '/' . $dir;
    if (! is_dir($fullDir)) {
        continue;
    }

    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($fullDir, \FilesystemIterator::SKIP_DOTS),
    );
    /** @var \SplFileInfo $entry */
    foreach ($iterator as $entry) {
        if (! $entry->isFile()) {
            continue;
        }
        $path = $entry->getPathname();
        $relative = substr($path, \strlen($root) + 1);
        if (str_starts_with($relative, 'tests/Fixtures/') || str_starts_with($relative, 'tests/fixtures/')) {
            continue;
        }
        $source = (string) file_get_contents($path);
        $isPhp = str_ends_with($path, '.php') || ($dir === 'bin' && str_starts_with($source, '#!/usr/bin/env php'));
        if (! $isPhp) {
            continue;
        }

        ++$checked;
        if (! hasStrictTypes($source)) {
            $missing[] = $relative;
        }
    }
}

sort($missing);

printf("STRICT TYPES — every live PHP file declares strict_types=1 (decisions/0644)\n\n");
printf("  checked %d PHP file(s) · missing %d\n", $checked, \count($missing));

if ($checked === 0) {
    printf("\nNO PHP FILE FOUND — an empty census is a vacuous green.\n");

    exit(1);
}

if ($missing === []) {
    printf("\nEVERY LIVE PHP FILE DECLARES strict_types=1.\n");

    exit(0);
}

printf("\nMISSING declare(strict_types=1);:\n\n");
foreach ($missing as $file) {
    printf("  ✗ %s\n", $file);
}
printf("\nAdd `declare(strict_types=1);` near the top of each listed file.\n");

exit(1);
