<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

/**
 * One request as a handler gets it: the method, its parameters, the connection it came on, and the service (for
 * events and timers).
 */
final readonly class Call
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public string $method,
        public array $params,
        public Connection $connection,
        public Service $service,
    ) {}

    /**
     * A required string parameter, trimmed; invalid when it is missing or empty.
     */
    public function string(string $name): string
    {
        $value = $this->params[$name] ?? null;
        if (! is_string($value) && ! is_int($value) || trim((string) $value) === '') {
            throw ServiceError::invalid("{$this->method} needs '{$name}'.");
        }

        return trim((string) $value);
    }
}
