<?php

declare(strict_types=1);

arch('every class uses strict types')
    ->expect('TheVosCache\McpSuite\Service')
    ->toUseStrictTypes();

arch('no debugging left behind')
    ->expect(['dd', 'dump', 'var_dump', 'ray'])
    ->not->toBeUsed();

it('has strict types in every PHP file, tests included', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2), FilesystemIterator::SKIP_DOTS));
    $missing = [];
    foreach ($files as $file) {
        $path = $file->getPathname();
        if ($file->getExtension() !== 'php' || str_contains($path, '/vendor/')) {
            continue;
        }
        if (! str_contains((string) file_get_contents($path), 'declare(strict_types=1);')) {
            $missing[] = $path;
        }
    }

    expect($missing)->toBe([]);
});

arch('the core does not depend on Laravel: only the commands and the provider do')
    ->expect(['TheVosCache\McpSuite\Service\Server', 'TheVosCache\McpSuite\Service\Client', 'TheVosCache\McpSuite\Service\Launchd'])
    ->not->toUse(['Illuminate']);
