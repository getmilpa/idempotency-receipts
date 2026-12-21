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
 * verify-commit-identity.php — every commit of this house is authored by its one identity.
 *
 *   php scripts/gates/verify-commit-identity.php [--root=DIR]               the commit being made
 *   php scripts/gates/verify-commit-identity.php [--root=DIR] --head        the HEAD commit
 *   php scripts/gates/verify-commit-identity.php [--root=DIR] --range=A..B  the commits in A..B
 *   php scripts/gates/verify-commit-identity.php --git-dir=DIR --range=A..B   the same, read from DIR
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * This is a TeamX-keyed GitHub repository: one author, `rodrigo@teamx.agency`, always (CLAUDE.md).
 * The rule lived in the pre-commit hook alone, which `--no-verify` skips, and the hook read
 * `git config user.email` — so `git commit --author=…` and `GIT_AUTHOR_EMAIL=…` both went through
 * it unseen. This reads the identity git will actually write (`git var GIT_AUTHOR_IDENT`), and CI
 * runs the same file over the pull request's own commits (greenhouse decisions/0639).
 *
 * In CI those commits are not in the checkout: `scripts/ci/resolve-identity-range.sh` fetches them
 * into a separate bare repository, and `--git-dir` points the range there. It is accepted only with
 * `--range`: the commit being made and HEAD live in the root.
 *
 * ── WHAT IT CHECKS, AND WHAT IT DOES NOT ────────────────────────────────────────────────────────
 *
 * The AUTHOR email, not the committer. Measured on 2026-12-02 over all 3193 commits of main: every
 * author is the house identity, while GitHub is the committer of every squash and merge it made
 * (99 of the last 100). Checking the committer would refuse the house's own history.
 *
 * MERGE COMMITS ARE SKIPPED in `--head` and `--range`: GitHub writes them, and the pull request's
 * own commits are what its author made. A merge with a foreign author passes; that is the declared
 * exception, not an oversight. It does not check the signature either: no required check verifies
 * it yet, and that stays prose.
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — every judged commit carries the identity (or the range holds no commit of its own, which is
 *   printed); 1 — at least one does not; 2 — git could not answer (no repository, an identity git
 *   cannot resolve, a range it cannot read), or an option is unknown.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that every commit of this house is authored rodrigo@teamx.agency, the one being made and the ones a pull request brings
 * @fires      pre-commit
 * @refuses    yes
 * @subject-in this-house
 * @enforces   signing-author-identity, commit-author-identity
 * @control    signing-author-identity EveryCommitIsAuthoredByTheHouseIdentityTest::testAnAuthorOverrideThatGitConfigWouldNotShowIsRefused
 * @control    commit-author-identity EveryCommitIsAuthoredByTheHouseIdentityTest::testARangeWithAForeignAuthorIsRefusedAndNamesTheCommit
 */
const HOUSE_IDENTITY = 'rodrigo@teamx.agency';
const ALLOWED_AUTOMATION_BOTS = [
    '41898282+github-actions[bot]@users.noreply.github.com',
    '49699333+dependabot[bot]@users.noreply.github.com',
    '55107282+release-please[bot]@users.noreply.github.com',
    '29139614+renovate[bot]@users.noreply.github.com',
];

const USAGE = "usage: php scripts/gates/verify-commit-identity.php [--root=DIR] [--allow-bots] [--head | [--git-dir=DIR] --range=A..B]\n";
const KNOWN_OPTIONS = ['root', 'head', 'range', 'git-dir', 'allow-bots'];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-commit-identity: unknown argument {$argument}\n" . USAGE);

        exit(2);
    }

    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

if (\array_key_exists('head', $options) && \array_key_exists('range', $options)) {
    fwrite(\STDERR, "verify-commit-identity: --head and --range are two different subjects; pass one\n" . USAGE);

    exit(2);
}

if (\array_key_exists('git-dir', $options) && ! \array_key_exists('range', $options)) {
    fwrite(\STDERR, "verify-commit-identity: --git-dir only reads a --range; the commit being made and HEAD live in the root\n" . USAGE);

    exit(2);
}

$allowBots = \array_key_exists('allow-bots', $options);
if ($allowBots && ! \array_key_exists('head', $options) && ! \array_key_exists('range', $options)) {
    fwrite(\STDERR, "verify-commit-identity: --allow-bots is valid only with --head or --range (local commits must use the house identity)\n" . USAGE);

    exit(2);
}

$root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');
if ($root === '' || ! is_dir($root)) {
    fwrite(\STDERR, "verify-commit-identity: no readable root at {$root}\n");

    exit(2);
}

$gitDir = $options['git-dir'] ?? null;
if ($gitDir !== null && ($gitDir === '' || ! is_dir($gitDir))) {
    fwrite(\STDERR, "verify-commit-identity: no readable --git-dir at «{$gitDir}»\n");

    exit(2);
}

/**
 * Runs git in the root (or on the given repository) and returns its stdout lines, or null when git refused.
 *
 * @param list<string> $arguments
 *
 * @return list<string>|null
 */
function git(string $root, array $arguments, ?string $gitDir = null): ?array
{
    // A separate repository is a partial clone: a missing object must fail the read, not be downloaded.
    $where = $gitDir === null ? 'git -C ' . escapeshellarg($root) : 'GIT_NO_LAZY_FETCH=1 git --git-dir=' . escapeshellarg($gitDir);
    $command = $where . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>/dev/null';
    exec($command, $output, $code);

    return $code === 0 ? array_values(array_filter($output, static fn (string $line): bool => $line !== '')) : null;
}

/**
 * The email inside a git ident line: `Name <email> 1764633600 -0600`.
 */
function emailOf(string $ident): string
{
    return preg_match('/<([^>]*)>/', $ident, $match) === 1 ? $match[1] : '';
}

/** @var list<array{string, string}> $judged [subject, email] */
$judged = [];

if (\array_key_exists('range', $options) || \array_key_exists('head', $options)) {
    if (\array_key_exists('range', $options)) {
        $range = $options['range'];
        if (! str_contains($range, '..') || str_starts_with($range, '-')) {
            fwrite(\STDERR, "verify-commit-identity: --range takes A..B, got «{$range}»\n" . USAGE);

            exit(2);
        }
        $subject = "range {$range}";
        $commits = git($root, ['rev-list', '--no-merges', '--format=%h %ae', $range], $gitDir);
    } else {
        $subject = 'HEAD';
        $commits = git($root, ['rev-list', '--no-merges', '--max-count=1', '--format=%h %ae', 'HEAD', '^HEAD^@']);
    }

    if ($commits === null) {
        fwrite(\STDERR, "verify-commit-identity: git could not read {$subject} — not measured\n");

        exit(2);
    }

    foreach ($commits as $line) {
        if (str_starts_with($line, 'commit ')) {
            continue;
        }
        [$hash, $email] = array_pad(explode(' ', $line, 2), 2, '');
        $judged[] = [$hash, $email];
    }
} else {
    $subject = 'the commit being made';
    $ident = git($root, ['var', 'GIT_AUTHOR_IDENT']);
    if ($ident === null || $ident === []) {
        fwrite(\STDERR, "verify-commit-identity: git cannot resolve the author of the commit being made — not measured\n");

        exit(2);
    }
    $judged[] = ['author', emailOf($ident[0])];
}

$allowedIdentities = array_map('strtolower', $allowBots ? [HOUSE_IDENTITY, ...ALLOWED_AUTOMATION_BOTS] : [HOUSE_IDENTITY]);
$foreign = array_values(array_filter($judged, static fn (array $row): bool => ! \in_array(strtolower($row[1]), $allowedIdentities, true)));

printf("verify-commit-identity · %s · judged %d · foreign %d\n", $subject, \count($judged), \count($foreign));

if ($judged === []) {
    printf("  no commit of its own in %s (merges are skipped): nothing to judge\n", $subject);
}

if ($foreign === []) {
    exit(0);
}

printf("\nA COMMIT IS NOT AUTHORED BY THE HOUSE IDENTITY (%s):\n\n", HOUSE_IDENTITY);
foreach ($foreign as [$what, $email]) {
    printf("  ✗ %-10s %s\n", $what, $email === '' ? '(no email)' : $email);
}
printf("\nCommit with the global git config. Never pass -c user.email, --author or GIT_AUTHOR_EMAIL here.\n");

exit(1);
