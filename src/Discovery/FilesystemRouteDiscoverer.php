<?php

declare(strict_types=1);

namespace Kirago\Routify\Discovery;

use ArrayIterator;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Exceptions\RoutifyException;
use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\Iterator\FilenameFilterIterator;
use Symfony\Component\Finder\SplFileInfo as FinderFile;

final class FilesystemRouteDiscoverer implements RouteDiscoverer
{
    /**
     * Every file under each scanned base path, built by ONE Finder walk and
     * reused by every stack and both discovery modes (ADR-0016).
     *
     * @var array<string, array<string, FinderFile>>
     */
    private array $inventory = [];

    public function discover(string $basePath, string $pattern): array
    {
        if (! is_dir($basePath)) {
            throw new RoutifyException(sprintf(
                'Routify cannot scan "%s": the directory does not exist. Check your routify.paths configuration.',
                $basePath,
            ));
        }

        $files = [];
        foreach (self::byName($this->inventory($basePath), $pattern) as $file) {
            $files[] = self::normalize($file->getPathname());
        }

        return self::existingSorted($files);
    }

    public function discoverInFolder(string $basePath, string $folderName): array
    {
        if (! is_dir($basePath)) {
            return [];
        }

        $files = [];
        foreach (self::byName($this->inventory($basePath), '*.php') as $file) {
            if (! $file instanceof FinderFile) {
                continue;
            }
            $relativeDir = str_replace('\\', '/', $file->getRelativePath());
            if ($relativeDir === '') {
                continue;
            }
            if (in_array($folderName, explode('/', $relativeDir), true)) {
                $files[] = self::normalize($file->getPathname());
            }
        }

        return self::existingSorted($files);
    }

    /**
     * @return array<string, FinderFile> keyed by pathname, like Finder itself
     */
    private function inventory(string $basePath): array
    {
        if (! isset($this->inventory[$basePath])) {
            $files = [];
            foreach ((new Finder)->files()->in($basePath) as $file) {
                $files[$file->getPathname()] = $file;
            }
            $this->inventory[$basePath] = $files;
        }

        return $this->inventory[$basePath];
    }

    /**
     * Same matcher as Finder::name(), so glob/regex semantics are unchanged.
     *
     * @param  array<string, FinderFile>  $files
     * @return iterable<SplFileInfo>
     */
    private static function byName(array $files, string $pattern): iterable
    {
        return new FilenameFilterIterator(new ArrayIterator($files), [$pattern], []);
    }

    /**
     * A file deleted after the inventory was built is never returned, so the
     * cache auto-heal of ADR-0014 stays correct when the inventory is reused.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    private static function existingSorted(array $files): array
    {
        $files = array_values(array_filter($files, 'is_file'));
        sort($files);

        return $files;
    }

    private static function normalize(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
