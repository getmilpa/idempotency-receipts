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
 * verify-conflict-markers.php — no unresolved git merge conflict markers enter the repository.
 *
 *   php scripts/gates/verify-conflict-markers.php --staged [--root=DIR]
 *   php scripts/gates/verify-conflict-markers.php [--root=DIR]
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * Unresolved merge conflict markers (`<<<<<<<`, `|||||||`, `=======`, `>>>>>>>`) in Markdown,
 * YAML, JSON, shell scripts, or PHP comments pass `php -l` and style checks undetected.
 *
 * Bare `=======` is a valid Setext Markdown H1 underline, so `=======` and `|||||||` are flagged
 * ONLY inside an open `<<<<<<<` conflict block, while `<<<<<<<` and `>>>>>>>` at column 0 are
 * always refused. Binary blobs (NUL byte in the first 8 KB) are skipped.
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — no unresolved conflict markers found;
 *   1 — at least one conflict marker found;
 *   2 — unreadable root, git failure, or unknown option.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that no staged or live tracked file contains unresolved git merge conflict markers
 * @fires      pre-commit
 * @refuses    yes
 * @subject-in this-house
 */
const CONFLICT_USAGE = "usage: php scripts/gates/verify-conflict-markers.php [--staged] [--root=DIR]\n";
const CONFLICT_KNOWN_OPTIONS = ['staged', 'root'];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, CONFLICT_KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-conflict-markers: unknown argument {$argument}\n" . CONFLICT_USAGE);

        exit(2);
    }
    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

$stagedOnly = \array_key_exists('staged', $options);
$root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');
if ($root === '' || ! is_dir($root)) {
    fwrite(\STDERR, "verify-conflict-markers: no readable root at {$root}\n");

    exit(2);
}

/**
 * Scan one blob for unresolved git conflict markers.
 *
 * @return list<array{line: int, marker: string}>
 */
function findConflictMarkers(string $content): array
{
    if (str_contains(substr($content, 0, 8192), "\0")) {
        return [];
    }

    $hits = [];
    $inConflict = false;
    $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];

    foreach ($lines as $index => $line) {
        $lineNumber = $index + 1;
        if (preg_match('/^<{7}(?: |$)/', $line) === 1) {
            $hits[] = ['line' => $lineNumber, 'marker' => '<<<<<<<'];
            $inConflict = true;

            continue;
        }
        if (preg_match('/^>{7}(?: |$)/', $line) === 1) {
            $hits[] = ['line' => $lineNumber, 'marker' => '>>>>>>>'];
            $inConflict = false;

            continue;
        }
        if ($inConflict && preg_match('/^\|{7}(?: |$)/', $line) === 1) {
            $hits[] = ['line' => $lineNumber, 'marker' => '|||||||'];

            continue;
        }
        if ($inConflict && $line === '=======') {
            $hits[] = ['line' => $lineNumber, 'marker' => '======='];
        }
    }

    return $hits;
}

/**
 * Read a file list separated by NUL from git.
 *
 * @param list<string> $gitArgs
 *
 * @return list<string>|null
 */
function gitFileList(string $root, array $gitArgs): ?array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open(['git', '-C', $root, ...$gitArgs], $descriptors, $pipes);
    if (! \is_resource($proc)) {
        return null;
    }
    $raw = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0) {
        return null;
    }

    return array_values(array_filter(explode("\0", $raw), static fn (string $p): bool => $p !== ''));
}

$checked = 0;
/** @var list<array{path: string, line: int, marker: string}> $findings */
$findings = [];

if ($stagedOnly) {
    $paths = gitFileList($root, ['diff', '--cached', '--name-only', '--diff-filter=ACMR', '-z']);
    if ($paths === null) {
        fwrite(\STDERR, "verify-conflict-markers: git could not list staged files — not measured\n");

        exit(2);
    }

    foreach ($paths as $rel) {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['git', '-C', $root, 'show', ':' . $rel], $descriptors, $pipes);
        if (! \is_resource($proc)) {
            continue;
        }
        $blob = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($proc) !== 0) {
            continue;
        }
        ++$checked;
        foreach (findConflictMarkers($blob) as $hit) {
            $findings[] = ['path' => $rel, 'line' => $hit['line'], 'marker' => $hit['marker']];
        }
    }
} else {
    $paths = gitFileList($root, ['ls-files', '-z']);
    if ($paths === null) {
        fwrite(\STDERR, "verify-conflict-markers: git could not list tracked files — not measured\n");

        exit(2);
    }

    foreach ($paths as $rel) {
        // Historical archived evidence subdirectories are raw immutable logs.
        if (preg_match('#^\.milpa/evidence/[^/]+/#', $rel) === 1) {
            continue;
        }
        $full = $root . '/' . $rel;
        if (! is_file($full) || is_link($full)) {
            continue;
        }
        $content = @file_get_contents($full);
        if ($content === false) {
            continue;
        }
        ++$checked;
        foreach (findConflictMarkers($content) as $hit) {
            $findings[] = ['path' => $rel, 'line' => $hit['line'], 'marker' => $hit['marker']];
        }
    }
}

printf("verify-conflict-markers · mode=%s · checked %d · markers %d\n", $stagedOnly ? 'staged' : 'tree', $checked, \count($findings));

if ($findings === []) {
    exit(0);
}

printf("\nUNRESOLVED MERGE CONFLICT MARKERS:\n\n");
foreach (\array_slice($findings, 0, 30) as $f) {
    printf("  ✗ %s:%d  (%s)\n", $f['path'], $f['line'], $f['marker']);
}
if (\count($findings) > 30) {
    printf("  … and %d more\n", \count($findings) - 30);
}
printf("\nResolve the merge conflict completely, remove all conflict markers, and stage again.\n");

exit(1);
