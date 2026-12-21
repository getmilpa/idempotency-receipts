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
 * verify-code-style.php — the PHP you are committing meets the family standard before CI says so.
 *
 *   php scripts/gates/verify-code-style.php [--root=DIR]
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * php-cs-fixer ran in CI only, so a commit could pass every local gate and turn the pull request red
 * an hour later. This runs the SAME check CI runs — `php-cs-fixer fix --dry-run` with the committed
 * `.php-cs-fixer.dist.php` — over the staged PHP files only (greenhouse decisions/0639).
 *
 * `--path-mode=intersection` is what keeps it the same check: the files passed are intersected with
 * the config's own finder, so a staged file CI does not judge (today: everything under `scripts/`)
 * is not judged here either. That CI does not check `scripts/` is a separate finding; the family
 * config is not this gate's to change.
 *
 * ── STAGED BLOBS, NOT WORKING-TREE DRIFT ────────────────────────────────────────────────────────
 *
 * When a staged file matches the working tree (the common case), php-cs-fixer runs directly on the
 * repo root with zero copy overhead. When a staged file has additional unstaged edits (`MM`/`AM`),
 * the staged blobs are materialized from git's index (`git show :PATH`) into a temporary directory
 * with the repo's `.php-cs-fixer.dist.php` so working-tree edits can never hide or distort what is
 * actually being committed. It does not modify any file in the repository.
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — every staged PHP file meets the standard, or none is staged; 1 — at least one does not (or
 *   has invalid syntax); 2 — it could not measure: `vendor/bin/php-cs-fixer` is missing, git did not
 *   answer, the fixer failed for its own reasons, or an option is unknown. The hook prints a 2 and
 *   lets the commit through, as the house does with what it cannot measure; CI still judges it.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that the staged PHP files meet the family code standard CI enforces, before the commit leaves the machine
 * @fires      pre-commit
 * @refuses    yes
 * @subject-in this-house
 * @enforces   family-code-style
 * @control    family-code-style StagedCodeMeetsTheFamilyStandardTest::testTheRealFixerWithTheRealConfigRefusesABadFileAndPassesAGoodOne
 */
const FIXER = 'vendor/bin/php-cs-fixer';
const CONFIG = '.php-cs-fixer.dist.php';

/** php-cs-fixer exit bits that are a verdict on the files: 4 invalid syntax, 8 needs fixing. */
const VERDICT_BITS = 4 | 8;

const USAGE = "usage: php scripts/gates/verify-code-style.php [--root=DIR]\n";
const KNOWN_OPTIONS = ['root'];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-code-style: unknown argument {$argument}\n" . USAGE);

        exit(2);
    }

    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

$root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');
if ($root === '' || ! is_dir($root)) {
    fwrite(\STDERR, "verify-code-style: no readable root at {$root}\n");

    exit(2);
}

exec('git -C ' . escapeshellarg($root) . ' diff --cached --name-only --diff-filter=ACMR -z 2>/dev/null', $output, $code);
if ($code !== 0) {
    fwrite(\STDERR, "verify-code-style: git could not list the staged files — not measured\n");

    exit(2);
}

$staged = array_values(array_filter(
    explode("\0", implode("\n", $output)),
    static fn (string $path): bool => $path !== '' && (str_ends_with($path, '.php') || str_starts_with($path, 'bin/')),
));

if ($staged === []) {
    echo "verify-code-style · no staged PHP file: nothing to judge\n";

    exit(0);
}

if (! is_file($root . '/' . FIXER) || ! is_file($root . '/' . CONFIG)) {
    fwrite(\STDERR, 'verify-code-style: ' . FIXER . ' or ' . CONFIG . " is missing (run composer install) — code style NOT measured\n");

    exit(2);
}

// Detect whether any staged file has unstaged working-tree edits (MM/AM).
$dirtyOut = [];
$dirtyCode = 0;
exec(
    'git -C ' . escapeshellarg($root) . ' diff --name-only -z -- '
    . implode(' ', array_map('escapeshellarg', $staged)) . ' 2>/dev/null',
    $dirtyOut,
    $dirtyCode,
);
$partiallyStaged = $dirtyCode === 0 && trim(implode('', $dirtyOut), "\0\r\n") !== '';

// php-cs-fixer >= 3.85 prefers `--allow-unsupported-php-version=yes` and deprecates PHP_CS_FIXER_IGNORE_ENV.
$fixCommandSource = $root . '/vendor/friendsofphp/php-cs-fixer/src/Console/Command/FixCommand.php';
$supportsUnsupportedFlag = is_file($fixCommandSource)
    && str_contains((string) @file_get_contents($fixCommandSource), 'allow-unsupported-php-version');

$fixerBin = $root . '/' . FIXER;
$envPrefix = $supportsUnsupportedFlag ? '' : 'PHP_CS_FIXER_IGNORE_ENV=1 ';
$extraFlags = ($supportsUnsupportedFlag ? ' --allow-unsupported-php-version=yes' : '') . ' --show-progress=none';

$workDir = $root;
$tempDir = null;
$report = [];
$fixerCode = 0;

try {
    if ($partiallyStaged) {
        $tempDir = sys_get_temp_dir() . '/milpa-code-style-' . bin2hex(random_bytes(6));
        if (! mkdir($tempDir, 0o700, true)) {
            fwrite(\STDERR, "verify-code-style: could not create temp directory — code style NOT measured\n");

            exit(2);
        }
        copy($root . '/' . CONFIG, $tempDir . '/' . CONFIG);
        // Create skeleton top-level directories that exist in $root so Finder::in() configs do not throw.
        foreach (['src', 'tests', 'public', 'config', 'bin', 'tools', 'scripts'] as $topDir) {
            if (is_dir($root . '/' . $topDir) && ! is_dir($tempDir . '/' . $topDir)) {
                mkdir($tempDir . '/' . $topDir, 0o755, true);
            }
        }
        foreach ($staged as $rel) {
            $dest = $tempDir . '/' . $rel;
            $parent = \dirname($dest);
            if (! is_dir($parent)) {
                mkdir($parent, 0o755, true);
            }
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open(['git', '-C', $root, 'show', ':' . $rel], $descriptors, $pipes);
            if (! \is_resource($proc)) {
                fwrite(\STDERR, "verify-code-style: could not read staged blob {$rel} — code style NOT measured\n");

                exit(2);
            }
            $blob = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) !== 0) {
                fwrite(\STDERR, "verify-code-style: git show :{$rel} failed — code style NOT measured\n");

                exit(2);
            }
            file_put_contents($dest, $blob);
        }
        $workDir = $tempDir;
    }

    $command = 'cd ' . escapeshellarg($workDir) . ' && ' . $envPrefix . escapeshellarg($fixerBin)
        . ' fix --dry-run --diff --using-cache=no --path-mode=intersection --config=' . CONFIG . $extraFlags
        . ' -- ' . implode(' ', array_map('escapeshellarg', $staged)) . ' 2>&1';
    exec($command, $report, $fixerCode);
} finally {
    if ($tempDir !== null && is_dir($tempDir)) {
        exec('rm -rf ' . escapeshellarg($tempDir));
    }
}

printf("verify-code-style · staged PHP files %d%s\n", \count($staged), $partiallyStaged ? ' (index blobs)' : '');

if ($fixerCode === 0) {
    exit(0);
}

$lines = array_values(array_filter(
    $report,
    static fn (string $line): bool => preg_match(
        '/^(Setting PHP_CS_FIXER_IGNORE_ENV|You are running PHP CS Fixer on PHP|If you need help while solving warnings|PHP needs|Current PHP|Ignoring environment|Running analysis|Parallel runner)/',
        $line,
    ) !== 1,
));

if (($fixerCode & ~VERDICT_BITS) !== 0) {
    fwrite(\STDERR, "verify-code-style: php-cs-fixer failed for its own reasons (exit {$fixerCode}) — code style NOT measured\n");
    fwrite(\STDERR, implode("\n", \array_slice($lines, -15)) . "\n");

    exit(2);
}

$offending = [];
foreach ($lines as $line) {
    if (preg_match('/^\s*\d+\)\s+(.+?)(?:\s+\(|$)/', $line, $m) === 1) {
        $candidate = trim($m[1]);
        if ($candidate !== '' && ! \in_array($candidate, $offending, true)) {
            $offending[] = $candidate;
        }
    }
}
$fixTargets = $offending !== [] ? $offending : $staged;
$quotedTargets = implode(' ', array_map('escapeshellarg', $fixTargets));
$fixCmd = $envPrefix . FIXER . ' fix' . ($supportsUnsupportedFlag ? ' --allow-unsupported-php-version=yes' : '')
    . ' --path-mode=intersection -- ' . $quotedTargets;

echo implode("\n", $lines) . "\n";
printf("\nA STAGED FILE DOES NOT MEET THE FAMILY STANDARD (php-cs-fixer exit %d).\n", $fixerCode);
printf("Fix & re-stage:\n  %s && git add -- %s\n", $fixCmd, $quotedTargets);
if ($partiallyStaged) {
    printf("Note: at least one file was partially staged; check `git diff` after fixing so you stage the exact hunks you want.\n");
}

exit(1);
