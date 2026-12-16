<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Kirago\Routify\Discovery\CachedRouteDiscoverer;
use Kirago\Routify\Discovery\FilesystemRouteDiscoverer;
use Kirago\Routify\Exceptions\InvalidConfigurationException;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Registrar;
use Throwable;

/**
 * Every check behind `routify:doctor` (ADR-0017). Reads the real filesystem
 * through a fresh, uncached discoverer, and loads http route files into an
 * ISOLATED router: the application router is never modified. When
 * laravel/mcp is installed, its Registrar is isolated the same way
 * (ADR-0018): the MCP servers of the application are never modified.
 */
final class Doctor
{
    /**
     * laravel/mcp puts this middleware on the POST route of every
     * Mcp::web() server, and on no other route.
     */
    private const MCP_SERVER_MIDDLEWARE = 'Laravel\Mcp\Server\Middleware\ValidateMcpHeaders';

    private readonly bool $mcpInstalled;

    /**
     * @param  bool|null  $mcpInstalled  null detects laravel/mcp; tests force it
     */
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly CacheFactory $cache,
        ?bool $mcpInstalled = null,
    ) {
        $this->mcpInstalled = $mcpInstalled ?? class_exists(Registrar::class);
    }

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

        /** @var list<array{stack: StackConfig, file: string, route: IlluminateRoute, mcp: bool}> $loaded */
        $loaded = [];
        /** @var array<string, list<string>> $localHandles Mcp::local() handle => declaring files */
        $localHandles = [];
        /** @var list<Finding> $doubleLoaded */
        $doubleLoaded = [];
        $mcpRoutesFile = $this->mcpRoutesFile();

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

            if ($mcpRoutesFile !== null) {
                foreach ($files as $file) {
                    if (realpath($file->path) === $mcpRoutesFile) {
                        $doubleLoaded[] = new Finding(
                            Finding::ERROR,
                            'mcp_routes_file_double_loaded',
                            sprintf('%s is loaded by stack "%s" and again by laravel/mcp, which always loads routes/ai.php. Remove the routes folder from routify.paths, or move the file into a module.', $file->relative, $stack->name),
                            stack: $stack->name,
                            file: $file->relative,
                        );
                    }
                }
            }

            if ($stack->context !== StackConfig::CONTEXT_HTTP) {
                continue;
            }

            foreach ($files as $file) {
                $finding = $this->inspectHttpFile($stack, $file, $loaded, $localHandles);
                if ($finding !== null) {
                    $findings[] = $finding;
                }
            }
        }

        $findings = [
            ...$findings,
            ...self::duplicateNames($loaded),
            ...self::shadowedRoutes($loaded),
            ...self::mcpRouteFindings($loaded),
            ...self::duplicateLocalHandles($localHandles),
            ...$doubleLoaded,
        ];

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
     * of the load and restored afterwards. The Mcp facade gets the same
     * treatment with a fresh Registrar, which then holds exactly the
     * Mcp::local() servers of this file. Loaded routes are appended to
     * $loaded in registration order, local handles to $localHandles.
     *
     * @param  list<array{stack: StackConfig, file: string, route: IlluminateRoute, mcp: bool}>  $loaded
     * @param  array<string, list<string>>  $localHandles
     */
    private function inspectHttpFile(StackConfig $stack, DiscoveredFile $file, array &$loaded, array &$localHandles): ?Finding
    {
        $router = new Router(
            $this->app->make(Dispatcher::class),
            $this->app instanceof Container ? $this->app : null,
        );
        $original = Route::getFacadeRoot();
        $registrar = $this->mcpInstalled ? new Registrar : null;
        $restoreMcp = $registrar !== null ? self::isolateMcp($registrar) : null;

        Route::swap($router);
        try {
            StackRouteRegistrar::register($router, $stack, $file->path);
        } catch (Throwable $e) {
            if (! $this->mcpInstalled && preg_match('/Class "Laravel\\\\Mcp\\\\[^"]*" not found/', $e->getMessage()) === 1) {
                return new Finding(
                    Finding::ERROR,
                    'mcp_package_missing',
                    sprintf('%s declares MCP servers but laravel/mcp is not installed. Run composer require laravel/mcp, or disable stack "%s".', $file->relative, $stack->name),
                    stack: $stack->name,
                    file: $file->relative,
                );
            }

            return new Finding(
                Finding::ERROR,
                'file_load_failed',
                sprintf('%s could not be loaded: %s', $file->relative, $e->getMessage()),
                stack: $stack->name,
                file: $file->relative,
            );
        } finally {
            Route::swap($original);
            if ($restoreMcp !== null) {
                $restoreMcp();
            }
        }

        $handles = $registrar !== null ? self::localHandles($registrar) : [];
        foreach ($handles as $handle) {
            $localHandles[$handle][] = $file->relative;
        }

        $routes = $router->getRoutes()->getRoutes();

        if ($routes === [] && $handles !== []) {
            return null;
        }

        if ($routes === []) {
            return new Finding(
                Finding::WARNING,
                'file_without_routes',
                sprintf('%s is loaded by stack "%s" but registers no route. Move it out of the stack folder if it is not a route file.', $file->relative, $stack->name),
                stack: $stack->name,
                file: $file->relative,
            );
        }

        // Mcp::web() registers POST (the server, with its MCP middleware)
        // plus GET and DELETE on the same URI: all three are MCP routes.
        $mcpUris = [];
        foreach ($routes as $route) {
            if (self::isMcpServerRoute($route)) {
                $mcpUris[$route->getDomain().'|'.$route->uri()] = true;
            }
        }

        foreach ($routes as $route) {
            $loaded[] = [
                'stack' => $stack,
                'file' => $file->relative,
                'route' => $route,
                'mcp' => isset($mcpUris[$route->getDomain().'|'.$route->uri()]),
            ];
        }

        return self::repeatedStackAttributes($stack, $file, $routes);
    }

    /**
     * The real path of routes/ai.php when laravel/mcp is installed and the
     * file exists: laravel/mcp loads it on its own.
     */
    private function mcpRoutesFile(): ?string
    {
        if (! $this->mcpInstalled || ! method_exists($this->app, 'basePath')) {
            return null;
        }

        $path = realpath($this->app->basePath('routes/ai.php'));

        return $path === false ? null : $path;
    }

    /**
     * Point the Mcp facade and the container binding at $registrar, and
     * return the closure that restores the application's Registrar. The
     * facade root is read even when no provider bound a singleton: the
     * facade then caches the instance the servers were registered on.
     *
     * @return Closure(): void
     */
    private static function isolateMcp(Registrar $registrar): Closure
    {
        $original = Mcp::getFacadeRoot();

        Mcp::swap($registrar);

        return static function () use ($original): void {
            Mcp::swap($original);
        };
    }

    /**
     * The Mcp::local() handles held by $registrar. servers() is not a
     * documented contract of laravel/mcp: when it changes, the handle
     * checks are skipped rather than failing the whole diagnosis.
     *
     * @return list<string>
     */
    private static function localHandles(Registrar $registrar): array
    {
        if (! method_exists($registrar, 'servers')) {
            return [];
        }

        try {
            $servers = $registrar->servers();
        } catch (Throwable) {
            return [];
        }

        $handles = [];
        foreach ($servers as $key => $server) {
            if (! $server instanceof IlluminateRoute) {
                $handles[] = (string) $key;
            }
        }

        return $handles;
    }

    private static function isMcpServerRoute(IlluminateRoute $route): bool
    {
        return in_array(self::MCP_SERVER_MIDDLEWARE, (array) ($route->getAction('middleware') ?? []), true);
    }

    /**
     * mcp_route_behind_web: the CSRF check of the web group rejects the
     * MCP POST (419). mcp_route_named_by_stack: a name prefix on the stack
     * gives the three unnamed routes of a server the prefix as their name.
     * One finding per file and kind.
     *
     * @param  list<array{stack: StackConfig, file: string, route: IlluminateRoute, mcp: bool}>  $loaded
     * @return list<Finding>
     */
    private static function mcpRouteFindings(array $loaded): array
    {
        /** @var array<string, array{stack: StackConfig, file: string, uri: string}> $behindWeb */
        $behindWeb = [];
        /** @var array<string, array{stack: StackConfig, file: string, uri: string}> $named */
        $named = [];

        foreach ($loaded as $entry) {
            if (! $entry['mcp']) {
                continue;
            }

            $stack = $entry['stack'];
            $key = $stack->name.'|'.$entry['file'];
            $uri = (string) $entry['route']->getDomain().'/'.ltrim($entry['route']->uri(), '/');

            if (in_array('web', $stack->middleware, true) && self::isMcpServerRoute($entry['route'])) {
                $behindWeb[$key] ??= ['stack' => $stack, 'file' => $entry['file'], 'uri' => $uri];
            }

            if (self::namedByStack($entry)) {
                $named[$key] ??= ['stack' => $stack, 'file' => $entry['file'], 'uri' => $uri];
            }
        }

        $findings = [];
        foreach ($behindWeb as $hit) {
            $findings[] = new Finding(
                Finding::ERROR,
                'mcp_route_behind_web',
                sprintf(
                    'MCP server %s in %s is loaded by stack "%s", which applies the web middleware: the CSRF check rejects every MCP request (419). Remove web from the stack, or move the file to the ai stack.',
                    $hit['uri'],
                    $hit['file'],
                    $hit['stack']->name,
                ),
                stack: $hit['stack']->name,
                file: $hit['file'],
            );
        }

        foreach ($named as $hit) {
            $findings[] = new Finding(
                Finding::WARNING,
                'mcp_route_named_by_stack',
                sprintf(
                    'The routes of MCP server %s in %s are all named "%s" by stack "%s". Set name => null on the stack.',
                    $hit['uri'],
                    $hit['file'],
                    (string) $hit['stack']->namePrefix,
                    $hit['stack']->name,
                ),
                stack: $hit['stack']->name,
                file: $hit['file'],
            );
        }

        return $findings;
    }

    /**
     * @param  array{stack: StackConfig, file: string, route: IlluminateRoute, mcp: bool}  $entry
     */
    private static function namedByStack(array $entry): bool
    {
        return $entry['mcp']
            && $entry['stack']->namePrefix !== null
            && $entry['route']->getName() === $entry['stack']->namePrefix;
    }

    /**
     * laravel/mcp keeps one server per Mcp::local() handle: the file loaded
     * last silently replaces the others.
     *
     * @param  array<string, list<string>>  $localHandles
     * @return list<Finding>
     */
    private static function duplicateLocalHandles(array $localHandles): array
    {
        ksort($localHandles);
        $findings = [];

        foreach ($localHandles as $handle => $files) {
            $files = array_values(array_unique($files));
            if (count($files) < 2) {
                continue;
            }

            sort($files);
            $findings[] = new Finding(
                Finding::ERROR,
                'mcp_local_handle_duplicate',
                sprintf('MCP local server "%s" is declared %d times; mcp:start %s only starts the last one. Rename one of the handles.', $handle, count($files), $handle),
                files: $files,
            );
        }

        return $findings;
    }

    /**
     * A route file must never re-apply what its stack already applies: a
     * re-declared middleware is dead noise (Laravel de-duplicates it), a
     * repeated prefix gives api/api/... and a repeated name prefix
     * api.api.... One finding per file, grouped by kind.
     *
     * @param  array<int, IlluminateRoute>  $routes
     */
    private static function repeatedStackAttributes(StackConfig $stack, DiscoveredFile $file, array $routes): ?Finding
    {
        /** @var array<string, list<string>> $problems kind => offending URIs or names */
        $problems = [];
        $prefix = trim((string) $stack->prefix, '/');

        foreach ($routes as $route) {
            $counts = array_count_values(array_filter(
                (array) ($route->getAction('middleware') ?? []),
                'is_string',
            ));
            foreach ($stack->middleware as $middleware) {
                if (($counts[$middleware] ?? 0) > 1) {
                    $problems[sprintf('middleware "%s" declared again', $middleware)][] = $route->uri();
                }
            }

            if ($prefix !== '' && str_starts_with($route->uri().'/', $prefix.'/'.$prefix.'/')) {
                $problems['URL prefix repeated'][] = $route->uri();
            }

            $name = $route->getName();
            if ($stack->namePrefix !== null && $name !== null && str_starts_with($name, $stack->namePrefix.$stack->namePrefix)) {
                $problems['name prefix repeated'][] = $name;
            }
        }

        if ($problems === []) {
            return null;
        }

        $summary = [];
        foreach ($problems as $kind => $subjects) {
            $subjects = array_values(array_unique($subjects));
            $summary[] = count($subjects) === 1
                ? sprintf('%s: %s', $kind, $subjects[0])
                : sprintf('%s on %d routes, e.g. %s', $kind, count($subjects), $subjects[0]);
        }

        return new Finding(
            Finding::WARNING,
            'stack_attribute_repeated',
            sprintf(
                '%s repeats what stack "%s" already applies (%s). Remove it from the route file.',
                $file->relative,
                $stack->name,
                implode('; ', $summary),
            ),
            stack: $stack->name,
            file: $file->relative,
        );
    }

    /**
     * @param  list<array{stack: StackConfig, file: string, route: IlluminateRoute, mcp: bool}>  $loaded
     * @return list<Finding>
     */
    private static function duplicateNames(array $loaded): array
    {
        /** @var array<string, list<string>> $owners */
        $owners = [];
        foreach ($loaded as $entry) {
            $name = $entry['route']->getName();
            // An unnamed route inside a name-prefixed group gets the prefix
            // alone as its name ("tenant.", "api.orders."): it declares no
            // name of its own, so it cannot collide with anything. MCP
            // routes named that way are reported by mcp_route_named_by_stack.
            if ($name !== null && ! str_ends_with($name, '.') && ! self::namedByStack($entry)) {
                $owners[$name][] = $entry['file'];
            }
        }

        ksort($owners);
        $findings = [];
        foreach ($owners as $name => $files) {
            if (count($files) > 1) {
                sort($files);
                $findings[] = new Finding(
                    Finding::WARNING,
                    'duplicate_route_name',
                    sprintf('Route name "%s" is registered %d times; route() will only resolve the last one.', $name, count($files)),
                    files: $files,
                );
            }
        }

        return $findings;
    }

    /**
     * Laravel answers a request with the FIRST registered route that matches
     * it. A later route with the same method and URI is unreachable when the
     * earlier one has no domain (it matches every host), the same domain, or
     * a parameterised domain covering the later fixed one ({tenant}.app.test
     * captures admin.app.test). The reverse order is fine: a more specific
     * route registered first only claims its own host.
     *
     * @param  list<array{stack: StackConfig, file: string, route: IlluminateRoute, mcp: bool}>  $loaded
     * @return list<Finding>
     */
    private static function shadowedRoutes(array $loaded): array
    {
        /** @var array<string, list<int>> $byUri registration indexes per URI */
        $byUri = [];
        /** @var list<int> $parameterised indexes of routes whose URI has a parameter */
        $parameterised = [];
        foreach ($loaded as $index => $entry) {
            $byUri[$entry['route']->uri()][] = $index;
            if (str_contains($entry['route']->uri(), '{') && ! $entry['route']->isFallback) {
                $parameterised[] = $index;
            }
        }

        $findings = [];
        foreach ($loaded as $later => $entry) {
            $shadowed = $entry['route'];
            if ($shadowed->isFallback) {
                continue;
            }

            $candidates = $byUri[$shadowed->uri()];
            if (! str_contains($shadowed->uri(), '{')) {
                $candidates = [...$candidates, ...$parameterised];
                sort($candidates);
            }

            foreach ($candidates as $earlier) {
                if ($earlier >= $later) {
                    break;
                }

                $winner = $loaded[$earlier]['route'];
                if (! self::answersFirst($winner, $shadowed)) {
                    continue;
                }

                $files = array_values(array_unique([$loaded[$earlier]['file'], $loaded[$later]['file']]));
                sort($files);
                $findings[] = new Finding(
                    Finding::WARNING,
                    'route_shadowed',
                    sprintf(
                        '%s %s (stack "%s") is unreachable: %s, registered earlier by stack "%s", answers it first. Change or constrain the URI, or reorder the stacks so the more specific route comes first.',
                        implode('|', self::methods($shadowed)),
                        self::describe($shadowed),
                        $loaded[$later]['stack']->name,
                        self::describe($winner),
                        $loaded[$earlier]['stack']->name,
                    ),
                    stack: $loaded[$later]['stack']->name,
                    files: $files,
                );

                break;
            }
        }

        return $findings;
    }

    /**
     * Whether $earlier answers every request $later would answer: shared
     * method, covering host, and the same URI or a parameterised URI that
     * matches $later's fixed one (constraints included).
     */
    private static function answersFirst(IlluminateRoute $earlier, IlluminateRoute $later): bool
    {
        $methods = array_intersect(self::methods($later), $earlier->methods());
        if ($methods === [] || $earlier->isFallback || ! self::domainCovers($earlier, $later)) {
            return false;
        }

        if ($earlier->uri() === $later->uri()) {
            return true;
        }

        // A parameterised URI against a fixed one: probe it with a request.
        // Cheap pre-filter: the fixed part before the first parameter must
        // already match.
        $literal = strstr($earlier->uri(), '{', true);
        if ($literal === false || ! str_starts_with($later->uri(), $literal)) {
            return false;
        }

        $host = $later->getDomain() ?? $earlier->getDomain() ?? 'localhost';
        $host = (string) preg_replace('/\{\w+\??\}/', 'probe', $host);
        $request = Request::create('http://'.$host.'/'.ltrim($later->uri(), '/'), reset($methods));

        return $earlier->matches($request, false);
    }

    /**
     * @return list<string>
     */
    private static function methods(IlluminateRoute $route): array
    {
        return array_values(array_diff($route->methods(), ['HEAD'])) ?: ['HEAD'];
    }

    private static function describe(IlluminateRoute $route): string
    {
        return (string) $route->getDomain().'/'.ltrim($route->uri(), '/');
    }

    /**
     * Whether every host the later route answers is also answered by the
     * earlier one. A parameterised later domain is only compared verbatim:
     * proving that one pattern contains another is out of scope.
     */
    private static function domainCovers(IlluminateRoute $earlier, IlluminateRoute $later): bool
    {
        $wide = $earlier->getDomain();
        $narrow = $later->getDomain();

        if ($wide === null || $wide === $narrow) {
            return true;
        }

        if ($narrow === null || str_contains($narrow, '{') || ! str_contains($wide, '{')) {
            return false;
        }

        $regex = preg_replace_callback(
            '/\\\\\{(\w+)(?:\\\\\?)?\\\\\}/',
            static fn (array $m): string => '(?:'.($earlier->wheres[$m[1]] ?? '[^.]+').')',
            preg_quote($wide, '#'),
        );

        return preg_match('#^'.$regex.'$#i', $narrow) === 1;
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
