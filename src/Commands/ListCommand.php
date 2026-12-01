<?php

declare(strict_types=1);

namespace Kirago\Routify\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Support\DiscoveredFile;
use Kirago\Routify\Support\StackConfig;
use Kirago\Routify\Support\StackInventory;
use Symfony\Component\Console\Output\OutputInterface;

final class ListCommand extends Command
{
    public const JSON_SCHEMA = 1;

    /** @var string */
    protected $signature = 'routify:list
        {--stack= : Restrict the listing to a single stack}
        {--json : Output machine-readable JSON (schema 1)}';

    /** @var string */
    protected $description = 'List every Routify-discovered route file, grouped by stack.';

    public function handle(RouteDiscoverer $discoverer, Config $config): int
    {
        $stacks = [];
        foreach ((array) $config->get('routify.stacks', []) as $name => $raw) {
            $stacks[] = StackConfig::fromArray((string) $name, (array) $raw);
        }
        $paths = array_values(array_filter((array) $config->get('routify.paths', []), 'is_string'));

        $filter = $this->option('stack');
        $filter = is_string($filter) && $filter !== '' ? $filter : null;

        if ($filter !== null && ! in_array($filter, array_map(fn (StackConfig $s): string => $s->name, $stacks), true)) {
            $this->components->error(sprintf('Unknown Routify stack "%s".', $filter));

            return self::FAILURE;
        }

        if ($filter !== null) {
            $stacks = array_values(array_filter($stacks, fn (StackConfig $s): bool => $s->name === $filter));
        }

        return $this->option('json')
            ? $this->renderJson($discoverer, $stacks, $paths)
            : $this->renderTable($discoverer, $stacks, $paths);
    }

    /**
     * @param  list<StackConfig>  $stacks
     * @param  list<string>  $paths
     */
    private function renderJson(RouteDiscoverer $discoverer, array $stacks, array $paths): int
    {
        $inventory = new StackInventory($discoverer);

        $payload = [
            'schema' => self::JSON_SCHEMA,
            'paths' => array_map(fn (string $p): string => rtrim(str_replace('\\', '/', $p), '/'), $paths),
            'stacks' => [],
        ];

        foreach ($stacks as $stack) {
            $files = $stack->enabled ? $inventory->files($stack, $paths) : [];

            $payload['stacks'][] = [
                'name' => $stack->name,
                'enabled' => $stack->enabled,
                'context' => $stack->context,
                'pattern' => $stack->pattern,
                'middleware' => $stack->middleware,
                'prefix' => $stack->prefix,
                'name_prefix' => $stack->namePrefix,
                'domain' => $stack->domain,
                'files' => array_map(fn (DiscoveredFile $f): array => [
                    'path' => $f->path,
                    'relative' => $f->relative,
                    'base_path' => $f->basePath,
                    'matched_by' => $f->matchedBy,
                ], $files),
            ];
        }

        $this->output->writeln(
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW,
        );

        return self::SUCCESS;
    }

    /**
     * Unchanged 1.1 table output.
     *
     * @param  list<StackConfig>  $stacks
     * @param  list<string>  $paths
     */
    private function renderTable(RouteDiscoverer $discoverer, array $stacks, array $paths): int
    {
        $rows = [];
        foreach ($stacks as $stack) {
            if (! $stack->enabled) {
                continue;
            }

            foreach ($paths as $path) {
                if ($stack->pattern !== null) {
                    foreach ($discoverer->discover($path, $stack->pattern) as $file) {
                        $rows[] = self::row($stack, $path, $file, $stack->pattern);
                    }
                }
                foreach ($discoverer->discoverInFolder($path, $stack->name) as $file) {
                    $rows[] = self::row($stack, $path, $file, '(by-folder)');
                }
            }
        }

        if ($rows === []) {
            $this->components->warn('No Routify route files discovered.');

            return self::SUCCESS;
        }

        $this->table(['Stack', 'Path', 'File', 'Pattern', 'Middleware', 'Prefix'], $rows);

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private static function row(StackConfig $stack, string $path, string $file, string $pattern): array
    {
        return [
            $stack->name,
            $path,
            ltrim(str_replace([$path, '\\'], ['', '/'], $file), '/'),
            $pattern,
            $stack->middleware === [] ? '-' : implode(', ', $stack->middleware),
            $stack->prefix ?? '-',
        ];
    }
}
