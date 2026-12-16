<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Kirago\Routify\Support\Doctor;
use Kirago\Routify\Support\Finding;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Mcp\Server\Registrar;

function mcpServerFile(string $body): string
{
    return "<?php\n\ndeclare(strict_types=1);\n\nuse Laravel\\Mcp\\Facades\\Mcp;\n\n".$body."\n";
}

/**
 * @param  array<string, array<string, mixed>>|null  $stacks
 * @return list<Finding>
 */
function mcpDoctorRun(string $root, ?array $stacks = null, ?bool $mcpInstalled = null): array
{
    config()->set('routify.paths', [$root]);
    config()->set('routify.stacks', $stacks ?? [
        'ai' => ['pattern' => 'ai.php'],
    ]);

    return (new Doctor(app(), app(Config::class), app(CacheFactory::class), $mcpInstalled))->diagnose();
}

/**
 * @param  list<Finding>  $findings
 * @return list<string>
 */
function mcpCodes(array $findings): array
{
    return array_map(static fn (Finding $finding): string => $finding->code, $findings);
}

/**
 * @param  list<Finding>  $findings
 */
function mcpFinding(array $findings, string $code): ?Finding
{
    foreach ($findings as $finding) {
        if ($finding->code === $code) {
            return $finding;
        }
    }

    return null;
}

it('reports a file calling an absent laravel/mcp instead of a load failure', function (): void {
    $root = routifyTempTree([
        'Billing/Routes/ai.php' => "<?php\n\n\\Laravel\\Mcp\\Facades\\RoutifyAbsentMcp::web('/mcp/billing', 'BillingServer');\n",
    ]);

    $findings = mcpDoctorRun($root, mcpInstalled: false);
    $finding = mcpFinding($findings, 'mcp_package_missing');

    expect(mcpCodes($findings))->toBe(['mcp_package_missing'])
        ->and($finding?->level)->toBe(Finding::ERROR)
        ->and($finding?->stack)->toBe('ai')
        ->and($finding?->file)->toBe('Billing/Routes/ai.php');
});

it('keeps file_load_failed for other errors when laravel/mcp is absent', function (): void {
    $root = routifyTempTree([
        'Billing/Routes/ai.php' => "<?php\n\nthrow new RuntimeException('boom');\n",
    ]);

    expect(mcpCodes(mcpDoctorRun($root, mcpInstalled: false)))->toBe(['file_load_failed']);
});

describe('with laravel/mcp', function (): void {
    beforeEach(function (): void {
        if (! class_exists(McpServiceProvider::class)) {
            $this->markTestSkipped('laravel/mcp is not installed.');
        }

        $this->app->register(McpServiceProvider::class);
    });

    it('reports nothing on MCP servers loaded by the default ai stack', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/ai.php' => mcpServerFile("Mcp::web('/mcp/billing', 'BillingServer')->middleware('auth');"),
            'Billing/Routes/ai/local.php' => mcpServerFile("Mcp::local('billing', 'BillingServer');"),
            'Shop/Routes/ai.php' => mcpServerFile("Mcp::web('/mcp/shop', 'ShopServer');\nMcp::local('shop', 'ShopServer');"),
        ]);

        expect(mcpDoctorRun($root))->toBe([]);
    });

    it('does not report a file that only declares local servers as without routes', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/ai.php' => mcpServerFile("Mcp::local('billing', 'BillingServer');"),
        ]);

        expect(mcpCodes(mcpDoctorRun($root)))->not->toContain('file_without_routes');
    });

    it('still reports an ai file without route nor local server', function (): void {
        $root = routifyTempTree(['Billing/Routes/ai.php']);

        expect(mcpCodes(mcpDoctorRun($root)))->toBe(['file_without_routes']);
    });

    it('reports an MCP server loaded by a stack with the web middleware', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/mcp/server.php' => mcpServerFile("Mcp::web('/mcp/billing', 'BillingServer');"),
        ]);

        $findings = mcpDoctorRun($root, ['mcp' => ['pattern' => null, 'middleware' => ['web']]]);
        $finding = mcpFinding($findings, 'mcp_route_behind_web');

        expect(mcpCodes($findings))->toBe(['mcp_route_behind_web'])
            ->and($finding?->level)->toBe(Finding::ERROR)
            ->and($finding?->stack)->toBe('mcp')
            ->and($finding?->file)->toBe('Billing/Routes/mcp/server.php')
            ->and($finding?->message)->toContain('/mcp/billing');
    });

    it('reports MCP routes named by the stack name prefix, without a duplicate name finding', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/ai.php' => mcpServerFile("Mcp::web('/mcp/billing', 'BillingServer');"),
            'Shop/Routes/ai.php' => mcpServerFile("Mcp::web('/mcp/shop', 'ShopServer');"),
        ]);

        $findings = mcpDoctorRun($root, ['ai' => ['pattern' => 'ai.php', 'name' => 'mcp']]);

        expect(mcpCodes($findings))->toBe(['mcp_route_named_by_stack', 'mcp_route_named_by_stack'])
            ->and($findings[0]->level)->toBe(Finding::WARNING)
            ->and($findings[0]->file)->toBe('Billing/Routes/ai.php')
            ->and($findings[1]->file)->toBe('Shop/Routes/ai.php');
    });

    it('still reports duplicate names of ordinary routes next to MCP routes', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/ai.php' => mcpServerFile("Mcp::web('/mcp/billing', 'BillingServer');\n\\Illuminate\\Support\\Facades\\Route::get('/a', fn () => 'a')->name('docs');"),
            'Shop/Routes/ai.php' => mcpServerFile("\\Illuminate\\Support\\Facades\\Route::get('/b', fn () => 'b')->name('docs');"),
        ]);

        expect(mcpCodes(mcpDoctorRun($root)))->toBe(['duplicate_route_name']);
    });

    it('reports a local handle declared by two files', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/ai.php' => mcpServerFile("Mcp::local('erp', 'BillingServer');"),
            'Shop/Routes/ai.php' => mcpServerFile("Mcp::local('erp', 'ShopServer');"),
        ]);

        $findings = mcpDoctorRun($root);
        $finding = mcpFinding($findings, 'mcp_local_handle_duplicate');

        expect(mcpCodes($findings))->toBe(['mcp_local_handle_duplicate'])
            ->and($finding?->level)->toBe(Finding::ERROR)
            ->and($finding?->files)->toBe(['Billing/Routes/ai.php', 'Shop/Routes/ai.php'])
            ->and($finding?->message)->toContain('"erp"');
    });

    it('reports routes/ai.php discovered by Routify as loaded twice', function (): void {
        $base = routifyTempTree([
            'routes/ai.php' => mcpServerFile("Mcp::web('/mcp/app', 'AppServer');"),
        ]);
        $this->app->setBasePath($base);

        $findings = mcpDoctorRun($base.'/routes');
        $finding = mcpFinding($findings, 'mcp_routes_file_double_loaded');

        expect(mcpCodes($findings))->toBe(['mcp_routes_file_double_loaded'])
            ->and($finding?->level)->toBe(Finding::ERROR)
            ->and($finding?->stack)->toBe('ai')
            ->and($finding?->file)->toBe('ai.php');
    });

    it('orders the MCP findings after duplicate names and shadowed routes', function (): void {
        $root = routifyTempTree([
            'Billing/Routes/mcp/server.php' => mcpServerFile("Mcp::web('/mcp/billing', 'BillingServer');\nMcp::local('erp', 'BillingServer');\n\\Illuminate\\Support\\Facades\\Route::get('/a', fn () => 'a')->name('docs');"),
            'Shop/Routes/mcp/server.php' => mcpServerFile("Mcp::local('erp', 'ShopServer');\n\\Illuminate\\Support\\Facades\\Route::get('/a', fn () => 'a')->name('docs');"),
        ]);

        $codes = mcpCodes(mcpDoctorRun($root, ['mcp' => ['pattern' => null, 'middleware' => ['web']]]));

        expect($codes)->toBe([
            'duplicate_route_name',
            'route_shadowed',
            'mcp_route_behind_web',
            'mcp_local_handle_duplicate',
        ]);
    });

    it('restores the Registrar and the Mcp facade of the application', function (): void {
        Mcp::local('app-server', 'AppServer');
        $registrar = app(Registrar::class);
        $root = routifyTempTree([
            'Billing/Routes/ai.php' => mcpServerFile("Mcp::web('/mcp/billing', 'BillingServer');\nMcp::local('billing', 'BillingServer');"),
        ]);

        mcpDoctorRun($root);

        expect(app(Registrar::class))->toBe($registrar)
            ->and(Mcp::getFacadeRoot())->toBe($registrar)
            ->and(Mcp::getLocalServer('app-server'))->toBeCallable()
            ->and(Mcp::getLocalServer('billing'))->toBeNull()
            ->and(Mcp::getWebServer('mcp/billing'))->toBeNull();
    });
});
