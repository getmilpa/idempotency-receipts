<?php

/**
 * This file is part of milpa/idempotency-receipts.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/idempotency-receipts
 */

declare(strict_types=1);

namespace Milpa\IdempotencyReceipts\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Milpa cuts releases with GPG-signed tags after green CI, then `gh release create`. release-please
 * must only manage release PRs here — never unsigned GitHub Releases, and never a spurious downgrade
 * PR when a release-prep commit lands on main before the signed tag exists.
 */
final class ReleasePleaseNeverSignsOrDowngradesTest extends TestCase
{
    private static function repoRoot(): string
    {
        return \dirname(__DIR__);
    }

    public function testReleasePleaseConfigSkipsGithubRelease(): void
    {
        $path = self::repoRoot() . '/.github/release-please-config.json';
        $config = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($config);
        self::assertTrue($config['skip-github-release'] ?? false, 'release-please must not create unsigned tags or GitHub Releases');
        self::assertTrue($config['bump-minor-pre-major'] ?? false);
        self::assertSame('simple', $config['packages']['.']['release-type'] ?? null);
    }

    public function testReleaseWorkflowDispatchesOnDemandAndSkipsReleasePrepCommits(): void
    {
        $path = self::repoRoot() . '/.github/workflows/release.yml';
        $yaml = (string) file_get_contents($path);

        self::assertStringContainsString('workflow_dispatch:', $yaml);
        self::assertMatchesRegularExpression('/paths-ignore:\s*\n\s*-\s*[\x27"]CHANGELOG\.md[\x27"]/', $yaml);
        self::assertMatchesRegularExpression(
            '/paths-ignore:\s*\n(?:\s*-\s*[\x27"][^\x27"]+[\x27"]\s*\n)+\s*-\s*[\x27"]\.github\/\.release-please-manifest\.json[\x27"]/',
            $yaml,
        );
        self::assertMatchesRegularExpression(
            "/if:.*github\\.event_name == 'workflow_dispatch'/s",
            $yaml,
        );
        self::assertStringContainsString("startsWith(github.event.head_commit.message, 'chore(main): release ')", $yaml);
        self::assertStringContainsString("startsWith(github.event.head_commit.message, 'chore: release ')", $yaml);
        self::assertStringNotContainsString('release-guard:', $yaml, 'release-guard runs on release: published, not from release-please');
    }
    public function testReleaseGuardStillListensForPublishedReleases(): void
    {
        $path = self::repoRoot() . '/.github/workflows/release-guard.yml';
        $yaml = (string) file_get_contents($path);

        self::assertMatchesRegularExpression('/^on:\s*\n\s*release:\s*$/m', $yaml);
        self::assertMatchesRegularExpression('/types:\s*\[published\]/', $yaml);
    }
}
