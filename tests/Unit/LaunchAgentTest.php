<?php

declare(strict_types=1);

use Tests\Support\FakeLaunchctl;
use TheVosCache\McpSuite\Service\Launchd\LaunchAgent;

function agent(string $folder): LaunchAgent
{
    return new LaunchAgent(
        label: 'nl.thevoscache.demo',
        program: ['/usr/local/bin/demo', 'serve:start'],
        environment: ['DEMO_HOME' => '/Users/me/.demo & co'],
        logPath: '/Users/me/.demo/serve.log',
        agentsFolder: $folder,
    );
}

it('writes a plist that keeps the service running', function () {
    $plist = agent('/x')->plist();

    expect($plist)->toContain('<string>nl.thevoscache.demo</string>')
        ->and($plist)->toContain("<string>/usr/local/bin/demo</string>\n        <string>serve:start</string>")
        ->and($plist)->toContain('<key>KeepAlive</key>')
        ->and($plist)->toContain('<key>RunAtLoad</key>')
        ->and($plist)->toContain('<key>DEMO_HOME</key>')
        ->and($plist)->toContain('/Users/me/.demo &amp; co')
        ->and($plist)->toContain('<string>/Users/me/.demo/serve.log</string>');
});

it('installs: writes the plist and loads it, after unloading an old one', function () {
    $folder = temporaryFolder().'/LaunchAgents';
    $launchctl = new FakeLaunchctl;

    agent($folder)->install($launchctl);

    $path = $folder.'/nl.thevoscache.demo.plist';
    expect(file_get_contents($path))->toBe(agent($folder)->plist())
        ->and(fileperms($path) & 0777)->toBe(0644)
        ->and($launchctl->calls)->toBe([
            ['bootout', 'gui/501/nl.thevoscache.demo'],
            ['bootstrap', 'gui/501', $path],
        ]);
});

it('uninstalls: unloads it and removes the plist', function () {
    $folder = temporaryFolder().'/LaunchAgents';
    $launchctl = new FakeLaunchctl;
    agent($folder)->install($launchctl);
    $launchctl->calls = [];

    agent($folder)->uninstall($launchctl);

    expect(file_exists($folder.'/nl.thevoscache.demo.plist'))->toBeFalse()
        ->and($launchctl->calls)->toBe([['bootout', 'gui/501/nl.thevoscache.demo']])
        ->and(agent($folder)->isInstalled())->toBeFalse();
});

it('runs a PHP script that starts itself (a PHAR) with php, since launchd has no php on its PATH', function () {
    $folder = temporaryFolder();
    file_put_contents($folder.'/tool', "#!/usr/bin/env php\n<?php\n");
    file_put_contents($folder.'/binary', "\x7fELF");

    expect(LaunchAgent::program([$folder.'/tool', 'serve:start'], '/opt/php'))->toBe(['/opt/php', $folder.'/tool', 'serve:start'])
        ->and(LaunchAgent::program([$folder.'/binary', 'serve:start'], '/opt/php'))->toBe([$folder.'/binary', 'serve:start'])
        ->and(LaunchAgent::program(['/opt/php', $folder.'/tool', 'serve:start'], '/opt/php'))->toBe(['/opt/php', $folder.'/tool', 'serve:start'])
        ->and(LaunchAgent::program(['/no/such/file', 'serve:start'], '/opt/php'))->toBe(['/no/such/file', 'serve:start']);
});
