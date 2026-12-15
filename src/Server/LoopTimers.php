<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Closure;
use React\EventLoop\LoopInterface;

final class LoopTimers implements Timers
{
    public function __construct(private readonly LoopInterface $loop) {}

    public function after(float $seconds, Closure $callback): Closure
    {
        $timer = $this->loop->addTimer($seconds, $callback);

        return fn () => $this->loop->cancelTimer($timer);
    }

    public function every(float $seconds, Closure $callback): Closure
    {
        $timer = $this->loop->addPeriodicTimer($seconds, $callback);

        return fn () => $this->loop->cancelTimer($timer);
    }
}
