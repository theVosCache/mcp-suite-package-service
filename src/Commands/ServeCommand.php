<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Commands;

use RuntimeException;
use TheVosCache\McpSuite\Service\Server\SocketServer;

/**
 * Runs the tool's service in the foreground until it is stopped. launchd runs this.
 */
final class ServeCommand extends ServiceCommand
{
    protected $signature = 'serve:start';

    protected $description = 'Run the service in the foreground';

    public function handle(): int
    {
        $definition = $this->definition();
        if ($definition === null) {
            return self::FAILURE;
        }

        try {
            $server = new SocketServer($definition);
            $server->start();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($server->isStopped()) {
            // Stopped while it started (a signal right after the socket appeared): the loop must not run then.
            return self::SUCCESS;
        }
        $this->line("The {$definition->name()} service listens on {$definition->socketPath()}.");
        $server->loop()->run();

        return self::SUCCESS;
    }
}
