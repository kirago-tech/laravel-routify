<?php

declare(strict_types=1);

use Kirago\Routify\Discovery\DirectorySignature;

afterEach(function (): void {
    DirectorySignature::flushProcessMemo();
});

it('returns the missing marker for a path that does not exist', function (): void {
    expect((new DirectorySignature)->compute('/definitely/not/here-'.bin2hex(random_bytes(4))))
        ->toBe(DirectorySignature::MISSING);
});

it('is stable for an unchanged tree', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php', 'B/Routes/web.php']);

    expect((new DirectorySignature)->compute($root))
        ->toBe((new DirectorySignature)->compute($root));
});

it('changes when a file is added deep in the tree', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $before = (new DirectorySignature)->compute($root);

    routifyWriteFile($root.'/A/Routes/api/v2/orders.php');

    expect((new DirectorySignature)->compute($root))->not->toBe($before);
});

it('changes when a file is deleted', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php', 'A/Routes/api/orders.php']);
    $before = (new DirectorySignature)->compute($root);

    unlink($root.'/A/Routes/api/orders.php');

    expect((new DirectorySignature)->compute($root))->not->toBe($before);
});

it('changes when a file is renamed', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $before = (new DirectorySignature)->compute($root);

    rename($root.'/A/Routes/api/billing.php', $root.'/A/Routes/api/invoices.php');

    expect((new DirectorySignature)->compute($root))->not->toBe($before);
});

it('ignores a change of file content', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $before = (new DirectorySignature)->compute($root);

    file_put_contents($root.'/A/Routes/api/billing.php', "<?php\n// edited\n");

    expect((new DirectorySignature)->compute($root))->toBe($before);
});

it('memoises per instance by default', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $signature = new DirectorySignature;
    $before = $signature->compute($root);

    routifyWriteFile($root.'/A/Routes/api/late.php');

    expect($signature->compute($root))->toBe($before)
        ->and((new DirectorySignature)->compute($root))->not->toBe($before);
});

it('memoises per process when asked, until the process memo is flushed', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $before = (new DirectorySignature(perProcess: true))->compute($root);

    routifyWriteFile($root.'/A/Routes/api/late.php');

    expect((new DirectorySignature(perProcess: true))->compute($root))->toBe($before);

    DirectorySignature::flushProcessMemo();

    expect((new DirectorySignature(perProcess: true))->compute($root))->not->toBe($before);
});
