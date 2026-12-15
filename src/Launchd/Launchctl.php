<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Launchd;

interface Launchctl
{
    /**
     * @param  list<string>  $arguments
     * @return array{0: int, 1: string} the exit code and output
     */
    public function run(array $arguments): array;

    /** The user's launchd domain: gui/<uid>. */
    public function domain(): string;
}
