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
 * verify-license-headers.php — every live code, test, hook, and gate file carries Apache-2.0 and copyright.
 *
 *   php scripts/gates/verify-license-headers.php [--root=DIR]
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * CLAUDE.md and CONTRIBUTING.md require `Apache-2.0` and `(c) Rodrigo Vicente - TeamX Agency` on
 * every artifact. Until now, `tools/verify-attribution.php` checked only the copyright line inside
 * `src/*.php` and only in CI on non-docs-only PRs, leaving `tests/`, `scripts/`, `tools/`, `bin/`,
 * `config/`, `public/`, `.githooks/`, and the `Apache-2.0` marker unguarded. This gate closes that
 * gap locally and in CI (greenhouse decisions/0644, step 2 of decisions/0637).
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — LICENSE, NOTICE, and every live PHP/shell artifact carry Apache-2.0 and the canonical copyright;
 *   1 — at least one artifact is missing either marker, or zero artifacts were found;
 *   2 — the root is unreadable or an option is unknown.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that LICENSE, NOTICE, and every live PHP and shell artifact carry Apache-2.0 and the canonical copyright header
 * @fires      pre-commit
 * @refuses    yes
 * @subject-in this-house
 * @enforces   license-attribution, artifact-license-attribution
 * @control    license-attribution EveryLiveArtifactCarriesApacheLicenseHeaderTest::testMissingApacheOrCopyrightIsRefused
 * @control    artifact-license-attribution EveryLiveArtifactCarriesApacheLicenseHeaderTest::testMissingLicenseOrNoticeFileIsRefused
 */
const LICENSE_SCAN_DIRS = [
    'src',
    'tests',
    'scripts/gates',
    'scripts/security',
    'scripts/ci',
    'tools',
    'bin',
    'config',
    'public',
    '.githooks',
];

const LICENSE_SPDX = 'Apache-2.0';
const LICENSE_HOLDER = '(c) Rodrigo Vicente - TeamX Agency';
const LICENSE_USAGE = "usage: php scripts/gates/verify-license-headers.php [--root=DIR]\n";
const LICENSE_KNOWN_OPTIONS = ['root'];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, LICENSE_KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-license-headers: unknown argument {$argument}\n" . LICENSE_USAGE);

        exit(2);
    }

    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

$root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');
if ($root === '' || ! is_dir($root)) {
    fwrite(\STDERR, "verify-license-headers: no readable root at {$root}\n");

    exit(2);
}

$failures = [];

$licenseFile = $root . '/LICENSE';
if (! is_file($licenseFile)) {
    $failures[] = ['LICENSE', 'missing LICENSE file'];
} elseif (! str_contains((string) file_get_contents($licenseFile), 'Apache License')) {
    $failures[] = ['LICENSE', 'LICENSE does not name Apache License'];
}

$noticeFile = $root . '/NOTICE';
if (! is_file($noticeFile)) {
    $failures[] = ['NOTICE', 'missing NOTICE file'];
} elseif (! str_contains((string) file_get_contents($noticeFile), 'Rodrigo Vicente - TeamX Agency')) {
    $failures[] = ['NOTICE', 'NOTICE does not name Rodrigo Vicente - TeamX Agency'];
}

$checked = 0;

foreach (LICENSE_SCAN_DIRS as $dir) {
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
        $isCandidate = str_ends_with($path, '.php')
            || str_ends_with($path, '.sh')
            || $dir === 'bin'
            || $dir === '.githooks';
        if (! $isCandidate) {
            continue;
        }

        ++$checked;
        $head = (string) file_get_contents($path, false, null, 0, 8192);

        $missingParts = [];
        if (! str_contains($head, LICENSE_SPDX)) {
            $missingParts[] = LICENSE_SPDX;
        }
        if (! str_contains($head, LICENSE_HOLDER)) {
            $missingParts[] = LICENSE_HOLDER;
        }
        if ($missingParts !== []) {
            $failures[] = [$relative, 'missing ' . implode(' and ', $missingParts)];
        }
    }
}

usort($failures, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

printf("LICENSE HEADERS — Apache-2.0 and canonical copyright on every live artifact (decisions/0644)\n\n");
printf("  checked %d artifact(s) · violations %d\n", $checked, \count($failures));

if ($checked === 0) {
    printf("\nNO ARTIFACT FOUND — an empty census is a vacuous green.\n");

    exit(1);
}

if ($failures === []) {
    printf("\nEVERY LIVE ARTIFACT CARRIES Apache-2.0 AND THE CANONICAL COPYRIGHT.\n");

    exit(0);
}

printf("\nARTIFACTS MISSING LICENSE OR COPYRIGHT HEADER:\n\n");
foreach ($failures as [$file, $why]) {
    printf("  ✗ %-50s %s\n", $file, $why);
}
printf("\nInclude `%s` and `%s` in the header of each listed file.\n", LICENSE_SPDX, LICENSE_HOLDER);

exit(1);
