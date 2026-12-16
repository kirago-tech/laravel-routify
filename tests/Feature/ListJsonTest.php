<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

/**
 * @return array<string, mixed>
 */
function routifyListJson(array $options = []): array
{
    $exit = Artisan::call('routify:list', ['--json' => true] + $options);
    expect($exit)->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('outputs schema 1 with paths and every stack configuration', function (): void {
    $json = routifyListJson();

    expect($json['schema'])->toBe(1)
        ->and($json['paths'])->toBe([str_replace('\\', '/', dirname(__DIR__).'/fixtures/modules')])
        ->and(array_column($json['stacks'], 'name'))->toBe(['web', 'api', 'console', 'channels', 'ai']);

    $api = $json['stacks'][1];
    expect($api)->toMatchArray([
        'name' => 'api',
        'enabled' => true,
        'context' => 'http',
        'pattern' => 'api*.php',
        'middleware' => ['api'],
        'prefix' => 'api',
        'name_prefix' => 'api.',
        'domain' => null,
    ]);
});

it('reports how each file was matched', function (): void {
    $api = routifyListJson(['--stack' => 'api'])['stacks'][0];
    $matched = array_column($api['files'], 'matched_by', 'relative');

    expect($matched['ModuleA/Routes/api.php'])->toBe('pattern')
        ->and($matched['ModuleF/Routes/api/billing.php'])->toBe('folder');
});

it('reports a file matched by both modes once, as both', function (): void {
    $root = routifyTempTree(['Shop/Routes/api/api-legacy.php']);
    config()->set('routify.paths', [$root]);

    $api = routifyListJson(['--stack' => 'api'])['stacks'][0];

    expect($api['files'])->toHaveCount(1)
        ->and($api['files'][0])->toBe([
            'path' => $root.'/Shop/Routes/api/api-legacy.php',
            'relative' => 'Shop/Routes/api/api-legacy.php',
            'base_path' => $root,
            'matched_by' => 'both',
        ]);
});

it('lists disabled stacks with no files', function (): void {
    config()->set('routify.stacks.channels.enabled', false);

    $channels = routifyListJson(['--stack' => 'channels'])['stacks'][0];

    expect($channels['enabled'])->toBeFalse()
        ->and($channels['files'])->toBe([]);
});

it('fails on an unknown stack, in json and table mode', function (): void {
    expect(Artisan::call('routify:list', ['--stack' => 'nope', '--json' => true]))->toBe(1);

    $this->artisan('routify:list --stack=nope')
        ->assertFailed()
        ->expectsOutputToContain('Unknown Routify stack "nope"');
});
