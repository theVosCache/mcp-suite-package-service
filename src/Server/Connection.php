<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Closure;
use RuntimeException;

/**
 * One client of the service: who it said it is in hello, what it subscribed to, and room for the tool's own state.
 */
final class Connection
{
    public ?string $kind = null;

    public ?string $name = null;

    /** @var list<string>|null the events it subscribed to ('*' for all); null for none */
    public ?array $subscribed = null;

    /** @var array<string, mixed> the tool's own state for this connection */
    public array $attributes = [];

    /** @var (Closure(resource): void)|null */
    private ?Closure $takeOver = null;

    /**
     * @param  Closure(array<string, mixed>): void  $push  sends one message to the client
     * @param  (Closure(array<string, mixed>, Closure(resource): void): void)|null  $handOver  writes the answer on the raw
     *                                                                                         socket and gives it away
     *                                                                                         (socket server only)
     */
    public function __construct(
        public readonly int $id,
        private readonly Closure $push,
        private readonly ?Closure $handOver = null,
    ) {}

    /**
     * @param  array<string, mixed>  $message
     */
    public function push(array $message): void
    {
        ($this->push)($message);
    }

    public function wantsEvent(string $event): bool
    {
        return $this->subscribed !== null && (in_array('*', $this->subscribed, true) || in_array($event, $this->subscribed, true));
    }

    /**
     * After the answer to this request is sent, the service stops reading this connection and gives its socket
     * (blocking, still open) to $receiver; the service no longer counts it as a client. For handing a session to
     * another process (the gateway's worker gets it as fd 3).
     *
     * @param  Closure(resource): void  $receiver
     */
    public function takeOverAfterAnswer(Closure $receiver): void
    {
        if ($this->handOver === null) {
            throw new RuntimeException('This connection has no socket to hand over.');
        }
        if ($this->subscribed !== null) {
            throw new RuntimeException('A connection that subscribed to events cannot be handed over: events may be on their way.');
        }
        $this->takeOver = $receiver;
    }

    public function isBeingTakenOver(): bool
    {
        return $this->takeOver !== null;
    }

    /**
     * @internal the service calls this instead of push() for the answer of the request that asked for the take-over
     *
     * @param  array<string, mixed>  $answer
     */
    public function handOver(array $answer): void
    {
        if ($this->takeOver === null || $this->handOver === null) {
            return;
        }
        ($this->handOver)($answer, $this->takeOver);
        $this->takeOver = null;
    }
}
