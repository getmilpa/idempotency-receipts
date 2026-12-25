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
 *
 * @fires      pre-commit
 *
 * @refuses    yes
 *
 * @subject-in this-house
 */
const CONFLICT_USAGE = "usage: php scripts/gates/verify-conflict-markers.php [--staged] [--root=DIR]\n";
const CONFLICT_KNOWN_OPTIONS = ['staged', 'root'];

require_once __DIR__ . '/lib/GateInput.php';

$options = GateInput::options($argv ?? [], CONFLICT_KNOWN_OPTIONS, CONFLICT_USAGE);

$stagedOnly = \array_key_exists('staged', $options);
$root = GateInput::root($options);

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

$checked = 0;
/** @var list<array{path: string, line: int, marker: string}> $findings */
$findings = [];

$files = GateInput::paths($root, $stagedOnly);
foreach ($files as $rel) {
    if ($stagedOnly) {
        $content = GateInput::blob($root, $rel);
    } else {
        // Historical archived evidence subdirectories are raw immutable logs.
        $full = $root . '/' . $rel;
        if (preg_match('#^\.milpa/evidence/[^/]+/#', $rel) === 1 || ! is_file($full) || is_link($full)) {
            continue;
        }
        $content = @file_get_contents($full);
        if ($content === false) {
            continue;
        }
    }
    ++$checked;
    foreach (findConflictMarkers($content) as $hit) {
        $findings[] = ['path' => $rel, 'line' => $hit['line'], 'marker' => $hit['marker']];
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
