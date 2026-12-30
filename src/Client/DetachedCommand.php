<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Client;

use TheVosCache\McpSuite\Common\Install\HomebrewCask;
use TheVosCache\McpSuite\Service\Install\StablePaths;

/**
 * Starts the service as its own process, detached from the client (nohup, in the background, output discarded), so
 * it outlives the process that started it. When several clients start it at once, the service's lock lets one run.
 * In a Homebrew cask it starts the version that is installed then, so an open AI session goes on after an upgrade.
 */
final readonly class DetachedCommand implements Starter
{
    /** Tells the service that nobody holds it: it then leaves the terminal of the client (SocketServer). */
    public const DETACHED = 'MCP_SUITE_DETACHED';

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

        return trim($prefix.' '.self::DETACHED.'=1 nohup '.implode(' ', array_map('escapeshellarg', StablePaths::command($this->command, HomebrewCask::running()))).' > /dev/null 2>&1 &');
    }
}
