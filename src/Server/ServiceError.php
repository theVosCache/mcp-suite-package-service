<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use RuntimeException;

/**
 * An error answer: a code from the standard (invalid, not_found, refused, internal) or one the tool declared, a plain
 * sentence for the user or the AI, and optional extra fields that go with it.
 */
final class ServiceError extends RuntimeException
{
    public const INVALID = 'invalid';

    public const NOT_FOUND = 'not_found';

    public const REFUSED = 'refused';

    public const INTERNAL = 'internal';

    public const STANDARD = [self::INVALID, self::NOT_FOUND, self::REFUSED, self::INTERNAL];

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public readonly string $errorCode, string $message, public readonly array $data = [])
    {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self(self::INVALID, $message);
    }

    public static function notFound(string $message): self
    {
        return new self(self::NOT_FOUND, $message);
    }

    public static function refused(string $message): self
    {
        return new self(self::REFUSED, $message);
    }

    /**
     * @return array<string, mixed> the error object of an answer
     */
    public function toArray(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage(), ...$this->data];
    }
}
