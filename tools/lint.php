<?php

declare(strict_types=1);

/**
 * Syntax-check every PHP file of the project (src, tests, config, bin, public,
 * tools) with `php -l`. Exits non-zero on the first broken file set, so it
 * works as a CI step and a pre-push check:  composer lint
 */

$root = dirname(__DIR__);
$files = [$root . '/bin/console'];

foreach (['src', 'tests', 'config', 'public', 'tools'] as $dir) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}

$failed = 0;
foreach ($files as $file) {
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $code);
    if ($code !== 0) {
        $failed++;
        fwrite(STDERR, implode("\n", $output) . "\n");
    }
    $output = [];
}

fwrite(STDOUT, count($files) . ' files checked' . ($failed > 0 ? ", {$failed} with errors" : ', no syntax errors') . "\n");
exit($failed > 0 ? 1 : 0);
