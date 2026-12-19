<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use React\EventLoop\Loop;
use Symfony\Component\Process\Process;
use Tests\Fixtures\DemoService;
use Tests\Support\FakeLaunchctl;
use TheVosCache\McpSuite\Service\Commands\ServeCommand;
use TheVosCache\McpSuite\Service\Commands\StopCommand;
use TheVosCache\McpSuite\Service\Launchd\Launchctl;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

beforeEach(function () {
    $this->home = temporaryFolder();
});

it('says plainly when the tool binds no ServiceDefinition', function () {
    $this->artisan('serve:stop')->expectsOutputToContain('binds no ServiceDefinition')->assertFailed();
});

it('stops a running service, and says so when none runs', function () {
    $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/serve.php', $this->home]);
    $process->start();
    $until = microtime(true) + 5;
    while (! file_exists($this->home.'/demo.sock') && microtime(true) < $until) {
        usleep(20_000);
    }
    app()->instance(ServiceDefinition::class, new DemoService($this->home));

    $this->artisan('serve:stop')->expectsOutputToContain('Stopped the demo service')->assertSuccessful();
    $process->wait();

    $this->artisan('serve:stop')->expectsOutputToContain('The demo service is not running')->assertSuccessful();
});

it('refuses to serve a second service for the same home', function () {
    $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/serve.php', $this->home]);
    $process->start();
    $until = microtime(true) + 5;
    while (! file_exists($this->home.'/demo.sock') && microtime(true) < $until) {
        usleep(20_000);
    }
    app()->instance(ServiceDefinition::class, new DemoService($this->home));

    $this->artisan('serve:start')->expectsOutputToContain('already runs')->assertFailed();

    $process->stop(1);
});

it('installs and uninstalls the launchd agent', function () {
    $launchctl = new FakeLaunchctl;
    app()->instance(Launchctl::class, $launchctl);
    app()->instance('mcp-suite-service.agents_folder', $this->home.'/LaunchAgents');
    app()->instance(ServiceDefinition::class, new DemoService($this->home));

    $this->artisan('service:install')->expectsOutputToContain('nl.thevoscache.demo')->assertSuccessful();

    $plist = (string) file_get_contents($this->home.'/LaunchAgents/nl.thevoscache.demo.plist');
    expect($plist)->toContain('<string>serve:start</string>')
        ->and($plist)->toContain('<key>PATH</key>')
        ->and($launchctl->calls[1][0])->toBe('bootstrap');

    $this->artisan('service:uninstall')->assertSuccessful();

    expect(file_exists($this->home.'/LaunchAgents/nl.thevoscache.demo.plist'))->toBeFalse();
});

it('serve ends when the service was stopped before its loop ran', function () {
    // A stop signal can come right after the socket appears and before serve runs the loop.
    $definition = new class($this->home) extends DemoService
    {
        public function boot(Service $service): void
        {
            $service->stop();
        }
    };
    app()->instance(ServiceDefinition::class, $definition);
    $hung = false;
    $guard = Loop::get()->addTimer(2, function () use (&$hung) {
        $hung = true;
        Loop::get()->stop();
    });

    $this->artisan('serve:start')->assertSuccessful();
    Loop::get()->cancelTimer($guard);

    expect($hung)->toBeFalse()
        ->and(file_exists($this->home.'/demo.sock'))->toBeFalse();
});

it('registers the grouped serve:start and serve:stop, not serve or stop', function () {
    $commands = Artisan::all();

    expect($commands['serve:start'] ?? null)->toBeInstanceOf(ServeCommand::class)
        ->and($commands['serve:stop'] ?? null)->toBeInstanceOf(StopCommand::class)
        ->and($commands)->toHaveKeys(['service:install', 'service:uninstall'])
        // The test app is Laravel itself, which has a `serve` of its own: it must not be the package's.
        ->and($commands['serve'] ?? null)->not->toBeInstanceOf(ServeCommand::class)
        ->and($commands)->not->toHaveKey('stop');
});

it('starts the service with serve:start', function () {
    $command = (new DemoService($this->home))->serveCommand();

    expect(end($command))->toBe('serve:start');
});
