<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Commands;

use TheVosCache\McpSuite\Service\Launchd\Launchctl;

/**
 * Unloads and removes the launchd agent; the service stops.
 */
final class ServiceUninstallCommand extends ServiceCommand
{
    protected $signature = 'service:uninstall';

    protected $description = 'Stop keeping the service running with launchd';

    public function handle(Launchctl $launchctl): int
    {
        $definition = $this->definition();
        if ($definition === null) {
            return self::FAILURE;
        }

        $this->launchAgent($definition)->uninstall($launchctl);
        $this->info("launchd no longer runs the {$definition->name()} service.");

        return self::SUCCESS;
    }
}
