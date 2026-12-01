<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

use Kirago\Routify\Contracts\RouteDiscoverer;

/**
 * The files of one stack across the given paths, each listed once with the
 * discovery mode(s) that matched it. Used by routify:list --json and
 * routify:doctor.
 */
final class StackInventory
{
    public function __construct(private readonly RouteDiscoverer $discoverer) {}

    /**
     * @param  list<string>  $paths  existing base paths (discover() throws on a missing one)
     * @return list<DiscoveredFile>
     */
    public function files(StackConfig $stack, array $paths): array
    {
        $found = [];

        foreach ($paths as $basePath) {
            $byPattern = $stack->pattern === null ? [] : $this->discoverer->discover($basePath, $stack->pattern);
            $byFolder = $this->discoverer->discoverInFolder($basePath, $stack->name);

            $all = array_values(array_unique(array_merge($byPattern, $byFolder)));
            sort($all);

            foreach ($all as $path) {
                if (isset($found[$path])) {
                    continue;
                }

                $inPattern = in_array($path, $byPattern, true);
                $inFolder = in_array($path, $byFolder, true);

                $found[$path] = new DiscoveredFile(
                    path: $path,
                    relative: self::relative($basePath, $path),
                    basePath: self::normalize($basePath),
                    matchedBy: match (true) {
                        $inPattern && $inFolder => DiscoveredFile::MATCHED_BY_BOTH,
                        $inPattern => DiscoveredFile::MATCHED_BY_PATTERN,
                        default => DiscoveredFile::MATCHED_BY_FOLDER,
                    },
                );
            }
        }

        return array_values($found);
    }

    private static function relative(string $basePath, string $path): string
    {
        $base = self::normalize($basePath).'/';

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    private static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
