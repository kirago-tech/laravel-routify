<?php

declare(strict_types=1);

namespace Kirago\Routify\Discovery;

use Illuminate\Contracts\Cache\Repository as Cache;
use Kirago\Routify\Contracts\RouteDiscoverer;

final class CachedRouteDiscoverer implements RouteDiscoverer
{
    /**
     * @param  DirectorySignature|null  $signature  null = no signature check
     *                                              (cache.validate = none)
     */
    public function __construct(
        private readonly RouteDiscoverer $inner,
        private readonly Cache $cache,
        private readonly string $keyPrefix,
        private readonly ?DirectorySignature $signature = null,
    ) {}

    public function discover(string $basePath, string $pattern): array
    {
        return $this->rememberValidated(
            self::cacheKey($this->keyPrefix, $basePath, $pattern),
            $basePath,
            fn (): array => $this->inner->discover($basePath, $pattern),
        );
    }

    public function discoverInFolder(string $basePath, string $folderName): array
    {
        return $this->rememberValidated(
            self::folderCacheKey($this->keyPrefix, $basePath, $folderName),
            $basePath,
            fn (): array => $this->inner->discoverInFolder($basePath, $folderName),
        );
    }

    public function forget(string $key): bool
    {
        return $this->cache->forget($key);
    }

    public static function cacheKey(string $keyPrefix, string $basePath, string $pattern): string
    {
        return $keyPrefix.':'.hash('xxh128', $basePath.'|'.$pattern);
    }

    public static function folderCacheKey(string $keyPrefix, string $basePath, string $folderName): string
    {
        // Distinct namespace ("folder:") so a folderName equal to a pattern
        // string cannot collide with a pattern cache entry.
        return $keyPrefix.':folder:'.hash('xxh128', $basePath.'|'.$folderName);
    }

    /**
     * The file list of a well-formed 1.2 entry, or null for anything else
     * (missing entry, 1.1 bare list, corrupted value).
     *
     * @return list<string>|null
     */
    public static function filesFromEntry(mixed $entry): ?array
    {
        if (! is_array($entry)
            || ! array_key_exists('files', $entry)
            || ! array_key_exists('signature', $entry)
            || ! is_array($entry['files'])
        ) {
            return null;
        }

        $files = [];
        foreach ($entry['files'] as $file) {
            if (! is_string($file)) {
                return null;
            }
            $files[] = $file;
        }

        return $files;
    }

    /**
     * Get-validate-or-rescan. An entry is honoured only when it is a 1.2
     * entry, every listed file still exists (ADR-0014) and — when signature
     * validation is on — the tree signature is unchanged (ADR-0015).
     *
     * The signature is computed BEFORE rescanning: if the tree moves during
     * the scan, the stored signature is the older one and the next read
     * rescans again instead of trusting a half-updated list.
     *
     * @param  callable(): list<string>  $producer
     * @return list<string>
     */
    private function rememberValidated(string $key, string $basePath, callable $producer): array
    {
        /** @var mixed $cached */
        $cached = $this->cache->get($key);
        $current = $this->signature?->compute($basePath);

        $files = self::filesFromEntry($cached);
        if ($files !== null
            && self::allExist($files)
            && ($current === null || (is_array($cached) && ($cached['signature'] ?? null) === $current))
        ) {
            return $files;
        }

        if ($cached !== null) {
            $this->cache->forget($key);
        }

        $fresh = $producer();
        $this->cache->forever($key, ['files' => $fresh, 'signature' => $current]);

        return $fresh;
    }

    /**
     * @param  list<string>  $files
     */
    private static function allExist(array $files): bool
    {
        foreach ($files as $file) {
            if (! is_file($file)) {
                return false;
            }
        }

        return true;
    }
}
