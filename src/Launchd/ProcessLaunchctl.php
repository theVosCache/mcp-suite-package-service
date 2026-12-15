<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Launchd;

use Symfony\Component\Process\Process;

final class ProcessLaunchctl implements Launchctl
{
    public function run(array $arguments): array
    {
        $process = new Process(['launchctl', ...$arguments]);
        $process->run();

        return [(int) $process->getExitCode(), trim($process->getOutput().$process->getErrorOutput())];
    }

    public function domain(): string
    {
        return 'gui/'.(function_exists('posix_getuid') ? posix_getuid() : (int) getmyuid());
    }
}
