<?php

declare(strict_types=1);

use Kirago\Routify\Tests\TestCase;

require_once __DIR__.'/Helpers.php';

uses(TestCase::class)->in('Feature');

uses()->afterEach(function (): void {
    routifyCleanupTempTrees();
})->in('Feature', 'Unit');
