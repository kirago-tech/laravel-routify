<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Discovery\DirectorySignature;
use Kirago\Routify\Exceptions\InvalidConfigurationException;

/**
 * A new discoverer instance = what the next request would get.
 */
function nextRequestDiscoverer(Application $app): RouteDiscoverer
{
    $app->forgetInstance(RouteDiscoverer::class);

    return $app->make(RouteDiscoverer::class);
}

beforeEach(function (): void {
    config()->set('routify.cache.enabled', true);
    $this->root = routifyTempTree(['Shop/Routes/api/products.php']);
    config()->set('routify.paths', [$this->root]);
});

it('sees an added file on the next request with validate = signature', function (): void {
    config()->set('routify.cache.validate', 'signature');
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(2);
});

it('does not see an added file with validate = none', function (): void {
    config()->set('routify.cache.validate', 'none');
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);
});

it('validates once per process under auto while running unit tests', function (): void {
    config()->set('routify.cache.validate', 'auto');
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    DirectorySignature::flushProcessMemo();
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(2);
});

it('validates on every request under auto in a local environment', function (): void {
    config()->set('routify.cache.validate', 'auto');
    $this->app['env'] = 'local';
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(2);
});

it('skips signature validation under auto in production', function (): void {
    config()->set('routify.cache.validate', 'auto');
    $this->app['env'] = 'production';
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');
    DirectorySignature::flushProcessMemo();

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);
});

it('defaults to auto when the key is absent from a published 1.1 config', function (): void {
    config()->set('routify.cache', ['enabled' => true, 'key' => 'routify:files', 'store' => null]);
    $this->app['env'] = 'local';
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(2);
});

it('rejects an unknown validate value', function (): void {
    config()->set('routify.cache.validate', 'sometimes');

    expect(fn () => nextRequestDiscoverer($this->app))
        ->toThrow(InvalidConfigurationException::class, 'routify.cache.validate');
});
