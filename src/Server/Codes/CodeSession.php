<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server\Codes;

/**
 * A client (such as an AI session) that was given a code and uses it, for as long as the code lives.
 */
final class CodeSession
{
    public function __construct(
        public readonly string $id,
        public readonly int $connection,
        public readonly string $client,
        public readonly string $codeId,
        public readonly int $owner,
        public readonly string $target,
        public readonly int $since,
        public int $lastCall,
    ) {}

    /**
     * @return array{id: string, client: string, since: string, last_call: string} for the client that shows the code
     */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            'client' => $this->client,
            'since' => gmdate('Y-m-d\TH:i:s\Z', $this->since),
            'last_call' => gmdate('Y-m-d\TH:i:s\Z', $this->lastCall),
        ];
    }
}
