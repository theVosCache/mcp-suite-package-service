<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server\Codes;

/**
 * A live code, as the service keeps it: who shows it, what it is for, and a keyed hash. Never the code itself.
 */
final readonly class SessionCode
{
    public function __construct(
        public string $id,
        public int $owner,
        public string $target,
        public string $hash,
        public int $createdAt,
    ) {}
}
