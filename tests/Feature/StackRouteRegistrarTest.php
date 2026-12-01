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

it('requires a cli file without touching the router', function (): void {
    $root = routifyTempTree(['Shop/Routes/console/schedule.php']);
    $stack = StackConfig::fromArray('console', []);

    expect(StackRouteRegistrar::register($this->app['router'], $stack, $root.'/Shop/Routes/console/schedule.php'))
        ->toBeFalse();
});
