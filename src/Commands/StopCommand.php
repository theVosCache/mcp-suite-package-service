<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Commands;

use RuntimeException;

/**
 * Stops the running service (launchd starts it again when it is installed with KeepAlive).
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

        $client = $definition->client(['client' => $definition->managementKind(), 'name' => 'stop'], autostart: false);
        try {
            $client->call('service.stop');
        } catch (RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'is not running')) {
                $this->info("The {$definition->name()} service is not running.");

                return self::SUCCESS;
            }
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $until = microtime(true) + 5;
        while (file_exists($definition->socketPath()) && microtime(true) < $until) {
            usleep(50_000);
        }
        $this->info("Stopped the {$definition->name()} service.");

        return self::SUCCESS;
    }
}
