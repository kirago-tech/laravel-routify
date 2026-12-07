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
        ->and($rendered)->toContain('laravel-routify-development');
});

it('ships a skill whose frontmatter Boost can read', function (): void {
    $skill = (string) file_get_contents(boostPath('skills/laravel-routify-development/SKILL.md'));

    expect($skill)->toStartWith("---\n")
        ->and($skill)->toMatch('/^name: laravel-routify-development$/m')
        ->and($skill)->toMatch('/^description: Use when .{40,1000}$/m')
        ->and($skill)->toContain('routify:list --json')
        ->and($skill)->toContain('routify:doctor');
});

it('ships every reference the skill points to', function (): void {
    $skill = (string) file_get_contents(boostPath('skills/laravel-routify-development/SKILL.md'));
    preg_match_all('#`(references/[\w-]+\.md)`#', $skill, $matches);

    expect($matches[1])->not->toBeEmpty();
    foreach ($matches[1] as $reference) {
        expect(is_file(boostPath('skills/laravel-routify-development/'.$reference)))->toBeTrue($reference.' is missing');
    }
});

it('documents every routify:doctor finding code in the guide', function (): void {
    $guide = (string) file_get_contents(boostPath('skills/laravel-routify-development/references/routify-guide.md'));
    preg_match_all("#Finding::(?:ERROR|WARNING|INFO),\s*'([a-z_]+)'#", (string) file_get_contents(dirname(__DIR__, 2).'/src/Support/Doctor.php'), $codes);

    expect($codes[1])->not->toBeEmpty();
    foreach (array_unique($codes[1]) as $code) {
        expect($guide)->toContain('`'.$code.'`');
    }
});
