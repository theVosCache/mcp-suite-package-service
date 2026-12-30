<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service;

use Illuminate\Support\ServiceProvider;
use TheVosCache\McpSuite\Common\Install\HomebrewCask;
use TheVosCache\McpSuite\Service\Commands\ServeCommand;
use TheVosCache\McpSuite\Service\Commands\ServiceInstallCommand;
use TheVosCache\McpSuite\Service\Commands\ServiceUninstallCommand;
use TheVosCache\McpSuite\Service\Commands\StopCommand;
use TheVosCache\McpSuite\Service\Launchd\Launchctl;
use TheVosCache\McpSuite\Service\Launchd\ProcessLaunchctl;
use TheVosCache\McpSuite\Service\Server\OwnFile;

/**
 * The thin Laravel layer: `serve:start`, `serve:stop`, `service:install` and `service:uninstall` for the ServiceDefinition the
 * tool binds (in its own service provider).
 */
final class ServiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Every process of the tool, from its start: an MCP process may do nothing for hours before its PHAR is replaced.
        OwnFile::hold();

        $this->app->bindIf(Launchctl::class, ProcessLaunchctl::class);
        $this->app->bindIf('mcp-suite-service.cask', fn (): ?HomebrewCask => HomebrewCask::running());
        $this->app->bindIf('mcp-suite-service.agents_folder', function (): string {
            $home = getenv('HOME') ?: (string) ($_SERVER['HOME'] ?? '');

            return rtrim($home, DIRECTORY_SEPARATOR).'/Library/LaunchAgents';
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ServeCommand::class, StopCommand::class, ServiceInstallCommand::class, ServiceUninstallCommand::class]);
        }
    }
}
