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
 * index (`git cat-file blob :PATH`) into `php -l` so working-tree edits cannot hide a broken staged blob.
 * Without `--staged` (used by `run-gates.sh` in CI), it lints every live PHP file across the tree, a batch
 * per process: one process per file took 24-45 s in milpa/app-runtime. A batch only ever saves time. It can
 * pass its files when PHP answers for each of them, and any doubt sends them back to be judged one by one.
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
 *
 * @fires      pre-commit
 *
 * @refuses    yes
 *
 * @subject-in this-house
 */
const SYNTAX_USAGE = "usage: php scripts/gates/verify-staged-php-syntax.php [--staged] [--root=DIR]\n";
const SYNTAX_KNOWN_OPTIONS = ['staged', 'root'];
const SYNTAX_BATCH = 100;
const SYNTAX_SCAN_DIRS = ['src', 'tests', 'config', 'public', 'tools', 'bin', 'scripts/gates', 'scripts/security', 'scripts/ci'];

require_once __DIR__ . '/lib/GateInput.php';

$options = GateInput::options($argv ?? [], SYNTAX_KNOWN_OPTIONS, SYNTAX_USAGE);

$stagedOnly = \array_key_exists('staged', $options);
$root = GateInput::root($options);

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

    return $firstLine !== false ? $firstLine : "php -l exited {$code}";
}

/**
 * Whether one `php -l` answers, file by file and in order, that all these files parse.
 *
 * PHP reads several files per process since 8.3; before that it reads the first and exits 0. So the exit code
 * is not the answer: the output must be one clean line per file and nothing else. An error, a notice, a path
 * PHP could not open or a missing line all return false, and the caller judges each file alone.
 *
 * @param list<string> $paths
 */
function everyFileParses(array $paths): bool
{
    if (\PHP_VERSION_ID < 80300) {
        return false;
    }
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
    ];
    $process = proc_open([\PHP_BINARY, '-l', ...$paths], $descriptors, $pipes);
    if (! \is_resource($process)) {
        return false;
    }
    $answer = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $clean = implode('', array_map(static fn (string $path): string => "No syntax errors detected in {$path}\n", $paths));

    return proc_close($process) === 0 && $answer === $clean;
}

/**
 * Yield exactly the staged PHP candidates or the live sources in the configured directories.
 *
 * @return Generator<string, string>
 */
function syntaxSources(string $root, bool $staged): Generator
{
    if ($staged) {
        foreach (GateInput::stagedPhp($root) as $rel) {
            yield $rel => GateInput::blob($root, $rel);
        }

        return;
    }

    foreach (GateInput::files($root, SYNTAX_SCAN_DIRS, includeFixtures: true) as $rel => $dir) {
        if (str_ends_with($rel, '.php') || $dir === 'bin') {
            yield $rel => (string) file_get_contents($root . '/' . $rel);
        }
    }
}

/** @var array<string, string> $targets relative path => the source this mode judges */
$targets = [];
foreach (syntaxSources($root, $stagedOnly) as $rel => $content) {
    if (isPhpTarget($rel, $content)) {
        $targets[$rel] = $content;
    }
}

$checked = \count($targets);
/** @var list<array{path: string, error: string}> $failures */
$failures = [];

foreach (array_chunk($targets, SYNTAX_BATCH, true) as $batch) {
    // A staged blob is not a file on disk, so the index has no batches.
    if (! $stagedOnly && everyFileParses(array_map(static fn (string $rel): string => $root . '/' . $rel, array_keys($batch)))) {
        continue;
    }
    foreach ($batch as $rel => $content) {
        $error = lintPhpSource($content);
        if ($error !== null) {
            $failures[] = ['path' => $rel, 'error' => $error];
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
