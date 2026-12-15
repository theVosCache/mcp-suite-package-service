<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

/**
 * Handles a group of a tool's methods. The service calls handle() only for the methods it names, and only after
 * hello and the client-kind check.
 */
interface Handler
{
    /**
     * @return list<string>
     */
    public function methods(): array;

    /**
     * @return array<string, mixed>|Deferred the result, now or later
     *
     * @throws ServiceError for an error answer
     */
    public function handle(Call $call): array|Deferred;
}
