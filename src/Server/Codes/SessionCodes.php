<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server\Codes;

use Closure;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * Short codes that let the user give a client more rights: one client (a TUI) shows a code, the user passes it on, and
 * the client that uses it (an AI session) may do more until the code ends. A client shows at most one code; several
 * clients may use it. A code ends when it is renewed, when the tool ends it and when its client goes; everyone who used
 * it is told why at their next call. The code is answered once, to the client that shows it; the service keeps a keyed
 * hash, in memory only. Wrong codes are limited per connection and for the whole service.
 *
 * What a code is for (its target) and the reasons for ending it are the tool's own. The tool calls forget() from its
 * definition's disconnected(), and adds ERROR_CODES to its errorCodes().
 */
final class SessionCodes
{
    public const ERROR_CODES = ['code_needed', 'code_ended', 'code_invalid', 'code_limited'];

    public const WRONG_PER_CONNECTION = 5;

    public const WRONG_PER_SERVICE = 30;

    public const LIMIT_SECONDS = 60;

    /** Without letters and digits that look alike (0/O, 1/I/L). */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private readonly string $key;

    /** @var array<int, SessionCode> the live code of each client that shows one */
    private array $codes = [];

    /** @var array<int, CodeSession> the clients that use a code */
    private array $sessions = [];

    /** @var array<int, string> connection => why its code ended, until its next call is told */
    private array $ended = [];

    /** @var array<int, int> connection => wrong codes in a row */
    private array $wrong = [];

    /** @var array<int, int> connection => refused until */
    private array $limitedUntil = [];

    /** @var list<int> when wrong codes were given to the service, in the last minute */
    private array $wrongTimes = [];

    private int $serviceLimitedUntil = 0;

    /** @var array<string, true> the hash of every code of this run: a code never comes back */
    private array $issued = [];

    /** @var Closure(): int */
    private readonly Closure $now;

    /** @var Closure(): string */
    private readonly Closure $generate;

    /**
     * @param  string  $askFor  where the user finds the code, for messages ("ask the user for the code ...")
     * @param  (Closure(): int)|null  $now
     * @param  (Closure(): string)|null  $generate  makes a code in the XXX-YYY shape (tests give their own)
     */
    public function __construct(private readonly string $askFor, ?Closure $now = null, ?Closure $generate = null)
    {
        $this->key = random_bytes(32);
        $this->now = $now ?? time(...);
        $this->generate = $generate ?? self::generate(...);
    }

    /**
     * A new code for a client to show, in the place of its old one. The only time the code itself is given.
     */
    public function issue(Connection $owner, Service $service, string $target = '', string $reason = 'renewed'): string
    {
        $this->end($owner, $reason, $service);
        do {
            $code = ($this->generate)();
            $hash = $this->hash($code);
        } while (isset($this->issued[$hash]));
        $this->issued[$hash] = true;
        $this->codes[$owner->id] = new SessionCode($this->newId('code'), $owner->id, $target, $hash, ($this->now)());

        return $code;
    }

    public function codeOf(Connection $owner): ?SessionCode
    {
        return $this->codes[$owner->id] ?? null;
    }

    /**
     * End a client's code, and with it the rights of everyone who used it.
     */
    public function end(Connection $owner, string $reason, Service $service): void
    {
        $this->endCode($owner->id, $reason, $service);
    }

    /**
     * End every code, or every code for one target.
     */
    public function endAll(string $reason, Service $service, ?string $target = null): void
    {
        foreach ($this->codes as $owner => $code) {
            if ($target === null || $code->target === $target) {
                $this->endCode($owner, $reason, $service);
            }
        }
    }

    /**
     * A client uses a code. A code it used before is left.
     */
    public function use(Connection $connection, string $given, Service $service): CodeSession
    {
        $now = ($this->now)();
        $until = max($this->limitedUntil[$connection->id] ?? 0, $this->serviceLimitedUntil);
        if ($now < $until) {
            throw new ServiceError('code_limited', "Too many wrong codes: wait a minute, then {$this->askFor}.", ['retry_after_seconds' => $until - $now]);
        }

        $code = $this->find($given);
        if ($code === null) {
            $this->countWrong($connection->id, $now, $service);

            throw new ServiceError('code_invalid', "That code is not valid (any more): {$this->askFor}.");
        }

        unset($this->wrong[$connection->id]);
        $this->leave($connection->id, null, $service);
        unset($this->ended[$connection->id]);
        $session = new CodeSession($this->newId('session'), $connection->id, $connection->name ?? '', $code->id, $code->owner, $code->target, $now, $now);
        $this->sessions[$connection->id] = $session;
        $this->tell($code->owner, $service, 'code.used', ['session' => $session->id, 'client' => $session->client]);

        return $session;
    }

    /**
     * The code this client uses, for a method that needs one. Refused without a code; once a code ended, the first call
     * says why.
     */
    public function require(Connection $connection): CodeSession
    {
        $session = $this->sessions[$connection->id] ?? null;
        if ($session !== null) {
            $session->lastCall = ($this->now)();

            return $session;
        }

        $reason = $this->ended[$connection->id] ?? null;
        unset($this->ended[$connection->id]);
        if ($reason !== null) {
            throw new ServiceError('code_ended', "The code ended ({$reason}): {$this->askFor}.", ['reason' => $reason]);
        }

        throw new ServiceError('code_needed', "This needs a code: {$this->askFor}.");
    }

    public function sessionOf(Connection $connection): ?CodeSession
    {
        return $this->sessions[$connection->id] ?? null;
    }

    /**
     * @return list<CodeSession> the clients that use this client's code
     */
    public function sessions(Connection $owner): array
    {
        $code = $this->codes[$owner->id] ?? null;

        return $code === null ? [] : array_values(array_filter($this->sessions, fn (CodeSession $session): bool => $session->codeId === $code->id));
    }

    /**
     * Take the rights of one client that uses this client's code. The code itself stays valid.
     */
    public function drop(Connection $owner, string $id, Service $service, string $reason = 'dropped'): void
    {
        foreach ($this->sessions($owner) as $session) {
            if ($session->id === $id) {
                $this->leave($session->connection, $reason, $service);

                return;
            }
        }

        throw ServiceError::notFound('No session with that id uses this code.');
    }

    /**
     * A client went away: the code it showed ends, and what was kept for it goes.
     */
    public function forget(Connection $connection, Service $service, string $reason = 'closed'): void
    {
        $this->endCode($connection->id, $reason, $service);
        $this->leave($connection->id, null, $service);
        unset($this->ended[$connection->id], $this->wrong[$connection->id], $this->limitedUntil[$connection->id]);
    }

    private static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($code, 0, 3).'-'.substr($code, 3);
    }

    /**
     * A code as typed, in upper case, without the dash or spaces.
     */
    private function hash(string $code): string
    {
        return hash_hmac('sha256', strtoupper(str_replace(['-', ' '], '', trim($code))), $this->key);
    }

    private function find(string $given): ?SessionCode
    {
        $hash = $this->hash($given);
        $found = null;
        foreach ($this->codes as $code) {
            if (hash_equals($code->hash, $hash)) {
                $found = $code;
            }
        }

        return $found;
    }

    private function endCode(int $owner, string $reason, Service $service): void
    {
        $code = $this->codes[$owner] ?? null;
        if ($code === null) {
            return;
        }
        unset($this->codes[$owner]);
        foreach ($this->sessions as $connection => $session) {
            if ($session->codeId === $code->id) {
                $this->leave($connection, $reason, $service);
            }
        }
        $this->tell($owner, $service, 'code.ended', ['code_id' => $code->id, 'reason' => $reason]);
    }

    /**
     * @param  string|null  $reason  told to the client at its next call; null when there is nobody to tell
     */
    private function leave(int $connection, ?string $reason, Service $service): void
    {
        $session = $this->sessions[$connection] ?? null;
        if ($session === null) {
            return;
        }
        unset($this->sessions[$connection]);
        if ($reason !== null) {
            $this->ended[$connection] = $reason;
        }
        $this->tell($session->owner, $service, 'code.left', ['session' => $session->id, 'client' => $session->client]);
    }

    private function countWrong(int $connection, int $now, Service $service): void
    {
        $this->wrong[$connection] = ($this->wrong[$connection] ?? 0) + 1;
        if ($this->wrong[$connection] >= self::WRONG_PER_CONNECTION) {
            $this->limitedUntil[$connection] = $now + self::LIMIT_SECONDS;
            $this->wrong[$connection] = 0;
        }

        $this->wrongTimes = [...array_values(array_filter($this->wrongTimes, fn (int $time): bool => $now - $time < self::LIMIT_SECONDS)), $now];
        if (count($this->wrongTimes) >= self::WRONG_PER_SERVICE) {
            $this->serviceLimitedUntil = $now + self::LIMIT_SECONDS;
            $this->wrongTimes = [];
            foreach (array_keys($this->codes) as $owner) {
                $this->tell($owner, $service, 'code.limited', ['retry_after_seconds' => self::LIMIT_SECONDS]);
            }
        }
    }

    /**
     * Only the client that shows the code hears about it (when it subscribed).
     *
     * @param  array<string, mixed>  $data
     */
    private function tell(int $owner, Service $service, string $event, array $data): void
    {
        $service->emit($event, $data, fn (Connection $connection): bool => $connection->id === $owner);
    }

    /**
     * Random, so an id a client remembers from an earlier run of the service never names something new.
     */
    private function newId(string $prefix): string
    {
        return $prefix.'-'.bin2hex(random_bytes(8));
    }
}
