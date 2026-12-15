<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Closure;

/**
 * Timers for the service and its tool (long-poll timeouts, periodic work). The socket server uses the event loop;
 * tests run them by hand (ManualTimers).
 */
interface Timers
{
    /**
     * @param  Closure(): void  $callback
     * @return Closure(): void cancels the timer
     */
    public function after(float $seconds, Closure $callback): Closure;

    /**
     * @param  Closure(): void  $callback
     * @return Closure(): void cancels the timer
     */
    public function every(float $seconds, Closure $callback): Closure;
}
