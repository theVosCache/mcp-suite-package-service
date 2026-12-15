<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Commands;

use Illuminate\Console\Command;
use TheVosCache\McpSuite\Service\Launchd\LaunchAgent;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

/**
 * The package's commands work on the ServiceDefinition the tool binds.
 */
abstract class ServiceCommand extends Command
{
    protected function definition(): ?ServiceDefinition
    {
        if (! $this->laravel->bound(ServiceDefinition::class)) {
            $this->error('This tool binds no ServiceDefinition, so it has no service.');

            return null;
        }

        return $this->laravel->make(ServiceDefinition::class);
    }

    protected function launchAgent(ServiceDefinition $definition): LaunchAgent
    {
        return new LaunchAgent(
            $definition->launchAgentLabel(),
            $definition->serveCommand(),
            $definition->serviceEnvironment(),
            $definition->logPath(),
            (string) $this->laravel->make('mcp-suite-service.agents_folder'),
        );
    }
}
