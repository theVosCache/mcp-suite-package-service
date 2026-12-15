<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class)->in('Feature');

require_once __DIR__.'/Fixtures/DemoService.php';

/**
 * A new empty folder with a short path (Unix socket paths must stay under about 100 bytes), removed after the test.
 */
function temporaryFolder(): string
{
    $folder = '/tmp/mss-'.bin2hex(random_bytes(3));
    mkdir($folder, 0700, true);
    $GLOBALS['__temporaryFolders'][] = $folder;

    return $folder;
}

afterEach(function () {
    foreach ($GLOBALS['__temporaryFolders'] ?? [] as $folder) {
        if (is_dir($folder)) {
            exec('rm -rf '.escapeshellarg($folder));
        }
    }
    $GLOBALS['__temporaryFolders'] = [];
});
