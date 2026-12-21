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
 * verify-hook-ci-parity.php — the gates a commit meets locally are the gates CI judges, and back.
 *
 *   php scripts/gates/verify-hook-ci-parity.php [--root=DIR]
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * The local hook is where a gate is felt; CI is where it is enforced (`run-gates.sh` says so). The
 * two lists were kept equal by hand, and an audit on 2026-12-01 found them apart: the identity check
 * lived only in the hook, php-cs-fixer only in CI. A gate only in the hook is skipped by
 * `--no-verify`; a gate only in CI is a red that arrives an hour late. Nothing stopped the two lists
 * from drifting apart again (greenhouse decisions/0639).
 *
 * ── WHAT IT COMPARES ────────────────────────────────────────────────────────────────────────────
 *
 * The gate scripts `.githooks/pre-commit` calls (`scripts/gates/<name>.php` on a line that is not a
 * comment) against the ones `scripts/ci/run-gates.sh` runs (`run_gate <name>.php`, or the same path
 * on a line that is not a comment). It refuses:
 *
 *   1. a gate on one side only that EXCEPTIONS does not declare, with its reason;
 *   2. a declared exception that is no longer true (the gate is on both sides, on neither, or on the
 *      other side), so an exception cannot outlive its reason;
 *   3. an exception that says where else CI covers it, when that file no longer holds the command;
 *   4. a named gate whose file does not exist — `run_gate` prints SKIP for a missing script, so a
 *      misspelled gate in CI would never run and never go red;
 *   5. an empty list on either side (an empty census is a vacuous green: the parser or the file broke).
 *
 * It compares the LIST, not the order, and not what each side does with a gate's output. It does not
 * read the other hooks (`commit-msg`, `pre-push`) or the other CI workflows except where an exception
 * names them.
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — the two lists agree, up to the declared exceptions; 1 — they do not; 2 — the hook or the CI
 *   script is unreadable, or an option is unknown.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that the pre-commit hook and CI's run-gates.sh run the same gate scripts, except the exceptions it declares with their reason
 * @fires      pre-commit
 * @refuses    yes
 * @subject-in this-house
 * @enforces   hooks-ci-parity
 * @control    hooks-ci-parity TheHookAndCiRunTheSameGatesTest::testAGateOnlyInTheHookIsRefused
 */
const HOOK = '.githooks/pre-commit';
const CI_SCRIPT = 'scripts/ci/run-gates.sh';

/**
 * A gate allowed on one side only. `only-in` is the side it runs on; `covered-by` is optional and
 * names a file and a command that must still be in it — where the other side gets the check instead.
 *
 * @var array<string, array{only-in: 'pre-commit'|'run-gates', reason: string, covered-by?: array{string, string}}>
 */
const EXCEPTIONS = [
    'verify-code-style.php' => [
        'only-in' => 'pre-commit',
        'reason' => 'CI runs php-cs-fixer over the whole config finder in its own job; run-gates.sh would judge the same files twice',
        'covered-by' => ['.github/workflows/ci.yml', 'php-cs-fixer fix --dry-run'],
    ],
    'verify-commit-message.php' => [
        'only-in' => 'run-gates',
        'reason' => 'pre-commit runs before a commit message exists; locally the commit-msg hook judges the message file',
        'covered-by' => ['.githooks/commit-msg', 'verify-commit-message.php'],
    ],
];

const USAGE = "usage: php scripts/gates/verify-hook-ci-parity.php [--root=DIR]\n";
const KNOWN_OPTIONS = ['root'];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-hook-ci-parity: unknown argument {$argument}\n" . USAGE);

        exit(2);
    }

    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

$root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');

foreach ([HOOK, CI_SCRIPT] as $file) {
    if (! is_file($root . '/' . $file) || ! is_readable($root . '/' . $file)) {
        fwrite(\STDERR, "verify-hook-ci-parity: cannot read {$file} under {$root}\n");

        exit(2);
    }
}

/**
 * The lines of a shell file that are not comments.
 *
 * @return list<string>
 */
function codeLines(string $path): array
{
    $lines = preg_split('/\R/', (string) file_get_contents($path)) ?: [];

    return array_values(array_filter($lines, static fn (string $line): bool => preg_match('/^\s*#/', $line) !== 1));
}

/**
 * The gate scripts a shell file names on its code lines, with the line each is first named on.
 *
 * @return array<string, int>
 */
function gatesIn(string $path, bool $runGateForm): array
{
    $found = [];
    $number = 0;
    foreach (preg_split('/\R/', (string) file_get_contents($path)) ?: [] as $line) {
        $number++;
        if (preg_match('/^\s*#/', $line) === 1) {
            continue;
        }
        preg_match_all('#scripts/gates/([A-Za-z0-9_.-]+\.php)#', $line, $paths);
        $names = $paths[1];
        if ($runGateForm && preg_match('/^\s*run_gate\s+([A-Za-z0-9_.-]+\.php)\b/', $line, $call) === 1) {
            $names[] = $call[1];
        }
        foreach ($names as $name) {
            $found[$name] ??= $number;
        }
    }

    return $found;
}

$hook = gatesIn($root . '/' . HOOK, false);
$ci = gatesIn($root . '/' . CI_SCRIPT, true);
$sides = ['pre-commit' => $hook, 'run-gates' => $ci];
$files = ['pre-commit' => HOOK, 'run-gates' => CI_SCRIPT];

/** @var list<array{string, string}> $failures [where, why] */
$failures = [];

foreach ($sides as $side => $gates) {
    if ($gates === []) {
        $failures[] = [$files[$side], 'names no gate script — an empty list is a vacuous green, so the parser or the file broke'];
    }
    foreach ($gates as $name => $line) {
        if (! is_file($root . '/scripts/gates/' . $name)) {
            $failures[] = [$files[$side] . ':' . $line, "names scripts/gates/{$name}, which does not exist"];
        }
    }
}

foreach (array_unique([...array_keys($hook), ...array_keys($ci)]) as $name) {
    $inHook = isset($hook[$name]);
    $inCi = isset($ci[$name]);
    if ($inHook && $inCi) {
        continue;
    }
    $side = $inHook ? 'pre-commit' : 'run-gates';
    $other = $inHook ? 'run-gates' : 'pre-commit';
    $exception = EXCEPTIONS[$name] ?? null;
    if ($exception === null) {
        $failures[] = [$files[$side] . ':' . $sides[$side][$name], "{$name} runs in {$side} and not in {$other}, and no exception declares why"];
    } elseif ($exception['only-in'] !== $side) {
        $failures[] = [$files[$side] . ':' . $sides[$side][$name], "{$name} runs in {$side}, but its exception declares it only in {$exception['only-in']}"];
    }
}

foreach (EXCEPTIONS as $name => $exception) {
    $inHook = isset($hook[$name]);
    $inCi = isset($ci[$name]);
    if ($inHook && $inCi) {
        $failures[] = ['EXCEPTIONS', "{$name} is declared {$exception['only-in']}-only but runs on both sides; remove the exception"];
    } elseif (! $inHook && ! $inCi) {
        $failures[] = ['EXCEPTIONS', "{$name} is declared {$exception['only-in']}-only but runs on neither side; remove the exception"];
    }
    if (trim($exception['reason']) === '') {
        $failures[] = ['EXCEPTIONS', "{$name} is an exception with no reason"];
    }
    if (isset($exception['covered-by'])) {
        [$file, $needle] = $exception['covered-by'];
        $holds = is_file($root . '/' . $file)
            && array_filter(codeLines($root . '/' . $file), static fn (string $line): bool => str_contains($line, $needle)) !== [];
        if (! $holds) {
            $failures[] = ['EXCEPTIONS', "{$name} says {$file} covers it with «{$needle}», and that line is not there"];
        }
    }
}

printf("verify-hook-ci-parity · pre-commit %d · run-gates %d · exceptions %d\n", \count($hook), \count($ci), \count(EXCEPTIONS));

if ($failures === []) {
    foreach (EXCEPTIONS as $name => $exception) {
        printf("  ◦ %s only in %s: %s\n", $name, $exception['only-in'], $exception['reason']);
    }
    printf("\nTHE HOOK AND CI RUN THE SAME GATES, up to the exceptions declared above (decisions/0639).\n");

    exit(0);
}

printf("\nTHE HOOK AND CI DO NOT RUN THE SAME GATES:\n\n");
foreach ($failures as [$where, $why]) {
    printf("  ✗ %-32s %s\n", $where, $why);
}
printf("\nAdd the gate to the other side, or declare it in EXCEPTIONS with the reason it belongs to one side only.\n");

exit(1);
