<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use React\EventLoop\Loop;
use Symfony\Component\Process\Process;
use Tests\Fixtures\DemoService;
use Tests\Support\FakeLaunchctl;
use TheVosCache\McpSuite\Common\Install\HomebrewCask;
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

/**
 * The demo service in a process of its own, with the seconds its stopping hook takes.
 */
function serveDemo(string $home, float $stopSeconds = 0): Process
{
    $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/serve.php', $home], env: ['DEMO_STOP_SECONDS' => (string) $stopSeconds]);
    $process->start();
    waitUntil(fn () => file_exists($home.'/demo.sock'));

    return $process;
}

function demoThatWaits(string $home, float $seconds): DemoService
{
    return new class($home, $seconds) extends DemoService
    {
        public function __construct(string $home, private readonly float $seconds)
        {
            parent::__construct($home);
        }

        public function stopTimeout(): float
        {
            return $this->seconds;
        }
    };
}

it('waits for a service that takes long to stop, and fails when it still runs', function () {
    $process = serveDemo($this->home, 7);

    app()->instance(ServiceDefinition::class, demoThatWaits($this->home, 1.5));
    $this->artisan('serve:stop')->expectsOutputToContain("still runs after 1.5 seconds (process {$process->getPid()})")->assertFailed();
    expect($process->isRunning())->toBeTrue();

    // Its socket is still there and it does not answer now: it is stopping.
    app()->instance(ServiceDefinition::class, new DemoService($this->home));
    $this->artisan('serve:stop')->assertSuccessful();
    expect(waitUntil(fn () => ! $process->isRunning(), 1))->toBeTrue()
        ->and(file_exists($this->home.'/stopped'))->toBeTrue();
});

it('fails when a service holds the lock but does not answer', function () {
    $lock = fopen($this->home.'/demo.lock', 'c');
    flock($lock, LOCK_EX);
    app()->instance(ServiceDefinition::class, demoThatWaits($this->home, 0.5));

    $this->artisan('serve:stop')->expectsOutputToContain('it does not answer')->assertFailed();
});

it('is fine when the tool was never used: no home, no lock, no socket', function () {
    app()->instance(ServiceDefinition::class, new DemoService($this->home.'/never'));

    $this->artisan('serve:stop')->expectsOutputToContain('is not running')->assertSuccessful();

    expect(file_exists($this->home.'/never'))->toBeFalse();
});

it('says that launchd starts the service again, and does not wait for that new one', function () {
    $process = serveDemo($this->home);
    app()->instance('mcp-suite-service.agents_folder', $this->home.'/LaunchAgents');
    mkdir($this->home.'/LaunchAgents');
    touch($this->home.'/LaunchAgents/nl.thevoscache.demo.plist');
    app()->instance(ServiceDefinition::class, new DemoService($this->home));
    // What launchd does: a new service as soon as the old one is gone.
    $launchd = new Process(['/bin/sh', '-c', 'while kill -0 "$1" 2>/dev/null && [ -e "$2/demo.sock" ]; do sleep 0.02; done; exec "$3" "$4" "$2"', 'sh', (string) $process->getPid(), $this->home, PHP_BINARY, __DIR__.'/../Fixtures/serve.php']);
    $launchd->start();

    $this->artisan('serve:stop')->expectsOutputToContain('launchd starts it again')->assertSuccessful();

    expect($process->isRunning())->toBeFalse()
        ->and(waitUntil(fn () => file_exists($this->home.'/demo.sock')))->toBeTrue();
    $launchd->stop(1);
});

it('installs a cask with the link in bin, and refuses without that link', function () {
    $prefix = brewPrefix();
    $file = "{$prefix}/Caskroom/demo/1.0.0/demo";
    mkdir(dirname($file));
    file_put_contents($file, "#!/usr/bin/env php\n");
    $launchctl = new FakeLaunchctl;
    app()->instance(Launchctl::class, $launchctl);
    app()->instance('mcp-suite-service.agents_folder', $this->home.'/LaunchAgents');
    app()->bind('mcp-suite-service.cask', fn () => HomebrewCask::fromPath($file));
    app()->instance(ServiceDefinition::class, new class($this->home, $file) extends DemoService
    {
        public function __construct(string $home, private readonly string $file)
        {
            parent::__construct($home);
        }

        public function serveCommand(): array
        {
            return [$this->file, 'serve:start'];
        }
    });

    $this->artisan('service:install')->expectsOutputToContain('brew reinstall --cask demo')->assertFailed();
    expect($launchctl->calls)->toBe([]);

    symlink($file, "{$prefix}/bin/demo");
    $this->artisan('service:install')->assertSuccessful();

    expect((string) file_get_contents($this->home.'/LaunchAgents/nl.thevoscache.demo.plist'))
        ->toContain("<string>{$prefix}/bin/demo</string>")
        ->not->toContain('Caskroom');
});

function demoThatSpeaks(string $home, int $api, string $kind = 'cli'): DemoService
{
    return new class($home, $api, $kind) extends DemoService
    {
        public function __construct(string $home, private readonly int $api, private readonly string $kind)
        {
            parent::__construct($home);
        }

        public function apiVersion(): int
        {
            return $this->api;
        }

        public function managementKind(): string
        {
            return $this->kind;
        }

        public function stopTimeout(): float
        {
            return 2.0;
        }
    };
}

it('stops a service that speaks another API version', function () {
    $process = serveDemo($this->home);
    app()->instance(ServiceDefinition::class, demoThatSpeaks($this->home, 99));

    $this->artisan('serve:stop')->expectsOutputToContain('Stopped the demo service')->assertSuccessful();

    expect($process->isRunning())->toBeFalse()
        ->and(file_exists($this->home.'/stopped'))->toBeTrue();
});

it('stops a released service that names its API version only in the message', function () {
    // An older service: it refuses the first hello with a message alone, and accepts its own version.
    $script = <<<'PHP'
        $server = stream_socket_server('unix://'.$argv[1]);
        while (true) {
            $client = stream_socket_accept($server, 10);
            while ($client !== false && ($line = fgets($client)) !== false) {
                $request = json_decode($line, true);
                $refused = $request['method'] === 'hello' && $request['params']['api'] !== 1;
                fwrite($client, json_encode(['id' => $request['id']] + ($refused
                    ? ['error' => ['code' => 'invalid', 'message' => "The demo service speaks API version 1, not {$request['params']['api']}."]]
                    : ['result' => ['service' => ['pid' => getmypid()]]]))."\n");
                if ($request['method'] === 'service.stop') {
                    unlink($argv[1]);
                    exit(0);
                }
            }
        }
        PHP;
    $process = new Process([PHP_BINARY, '-r', $script, $this->home.'/demo.sock']);
    $process->start();
    waitUntil(fn () => file_exists($this->home.'/demo.sock'));
    app()->instance(ServiceDefinition::class, demoThatSpeaks($this->home, 99));

    $this->artisan('serve:stop')->expectsOutputToContain('Stopped the demo service')->assertSuccessful();
    expect($process->isRunning())->toBeFalse();
});

it('says how to find the process of a service that refuses to stop', function () {
    $process = serveDemo($this->home);
    app()->instance(ServiceDefinition::class, demoThatSpeaks($this->home, 1, 'unknown'));

    $this->artisan('serve:stop')->expectsOutputToContain("lsof -t {$this->home}/demo.sock")->assertFailed();
    expect(trim((string) shell_exec('command -v lsof')) === '' ? $process->getPid() : (int) shell_exec("lsof -t {$this->home}/demo.sock"))->toBe($process->getPid());

    app()->instance(ServiceDefinition::class, demoThatSpeaks($this->home, 1, 'reader'));
    $this->artisan('serve:stop')->expectsOutputToContain("still runs (process {$process->getPid()})")->assertFailed();
    $process->stop(1);
});

it('does not wait longer than its time for a service that hangs', function () {
    $process = serveDemo($this->home);
    $process->signal(SIGSTOP);
    app()->instance(ServiceDefinition::class, demoThatSpeaks($this->home, 1));
    $start = microtime(true);

    $this->artisan('serve:stop')->assertFailed();

    expect(microtime(true) - $start)->toBeLessThan(4.0);
    $process->signal(SIGKILL);
});
