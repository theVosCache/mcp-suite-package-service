<?php

declare(strict_types=1);

namespace Tests\Support;

use TheVosCache\McpSuite\Service\Launchd\Launchctl;

final class FakeLaunchctl implements Launchctl
{
    /** @var list<list<string>> */
    public array $calls = [];

    public function run(array $arguments): array
    {
        $this->calls[] = $arguments;

        return [0, ''];
    }

    public function domain(): string
    {
        return 'gui/501';
    }
}
