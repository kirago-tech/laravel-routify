<?php

declare(strict_types=1);

namespace Kirago\Routify\Discovery;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Fingerprint of a directory tree built from the NAMES of every entry
 * (ADR-0015). Adding, deleting or renaming anything, at any depth, changes
 * it; editing a file's content does not (the cache only stores paths).
 */
final class DirectorySignature
{
    public const MISSING = 'missing';

    /** @var array<string, string> */
    private static array $processMemo = [];

    /** @var array<string, string> */
    private array $memo = [];

    /**
     * @param  bool  $perProcess  true = one walk per path for the whole PHP
     *                            process (test runs, where code does not change);
     *                            false = one walk per path per instance (= request).
     */
    public function __construct(private readonly bool $perProcess = false) {}

    public function compute(string $basePath): string
    {
        if ($this->perProcess) {
            return self::$processMemo[$basePath] ??= self::walk($basePath);
        }

        return $this->memo[$basePath] ??= self::walk($basePath);
    }

    public static function flushProcessMemo(): void
    {
        self::$processMemo = [];
    }

    private static function walk(string $basePath): string
    {
        if (! is_dir($basePath)) {
            return self::MISSING;
        }

        $root = rtrim(str_replace('\\', '/', $basePath), '/');
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($basePath, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        $entries = [];
        foreach ($iterator as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $entry->getPathname()), strlen($root) + 1);
            $entries[] = $entry->isDir() ? $relative.'/' : $relative;
        }
        sort($entries);

        return hash('xxh128', implode("\n", $entries));
    }
}
