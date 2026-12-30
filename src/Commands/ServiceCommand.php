<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Commands;

use Illuminate\Console\Command;
use TheVosCache\McpSuite\Common\Install\HomebrewCask;
use TheVosCache\McpSuite\Service\Install\StablePaths;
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

    protected function cask(): ?HomebrewCask
    {
        return $this->laravel->make('mcp-suite-service.cask');
    }

    protected function launchAgent(ServiceDefinition $definition): LaunchAgent
    {
        // launchd's PATH has no php and none of the user's tools; the service and what it starts get the PATH of the
        // shell that installed the agent, unless the tool sets one.
        $environment = $definition->serviceEnvironment();
        $path = getenv('PATH');
        if (! isset($environment['PATH']) && is_string($path) && $path !== '') {
            $environment['PATH'] = $path;
        }

        return new LaunchAgent(
            $definition->launchAgentLabel(),
            LaunchAgent::program(StablePaths::command($definition->serveCommand(), $this->cask()), StablePaths::php()),
            $environment,
            $definition->logPath(),
            (string) $this->laravel->make('mcp-suite-service.agents_folder'),
        );
    }
}
