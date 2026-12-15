<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Testing;

use RuntimeException;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Service;

/**
 * A client connected to a Service in the same process, for tests: requests go in as lines, every message the service
 * pushes is kept.
 */
final class InProcessClient
{
    /** @var list<array<string, mixed>> */
    private array $received = [];

    private Connection $connection;

    private int $nextId = 1;

    public function __construct(private readonly Service $service)
    {
        $this->connection = $service->connect(function (array $message) {
            $this->received[] = $message;
        });
    }

    /**
     * Sends a request and returns its id (the answer may come later).
     *
     * @param  array<string, mixed>  $params
     */
    public function send(string $method, array $params = []): int
    {
        $id = $this->nextId++;
        $this->service->receive($this->connection, (string) json_encode(['id' => $id, 'method' => $method, 'params' => (object) $params]));

        return $id;
    }

    /**
     * The answer to a request: ['result' => ...] or ['error' => ...], or null when there is none yet.
     *
     * @return array<string, mixed>|null
     */
    public function answer(int $id): ?array
    {
        foreach ($this->received as $message) {
            if (($message['id'] ?? null) === $id && ! isset($message['event'])) {
                unset($message['id']);

                return $message;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = []): array
    {
        $answer = $this->answer($this->send($method, $params));
        if ($answer === null || isset($answer['error'])) {
            throw new RuntimeException("{$method} failed: ".json_encode($answer));
        }

        return (array) $answer['result'];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the error object
     */
    public function error(string $method, array $params = []): array
    {
        $answer = $this->answer($this->send($method, $params));
        if ($answer === null || ! isset($answer['error'])) {
            throw new RuntimeException("{$method} did not fail: ".json_encode($answer));
        }

        return (array) $answer['error'];
    }

    /**
     * Sends a raw line; returns the last message it got.
     *
     * @return array<string, mixed>
     */
    public function raw(string $line): array
    {
        $this->service->receive($this->connection, $line);

        return (array) end($this->received);
    }

    /**
     * @return list<array<string, mixed>> the events received so far
     */
    public function events(): array
    {
        return array_values(array_filter($this->received, fn (array $message) => isset($message['event'])));
    }

    /**
     * For tests: set the tool's own state on this client's connection.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function connectionAttributes(array $attributes): void
    {
        $this->connection->attributes = [...$this->connection->attributes, ...$attributes];
    }

    public function disconnect(): void
    {
        $this->service->disconnect($this->connection);
    }
}
