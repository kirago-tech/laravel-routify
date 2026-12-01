<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Kirago\Routify\Discovery\CachedRouteDiscoverer;
use Kirago\Routify\Discovery\FilesystemRouteDiscoverer;
use Kirago\Routify\Exceptions\InvalidConfigurationException;
use Throwable;

/**
 * Every check behind `routify:doctor` (ADR-0017). Reads the real filesystem
 * through a fresh, uncached discoverer, and loads http route files into an
 * ISOLATED router: the application router is never modified.
 */
final class Doctor
{
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly CacheFactory $cache,
    ) {}

    /**
     * @return list<Finding>
     */
    public function diagnose(): array
    {
        [$paths, $findings] = $this->checkPaths();
        [$stacks, $stackFindings] = $this->checkStacks();
        $findings = [...$findings, ...$stackFindings];

        $discoverer = new FilesystemRouteDiscoverer;
        $inventory = new StackInventory($discoverer);

        /** @var array<string, list<string>> $routeNames name => files declaring it */
        $routeNames = [];

        foreach ($stacks as $stack) {
            if (! $stack->enabled) {
                continue;
            }

            $files = $inventory->files($stack, $paths);

            if ($files === []) {
                $findings[] = new Finding(
                    Finding::WARNING,
                    'stack_empty',
                    sprintf('Stack "%s" is enabled but no route file was discovered for it.', $stack->name),
                    stack: $stack->name,
                );

                continue;
            }

            if ($stack->context !== StackConfig::CONTEXT_HTTP) {
                continue;
            }

            foreach ($files as $file) {
                $finding = $this->inspectHttpFile($stack, $file, $routeNames);
                if ($finding !== null) {
                    $findings[] = $finding;
                }
            }
        }

        ksort($routeNames);
        foreach ($routeNames as $name => $owners) {
            if (count($owners) > 1) {
                sort($owners);
                $findings[] = new Finding(
                    Finding::WARNING,
                    'duplicate_route_name',
                    sprintf('Route name "%s" is registered %d times; route() will only resolve the last one.', $name, count($owners)),
                    files: $owners,
                );
            }
        }

        if ($this->config->get('routify.cache.enabled')) {
            $findings = [...$findings, ...$this->checkCache($stacks, $paths, $discoverer)];
        } elseif ($this->app->environment('production')) {
            $findings[] = new Finding(
                Finding::WARNING,
                'cache_disabled_in_production',
                'The discovery cache is disabled in production: every request scans the filesystem. Set ROUTIFY_CACHE=true and run php artisan routify:optimize on deploy.',
            );
        }

        return $findings;
    }

    /**
     * @return array{0: list<string>, 1: list<Finding>}
     */
    private function checkPaths(): array
    {
        $existing = [];
        $findings = [];

        foreach ((array) $this->config->get('routify.paths', []) as $path) {
            if (! is_string($path)) {
                continue;
            }
            if (! is_dir($path)) {
                $findings[] = new Finding(
                    Finding::ERROR,
                    'path_missing',
                    sprintf('Configured path "%s" does not exist.', $path),
                );

                continue;
            }
            $existing[] = $path;
        }

        return [$existing, $findings];
    }

    /**
     * @return array{0: list<StackConfig>, 1: list<Finding>}
     */
    private function checkStacks(): array
    {
        $raw = $this->config->get('routify.stacks', []);

        if (! is_array($raw)) {
            return [[], [new Finding(Finding::ERROR, 'stack_invalid', 'routify.stacks must be an array.')]];
        }

        $stacks = [];
        $findings = [];

        foreach ($raw as $name => $config) {
            try {
                $stacks[] = StackConfig::fromArray((string) $name, (array) $config);
            } catch (InvalidConfigurationException $e) {
                $findings[] = new Finding(Finding::ERROR, 'stack_invalid', $e->getMessage(), stack: (string) $name);
            }
        }

        return [$stacks, $findings];
    }

    /**
     * Load one http file into an isolated router. Route files use the Route
     * facade, so the facade is pointed at the isolated router for the time
     * of the load and restored afterwards.
     *
     * @param  array<string, list<string>>  $routeNames
     */
    private function inspectHttpFile(StackConfig $stack, DiscoveredFile $file, array &$routeNames): ?Finding
    {
        $router = new Router(
            $this->app->make(Dispatcher::class),
            $this->app instanceof Container ? $this->app : null,
        );
        $original = Route::getFacadeRoot();

        Route::swap($router);
        try {
            StackRouteRegistrar::register($router, $stack, $file->path);
        } catch (Throwable $e) {
            return new Finding(
                Finding::ERROR,
                'file_load_failed',
                sprintf('%s could not be loaded: %s', $file->relative, $e->getMessage()),
                stack: $stack->name,
                file: $file->relative,
            );
        } finally {
            Route::swap($original);
        }

        $routes = $router->getRoutes()->getRoutes();

        if ($routes === []) {
            return new Finding(
                Finding::WARNING,
                'file_without_routes',
                sprintf('%s is loaded by stack "%s" but registers no route. Move it out of the stack folder if it is not a route file.', $file->relative, $stack->name),
                stack: $stack->name,
                file: $file->relative,
            );
        }

        foreach ($routes as $route) {
            $name = $route->getName();
            // An unnamed route inside a name-prefixed group gets the prefix
            // alone as its name ("tenant.", "api.orders."): it declares no
            // name of its own, so it cannot collide with anything.
            if ($name !== null && ! str_ends_with($name, '.')) {
                $routeNames[$name][] = $file->relative;
            }
        }

        return null;
    }

    /**
     * @param  list<StackConfig>  $stacks
     * @param  list<string>  $paths
     * @return list<Finding>
     */
    private function checkCache(array $stacks, array $paths, FilesystemRouteDiscoverer $discoverer): array
    {
        $store = $this->cache->store(self::nullableString($this->config->get('routify.cache.store')));
        $prefix = (string) $this->config->get('routify.cache.key', 'routify:files');
        $findings = [];

        foreach ($stacks as $stack) {
            if (! $stack->enabled) {
                continue;
            }

            $stale = false;
            $cold = false;

            foreach ($paths as $path) {
                $checks = [];
                if ($stack->pattern !== null) {
                    $checks[] = [
                        CachedRouteDiscoverer::cacheKey($prefix, $path, $stack->pattern),
                        $discoverer->discover($path, $stack->pattern),
                    ];
                }
                $checks[] = [
                    CachedRouteDiscoverer::folderCacheKey($prefix, $path, $stack->name),
                    $discoverer->discoverInFolder($path, $stack->name),
                ];

                foreach ($checks as [$key, $fresh]) {
                    $entry = $store->get($key);
                    if ($entry === null) {
                        $cold = true;
                    } elseif (CachedRouteDiscoverer::filesFromEntry($entry) !== $fresh) {
                        $stale = true;
                    }
                }
            }

            if ($stale) {
                $findings[] = new Finding(
                    Finding::WARNING,
                    'cache_stale',
                    sprintf('Cached discovery for stack "%s" no longer matches the filesystem. Run php artisan routify:optimize.', $stack->name),
                    stack: $stack->name,
                );
            } elseif ($cold) {
                $findings[] = new Finding(
                    Finding::INFO,
                    'cache_cold',
                    sprintf('No cached discovery for stack "%s" yet. Run php artisan routify:cache.', $stack->name),
                    stack: $stack->name,
                );
            }
        }

        return $findings;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
