<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Closure;
use Throwable;

/**
 * The service without its socket: the standard (hello first, requests, answers, errors, events) and the base methods
 * (hello, status, subscribe, unsubscribe, service.stop), with the tool's methods from its definition. The socket
 * server feeds it lines; tests feed it directly.
 */
final class Service
{
    public const BASE = ['hello', 'status', 'subscribe', 'unsubscribe', 'service.stop'];

    /** @var array<int, Connection> */
    private array $connections = [];

    /** @var array<string, Handler> */
    private array $handlers = [];

    /** @var list<Closure(): void> */
    private array $onStop = [];

    private readonly string $startedAt;

    private int $nextId = 1;

    private bool $stopping = false;

    public function __construct(private readonly ServiceDefinition $definition, private readonly Timers $timers)
    {
        $this->startedAt = gmdate('Y-m-d\TH:i:s\Z');
        foreach ($definition->handlers() as $handler) {
            foreach ($handler->methods() as $method) {
                // A tool may replace a base method (its own subscribe, status), never hello.
                if ($method !== 'hello') {
                    $this->handlers[$method] = $handler;
                }
            }
        }
    }

    public function definition(): ServiceDefinition
    {
        return $this->definition;
    }

    public function timers(): Timers
    {
        return $this->timers;
    }

    /**
     * Runs the tool's boot hook. The socket server calls it once it listens.
     */
    public function start(): void
    {
        $this->definition->boot($this);
    }

    /**
     * @param  Closure(): void  $callback  the socket server stops its loop here
     */
    public function onStop(Closure $callback): void
    {
        $this->onStop[] = $callback;
    }

    /**
     * Runs the tool's stopping hook once, also when a second stop (a signal) comes while the hook is still busy.
     */
    public function stop(): void
    {
        if ($this->stopping) {
            return;
        }
        $this->stopping = true;
        try {
            $this->definition->stopping($this);
        } finally {
            foreach ($this->onStop as $callback) {
                $callback();
            }
        }
    }

    /**
     * @param  Closure(array<string, mixed>): void  $push
     * @param  (Closure(array<string, mixed>, Closure(resource): void): void)|null  $handOver
     */
    public function connect(Closure $push, ?Closure $handOver = null): Connection
    {
        $connection = new Connection($this->nextId++, $push, $handOver);
        $this->connections[$connection->id] = $connection;
        $this->definition->connected($connection, $this);

        return $connection;
    }

    public function disconnect(Connection $connection): void
    {
        foreach ($connection->attributes['__pending'] ?? [] as $deferred) {
            $deferred->cancel();
        }
        unset($this->connections[$connection->id]);
        $this->definition->disconnected($connection, $this);
    }

    /**
     * @return array<int, Connection>
     */
    public function connections(): array
    {
        return $this->connections;
    }

    /**
     * Sends an event to every client that subscribed to it; with $to, only to those it picks (by the tool's own
     * state on the connection, such as which bus it subscribed to).
     *
     * @param  array<string, mixed>  $data
     * @param  (Closure(Connection): bool)|null  $to
     */
    public function emit(string $event, array $data = [], ?Closure $to = null): void
    {
        foreach ($this->connections as $connection) {
            if ($connection->wantsEvent($event) && ($to === null || $to($connection))) {
                $connection->push(['event' => $event, 'data' => $data]);
            }
        }
    }

    /**
     * One line from a client.
     */
    public function receive(Connection $connection, string $line): void
    {
        $request = json_decode($line, true);
        $id = is_array($request) ? ($request['id'] ?? null) : null;

        if (! is_array($request) || ! is_string($request['method'] ?? null)) {
            $connection->push(['id' => $id, 'error' => ServiceError::invalid('A request is one JSON object per line: {"id": 1, "method": "...", "params": {...}}.')->toArray()]);

            return;
        }

        $method = $request['method'];
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        try {
            $result = $this->dispatch(new Call($method, $params, $connection, $this));
        } catch (ServiceError $error) {
            $connection->push(['id' => $id, 'error' => $error->toArray()]);

            return;
        } catch (Throwable $exception) {
            fwrite(STDERR, "{$this->definition->name()} service: ".$exception::class." in {$method}: {$exception->getMessage()}".PHP_EOL);
            $connection->push(['id' => $id, 'error' => (new ServiceError(ServiceError::INTERNAL, "The {$this->definition->name()} service could not handle {$method}."))->toArray()]);

            return;
        }

        if ($result instanceof Deferred) {
            $result->bind(
                fn (array $answer) => $connection->push(['id' => $id, 'result' => $answer]),
                fn (ServiceError $error) => $connection->push(['id' => $id, 'error' => $error->toArray()]),
            );
            $connection->attributes['__pending'][] = $result;

            return;
        }

        if ($connection->isBeingTakenOver()) {
            unset($this->connections[$connection->id]);
            $connection->handOver(['id' => $id, 'result' => $result]);
            $this->definition->disconnected($connection, $this);

            return;
        }

        $connection->push(['id' => $id, 'result' => $result]);
    }

    /**
     * @return array<string, mixed>|Deferred
     */
    private function dispatch(Call $call): array|Deferred
    {
        $connection = $call->connection;

        if ($call->method === 'hello') {
            return $this->hello($connection, $call->params);
        }
        if ($connection->kind === null) {
            throw ServiceError::invalid('Say hello first: {"method": "hello", "params": {"api": '.$this->definition->apiVersion().', "client": "...", "name": "..."}}.');
        }

        if (! in_array($call->method, self::BASE, true) && ! isset($this->handlers[$call->method])) {
            throw ServiceError::notFound("The {$this->definition->name()} service has no method '{$call->method}'.");
        }
        if (! $this->allows($connection->kind, $call->method)) {
            throw ServiceError::refused("A '{$connection->kind}' client may not call {$call->method}.");
        }

        if (isset($this->handlers[$call->method])) {
            return $this->handlers[$call->method]->handle($call);
        }

        return match ($call->method) {
            'status' => $this->status(),
            'subscribe' => $this->subscribe($connection, $call->params),
            'unsubscribe' => $this->unsubscribe($connection),
            'service.stop' => $this->stopSoon(),
        };
    }

    private function allows(string $kind, string $method): bool
    {
        if (in_array($method, ['status', 'subscribe', 'unsubscribe'], true)) {
            return true;
        }
        $allowed = $this->definition->clientKinds()[$kind] ?? [];

        return in_array('*', $allowed, true) || in_array($method, $allowed, true);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function hello(Connection $connection, array $params): array
    {
        if ($connection->kind !== null) {
            throw ServiceError::invalid('This connection said hello already.');
        }

        $api = (int) ($params['api'] ?? 0);
        if ($api !== $this->definition->apiVersion()) {
            throw new ServiceError(ServiceError::INVALID, "The {$this->definition->name()} service speaks API version {$this->definition->apiVersion()}, not {$api}.", ['api' => $this->definition->apiVersion()]);
        }

        $kinds = array_keys($this->definition->clientKinds());
        $kind = (string) ($params['client'] ?? '');
        if (! in_array($kind, $kinds, true)) {
            throw ServiceError::invalid("Unknown client kind '{$kind}'. Kinds: ".implode(', ', $kinds).'.');
        }

        $connection->kind = $kind;
        $connection->name = isset($params['name']) ? (string) $params['name'] : null;

        return [
            'api' => $this->definition->apiVersion(),
            'version' => $this->definition->version(),
            'service' => ['pid' => getmypid(), 'started_at' => $this->startedAt],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function status(): array
    {
        return [
            'version' => $this->definition->version(),
            'pid' => getmypid(),
            'started_at' => $this->startedAt,
            'clients' => count(array_filter($this->connections, fn (Connection $connection) => $connection->kind !== null)),
            ...$this->definition->status($this),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function subscribe(Connection $connection, array $params): array
    {
        $events = array_values(array_map('strval', (array) ($params['events'] ?? ['*'])));
        $connection->subscribed = array_values(array_unique([...($connection->subscribed ?? []), ...$events]));

        return ['events' => $connection->subscribed];
    }

    /**
     * @return array<string, mixed>
     */
    private function unsubscribe(Connection $connection): array
    {
        $connection->subscribed = null;

        return ['events' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private function stopSoon(): array
    {
        // Answer first; the socket server stops on the next turn of its loop.
        $this->timers->after(0, fn () => $this->stop());

        return ['stopping' => true];
    }
}
