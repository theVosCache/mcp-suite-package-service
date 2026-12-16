<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Deferred;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * The demo tool of the tests: a tool's service built only on the extension points, covering what aibus needs
 * (client kinds with their own methods, events, a long-poll, a timer, its own error code, extra status fields) and
 * what the gateway needs (taking over a connection).
 */
class DemoService extends ServiceDefinition
{
    /** @var list<string> */
    public array $notes = [];

    public int $ticks = 0;

    public bool $stopped = false;

    public function __construct(private readonly string $home) {}

    public function name(): string
    {
        return 'demo';
    }

    public function socketPath(): string
    {
        return $this->home.'/demo.sock';
    }

    public function apiVersion(): int
    {
        return 1;
    }

    public function version(): string
    {
        return '0.1.0';
    }

    public function clientKinds(): array
    {
        return [
            'cli' => ['*'],
            'reader' => ['note.list', 'wait'],
            'session' => ['take'],
        ];
    }

    public function errorCodes(): array
    {
        return ['full'];
    }

    public function handlers(): array
    {
        return [new DemoNotes($this), new DemoTake];
    }

    public function status(Service $service): array
    {
        return ['notes' => count($this->notes), 'ticks' => $this->ticks];
    }

    public function boot(Service $service): void
    {
        $service->timers()->every(60, function () {
            $this->ticks++;
        });
    }

    public function stopping(Service $service): void
    {
        $this->stopped = true;
        // A real process leaves a mark, so a test can see the hook ran before the process ended.
        if (is_dir($this->home)) {
            file_put_contents($this->home.'/stopped', 'stopped');
        }
    }
}

/**
 * note.add, note.list and the long-poll wait for the next note.
 */
final class DemoNotes implements Handler
{
    /** @var list<Deferred> */
    private array $waiting = [];

    public function __construct(private readonly DemoService $demo) {}

    public function methods(): array
    {
        return ['note.add', 'note.list', 'wait', 'boom', 'shout'];
    }

    public function handle(Call $call): array|Deferred
    {
        return match ($call->method) {
            'note.add' => $this->add($call),
            'note.list' => ['notes' => $this->demo->notes],
            'wait' => $this->wait($call),
            'boom' => throw new \LogicException('secret internals'),
            'shout' => $this->shout($call),
        };
    }

    private function add(Call $call): array
    {
        $text = $call->string('text');
        if (count($this->demo->notes) >= 3) {
            throw new ServiceError('full', 'There are three notes already.', ['max' => 3]);
        }
        $this->demo->notes[] = $text;
        $call->service->emit('note.added', ['text' => $text]);
        foreach ($this->waiting as $deferred) {
            $deferred->resolve(['note' => $text]);
        }
        $this->waiting = [];

        return ['notes' => $this->demo->notes];
    }

    private function shout(Call $call): array
    {
        $call->service->emit('shout', ['text' => $call->string('text')]);

        return ['shouted' => true];
    }

    private function wait(Call $call): Deferred
    {
        $deferred = new Deferred;
        $this->waiting[] = $deferred;
        $cancel = $call->service->timers()->after((float) ($call->params['timeout'] ?? 30), fn () => $deferred->resolve(['note' => null]));
        $deferred->onCancel($cancel);

        return $deferred;
    }
}

/**
 * take: the gateway's handover. The service answers, then gives the connection's socket to the handler, which writes
 * on it directly (a worker would get it as fd 3).
 */
final class DemoTake implements Handler
{
    public function methods(): array
    {
        return ['take'];
    }

    public function handle(Call $call): array
    {
        $call->connection->takeOverAfterAnswer(function ($socket) {
            stream_set_blocking($socket, true);
            fwrite($socket, "taken over\n");
            fclose($socket);
        });

        return ['taking' => true];
    }
}
