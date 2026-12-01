<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Support\Doctor;
use Kirago\Routify\Support\Finding;

/**
 * @param  array<string, array<string, mixed>>|null  $stacks
 */
function doctorConfigure(string $root, ?array $stacks = null): void
{
    config()->set('routify.paths', [$root]);
    config()->set('routify.stacks', $stacks ?? [
        'web' => ['pattern' => null, 'middleware' => ['web']],
        'api' => ['pattern' => null, 'middleware' => ['api'], 'prefix' => 'api', 'name' => 'api.'],
    ]);
}

/**
 * @return list<Finding>
 */
function doctorRun(): array
{
    return app(Doctor::class)->diagnose();
}

/**
 * @param  list<Finding>  $findings
 */
function doctorFinding(array $findings, string $code): ?Finding
{
    foreach ($findings as $finding) {
        if ($finding->code === $code) {
            return $finding;
        }
    }

    return null;
}

function healthyTree(): string
{
    return routifyTempTree([
        'Shop/Routes/web/home.php' => routifyRouteFile("Route::get('/', fn () => 'home')->name('home');"),
        'Shop/Routes/api/products.php' => routifyRouteFile("Route::get('/products', fn () => 'p')->name('products.index');"),
    ]);
}

it('reports nothing on a healthy configuration', function (): void {
    doctorConfigure(healthyTree());

    expect(doctorRun())->toBe([]);
});

it('reports a configured path that does not exist as an error', function (): void {
    $root = healthyTree();
    doctorConfigure($root);
    config()->set('routify.paths', [$root, $root.'/nope']);

    $finding = doctorFinding(doctorRun(), 'path_missing');

    expect($finding?->level)->toBe(Finding::ERROR);
});

it('reports an invalid stack as an error', function (): void {
    doctorConfigure(healthyTree(), [
        'web' => ['pattern' => null, 'middleware' => ['web']],
        'bad' => ['middleware' => 'web'],
    ]);

    $finding = doctorFinding(doctorRun(), 'stack_invalid');

    expect($finding?->level)->toBe(Finding::ERROR)
        ->and($finding?->stack)->toBe('bad');
});

it('warns about an enabled stack that loads no file', function (): void {
    doctorConfigure(healthyTree(), [
        'web' => ['pattern' => null, 'middleware' => ['web']],
        'admin' => ['pattern' => null, 'middleware' => ['web']],
    ]);

    $finding = doctorFinding(doctorRun(), 'stack_empty');

    expect($finding?->level)->toBe(Finding::WARNING)
        ->and($finding?->stack)->toBe('admin');
});

it('warns about an http stack file that registers no route', function (): void {
    $root = healthyTree();
    routifyWriteFile($root.'/Shop/Routes/api/helpers.php', "<?php\n\n// not a route file\n");
    doctorConfigure($root);

    $finding = doctorFinding(doctorRun(), 'file_without_routes');

    expect($finding?->level)->toBe(Finding::WARNING)
        ->and($finding?->file)->toBe('Shop/Routes/api/helpers.php');
});

it('reports a file that throws while loading as an error', function (): void {
    $root = healthyTree();
    routifyWriteFile($root.'/Shop/Routes/web/broken.php', "<?php\n\nthrow new RuntimeException('boom');\n");
    doctorConfigure($root);

    $finding = doctorFinding(doctorRun(), 'file_load_failed');

    expect($finding?->level)->toBe(Finding::ERROR)
        ->and($finding?->message)->toContain('boom');
});

it('warns about a route name registered twice, listing both files', function (): void {
    $root = healthyTree();
    routifyWriteFile($root.'/Blog/Routes/api/posts.php', routifyRouteFile("Route::get('/posts', fn () => 'x')->name('products.index');"));
    doctorConfigure($root);

    $finding = doctorFinding(doctorRun(), 'duplicate_route_name');

    expect($finding?->level)->toBe(Finding::WARNING)
        ->and($finding?->message)->toContain('api.products.index')
        ->and($finding?->files)->toBe(['Blog/Routes/api/posts.php', 'Shop/Routes/api/products.php']);
});

it('does not report unnamed routes that only inherit a group name prefix', function (): void {
    // Laravel names an unnamed route in a name-prefixed group after the
    // prefix alone ("api.", "api.orders."): that is not a declared name.
    $root = healthyTree();
    routifyWriteFile($root.'/Shop/Routes/api/orders.php', routifyRouteFile("Route::redirect('/orders', '/orders/list');"));
    routifyWriteFile($root.'/Blog/Routes/api/posts.php', routifyRouteFile("Route::redirect('/posts', '/posts/list');"));
    routifyWriteFile($root.'/Blog/Routes/api/tags.php', routifyRouteFile("Route::name('tags.')->group(fn () => Route::redirect('/tags', '/t'));"));
    routifyWriteFile($root.'/Shop/Routes/api/labels.php', routifyRouteFile("Route::name('tags.')->group(fn () => Route::redirect('/labels', '/l'));"));
    doctorConfigure($root);

    expect(doctorFinding(doctorRun(), 'duplicate_route_name'))->toBeNull();
});

it('never touches the application router', function (): void {
    doctorConfigure(healthyTree());
    $router = app('router');
    $before = count($router->getRoutes()->getRoutes());

    doctorRun();

    expect(count(app('router')->getRoutes()->getRoutes()))->toBe($before)
        ->and(Route::getFacadeRoot())->toBe($router);
});

it('reports a cold cache as info', function (): void {
    doctorConfigure(healthyTree());
    config()->set('routify.cache.enabled', true);

    $finding = doctorFinding(doctorRun(), 'cache_cold');

    expect($finding?->level)->toBe(Finding::INFO);
});

it('warns about a cached discovery that no longer matches the filesystem', function (): void {
    $root = healthyTree();
    doctorConfigure($root);
    config()->set('routify.cache.enabled', true);
    config()->set('routify.cache.validate', 'none');
    $this->app->forgetInstance(RouteDiscoverer::class);
    $this->artisan('routify:cache')->assertSuccessful();

    routifyWriteFile($root.'/Shop/Routes/api/orders.php', routifyRouteFile("Route::get('/orders', fn () => 'o')->name('orders.index');"));

    $finding = doctorFinding(doctorRun(), 'cache_stale');

    expect($finding?->level)->toBe(Finding::WARNING)
        ->and($finding?->stack)->toBe('api');
});

it('warns when the cache is disabled in production', function (): void {
    doctorConfigure(healthyTree());
    $this->app['env'] = 'production';

    $finding = doctorFinding(doctorRun(), 'cache_disabled_in_production');

    expect($finding?->level)->toBe(Finding::WARNING);
});

it('serialises a finding without null keys', function (): void {
    $finding = new Finding(Finding::WARNING, 'stack_empty', 'msg', stack: 'admin');

    expect($finding->toArray())->toBe([
        'level' => 'warning',
        'code' => 'stack_empty',
        'message' => 'msg',
        'stack' => 'admin',
    ]);
});
