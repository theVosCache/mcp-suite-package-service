<?php

declare(strict_types=1);

use React\EventLoop\StreamSelectLoop;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Fixtures\DemoService;
use TheVosCache\McpSuite\Service\Client\ServiceStopper;
use TheVosCache\McpSuite\Service\Client\StopResult;
use TheVosCache\McpSuite\Service\Server\OwnFile;
use TheVosCache\McpSuite\Service\Server\SocketServer;

it('sees that its file was removed, renamed, replaced or overwritten', function () {
    $folder = temporaryFolder();
    $gone = [];
    foreach (['kept', 'removed', 'renamed', 'replaced', 'overwritten'] as $name) {
        file_put_contents("{$folder}/{$name}", 'x');
        $files[$name] = new OwnFile("{$folder}/{$name}");
    }
    unlink($folder.'/removed');
    rename($folder.'/renamed', $folder.'/elsewhere');
    file_put_contents($folder.'/new', 'x');
    rename($folder.'/new', $folder.'/replaced');

    file_put_contents($folder.'/overwritten', 'new content');

    foreach ($files as $name => $file) {
        $gone[$name] = $file->isGone();
    }

    expect($gone)->toBe(['kept' => false, 'removed' => true, 'renamed' => true, 'replaced' => true, 'overwritten' => true])
        ->and(OwnFile::running())->toBeNull();
});

it('does not stop for a file that is away for a moment', function () {
    $home = temporaryFolder();
    file_put_contents($home.'/tool', 'x');
    $loop = new StreamSelectLoop;
    $server = new SocketServer(new DemoService($home), $loop);
    $server->start();
    $server->watch(new OwnFile($home.'/tool'), 0.2);
    $loop->addTimer(0.3, fn () => rename($home.'/tool', $home.'/away'));
    $loop->addTimer(0.5, fn () => rename($home.'/away', $home.'/tool'));
    $stoppedEarly = null;
    $loop->addTimer(1.0, function () use ($server, $home, &$stoppedEarly) {
        $stoppedEarly = $server->isStopped();
        unlink($home.'/tool');
    });
    $guard = $loop->addTimer(5, fn () => $loop->stop());
    $loop->run();
    $loop->cancelTimer($guard);

    expect($stoppedEarly)->toBeFalse()
        ->and($server->isStopped())->toBeTrue();
});

it('stops cleanly when its PHAR is gone, with a stopping hook that still loads classes from it', function () {
    $actions = [
        'removed' => fn (string $folder) => exec('rm -rf '.escapeshellarg($folder)),
        // As Homebrew does in an upgrade: the folder gets another name first and is removed later.
        'renamed, removed later' => function (string $folder) {
            rename($folder, $folder.'.upgrading');
            usleep(500_000);
            exec('rm -rf '.escapeshellarg($folder.'.upgrading'));
        },
        'replaced' => function (string $folder) {
            file_put_contents($folder.'/new', random_bytes(200_000));
            rename($folder.'/new', $folder.'/demo');
        },
    ];
    $phar = makeServicePhar(temporaryFolder().'/demo');
    $services = [];
    foreach (array_keys($actions) as $name) {
        $home = temporaryFolder();
        mkdir($home.'/1.0.0');
        copy($phar, $home.'/1.0.0/demo');
        $services[$name] = [$home, new Process([PHP_BINARY, $home.'/1.0.0/demo', 'serve:start'], env: ['DEMO_HOME' => $home])];
        $services[$name][1]->start();
    }
    foreach ($services as $name => [$home, $process]) {
        expect(waitUntil(fn () => file_exists($home.'/demo.sock')))->toBeTrue($name.': '.$process->getErrorOutput());
    }
    foreach ($services as $name => [$home, $process]) {
        $actions[$name]($home.'/1.0.0');
    }

    foreach ($services as $name => [$home, $process]) {
        $ended = waitUntil(fn () => ! $process->isRunning());
        $process->stop(0);
        expect($ended)->toBeTrue("{$name}: still runs")
            ->and($process->getExitCode())->toBe(0, $name.': '.$process->getErrorOutput())
            ->and(file_get_contents($home.'/stopped'))->toBe('late class, late file')
            ->and(file_exists($home.'/demo.sock'))->toBeFalse()
            ->and($process->getErrorOutput())->toContain('was updated or removed');
    }
});

it('lets an open session of the old version go on with the new version after an upgrade', function () {
    $prefix = brewPrefix();
    $home = temporaryFolder();
    $caskroom = $prefix.'/Caskroom/demo';
    mkdir($caskroom.'/1.0.0');
    makeServicePhar($caskroom.'/1.0.0/demo', '1.0.0');
    symlink($caskroom.'/1.0.0/demo', $prefix.'/bin/demo');
    // The service starts through `#!/usr/bin/env php`: with the PHP of this test.
    mkdir($home.'/php');
    symlink(PHP_BINARY, $home.'/php/php');
    $lines = new InputStream;
    $session = new Process([PHP_BINARY, $prefix.'/bin/demo', 'session'], env: ['DEMO_HOME' => $home, 'PATH' => $home.'/php:'.getenv('PATH')], input: $lines);
    $session->start();
    $lines->write("\n");
    expect(waitUntil(fn () => $session->getOutput() === "1.0.0\n"))->toBeTrue($session->getErrorOutput());

    mkdir($caskroom.'/1.1.0');
    makeServicePhar($caskroom.'/1.1.0/demo', '1.1.0');
    unlink($prefix.'/bin/demo');
    rename($caskroom.'/1.0.0', $caskroom.'/1.0.0.upgrading');
    symlink($caskroom.'/1.1.0/demo', $prefix.'/bin/demo');
    exec('rm -rf '.escapeshellarg($caskroom.'/1.0.0.upgrading'));
    expect(waitUntil(fn () => file_exists($home.'/stopped')))->toBeTrue();

    $lines->write("\n");
    $answered = waitUntil(fn () => $session->getOutput() === "1.0.0\n1.1.0\n");
    $lines->close();
    $session->wait();
    $stopped = (new ServiceStopper(new DemoService($home)))->stop();

    expect($answered)->toBeTrue($session->getOutput().$session->getErrorOutput())
        ->and($stopped)->toBe(StopResult::Stopped);
});

it('keeps the PHAR readable for a process that read nothing new before the PHAR went', function (string $command) {
    $folder = temporaryFolder();
    makeServicePhar($folder.'/demo');
    $lines = new InputStream;
    $client = new Process([PHP_BINARY, $folder.'/demo', $command], env: ['DEMO_HOME' => $folder], input: $lines);
    $client->start();
    expect(waitUntil(fn () => $client->getOutput() === "ready\n"))->toBeTrue($client->getErrorOutput());

    unlink($folder.'/demo');
    $lines->write("\n");
    $lines->close();
    $client->wait();

    expect($client->getOutput())->toBe("ready\nlate class, late file\n", $client->getErrorOutput())
        ->and($client->getExitCode())->toBe(0);
})->with(['a client' => 'quiet', 'only the provider' => 'idle']);

it('goes on and says so, only on stderr, when the file it holds is not in the PHAR', function (string $command) {
    $folder = temporaryFolder();
    makeServicePhar($folder.'/demo', without: 'service/Server/unread.php');
    $client = new Process([PHP_BINARY, $folder.'/demo', $command], env: ['DEMO_HOME' => $folder], input: "\n");
    $client->run();

    expect($client->getOutput())->toBe("ready\nlate class, late file\n")
        ->and($client->getErrorOutput())->toBe('Cannot keep '.realpath($folder)."/demo open: this process may fail after an update.\n");
})->with(['quiet', 'idle']);

it('holds a file that nothing else names', function () {
    $named = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_contains((string) file_get_contents($file->getPathname()), 'unread.php')) {
            $named[] = $file->getFilename();
        }
    }

    expect($named)->toBe(['OwnFile.php'])
        ->and(filesize(dirname(__DIR__, 2).'/src/Server/unread.php'))->toBeGreaterThan(0);
});
