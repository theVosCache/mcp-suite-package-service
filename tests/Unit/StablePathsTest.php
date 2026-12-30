<?php

declare(strict_types=1);

use TheVosCache\McpSuite\Common\Install\HomebrewCask;
use TheVosCache\McpSuite\Service\Install\StablePaths;

it('takes the fixed path of Homebrew\'s PHP, and leaves another PHP as it is', function () {
    $prefix = brewPrefix();
    mkdir("{$prefix}/Cellar/php@8.4/8.4.9/bin", recursive: true);
    mkdir("{$prefix}/opt");
    $php = "{$prefix}/Cellar/php@8.4/8.4.9/bin/php";
    touch($php);
    chmod($php, 0755);

    expect(StablePaths::php($php))->toBe($php);

    symlink('../Cellar/php@8.4/8.4.9', "{$prefix}/opt/php@8.4");

    expect(StablePaths::php($php))->toBe("{$prefix}/opt/php@8.4/bin/php")
        ->and(StablePaths::php('/usr/local/bin/php'))->toBe('/usr/local/bin/php')
        ->and(StablePaths::command([$php, '/checkout/demo', 'serve:start'], null, $php))->toBe(["{$prefix}/opt/php@8.4/bin/php", '/checkout/demo', 'serve:start']);
});

it('takes the link of the cask, and the command as it is without one', function () {
    $prefix = brewPrefix();
    $file = "{$prefix}/Caskroom/demo/1.0.0/demo";
    mkdir(dirname($file));
    touch($file);

    expect(StablePaths::command([$file, 'serve:start'], HomebrewCask::fromPath($file)))->toBe([$file, 'serve:start']);

    symlink($file, "{$prefix}/bin/demo");

    expect(StablePaths::command([$file, 'serve:start'], HomebrewCask::fromPath($file)))->toBe(["{$prefix}/bin/demo", 'serve:start'])
        ->and(StablePaths::command(['/Users/me/.bin/demo', 'serve:start'], null))->toBe(['/Users/me/.bin/demo', 'serve:start']);
});
