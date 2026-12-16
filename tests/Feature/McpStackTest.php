<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kirago\Routify\Discovery\FilesystemRouteDiscoverer;
use Kirago\Routify\Facades\Routify;
use Kirago\Routify\RoutifyManager;
use Kirago\Routify\Support\StackConfig;
use Kirago\Routify\Support\StackInventory;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Mcp\Server\Registrar;

function mcpFile(string $body): string
{
    return "<?php\n\ndeclare(strict_types=1);\n\nuse Laravel\\Mcp\\Facades\\Mcp;\n\n".$body."\n";
}

/**
 * @return list<string>
 */
function aiStackFiles(string $root): array
{
    $stack = StackConfig::fromArray('ai', (array) config('routify.stacks.ai'));
    $files = (new StackInventory(new FilesystemRouteDiscoverer))->files($stack, [$root]);

    return array_map(static fn ($file): string => $file->relative, $files);
}

it('ships an ai stack in the http context, without middleware, prefix nor name', function (): void {
    $config = (array) config('routify.stacks.ai');
    $stack = StackConfig::fromArray('ai', $config);

    expect($config['enabled'])->toBe(class_exists(Registrar::class))
        ->and($stack->context)->toBe(StackConfig::CONTEXT_HTTP)
        ->and($stack->pattern)->toBe('ai.php')
        ->and($stack->middleware)->toBe([])
        ->and($stack->prefix)->toBeNull()
        ->and($stack->namePrefix)->toBeNull()
        ->and($stack->domain)->toBeNull();
});

it('discovers ai.php and the ai folder, but not files merely starting with ai', function (): void {
    $root = routifyTempTree([
        'Billing/Routes/ai.php',
        'Billing/Routes/ai/tools.php',
        'Billing/Routes/airlines.php',
        'Billing/Routes/airport.php',
    ]);

    $files = aiStackFiles($root);
    sort($files);

    expect($files)->toBe(['Billing/Routes/ai.php', 'Billing/Routes/ai/tools.php']);
});

describe('with laravel/mcp', function (): void {
    beforeEach(function (): void {
        if (! class_exists(McpServiceProvider::class)) {
            $this->markTestSkipped('laravel/mcp is not installed.');
        }

        $this->app->register(McpServiceProvider::class);
    });

    it('registers the POST, GET and DELETE routes of an Mcp::web() server declared in a module', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/ai.php' => mcpFile("Mcp::web('/mcp/billing', 'Modules\\\\Billing\\\\BillingServer');"),
        ]);
        config()->set('routify.paths', [$root]);

        Routify::for('ai')->load();

        $routes = array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            static fn ($route): bool => $route->uri() === 'mcp/billing',
        ));
        $methods = array_merge(...array_map(static fn ($route): array => $route->methods(), $routes));
        sort($methods);
        $post = array_values(array_filter($routes, static fn ($route): bool => in_array('POST', $route->methods(), true)))[0];

        expect($methods)->toBe(['DELETE', 'GET', 'HEAD', 'POST'])
            ->and($post->gatherMiddleware())->toContain(ValidateMcpHeaders::class)
            ->and($post->gatherMiddleware())->not->toContain('web');
    });

    it('registers an Mcp::local() server declared in a module, in console', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/ai/local.php' => mcpFile("Mcp::local('billing', 'Modules\\\\Billing\\\\BillingServer');"),
        ]);
        config()->set('routify.paths', [$root]);

        expect($this->app->runningInConsole())->toBeTrue();

        // What RoutifyServiceProvider::boot() runs before artisan mcp:start.
        app(RoutifyManager::class)->discover();

        expect(Mcp::getLocalServer('billing'))->toBeCallable();
    });
});
