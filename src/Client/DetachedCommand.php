<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Client;

/**
 * Starts the service as its own process, detached from the client (nohup, in the background, output discarded), so
 * it outlives the process that started it. When several clients start it at once, the service's lock lets one run.
 */
final readonly class DetachedCommand implements Starter
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment  set for the service (its home, for example)
     */
    public function __construct(private array $command, private array $environment = []) {}

    public function start(): void
    {
        exec($this->shellCommand());
    }

    public function shellCommand(): string
    {
        $prefix = implode(' ', array_map(
            static fn (string $key, string $value): string => $key.'='.escapeshellarg($value),
            array_keys($this->environment),
            $this->environment,
        ));

        return trim($prefix.' nohup '.implode(' ', array_map('escapeshellarg', $this->command)).' > /dev/null 2>&1 &');
    }
}
