<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Client;

enum StopResult: string
{
    case Stopped = 'stopped';
    case NotRunning = 'not_running';
    case StillRunning = 'still_running';
}
