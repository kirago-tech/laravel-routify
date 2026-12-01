<?php

declare(strict_types=1);

use Kirago\Routify\Discovery\FilesystemRouteDiscoverer;
use Kirago\Routify\Support\DiscoveredFile;
use Kirago\Routify\Support\StackConfig;
use Kirago\Routify\Support\StackInventory;

it('lists each file once with how it was matched', function (): void {
    $root = routifyTempTree([
        'Shop/Routes/api.php',              // pattern only
        'Shop/Routes/api/products.php',     // folder only
        'Shop/Routes/api/api-legacy.php',   // pattern AND folder
    ]);
    $stack = StackConfig::fromArray('api', ['pattern' => 'api*.php']);

    $files = (new StackInventory(new FilesystemRouteDiscoverer))->files($stack, [$root]);

    $byRelative = [];
    foreach ($files as $file) {
        $byRelative[$file->relative] = $file->matchedBy;
    }
    expect($byRelative)->toBe([
        'Shop/Routes/api.php' => DiscoveredFile::MATCHED_BY_PATTERN,
        'Shop/Routes/api/api-legacy.php' => DiscoveredFile::MATCHED_BY_BOTH,
        'Shop/Routes/api/products.php' => DiscoveredFile::MATCHED_BY_FOLDER,
    ]);
});

it('exposes absolute path and normalised base path', function (): void {
    $root = routifyTempTree(['Shop/Routes/api/products.php']);
    $stack = StackConfig::fromArray('api', []);

    [$file] = (new StackInventory(new FilesystemRouteDiscoverer))->files($stack, [$root]);

    expect($file->path)->toBe($root.'/Shop/Routes/api/products.php')
        ->and($file->basePath)->toBe($root);
});

it('returns an empty list when nothing matches', function (): void {
    $root = routifyTempTree(['Shop/Misc/helper.php']);
    $stack = StackConfig::fromArray('admin', []);

    expect((new StackInventory(new FilesystemRouteDiscoverer))->files($stack, [$root]))->toBe([]);
});
