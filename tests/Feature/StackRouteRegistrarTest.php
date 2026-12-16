<?php

declare(strict_types=1);

use Illuminate\Routing\Router;
use Kirago\Routify\Support\StackConfig;
use Kirago\Routify\Support\StackRouteRegistrar;

it('registers an http file with the stack middleware, prefix, name prefix and domain', function (): void {
    $root = routifyTempTree([
        'Shop/Routes/api/products.php' => routifyRouteFile("Route::get('/products', fn () => 'p')->name('products.index');"),
    ]);
    $stack = StackConfig::fromArray('api', [
        'middleware' => ['api'], 'prefix' => 'api', 'name' => 'api.', 'domain' => 'shop.test',
    ]);
    /** @var Router $router */
    $router = $this->app['router'];

    $touched = StackRouteRegistrar::register($router, $stack, $root.'/Shop/Routes/api/products.php');
    $router->getRoutes()->refreshNameLookups();

    $route = $router->getRoutes()->getByName('api.products.index');
    expect($touched)->toBeTrue()
        ->and($route)->not->toBeNull()
        ->and($route->uri())->toBe('api/products')
        ->and($route->getDomain())->toBe('shop.test')
        ->and($route->middleware())->toContain('api');
});

it('registers an http file of a stack without any attribute as written', function (): void {
    $root = routifyTempTree([
        'Shop/Routes/ai/server.php' => routifyRouteFile("Route::post('/mcp/shop', fn () => 'mcp')->name('mcp.shop');"),
    ]);
    $stack = StackConfig::fromArray('ai', ['pattern' => null]);
    /** @var Router $router */
    $router = $this->app['router'];

    $touched = StackRouteRegistrar::register($router, $stack, $root.'/Shop/Routes/ai/server.php');
    $router->getRoutes()->refreshNameLookups();

    $route = $router->getRoutes()->getByName('mcp.shop');
    expect($touched)->toBeTrue()
        ->and($route?->uri())->toBe('mcp/shop')
        ->and($route?->middleware())->toBe([]);
});

it('requires a cli file without touching the router', function (): void {
    $root = routifyTempTree(['Shop/Routes/console/schedule.php']);
    $stack = StackConfig::fromArray('console', []);

    expect(StackRouteRegistrar::register($this->app['router'], $stack, $root.'/Shop/Routes/console/schedule.php'))
        ->toBeFalse();
});
