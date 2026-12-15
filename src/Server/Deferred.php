<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Closure;

/**
 * An answer that comes later (a long-poll). The service keeps the request open; resolve() sends the answer, reject()
 * an error. When the client goes away first, it is cancelled: the onCancel callbacks stop its timers.
 */
final class Deferred
{
    private ?Closure $send = null;

    private ?Closure $fail = null;

    private bool $done = false;

    /** @var list<Closure(): void> */
    private array $onCancel = [];

    /**
     * @param  Closure(array<string, mixed>): void  $send
     * @param  Closure(ServiceError): void  $fail
     */
    public function bind(Closure $send, Closure $fail): void
    {
        $this->send = $send;
        $this->fail = $fail;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function resolve(array $result): void
    {
        if ($this->done || $this->send === null) {
            return;
        }
        $this->done = true;
        ($this->send)($result);
        $this->cancel();
    }

    public function reject(ServiceError $error): void
    {
        if ($this->done || $this->fail === null) {
            return;
        }
        $this->done = true;
        ($this->fail)($error);
        $this->cancel();
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    /**
     * @param  Closure(): void  $callback
     */
    public function onCancel(Closure $callback): void
    {
        $this->onCancel[] = $callback;
    }

    public function cancel(): void
    {
        $this->done = true;
        foreach ($this->onCancel as $callback) {
            $callback();
        }
        $this->onCancel = [];
    }
}
