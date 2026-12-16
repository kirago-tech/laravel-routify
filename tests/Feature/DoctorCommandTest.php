<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    // The fixtures have no channels nor ai file: disable those stacks so
    // the fixture configuration is fully healthy.
    config()->set('routify.stacks.channels.enabled', false);
    config()->set('routify.stacks.ai.enabled', false);
});

it('says the configuration is healthy and exits 0', function (): void {
    $this->artisan('routify:doctor')
        ->assertSuccessful()
        ->expectsOutputToContain('Routify configuration looks healthy.');
});

it('exits 0 on warnings only, 1 with --strict', function (): void {
    config()->set('routify.stacks.channels.enabled', true);

    $this->artisan('routify:doctor')
        ->assertSuccessful()
        ->expectsOutputToContain('no route file was discovered');

    $this->artisan('routify:doctor --strict')->assertFailed();
});

it('exits 1 when an error is found', function (): void {
    config()->set('routify.paths', [dirname(__DIR__).'/fixtures/modules', '/definitely/missing/path']);

    $this->artisan('routify:doctor')
        ->assertFailed()
        ->expectsOutputToContain('does not exist');
});

it('outputs schema 1 json with a status and the checks', function (): void {
    config()->set('routify.stacks.channels.enabled', true);

    $exit = Artisan::call('routify:doctor', ['--json' => true]);
    $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0)
        ->and($json['schema'])->toBe(1)
        ->and($json['status'])->toBe('warning')
        ->and($json['checks'][0])->toMatchArray([
            'level' => 'warning',
            'code' => 'stack_empty',
            'stack' => 'channels',
        ]);
});
