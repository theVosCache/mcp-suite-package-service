<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Commands;

use RuntimeException;
use TheVosCache\McpSuite\Service\Client\ServiceStopper;
use TheVosCache\McpSuite\Service\Client\StopResult;

/**
 * Stops the running service and waits until it is gone; fails when it still runs. Nothing to stop is fine too.
 * Homebrew runs this before it replaces or removes a version. launchd starts the service again when it is installed.
 */
final class StopCommand extends ServiceCommand
{
    protected $signature = 'serve:stop';

    protected $description = 'Stop the running service';

    public function handle(): int
    {
        $definition = $this->definition();
        if ($definition === null) {
            return self::FAILURE;
        }

        $stopper = new ServiceStopper($definition);
        try {
            $result = $stopper->stop();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());
            $this->line($stopper->pid() === null
                ? "The service still runs. Its process: lsof -t {$definition->socketPath()}"
                : "The service still runs (process {$stopper->pid()}).");

            return self::FAILURE;
        }

        if ($result === StopResult::StillRunning) {
            $process = $stopper->pid() === null ? 'it does not answer' : "process {$stopper->pid()}";
            $this->error("The {$definition->name()} service still runs after {$definition->stopTimeout()} seconds ({$process}).");

            return self::FAILURE;
        }
        if ($result === StopResult::NotRunning) {
            $this->info("The {$definition->name()} service is not running.");

            return self::SUCCESS;
        }

        $this->info("Stopped the {$definition->name()} service.");
        if ($this->launchAgent($definition)->isInstalled()) {
            $this->line('launchd starts it again. To end that: service:uninstall');
        }

        return self::SUCCESS;
    }
}
