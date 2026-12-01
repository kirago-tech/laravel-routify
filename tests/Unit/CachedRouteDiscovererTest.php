<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Discovery\CachedRouteDiscoverer;
use Kirago\Routify\Discovery\DirectorySignature;

function spyDiscoverer(array $result = []): RouteDiscoverer
{
    return new class($result) implements RouteDiscoverer
    {
        public int $calls = 0;

        public int $folderCalls = 0;

        /** @param  list<string>  $result */
        public function __construct(public array $result) {}

        public function discover(string $basePath, string $pattern): array
        {
            $this->calls++;

            return $this->result;
        }

        public function discoverInFolder(string $basePath, string $folderName): array
        {
            $this->folderCalls++;

            return $this->result;
        }
    };
}

function arrayCache(): Repository
{
    return new Repository(new ArrayStore);
}

it('forwards to the inner discoverer on cache miss and returns its result', function (): void {
    // Since 1.1.1 the cached discoverer validates that every cached path
    // still exists on disk; tests therefore pin to real files (this test
    // file is a convenient always-present anchor).
    $real = __FILE__;
    $inner = spyDiscoverer([$real]);
    $cached = new CachedRouteDiscoverer($inner, arrayCache(), 'routify:files');

    $result = $cached->discover('/tmp', 'api*.php');

    expect($result)->toBe([$real]);
    expect($inner->calls)->toBe(1);
});

it('does not call the inner discoverer on a cache hit (same basePath and pattern)', function (): void {
    $real = __FILE__;
    $inner = spyDiscoverer([$real]);
    $cached = new CachedRouteDiscoverer($inner, arrayCache(), 'routify:files');

    $first = $cached->discover('/tmp', 'api*.php');
    $second = $cached->discover('/tmp', 'api*.php');

    expect($first)->toBe($second);
    expect($inner->calls)->toBe(1);
});

// ---------------------------------------------------------------------------
// discoverInFolder (1.1 — folder-based discovery)
// ---------------------------------------------------------------------------

it('forwards discoverInFolder to the inner discoverer on cache miss and returns its result', function (): void {
    $real = __FILE__;
    $inner = spyDiscoverer([$real]);
    $cached = new CachedRouteDiscoverer($inner, arrayCache(), 'routify:files');

    $result = $cached->discoverInFolder('/tmp', 'api');

    expect($result)->toBe([$real]);
    expect($inner->folderCalls)->toBe(1);
});

it('does not call the inner discoverer on a cache hit for discoverInFolder (same basePath and folderName)', function (): void {
    $real = __FILE__;
    $inner = spyDiscoverer([$real]);
    $cached = new CachedRouteDiscoverer($inner, arrayCache(), 'routify:files');

    $first = $cached->discoverInFolder('/tmp', 'api');
    $second = $cached->discoverInFolder('/tmp', 'api');

    expect($first)->toBe($second);
    expect($inner->folderCalls)->toBe(1);
});

it('uses distinct cache keys for discover() and discoverInFolder() even when arguments share the same string', function (): void {
    // basePath '/tmp' + 'api' must not collide between discover(.., 'api')
    // (pattern call) and discoverInFolder(.., 'api') (folder call).
    $inner = new class implements RouteDiscoverer
    {
        public function discover(string $basePath, string $pattern): array
        {
            return ['pattern:'.$basePath.':'.$pattern];
        }

        public function discoverInFolder(string $basePath, string $folderName): array
        {
            return ['folder:'.$basePath.':'.$folderName];
        }
    };
    $cached = new CachedRouteDiscoverer($inner, arrayCache(), 'routify:files');

    expect($cached->discover('/tmp', 'api'))->toBe(['pattern:/tmp:api']);
    expect($cached->discoverInFolder('/tmp', 'api'))->toBe(['folder:/tmp:api']);
});

it('uses distinct cache keys for distinct (basePath, pattern) pairs', function (): void {
    $inner = new class implements RouteDiscoverer
    {
        public int $calls = 0;

        public function discover(string $basePath, string $pattern): array
        {
            $this->calls++;

            return [$basePath.':'.$pattern];
        }

        public function discoverInFolder(string $basePath, string $folderName): array
        {
            return [];
        }
    };
    $cached = new CachedRouteDiscoverer($inner, arrayCache(), 'routify:files');

    $apiInModules = $cached->discover('/app/Modules', 'api*.php');
    $webInModules = $cached->discover('/app/Modules', 'web*.php');
    $apiInFeatures = $cached->discover('/app/Features', 'api*.php');

    expect($apiInModules)->toBe(['/app/Modules:api*.php']);
    expect($webInModules)->toBe(['/app/Modules:web*.php']);
    expect($apiInFeatures)->toBe(['/app/Features:api*.php']);
    expect($inner->calls)->toBe(3);
});

// ---------------------------------------------------------------------------
// 1.2 — entry format and signature validation (ADR-0015)
// ---------------------------------------------------------------------------

it('stores entries as files plus a null signature when validation is off', function (): void {
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $cached = new CachedRouteDiscoverer(spyDiscoverer([$real]), $cache, 'routify:files');

    $cached->discover('/tmp', 'api*.php');

    expect($cache->get(CachedRouteDiscoverer::cacheKey('routify:files', '/tmp', 'api*.php')))
        ->toBe(['files' => [$real], 'signature' => null]);
});

it('stores the current signature of the base path when validation is on', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $cached = new CachedRouteDiscoverer(spyDiscoverer([$real]), $cache, 'routify:files', new DirectorySignature);

    $cached->discoverInFolder($root, 'api');

    expect($cache->get(CachedRouteDiscoverer::folderCacheKey('routify:files', $root, 'api')))
        ->toBe(['files' => [$real], 'signature' => (new DirectorySignature)->compute($root)]);
});

it('treats a 1.1-format entry (bare list) as stale and rewrites it', function (): void {
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $key = CachedRouteDiscoverer::cacheKey('routify:files', '/tmp', 'api*.php');
    $cache->forever($key, [$real]);
    $inner = spyDiscoverer([$real]);

    (new CachedRouteDiscoverer($inner, $cache, 'routify:files'))->discover('/tmp', 'api*.php');

    expect($inner->calls)->toBe(1)
        ->and($cache->get($key))->toBe(['files' => [$real], 'signature' => null]);
});

it('rescans when the tree signature changed since the entry was written', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $inner = spyDiscoverer([$real]);

    (new CachedRouteDiscoverer($inner, $cache, 'routify:files', new DirectorySignature))->discoverInFolder($root, 'api');
    routifyWriteFile($root.'/A/Routes/api/late.php');
    (new CachedRouteDiscoverer($inner, $cache, 'routify:files', new DirectorySignature))->discoverInFolder($root, 'api');

    expect($inner->folderCalls)->toBe(2);
});

it('keeps the hit when the tree signature is unchanged', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $inner = spyDiscoverer([$real]);

    (new CachedRouteDiscoverer($inner, $cache, 'routify:files', new DirectorySignature))->discoverInFolder($root, 'api');
    (new CachedRouteDiscoverer($inner, $cache, 'routify:files', new DirectorySignature))->discoverInFolder($root, 'api');

    expect($inner->folderCalls)->toBe(1);
});

it('ignores added files when signature validation is off', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $inner = spyDiscoverer([$real]);

    (new CachedRouteDiscoverer($inner, $cache, 'routify:files'))->discoverInFolder($root, 'api');
    routifyWriteFile($root.'/A/Routes/api/late.php');
    (new CachedRouteDiscoverer($inner, $cache, 'routify:files'))->discoverInFolder($root, 'api');

    expect($inner->folderCalls)->toBe(1);
});

it('extracts the file list from a well-formed entry only', function (): void {
    expect(CachedRouteDiscoverer::filesFromEntry(['files' => ['/a.php'], 'signature' => null]))->toBe(['/a.php'])
        ->and(CachedRouteDiscoverer::filesFromEntry(['/a.php']))->toBeNull()
        ->and(CachedRouteDiscoverer::filesFromEntry(null))->toBeNull()
        ->and(CachedRouteDiscoverer::filesFromEntry(['files' => 'x', 'signature' => null]))->toBeNull();
});
