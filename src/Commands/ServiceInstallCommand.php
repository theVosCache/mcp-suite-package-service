<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Commands;

use RuntimeException;
use TheVosCache\McpSuite\Service\Launchd\Launchctl;

/**
 * Installs the launchd agent that keeps the service running (macOS), and loads it.
 */
final class ServiceInstallCommand extends ServiceCommand
{
    protected $signature = 'service:install';

    protected $description = 'Keep the service running with launchd (macOS)';

    public function handle(Launchctl $launchctl): int
    {
        $definition = $this->definition();
        if ($definition === null) {
            return self::FAILURE;
        }

        $cask = $this->cask();
        if ($cask !== null && $cask->link() === null) {
            $this->error("{$cask->prefix}/bin/".basename($cask->file)." is not this tool's link, and any other path breaks at the next upgrade. Repair it with: brew reinstall --cask {$cask->token}");

            return self::FAILURE;
        }

        $agent = $this->launchAgent($definition);
        try {
            $agent->install($launchctl);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("launchd keeps the {$definition->name()} service running ({$agent->label}, {$agent->plistPath()}).");

        return self::SUCCESS;
    }
}
