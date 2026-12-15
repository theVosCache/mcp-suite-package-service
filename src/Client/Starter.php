<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Client;

/**
 * Starts the service when a client finds no socket.
 */
interface Starter
{
    public function start(): void;
}
