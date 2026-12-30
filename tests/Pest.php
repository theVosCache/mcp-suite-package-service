<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');

require_once __DIR__.'/Fixtures/DemoService.php';

/**
 * A new empty folder with a short path (Unix socket paths must stay under about 100 bytes), removed after the test.
 */
function temporaryFolder(): string
{
    do {
        $folder = '/tmp/mss-'.bin2hex(random_bytes(3));
    } while (file_exists($folder) || ! mkdir($folder, 0700, true));
    $GLOBALS['__temporaryFolders'][] = $folder;

    return $folder;
}

pest()->afterEach(function () {
    foreach ($GLOBALS['__temporaryFolders'] ?? [] as $folder) {
        if (is_dir($folder)) {
            exec('rm -rf '.escapeshellarg($folder));
        }
    }
    $GLOBALS['__temporaryFolders'] = [];
})->in('Feature', 'Unit');

/**
 * A real PHAR with gzip-compressed files, as Box makes a tool's, that runs the demo service (Fixtures/phar-main.php).
 * PHARs can only be written with phar.readonly off, so a separate PHP process makes it.
 */
function makeServicePhar(string $path, string $version = '1.0.0', string $without = ''): string
{
    $root = dirname(__DIR__);
    $folders = [
        'service' => "{$root}/src",
        'common' => "{$root}/vendor/thevoscache/mcp-suite-common/src",
        'event-loop' => "{$root}/vendor/react/event-loop/src",
        'socket' => "{$root}/vendor/react/socket/src",
        'stream' => "{$root}/vendor/react/stream/src",
        'promise' => "{$root}/vendor/react/promise/src",
        'dns' => "{$root}/vendor/react/dns/src",
        'evenement' => "{$root}/vendor/evenement/evenement/src",
        'fixtures' => "{$root}/tests/Fixtures",
    ];
    $files = [
        'version' => $version,
        'late.txt' => 'late file',
        'ServiceProvider.php' => (string) file_get_contents((string) (new ReflectionClass(ServiceProvider::class))->getFileName()),
        'fixtures/LateStop.php' => '<?php namespace Tests\Fixtures; final class LateStop { public static function text(): string { return "late class, "; } }',
    ];
    $script = <<<'PHP'
        [$_, $path, $folders, $files, $without] = $argv;
        $phar = new Phar($path.'.phar');
        foreach (json_decode($folders, true) as $name => $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                $phar->addFile($file->getPathname(), $name.substr($file->getPathname(), strlen($folder)));
            }
        }
        foreach (json_decode($files, true) as $name => $content) {
            $phar->addFromString($name, $content);
        }
        $phar->addFile($folder.'/phar-main.php', 'main.php');
        if ($without !== '') {
            $phar->delete($without);
        }
        $phar->compressFiles(Phar::GZ);
        $phar->setStub("#!/usr/bin/env php\n<?php Phar::mapPhar('demo.phar'); require 'phar://demo.phar/main.php'; __HALT_COMPILER();");
        unset($phar);
        rename($path.'.phar', $path);
        chmod($path, 0755);
        PHP;
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'phar.readonly=0', '-r', $script, $path, json_encode($folders), json_encode($files), $without])).' 2>&1', $output, $exit);
    if ($exit !== 0) {
        throw new RuntimeException('Could not make a PHAR: '.implode("\n", $output));
    }

    return $path;
}

/**
 * A temporary Homebrew prefix with a cask's receipt; installVersion() puts a version in it.
 */
function brewPrefix(string $token = 'demo'): string
{
    $prefix = (string) realpath(temporaryFolder());
    mkdir("{$prefix}/bin");
    mkdir("{$prefix}/Caskroom/{$token}/.metadata", recursive: true);
    file_put_contents("{$prefix}/Caskroom/{$token}/.metadata/INSTALL_RECEIPT.json", '{}');

    return $prefix;
}

function waitUntil(Closure $condition, float $seconds = 10): bool
{
    $until = microtime(true) + $seconds;
    while (! $condition()) {
        if (microtime(true) > $until) {
            return false;
        }
        usleep(50_000);
    }

    return true;
}
