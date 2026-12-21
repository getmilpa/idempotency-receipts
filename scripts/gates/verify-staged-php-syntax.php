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
 * verify-staged-php-syntax.php — every staged or live PHP file parses cleanly (`php -l`).
 *
 *   php scripts/gates/verify-staged-php-syntax.php --staged [--root=DIR]
 *   php scripts/gates/verify-staged-php-syntax.php [--root=DIR]
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * `ci.yml` previously linted only `src/`, `public/`, `config/`, `tests/` and `bin/coa` — leaving
 * `scripts/gates/`, `scripts/security/`, `scripts/ci/`, `tools/`, and `bin/mcp-server.php`
 * unchecked until runtime. Locally, staging a broken hunk while editing the working tree could
 * also slip past working-tree linters.
 *
 * In `--staged` mode (used by `pre-commit`), this pipes each staged blob directly from git's
 * index (`git show :PATH`) into `php -l` so working-tree edits cannot hide a broken staged blob.
 * Without `--staged` (used by `run-gates.sh` in CI), it lints every live PHP file across the tree.
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — every judged PHP file has valid syntax (or none was staged);
 *   1 — at least one PHP file failed `php -l`;
 *   2 — unreadable root, git failure in `--staged` mode, or unknown option.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that every staged or live PHP file parses cleanly with php -l
 * @fires      pre-commit
 * @refuses    yes
 * @subject-in this-house
 */
const SYNTAX_USAGE = "usage: php scripts/gates/verify-staged-php-syntax.php [--staged] [--root=DIR]\n";
const SYNTAX_KNOWN_OPTIONS = ['staged', 'root'];
const SYNTAX_SCAN_DIRS = ['src', 'tests', 'config', 'public', 'tools', 'bin', 'scripts/gates', 'scripts/security', 'scripts/ci'];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, SYNTAX_KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-staged-php-syntax: unknown argument {$argument}\n" . SYNTAX_USAGE);

        exit(2);
    }
    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

$stagedOnly = \array_key_exists('staged', $options);
$root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');
if ($root === '' || ! is_dir($root)) {
    fwrite(\STDERR, "verify-staged-php-syntax: no readable root at {$root}\n");

    exit(2);
}

/**
 * Whether a relative path is a PHP file (or an extensionless PHP binary under `bin/`).
 */
function isPhpTarget(string $relPath, string $content): bool
{
    if (str_ends_with($relPath, '.php')) {
        return true;
    }

    if (str_starts_with($relPath, 'bin/')) {
        $head = substr($content, 0, 256);

        return str_contains($head, '<?php') || preg_match('/^#!.*\bphp\b/m', $head) === 1;
    }

    return false;
}

/**
 * Lint PHP source via `php -l` on stdin so we judge the exact staged blob.
 */
function lintPhpSource(string $source): ?string
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open([\PHP_BINARY, '-l'], $descriptors, $pipes);
    if (! \is_resource($process)) {
        return 'failed to invoke php -l';
    }

    fwrite($pipes[0], $source);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($process);

    if ($code === 0) {
        return null;
    }

    $message = trim($stderr !== '' ? $stderr : $stdout);
    $firstLine = strtok($message, "\r\n");

    return $firstLine !== false && $firstLine !== '' ? $firstLine : "php -l exited {$code}";
}

$checked = 0;
/** @var list<array{path: string, error: string}> $failures */
$failures = [];

if ($stagedOnly) {
    $output = [];
    $code = 0;
    exec('git -C ' . escapeshellarg($root) . ' diff --cached --name-only --diff-filter=ACMR -z 2>/dev/null', $output, $code);
    if ($code !== 0) {
        fwrite(\STDERR, "verify-staged-php-syntax: git could not list staged files — not measured\n");

        exit(2);
    }

    $paths = array_values(array_filter(
        explode("\0", implode("\n", $output)),
        static fn (string $p): bool => $p !== '' && (str_ends_with($p, '.php') || str_starts_with($p, 'bin/')),
    ));

    foreach ($paths as $rel) {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['git', '-C', $root, 'show', ':' . $rel], $descriptors, $pipes);
        if (! \is_resource($proc)) {
            fwrite(\STDERR, "verify-staged-php-syntax: could not read staged blob {$rel}\n");

            exit(2);
        }
        $blob = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $showCode = proc_close($proc);
        if ($showCode !== 0) {
            continue;
        }
        if (! isPhpTarget($rel, $blob)) {
            continue;
        }

        ++$checked;
        $error = lintPhpSource($blob);
        if ($error !== null) {
            $failures[] = ['path' => $rel, 'error' => $error];
        }
    }
} else {
    foreach (SYNTAX_SCAN_DIRS as $dir) {
        $base = $root . '/' . $dir;
        if (! is_dir($base)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }
            $rel = ltrim(str_replace($root, '', $file->getPathname()), '/');
            if (! str_ends_with($rel, '.php') && ! str_starts_with($rel, 'bin/')) {
                continue;
            }
            $content = (string) @file_get_contents($file->getPathname());
            if (! isPhpTarget($rel, $content)) {
                continue;
            }

            ++$checked;
            $error = lintPhpSource($content);
            if ($error !== null) {
                $failures[] = ['path' => $rel, 'error' => $error];
            }
        }
    }
}

printf("verify-staged-php-syntax · mode=%s · checked %d · errors %d\n", $stagedOnly ? 'staged' : 'tree', $checked, \count($failures));

if ($failures === []) {
    exit(0);
}

printf("\nPHP SYNTAX ERRORS DETECTED:\n\n");
foreach ($failures as $failure) {
    printf("  ✗ %s\n    %s\n", $failure['path'], $failure['error']);
}
printf("\nFix the syntax error(s), verify with `php -l <file>`, and stage again.\n");

exit(1);
