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
 * Input shared by the portable gates. A sibling can run these before Composer is installed.
 * A failed read is unmeasured (2). An empty, successfully read blob is still a real input.
 */
final class GateInput
{
    /**
     * @param list<string> $arguments
     * @param list<string> $known
     *
     * @return array<string, string>
     */
    public static function options(array $arguments, array $known, string $usage): array
    {
        $options = [];
        foreach (\array_slice($arguments, 1) as $argument) {
            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, '');
            if (! str_starts_with($argument, '--') || ! \in_array($name, $known, true)) {
                self::unmeasured("unknown argument {$argument}\n" . $usage);
            }
            $options[$name] = $value;
        }

        return $options;
    }

    /** @param array<string, string> $options */
    public static function root(array $options): string
    {
        $root = rtrim($options['root'] ?? \dirname(__DIR__, 3), '/');
        if ($root === '' || ! is_dir($root)) {
            self::unmeasured("no readable root at {$root}\n");
        }

        return $root;
    }

    public static function unmeasured(string $message): never
    {
        fwrite(\STDERR, pathinfo($_SERVER['SCRIPT_NAME'], \PATHINFO_FILENAME) . ': ' . $message);

        exit(2);
    }

    /**
     * Keep stdout byte-for-byte. Line-based readers can corrupt both Git paths and blobs.
     *
     * @param list<string> $args
     */
    public static function git(string $root, array $args): ?string
    {
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        ];
        $process = proc_open(['git', '-C', $root, ...$args], $descriptors, $pipes);
        if (! \is_resource($process)) {
            return null;
        }
        $raw = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 && $raw !== false ? $raw : null;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public static function paths(string $root, bool $staged, array $paths = []): array
    {
        $command = $staged ? ['diff', '--cached', '--name-only', '--diff-filter=ACMR'] : ['ls-files'];
        $raw = self::git($root, [...$command, '-z', '--', ...$paths])
            ?? self::unmeasured("git could not list files — not measured\n");

        return array_values(array_filter(explode("\0", $raw), static fn (string $path): bool => $path !== ''));
    }

    public static function blob(string $root, string $path): string
    {
        return self::git($root, ['cat-file', 'blob', ':' . $path])
            ?? self::unmeasured("could not read staged blob {$path} — not measured\n");
    }

    /** @return list<string> */
    public static function stagedPhp(string $root): array
    {
        return array_values(array_filter(
            self::paths($root, true),
            static fn (string $path): bool => str_ends_with($path, '.php') || str_starts_with($path, 'bin/'),
        ));
    }

    /**
     * Walk each live directory once, keeping its name for extensionless scripts.
     * Syntax includes fixtures. The two source policy gates deliberately exclude them.
     *
     * @param list<string> $directories
     *
     * @return Generator<string, string> relative path to scan directory
     */
    public static function files(string $root, array $directories, bool $includeFixtures = false): Generator
    {
        foreach ($directories as $dir) {
            $base = $root . '/' . $dir;
            if (! is_dir($base)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                    continue;
                }
                $path = substr($file->getPathname(), \strlen($root) + 1);
                if ($includeFixtures || (! str_starts_with($path, 'tests/Fixtures/') && ! str_starts_with($path, 'tests/fixtures/'))) {
                    yield $path => $dir;
                }
            }
        }
    }
}
