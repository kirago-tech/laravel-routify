<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

function boostPath(string $relative): string
{
    return dirname(__DIR__, 2).'/resources/boost/'.$relative;
}

it('ships a guideline that Blade can render and that points to the skill', function (): void {
    $rendered = Blade::render((string) file_get_contents(boostPath('guidelines/core.blade.php')));

    expect($rendered)->toContain('Routify')
        ->and($rendered)->toContain('routify-development');
});

it('ships a skill whose frontmatter Boost can read', function (): void {
    $skill = (string) file_get_contents(boostPath('skills/routify-development/SKILL.md'));

    expect($skill)->toStartWith("---\n")
        ->and($skill)->toMatch('/^name: routify-development$/m')
        ->and($skill)->toMatch('/^description: .{40,}$/m')
        ->and($skill)->toContain('routify:list --json')
        ->and($skill)->toContain('routify:doctor');
});

it('ships the reference the skill points to', function (): void {
    expect(is_file(boostPath('skills/routify-development/references/routify-guide.md')))->toBeTrue();
});
