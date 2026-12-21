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
 * verify-staged-secrets-and-privacy.php — no secret file, API credential, or personal machine path enters git.
 *
 *   php scripts/gates/verify-staged-secrets-and-privacy.php --staged [--public-repo] [--root=DIR]
 *   php scripts/gates/verify-staged-secrets-and-privacy.php [--public-repo] [--range=BASE..HEAD] [--root=DIR]
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * `.gitignore` protects against accidental `git add`, not `git add -f` or a token/path pasted into
 * a source or doc file. This gate catches three leak classes before they ever enter git history:
 *
 *   1. Forbidden secret/local-state filenames (`.env`, `*.pem`, `*.key`, `*.sqlite*`, `.milpa/secrets.json`, etc.).
 *   2. High-confidence credentials on newly added lines (PEM private key headers, Anthropic/OpenAI/GitHub/AWS/Slack/Google keys).
 *   3. Personal machine paths (`/(home|Users)/<user>/`, excluding standard placeholders) on newly added lines.
 *
 * With `--public-repo` (enabled by default in the portable sibling kit), it also blocks private
 * Tailscale (`*.ts.net`), LAN (`*.local` hostnames), and private RFC1918/CGNAT IP addresses.
 *
 * LOG SAFETY: this instrument NEVER prints the matched secret value — only `file:line` and rule ID.
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — no forbidden file or leak detected;
 *   1 — at least one forbidden file or newly added leak detected;
 *   2 — unreadable root, git failure, or unknown option.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that no secret file, hardcoded credential, or local machine user path enters git
 * @fires      pre-commit
 * @refuses    yes
 * @subject-in this-house
 */
const PRIVACY_USAGE = "usage: php scripts/gates/verify-staged-secrets-and-privacy.php [--staged] [--public-repo] [--range=BASE..HEAD] [--root=DIR]\n";
const PRIVACY_KNOWN_OPTIONS = ['staged', 'public-repo', 'range', 'root'];

/**
 * Forbidden secret/local-state file patterns (relative paths inside the repo).
 *
 * @var array<string, string> rule-id => PCRE
 */
const PRIVACY_FORBIDDEN_FILES = [
    'forbidden-dotenv' => '#(?:^|/)\.env(?:\.(?!(?:example|sample|template|dist)$)[^/]+)?$#i',
    'forbidden-key-material' => '#\.(?:pem|key|p12|pfx|jks|kdbx)$#i',
    'forbidden-local-db' => '#\.(?:sqlite|sqlite3|db)$#i',
    'forbidden-local-overlay' => '#^(?:\.milpa/(?:secrets|agent)\.json|\.claude/settings\.local\.json|\.mcp\.json|\.comal/|\.aws/)#',
];

/**
 * High-confidence secret patterns checked on newly added lines only (never echoed in logs).
 *
 * @var array<string, string> rule-id => PCRE
 */
const PRIVACY_SECRET_PATTERNS = [
    'pem-private-key' => '/-----BEGIN (?:[A-Z0-9]+ )?PRIVATE KEY-----/',
    'anthropic-api-key' => '/\bsk-ant-[A-Za-z0-9_-]{20,}\b/',
    'openai-api-key' => '/\bsk-(?:proj|live)-[A-Za-z0-9_-]{20,}\b/',
    'github-token' => '/\b(?:gh[pos]_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{22,})\b/',
    'aws-access-key' => '/\bAKIA[0-9A-Z]{16}\b/',
    'slack-token' => '/\bxox[baprs]-[0-9A-Za-z-]{10,}\b/',
    'google-api-key' => '/\bAIza[0-9A-Za-z_-]{35}\b/',
];

/** Personal machine home directory paths, excluding standard generic documentation placeholders. */
const PRIVACY_LOCAL_USER_PATH = '#/(?:home|Users)/(?!(?:user|example|runner|build|ubuntu|dev|app|milpa|alice|bob|you)/)[A-Za-z0-9._-]+/#';

/** Extra leak patterns enforced on public repositories (`--public-repo`). */
const PRIVACY_PUBLIC_PATTERNS = [
    'tailscale-host' => '/\b[a-z0-9-]+\.[a-z0-9-]+\.ts\.net\b/i',
    'lan-local-host' => '/(?:https?:\/\/|[A-Za-z0-9._-]+@|\bHOST=)[a-z0-9-]+\.local(?![.\w])/i',
    'private-network-ip' => '/\b(?:192\.168\.\d{1,3}\.\d{1,3}|100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.\d{1,3}\.\d{1,3})\b/',
];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, PRIVACY_KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-staged-secrets-and-privacy: unknown argument {$argument}\n" . PRIVACY_USAGE);

        exit(2);
    }
    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

$stagedOnly = \array_key_exists('staged', $options);
$publicRepo = \array_key_exists('public-repo', $options);
$range = $options['range'] ?? null;
$root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');

if ($root === '' || ! is_dir($root)) {
    fwrite(\STDERR, "verify-staged-secrets-and-privacy: no readable root at {$root}\n");

    exit(2);
}

if ($range !== null && ($range === '' || str_starts_with($range, '-') || ! str_contains($range, '..'))) {
    fwrite(\STDERR, "verify-staged-secrets-and-privacy: invalid --range «{$range}»\n" . PRIVACY_USAGE);

    exit(2);
}

/**
 * Run a git command and capture raw stdout.
 *
 * @param list<string> $args
 *
 * @return array{code: int, out: string}
 */
function runPrivacyGit(string $root, array $args): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open(['git', '-C', $root, ...$args], $descriptors, $pipes);
    if (! \is_resource($proc)) {
        return ['code' => 2, 'out' => ''];
    }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($proc), 'out' => $out];
}

/**
 * Whether a path is a dedicated privacy-scanner canary harness exempt from content scans.
 */
function isExemptFromContentScan(string $path, bool $forUserPath): bool
{
    if (str_starts_with($path, 'scripts/lab/names-1144/')) {
        return true;
    }

    if ($forUserPath && preg_match('#^\.milpa/evidence/[^/]+/#', $path) === 1) {
        return true;
    }

    return false;
}

/** @var list<array{path: string, line: int, rule: string}> $findings */
$findings = [];

// ── 1 · Forbidden secret/local-state filenames ──────────────────────────────────────────────────
$fileListRes = $stagedOnly
    ? runPrivacyGit($root, ['diff', '--cached', '--name-only', '--diff-filter=ACMR', '-z'])
    : runPrivacyGit($root, ['ls-files', '-z']);

if ($fileListRes['code'] !== 0) {
    fwrite(\STDERR, "verify-staged-secrets-and-privacy: git could not list files — not measured\n");

    exit(2);
}

$files = array_values(array_filter(explode("\0", $fileListRes['out']), static fn (string $p): bool => $p !== ''));
foreach ($files as $rel) {
    foreach (PRIVACY_FORBIDDEN_FILES as $rule => $pattern) {
        if (preg_match($pattern, $rel) === 1) {
            $findings[] = ['path' => $rel, 'line' => 0, 'rule' => $rule];
            break;
        }
    }
}

// ── 2 · Newly added lines in unified diff (staged diff locally, commit/range diff in CI) ────────
// Force canonical a/ and b/ prefixes regardless of user git config (`diff.mnemonicPrefix`, `diff.noprefix`).
$diffConfig = ['-c', 'diff.noprefix=false', '-c', 'diff.mnemonicPrefix=false', '-c', 'core.quotePath=false'];
if ($stagedOnly) {
    $diffRes = runPrivacyGit($root, [...$diffConfig, 'diff', '--cached', '--no-color', '--no-ext-diff', '--src-prefix=a/', '--dst-prefix=b/', '-U0']);
} elseif ($range !== null) {
    $diffRes = runPrivacyGit($root, [...$diffConfig, 'diff', '--no-color', '--no-ext-diff', '--src-prefix=a/', '--dst-prefix=b/', '-U0', $range]);
} else {
    $hasParent = runPrivacyGit($root, ['rev-parse', '--verify', '-q', 'HEAD^1'])['code'] === 0;
    $diffRes = $hasParent
        ? runPrivacyGit($root, [...$diffConfig, 'diff', '--no-color', '--no-ext-diff', '--src-prefix=a/', '--dst-prefix=b/', '-U0', 'HEAD^1', 'HEAD'])
        : runPrivacyGit($root, [...$diffConfig, 'show', '--no-color', '--no-ext-diff', '--src-prefix=a/', '--dst-prefix=b/', '--format=', '-U0', 'HEAD']);
}

if ($diffRes['code'] !== 0) {
    fwrite(\STDERR, "verify-staged-secrets-and-privacy: git could not read diff — not measured\n");

    exit(2);
}

$addedLinesScanned = 0;
$currentFile = '';
$currentLine = 0;

foreach (preg_split('/\r\n|\r|\n/', $diffRes['out']) ?: [] as $rawLine) {
    if (str_starts_with($rawLine, '+++ b/')) {
        $currentFile = substr($rawLine, 6);
        $currentLine = 0;

        continue;
    }
    if (str_starts_with($rawLine, '+++ /dev/null')) {
        $currentFile = '';

        continue;
    }
    if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $rawLine, $hunk) === 1) {
        $currentLine = (int) $hunk[1];

        continue;
    }
    if ($currentFile === '' || ! str_starts_with($rawLine, '+') || str_starts_with($rawLine, '+++')) {
        continue;
    }

    $lineNumber = $currentLine++;
    $content = substr($rawLine, 1);
    ++$addedLinesScanned;

    if (! isExemptFromContentScan($currentFile, false)) {
        foreach (PRIVACY_SECRET_PATTERNS as $rule => $pattern) {
            if (preg_match($pattern, $content) === 1) {
                $findings[] = ['path' => $currentFile, 'line' => $lineNumber, 'rule' => $rule];
            }
        }
        if ($publicRepo) {
            foreach (PRIVACY_PUBLIC_PATTERNS as $rule => $pattern) {
                if (preg_match($pattern, $content) === 1) {
                    $findings[] = ['path' => $currentFile, 'line' => $lineNumber, 'rule' => $rule];
                }
            }
        }
    }

    if (! isExemptFromContentScan($currentFile, true) && preg_match(PRIVACY_LOCAL_USER_PATH, $content) === 1) {
        $findings[] = ['path' => $currentFile, 'line' => $lineNumber, 'rule' => 'local-user-path'];
    }
}

printf(
    "verify-staged-secrets-and-privacy · mode=%s%s · files %d · added-lines %d · findings %d\n",
    $stagedOnly ? 'staged' : 'commit',
    $publicRepo ? ' (public)' : '',
    \count($files),
    $addedLinesScanned,
    \count($findings),
);

if ($findings === []) {
    exit(0);
}

printf("\nSECRET OR PRIVATE MACHINE DATA DETECTED (matched values are intentionally redacted):\n\n");
foreach (\array_slice($findings, 0, 30) as $f) {
    $where = $f['line'] > 0 ? $f['path'] . ':' . $f['line'] : $f['path'];
    printf("  ✗ %-50s [%s]\n", $where, $f['rule']);
}
if (\count($findings) > 30) {
    printf("  … and %d more\n", \count($findings) - 30);
}
printf("\nRemove the secret/private file or replace the credential/machine path with a relative path or env var, then stage again.\n");

exit(1);
