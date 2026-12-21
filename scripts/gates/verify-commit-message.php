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
 * verify-commit-message.php — public commit subjects are in English and carry a documented house prefix.
 *
 *   php scripts/gates/verify-commit-message.php --file=PATH
 *   php scripts/gates/verify-commit-message.php --head [--root=DIR]
 *   php scripts/gates/verify-commit-message.php --range=BASE..HEAD [--root=DIR] [--git-dir=DIR]
 *
 * ── WHY ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * CLAUDE.md requires public commit messages in English and CONTRIBUTING.md specifies the prefixes the
 * house uses (`feat:`, `fix:`, `docs:`, `chore:`, `test:`, `ci:`, `build:`, `refactor:`, `perf:`,
 * `style:`, `revert:`, `decision:`, `evidence:`, `decision+evidence:`, `board:`, `lab:`, `frame:`,
 * `measure:`, `decide:`, `close:`, `security:`, `audit:`, or numbered `decision NNNN:` / `evidence NNNN:`).
 * Until now, `.githooks/commit-msg` and `message-gate.yml` checked assistant attribution only. This
 * gate enforces both language and prefix locally in `commit-msg` and in CI over the PR's own commit
 * range, skipping merge commits (greenhouse decisions/0644, step 2 of decisions/0637).
 *
 * ── EXIT CODES (decisions/0229) ─────────────────────────────────────────────────────────────────
 *
 *   0 — every judged commit subject is in English and uses a documented prefix;
 *   1 — at least one subject lacks a documented prefix or uses Spanish;
 *   2 — git or the message file could not be read, or arguments are invalid.
 *
 * THE CONTRACT OF THIS INSTRUMENT (greenhouse decisions/0229):
 *
 * @guards     that public commit subjects are written in English and carry a documented house prefix
 * @fires      commit-msg
 * @refuses    yes
 * @subject-in this-house
 * @enforces   commit-language-english, commit-subject-english, commit-subject-prefix
 * @control    commit-language-english EveryCommitMessageIsEnglishWithADocumentedPrefixTest::testSpanishDiacriticsAndSpanishWordsAreRefused
 * @control    commit-subject-english EveryCommitMessageIsEnglishWithADocumentedPrefixTest::testSpanishDiacriticsAndSpanishWordsAreRefused
 * @control    commit-subject-prefix EveryCommitMessageIsEnglishWithADocumentedPrefixTest::testMissingPrefixIsRefused
 */
const MSG_USAGE = "usage: php scripts/gates/verify-commit-message.php (--file=PATH | --head | --range=BASE..HEAD) [--root=DIR] [--git-dir=DIR]\n";
const MSG_KNOWN_OPTIONS = ['file', 'head', 'range', 'root', 'git-dir'];

/**
 * Allowed subject prefixes, measured against recent history on `main` (decisions/0644).
 * Git-generated merge/revert/fixup/squash subjects are accepted as-is.
 */
const MSG_PREFIX_PATTERN = '/^(?:'
    . '(?:feat|fix|docs|chore|refactor|test|ci|style|perf|build|revert|decision|evidence|decision\+evidence|board|lab|frame|measure|decide|close|security|audit)'
    . '(?:\([a-z0-9._\/+-]+\))?!?: \S'
    . '|(?:decision|evidence)\s+\d{4}(?:\s*\+\s*(?:decision|evidence)\s+\d{4})?(?:\s*\([^)]+\))?: \S'
    . '|Merge\s+(?:pull request|branch)\b'
    . '|Revert\s+"'
    . '|(?:fixup|squash)!\s+\S'
    . ')/';

const MSG_LOCAL_EXEMPT_PATTERN = '/^(?:Merge\s+(?:pull request|branch)\b|Revert\s+"|(?:fixup|squash)!\s+)/';
const MSG_CI_DISALLOWED_EXEMPT_PATTERN = '/^(?:Merge\s+(?:pull request|branch)\b|(?:fixup|squash)!\s+)/';

const MSG_SPANISH_CHARS_PATTERN = '/[áéíóúñüÁÉÍÓÚÑÜ¿¡]/u';

const MSG_SPANISH_WORDS_PATTERN = '/\b(?:'
    . 'el|la|los|las|del|al|para|con|sin|por|que|como|sobre|entre|hacia|desde|pero|cuando|donde|también|según|'
    . 'agrega|agregar|añade|añadir|arregla|arreglar|corrige|corregir|actualiza|actualizar|elimina|eliminar|'
    . 'cierra|cerrar|mide|medir|verifica|verificar|publica|publicar|fusiona|fusionar|cambia|cambiar|'
    . 'nuevo|nueva|nuevos|nuevas|regla|reglas|compuerta|compuertas|prueba|pruebas|evidencia|decisión|casa|ensayo|puerta'
    . ')\b/iu';

/**
 * Co-author addresses admitted by this house (aligned with `milpa/devtools` MessageGate + family bots).
 */
const MSG_ADMITTED_COAUTHORS = [
    'rodrigo@teamx.agency',
    '41898282+github-actions[bot]@users.noreply.github.com',
    '49699333+dependabot[bot]@users.noreply.github.com',
    '55107282+release-please[bot]@users.noreply.github.com',
    '29139614+renovate[bot]@users.noreply.github.com',
];

/** Generator link targets admitted by this house (aligned with `milpa/devtools` MessageGate). */
const MSG_ADMITTED_GENERATORS = [
    'github.com/googleapis/release-please',
    'mend.io/renovate',
];

$options = [];
foreach (\array_slice($argv, 1) as $argument) {
    $name = str_starts_with($argument, '--') ? explode('=', substr($argument, 2), 2)[0] : '';
    if (! \in_array($name, MSG_KNOWN_OPTIONS, true)) {
        fwrite(\STDERR, "verify-commit-message: unknown argument {$argument}\n" . MSG_USAGE);

        exit(2);
    }

    $options[$name] = explode('=', $argument, 2)[1] ?? '';
}

$modes = array_intersect(['file', 'head', 'range'], array_keys($options));
if (\count($modes) !== 1) {
    fwrite(\STDERR, "verify-commit-message: pass exactly one of --file=PATH, --head, or --range=BASE..HEAD\n" . MSG_USAGE);

    exit(2);
}

$mode = array_values($modes)[0];

if (\array_key_exists('git-dir', $options) && $mode !== 'range') {
    fwrite(\STDERR, "verify-commit-message: --git-dir may only be used with --range\n" . MSG_USAGE);

    exit(2);
}

/**
 * Clean a raw commit message file by stripping `#` comment lines and anything below git's scissor line.
 */
function cleanMessageFromFile(string $contents): string
{
    $kept = [];
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        if (str_starts_with($line, '# ------------------------ >8 ------------------------')) {
            break;
        }
        if (str_starts_with(ltrim($line), '#')) {
            continue;
        }
        $kept[] = $line;
    }

    return implode("\n", $kept);
}

/**
 * Extract the subject line from a cleaned commit message.
 */
function subjectFromMessage(string $message): string
{
    foreach (preg_split('/\R/', $message) ?: [] as $line) {
        $trimmed = trim($line);
        if ($trimmed !== '') {
            return $trimmed;
        }
    }

    return '';
}

/**
 * Strip conventional prefix from a subject so `fix: Generated with ...` is caught too.
 */
function withoutConventionalPrefix(string $subject): string
{
    return preg_replace('/^\s*[a-z+]+(?:\([^)]*\))?!?:\s*/i', '', $subject) ?? $subject;
}

/**
 * Whether a link target belongs to a generator admitted by the house.
 */
function isAdmittedGenerator(string $target): bool
{
    $target = strtolower(preg_replace('~^www\.~i', '', $target) ?? $target);
    foreach (MSG_ADMITTED_GENERATORS as $admitted) {
        if ($target === $admitted || str_starts_with($target, $admitted . '/') || str_starts_with($target, $admitted . '#')) {
            return true;
        }
    }

    return false;
}

/**
 * Attribution, generator signature, and session reference checks (full parity with MessageGate).
 * Never repeats the offending line content in output.
 *
 * @return list<string>
 */
function attributionProblems(string $message): array
{
    $problems = [];
    $lines = preg_split('/\r\n|\r|\n/', $message) ?: [];

    foreach ($lines as $index => $rawLine) {
        $number = $index + 1;
        $line = str_replace("\u{00A0}", ' ', $rawLine);

        if (preg_match_all('/co-authored-by\s*:(.*?)(?=co-authored-by\s*:|$)/i', $line, $trailers) > 0) {
            foreach ($trailers[1] as $named) {
                $address = preg_match('/<\s*([^<>\s]+)\s*>/', $named, $m) === 1 ? strtolower($m[1]) : '';
                if (! \in_array($address, MSG_ADMITTED_COAUTHORS, true)) {
                    $problems[] = "line {$number}: co-author trailer for an identity this house does not list";
                    break;
                }
            }
        }

        $candidate = $index === 0 ? withoutConventionalPrefix($line) : $line;
        $links = preg_match_all('~generated[\s-]+(?:with|by)\s+\[[^\]]*\]\(\s*(?:https?://)?([^)\s]*)~i', $candidate, $linked);
        if ($links > 0) {
            foreach ($linked[1] as $target) {
                if (! isAdmittedGenerator($target)) {
                    $problems[] = "line {$number}: assistant/generator signature is forbidden in commit messages";
                    break;
                }
            }
        } elseif (preg_match('/^(?:<[^>]*>|[^A-Za-z0-9<])*(?:Generated|GENERATED)[\s-]+(?i:with|by)\b/', $candidate) === 1) {
            $problems[] = "line {$number}: assistant/generator signature is forbidden in commit messages";
        } elseif (preg_match('/noreply@anthropic\.com/i', $line) === 1) {
            $problems[] = "line {$number}: assistant attribution email is forbidden in commit messages";
        }

        if (
            preg_match('/^\s*(?:[A-Za-z0-9_]+-)+session(?:-(?:id|url|link))?\s*:/i', $line) === 1
            || preg_match('~https?://[^\s<>()\[\]"\'`]*/session[_-][A-Za-z0-9][A-Za-z0-9_-]{7,}~i', $line) === 1
        ) {
            $problems[] = "line {$number}: session trailer or session link is forbidden in commit messages";
        }
    }

    return $problems;
}

/**
 * Reasons a commit subject is rejected, or an empty list when valid.
 *
 * @return list<string>
 */
function subjectProblems(string $subject, bool $strictCi): array
{
    if ($subject === '') {
        return ['empty commit subject'];
    }

    if ($strictCi) {
        if (preg_match(MSG_CI_DISALLOWED_EXEMPT_PATTERN, $subject) === 1) {
            return ['non-merge commit uses fixup!/squash! or Merge prefix — squash or rewrite before merging'];
        }
        if (preg_match('/^Revert\s+"(.+)"$/', $subject, $rev) === 1) {
            $plain = (string) preg_replace('/`[^`]*`/', ' ', $rev[1]);
            if (preg_match(MSG_SPANISH_CHARS_PATTERN, $plain) === 1) {
                return ['commit subject contains Spanish diacritics/punctuation — public commit messages must be in English'];
            }
            if (preg_match(MSG_SPANISH_WORDS_PATTERN, $plain, $match) === 1) {
                return ["commit subject contains Spanish word «{$match[0]}» — public commit messages must be in English"];
            }

            return [];
        }
    } elseif (preg_match(MSG_LOCAL_EXEMPT_PATTERN, $subject) === 1) {
        return [];
    }

    $problems = [];

    if (preg_match(MSG_PREFIX_PATTERN, $subject) !== 1) {
        $problems[] = 'missing documented prefix (use feat:, fix:, docs:, chore:, test:, ci:, decision:, evidence:, board:, etc.)';
    }

    // Strip inline code spans so an identifier or filename inside backticks does not trigger the language check.
    $plain = (string) preg_replace('/`[^`]*`/', ' ', $subject);

    if (preg_match(MSG_SPANISH_CHARS_PATTERN, $plain) === 1) {
        $problems[] = 'commit subject contains Spanish diacritics/punctuation — public commit messages must be in English';
    } elseif (preg_match(MSG_SPANISH_WORDS_PATTERN, $plain, $match) === 1) {
        $problems[] = "commit subject contains Spanish word «{$match[0]}» — public commit messages must be in English";
    }

    // Prevent backtick-only stuffing like `feat: \`todo en español\`` from emptying the subject description.
    $descOnly = trim((string) preg_replace('/`[^`]*`/', ' ', withoutConventionalPrefix($subject)));
    if ($problems === [] && str_contains($subject, '`') && preg_match('/[A-Za-z]/', $descOnly) !== 1) {
        $problems[] = 'commit subject description cannot live entirely inside backticks — explain the change in English';
    }

    return $problems;
}

/**
 * Run a git command without lazy-fetching missing objects, preserving raw stdout.
 *
 * @return array{code: int, raw: string}
 */
function runGitRaw(string $command): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open('GIT_NO_LAZY_FETCH=1 ' . $command, $descriptors, $pipes);
    if (! \is_resource($proc)) {
        return ['code' => 2, 'raw' => ''];
    }
    $raw = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($proc), 'raw' => $raw];
}

/**
 * Parse `%h%x1f%B%x1e` records returned by git log.
 *
 * @return list<array{label: string, subject: string, message: string}>
 */
function parseCommitRecords(string $raw): array
{
    $entries = [];
    foreach (explode("\x1e", $raw) as $record) {
        $record = ltrim($record, "\r\n");
        if ($record === '') {
            continue;
        }
        [$sha, $body] = array_pad(explode("\x1f", $record, 2), 2, '');
        $sha = trim($sha);
        if ($sha === '') {
            continue;
        }
        $entries[] = [
            'label' => $sha,
            'subject' => subjectFromMessage($body),
            'message' => rtrim($body),
        ];
    }

    return $entries;
}

/** @var list<array{label: string, subject: string, message: string}> */
$entries = [];
$strictCi = $mode !== 'file';

if ($mode === 'file') {
    $path = $options['file'];
    if ($path === '' || ! is_file($path)) {
        fwrite(\STDERR, "verify-commit-message: unreadable message file {$path}\n");

        exit(2);
    }

    $cleaned = cleanMessageFromFile((string) file_get_contents($path));
    $entries[] = [
        'label' => basename($path),
        'subject' => subjectFromMessage($cleaned),
        'message' => $cleaned,
    ];
} else {
    $root = rtrim($options['root'] ?? \dirname(__DIR__, 2), '/');
    if ($root === '' || ! is_dir($root)) {
        fwrite(\STDERR, "verify-commit-message: no readable root at {$root}\n");

        exit(2);
    }

    if ($mode === 'range') {
        $range = $options['range'];
        if ($range === '' || str_starts_with($range, '-') || ! str_contains($range, '..')) {
            fwrite(\STDERR, "verify-commit-message: invalid range «{$range}»; expected BASE..HEAD\n");

            exit(2);
        }

        $gitTarget = '-C ' . escapeshellarg($root);
        if (\array_key_exists('git-dir', $options)) {
            $gitDir = rtrim($options['git-dir'], '/');
            if ($gitDir === '' || ! is_dir($gitDir)) {
                fwrite(\STDERR, "verify-commit-message: no readable git-dir at {$gitDir}\n");

                exit(2);
            }
            $gitTarget = '--git-dir=' . escapeshellarg($gitDir);
        }

        $res = runGitRaw(\sprintf('git %s log --no-merges --format=%s %s', $gitTarget, escapeshellarg('%h%x1f%B%x1e'), escapeshellarg($range)));
        if ($res['code'] !== 0) {
            fwrite(\STDERR, "verify-commit-message: git could not read range {$range} — not measured\n");

            exit(2);
        }

        $entries = parseCommitRecords($res['raw']);
    } else {
        // Verify HEAD exists; if HEAD itself is a merge commit (has a 2nd parent), skip it cleanly
        // without walking backwards onto an ancestor commit.
        $headCheck = runGitRaw(\sprintf('git -C %s rev-parse --verify -q HEAD', escapeshellarg($root)));
        if ($headCheck['code'] !== 0) {
            fwrite(\STDERR, "verify-commit-message: git could not read HEAD — not measured\n");

            exit(2);
        }
        $isMerge = runGitRaw(\sprintf('git -C %s rev-parse --verify -q HEAD^2', escapeshellarg($root)))['code'] === 0;
        if (! $isMerge) {
            $res = runGitRaw(\sprintf('git -C %s log -1 --format=%s HEAD', escapeshellarg($root), escapeshellarg('%h%x1f%B%x1e')));
            if ($res['code'] !== 0) {
                fwrite(\STDERR, "verify-commit-message: git could not read HEAD — not measured\n");

                exit(2);
            }
            $entries = parseCommitRecords($res['raw']);
        }
    }
}

$failures = [];
foreach ($entries as $entry) {
    foreach (subjectProblems($entry['subject'], $strictCi) as $why) {
        $failures[] = [$entry['label'], $entry['subject'], $why, true];
    }
    foreach (attributionProblems($entry['message']) as $why) {
        $failures[] = [$entry['label'], '', $why, false];
    }
}

printf("COMMIT MESSAGES — English subjects, documented prefixes, and zero assistant attribution (decisions/0644)\n\n");
printf("  judged %d commit(s) · violations %d\n", \count($entries), \count($failures));

if ($entries === []) {
    printf("\nNOTHING TO JUDGE (merge commit or empty range; merges are skipped).\n");

    exit(0);
}

if ($failures === []) {
    printf("\nEVERY COMMIT SUBJECT IS IN ENGLISH, CARRIES A DOCUMENTED PREFIX, AND HAS ZERO ASSISTANT ATTRIBUTION.\n");

    exit(0);
}

printf("\nCOMMIT MESSAGE VIOLATIONS:\n\n");
foreach ($failures as [$label, $subject, $why, $showSubject]) {
    printf("  ✗ %-12s %s\n", $label, $why);
    if ($showSubject) {
        printf("               subject: %s\n", $subject);
    }
}
printf("\nWrite public commit subjects in English with a documented prefix (e.g. feat:, fix:, docs:, chore:, decision:, evidence:)\n");
printf("and keep commit messages free of assistant/generator attribution, unlisted Co-Authored-By trailers, or session links.\n");

exit(1);
