#!/usr/bin/env php
<?php

// Update.sh runs this before it checks out a release:
//
//     php bin/update-preflight.php <composer.json> <composer.lock>
//
// with the two files of the release it is about to install. It prints one line
// per finding ("Error: ..." or "Warning: ...") and exits 0 when this PHP can
// run the release, 1 when it cannot, 2 when the files could not be read.
//
// It must not need the autoloader: vendor/ may belong to another release, or
// be broken, when this runs.

require dirname(__DIR__).'/src/Update/PlatformRequirements.php';

use App\Update\PlatformRequirements;

if (3 !== $argc) {
    fwrite(STDERR, "Usage: php bin/update-preflight.php <composer.json> <composer.lock>\n");
    exit(2);
}

$files = [];
foreach ([1, 2] as $index) {
    $content = @file_get_contents($argv[$index]);
    $decoded = false === $content ? null : json_decode($content, true);
    if (!is_array($decoded)) {
        echo sprintf("Error: %s could not be read as JSON.\n", basename($argv[$index]));
        exit(2);
    }
    $files[] = $decoded;
}

$report = PlatformRequirements::check(
    $files[0],
    $files[1],
    sprintf('%d.%d.%d', PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_RELEASE_VERSION),
    get_loaded_extensions(),
    8 === PHP_INT_SIZE,
);

foreach ($report['warnings'] as $warning) {
    echo 'Warning: '.$warning."\n";
}
foreach ($report['errors'] as $error) {
    echo 'Error: '.$error."\n";
}

exit([] === $report['errors'] ? 0 : 1);
