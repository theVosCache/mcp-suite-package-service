<?php

declare(strict_types=1);

use React\EventLoop\StreamSelectLoop;
use Symfony\Component\Process\Process;
use Tests\Fixtures\DemoService;
use TheVosCache\McpSuite\Service\Client\DetachedCommand;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Service\Server\SocketServer;

/**
 * Starts the demo service in its own process and waits for its socket.
 */
function startDemo(string $home): Process
{
    $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/serve.php', $home]);
    $process->start();
    $until = microtime(true) + 5;
    while (! file_exists($home.'/demo.sock') && microtime(true) < $until) {
        usleep(20_000);
    }
    $GLOBALS['__processes'][] = $process;

    return $process;
}

function demoClient(string $home, string $kind = 'cli', bool $autostart = false): ServiceClient
{
    $starter = $autostart ? new DetachedCommand([PHP_BINARY, __DIR__.'/../Fixtures/serve.php', $home]) : null;

    return new ServiceClient($home.'/demo.sock', ['client' => $kind, 'name' => 'test'], api: 1, starter: $starter, serviceName: 'demo');
}

afterEach(function () {
    foreach ($GLOBALS['__processes'] ?? [] as $process) {
        $process->stop(1);
    }
    $GLOBALS['__processes'] = [];
    foreach ($GLOBALS['__homes'] ?? [] as $home) {
        exec('pkill -f '.escapeshellarg('serve.php '.$home).' 2>/dev/null');
    }
    $GLOBALS['__homes'] = [];
});

it('answers over a real socket', function () {
    $home = temporaryFolder();
    startDemo($home);
    $client = demoClient($home);

    expect($client->hello()['version'])->toBe('0.1.0')
        ->and($client->call('note.add', ['text' => 'over the socket']))->toBe(['notes' => ['over the socket']])
        ->and($client->call('status')['notes'])->toBe(1);
});

it('throws the service\'s error with its code and data', function () {
    $home = temporaryFolder();
    startDemo($home);
    $client = demoClient($home, 'reader');

    try {
        $client->call('note.add', ['text' => 'x']);
        $this->fail('no error');
    } catch (ServiceError $error) {
        expect($error->errorCode)->toBe('refused');
    }
});

it('makes the socket only for this user', function () {
    $home = temporaryFolder();
    startDemo($home);

    expect(fileperms($home.'/demo.sock') & 0077)->toBe(0);
});

it('runs one service per home', function () {
    $home = temporaryFolder();
    startDemo($home);

    $second = new Process([PHP_BINARY, __DIR__.'/../Fixtures/serve.php', $home]);
    $second->run();

    expect($second->getExitCode())->toBe(1)
        ->and($second->getErrorOutput())->toContain('already runs')
        ->and(demoClient($home)->call('status'))->toHaveKey('pid');
});

it('refuses a socket path that is too long', function () {
    $home = temporaryFolder().'/'.str_repeat('a', 100);
    mkdir($home, 0700, true);

    $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/serve.php', $home]);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('too long');
});

it('delivers events to a subscriber over the socket', function () {
    $home = temporaryFolder();
    startDemo($home);
    $listener = demoClient($home);
    $listener->call('subscribe', ['events' => ['note.added']]);

    demoClient($home)->call('note.add', ['text' => 'ping']);

    expect($listener->nextEvent(2))->toBe(['event' => 'note.added', 'data' => ['text' => 'ping']]);
});

it('does not let a client that never reads hold up the others', function () {
    $home = temporaryFolder();
    startDemo($home);
    $sleeper = demoClient($home);
    $sleeper->call('subscribe', ['events' => ['*']]);
    $writer = demoClient($home);

    $start = microtime(true);
    for ($i = 0; $i < 200; $i++) {
        $writer->call('shout', ['text' => str_repeat('x', 20_000)]);
    }

    expect(microtime(true) - $start)->toBeLessThan(10.0);
});

it('answers a long-poll when the note comes', function () {
    $home = temporaryFolder();
    startDemo($home);
    $waiter = demoClient($home, 'reader');

    $adder = new Process([PHP_BINARY, '-r', 'usleep(300000); require "'.__DIR__.'/../../vendor/autoload.php"; (new TheVosCache\McpSuite\Service\Client\ServiceClient($argv[1]."/demo.sock", ["client" => "cli"], 1))->call("note.add", ["text" => "late"]);', $home]);
    $adder->start();

    expect($waiter->call('wait', ['timeout' => 5], timeout: 5))->toBe(['note' => 'late']);
    $adder->wait();
});

it('starts one service when ten clients find none at the same moment', function () {
    $home = temporaryFolder();
    $GLOBALS['__homes'][] = $home;
    $script = 'require "'.__DIR__.'/../../vendor/autoload.php"; $h = $argv[1];'
        .'$c = new TheVosCache\McpSuite\Service\Client\ServiceClient($h."/demo.sock", ["client" => "cli"], 1, new TheVosCache\McpSuite\Service\Client\DetachedCommand([PHP_BINARY, "'.__DIR__.'/../Fixtures/serve.php", $h]));'
        .'echo $c->call("status")["pid"];';

    $processes = [];
    for ($i = 0; $i < 10; $i++) {
        $processes[$i] = new Process([PHP_BINARY, '-r', $script, $home]);
        $processes[$i]->start();
    }
    $pids = [];
    foreach ($processes as $process) {
        $process->wait();
        $pids[] = trim($process->getOutput());
    }

    expect(array_unique($pids))->toHaveCount(1)
        ->and($pids[0])->not->toBe('');
});

it('reconnects after the service restarted and runs the resume hook', function () {
    $home = temporaryFolder();
    $GLOBALS['__homes'][] = $home;
    $client = demoClient($home, autostart: true);
    $resumed = 0;
    $client->onReconnect(function (ServiceClient $client) use (&$resumed) {
        $resumed++;
    });
    $first = $client->call('status')['pid'];

    posix_kill($first, SIGKILL);
    usleep(200_000);

    $second = $client->call('status')['pid'];

    expect($second)->not->toBe($first)
        ->and($resumed)->toBe(1);
});

it('says plainly that the service is not running when it may not start it', function () {
    expect(fn () => demoClient(temporaryFolder())->call('status'))
        ->toThrow(RuntimeException::class, 'The demo service is not running');
});

it('runs the stopping hook and removes its socket when it gets a stop signal', function (int $signal) {
    $home = temporaryFolder();
    $process = startDemo($home);

    $process->signal($signal);
    $process->wait();

    expect(file_exists($home.'/demo.sock'))->toBeFalse()
        ->and(file_exists($home.'/stopped'))->toBeTrue();
})->with([
    'SIGTERM' => [SIGTERM],
    'SIGINT' => [SIGINT],
    'SIGHUP' => [SIGHUP],
]);

it('stops on service.stop', function () {
    $home = temporaryFolder();
    $process = startDemo($home);

    demoClient($home)->call('service.stop');
    $process->wait();

    expect($process->getExitCode())->toBe(0)
        ->and(file_exists($home.'/demo.sock'))->toBeFalse();
});

it('hands a connection\'s socket to a handler after the answer', function () {
    $home = temporaryFolder();
    startDemo($home);
    $client = demoClient($home, 'session');

    $answer = $client->call('take');
    $line = fgets($client->stream());

    expect($answer)->toBe(['taking' => true])
        ->and($line)->toBe("taken over\n")
        ->and(demoClient($home)->call('status')['clients'])->toBe(1);
});

it('does not run its loop when it was stopped before the loop started', function () {
    // A stop signal can come right after the socket appears and before the loop runs: the service must end then too.
    $home = temporaryFolder();
    require_once __DIR__.'/../Fixtures/DemoService.php';
    $definition = new class($home) extends DemoService
    {
        public function boot(Service $service): void
        {
            $service->stop();
        }
    };
    $loop = new StreamSelectLoop;
    $hung = false;
    $loop->addTimer(2, function () use ($loop, &$hung) {
        $hung = true;
        $loop->stop();
    });

    (new SocketServer($definition, $loop))->run();

    expect($hung)->toBeFalse()
        ->and(file_exists($home.'/demo.sock'))->toBeFalse()
        ->and(file_exists($home.'/stopped'))->toBeTrue();
});

it('leaves the terminal of the client that started it', function () {
    $home = temporaryFolder();
    $GLOBALS['__homes'][] = $home;
    $pid = demoClient($home, autostart: true)->call('status')['pid'];

    expect(posix_getsid($pid))->toBe($pid)->not->toBe(posix_getsid(posix_getpid()));
});

it('stays in the terminal when a person started it', function () {
    $home = temporaryFolder();
    startDemo($home);
    $pid = demoClient($home)->call('status')['pid'];

    expect(posix_getsid($pid))->toBe(posix_getsid(posix_getpid()));
});

it('runs the stopping hook once when a signal comes while it stops, and cleans up when the hook fails', function () {
    $home = temporaryFolder();
    $definition = new class($home) extends DemoService
    {
        public function stopping(Service $service): void
        {
            parent::stopping($service);
            $service->stop();

            throw new RuntimeException('the hook failed');
        }
    };
    $server = new SocketServer($definition, new StreamSelectLoop);
    $server->start();

    expect(fn () => $server->service()->stop())->toThrow(RuntimeException::class, 'the hook failed')
        ->and($definition->stops)->toBe(1)
        ->and($server->isStopped())->toBeTrue()
        ->and(file_exists($home.'/demo.sock'))->toBeFalse();
});
