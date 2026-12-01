<?php

declare(strict_types=1);

/**
 * Create a throw-away directory tree for one test. Every tree is removed
 * after the test by routifyCleanupTempTrees() (wired in tests/Pest.php).
 *
 * @param  array<int|string, string>  $files  either "relative/path.php" entries
 *                                             (content "<?php\n") or
 *                                             "relative/path.php" => content
 */
function routifyTempTree(array $files = []): string
{
    $root = str_replace('\\', '/', sys_get_temp_dir()).'/routify-tree-'.bin2hex(random_bytes(6));
    mkdir($root, 0o777, true);

    foreach ($files as $relative => $content) {
        if (is_int($relative)) {
            $relative = $content;
            $content = "<?php\n";
        }
        routifyWriteFile($root.'/'.$relative, $content);
    }

    $GLOBALS['_routify_temp_trees'][] = $root;

    return $root;
}

function routifyWriteFile(string $path, string $content = "<?php\n"): string
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0o777, true);
    }
    file_put_contents($path, $content);

    return str_replace('\\', '/', $path);
}

/**
 * Build the source of a route file that uses the Route facade.
 */
function routifyRouteFile(string $body): string
{
    return "<?php\n\ndeclare(strict_types=1);\n\nuse Illuminate\\Support\\Facades\\Route;\n\n".$body."\n";
}

function routifyCleanupTempTrees(): void
{
    foreach ($GLOBALS['_routify_temp_trees'] ?? [] as $root) {
        if (! is_dir($root)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $node) {
            $node->isDir() ? @rmdir($node->getPathname()) : @unlink($node->getPathname());
        }
        @rmdir($root);
    }
    $GLOBALS['_routify_temp_trees'] = [];
}
