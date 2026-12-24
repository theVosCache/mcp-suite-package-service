<?php

declare(strict_types=1);

use Tests\Fixtures\DemoService;
use TheVosCache\McpSuite\Service\Server\Codes\SessionCodes;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\ManualTimers;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Service\Testing\InProcessClient;

beforeEach(function () {
    $this->service = new Service(new DemoService('/tmp/demo-unused'), new ManualTimers);
    $this->clock = 1_000;
    $this->events = [];
    $this->codes = new SessionCodes('ask the user', fn (): int => $this->clock, ticks: fn (): int => $this->clock);
    $this->connect = function (string $name = 'ai', bool $listens = false): Connection {
        $connection = $this->service->connect(function (array $message) use ($name): void {
            $this->events[] = [$name, $message['event'], $message['data']];
        });
        $connection->kind = 'cli';
        $connection->name = $name;
        $connection->subscribed = $listens ? ['*'] : null;

        return $connection;
    };
    $this->owner = ($this->connect)('tui', listens: true);
    $this->ai = ($this->connect)();
    $this->error = function (Closure $call): array {
        try {
            $call();
        } catch (ServiceError $error) {
            return $error->toArray();
        }

        return [];
    };
});

it('gives rights to a client that uses the code', function () {
    $code = $this->codes->issue($this->owner, $this->service, 'numbers');
    $session = $this->codes->use($this->ai, $code, $this->service);

    expect($code)->toMatch('/^[A-HJKMNP-Z2-9]{3}-[A-HJKMNP-Z2-9]{3}$/')
        ->and($session->target)->toBe('numbers')
        ->and($this->codes->require($this->ai, $this->service))->toBe($session)
        ->and($this->codes->sessions($this->owner))->toBe([$session]);
});

it('takes a code in lower case, with spaces and without the dash', function (Closure $typed) {
    $code = $this->codes->issue($this->owner, $this->service);

    expect($this->codes->use($this->ai, $typed($code), $this->service)->owner)->toBe($this->owner->id);
})->with([
    'lower case' => [fn (string $code): string => strtolower($code)],
    'no dash' => [fn (string $code): string => str_replace('-', '', $code)],
    'spaces' => [fn (string $code): string => ' '.str_replace('-', ' ', $code).' '],
]);

it('asks for a code when there is none', function () {
    expect(($this->error)(fn () => $this->codes->require($this->ai, $this->service)))
        ->toBe(['code' => 'code_needed', 'message' => 'This needs a code: ask the user.']);
});

it('ends a code and tells its sessions why, once', function (Closure $end, string $reason) {
    $code = $this->codes->issue($this->owner, $this->service, 'numbers');
    $this->codes->use($this->ai, $code, $this->service);
    $end->call($this);

    expect(($this->error)(fn () => $this->codes->require($this->ai, $this->service)))->toMatchArray(['code' => 'code_ended', 'reason' => $reason])
        ->and(($this->error)(fn () => $this->codes->require($this->ai, $this->service))['code'])->toBe('code_needed')
        ->and(($this->error)(fn () => $this->codes->use($this->ai, $code, $this->service))['code'])->toBe('code_invalid');
})->with([
    'renewed' => [function () {
        $this->codes->issue($this->owner, $this->service, 'numbers');
    }, 'renewed'],
    'ended by the tool' => [function () {
        $this->codes->end($this->owner, 'locked', $this->service);
    }, 'locked'],
    'every code' => [function () {
        $this->codes->endAll('stopped', $this->service);
    }, 'stopped'],
    'every code for its target' => [function () {
        $this->codes->endAll('locked', $this->service, 'numbers');
    }, 'locked'],
    'its client went away' => [function () {
        $this->codes->forget($this->owner, $this->service);
    }, 'closed'],
]);

it('leaves the codes for another target alone', function () {
    $code = $this->codes->issue($this->owner, $this->service, 'numbers');
    $this->codes->endAll('locked', $this->service, 'letters');

    expect($this->codes->use($this->ai, $code, $this->service)->target)->toBe('numbers');
});

it('drops one session and keeps the code for the others', function () {
    $code = $this->codes->issue($this->owner, $this->service);
    $other = ($this->connect)('other');
    $dropped = $this->codes->use($this->ai, $code, $this->service);
    $kept = $this->codes->use($other, $code, $this->service);
    $this->codes->drop($this->owner, $dropped->id, $this->service);

    expect(($this->error)(fn () => $this->codes->require($this->ai, $this->service)))->toMatchArray(['code' => 'code_ended', 'reason' => 'dropped'])
        ->and($this->codes->require($other, $this->service))->toBe($kept)
        ->and(($this->error)(fn () => $this->codes->drop($this->owner, $dropped->id, $this->service))['code'])->toBe('not_found');
});

it('lets a client drop only the sessions of its own code', function () {
    $session = $this->codes->use($this->ai, $this->codes->issue($this->owner, $this->service), $this->service);
    $stranger = ($this->connect)('stranger');
    $this->codes->issue($stranger, $this->service);

    expect(($this->error)(fn () => $this->codes->drop($stranger, $session->id, $this->service))['code'])->toBe('not_found')
        ->and($this->codes->require($this->ai, $this->service))->toBe($session);
});

it('never gives the same code twice', function () {
    $made = ['AAA-222', 'AAA-222', 'BBB-333'];
    $codes = new SessionCodes('ask the user', generate: function () use (&$made): string {
        return (string) array_shift($made);
    });

    expect($codes->issue($this->owner, $this->service))->toBe('AAA-222')
        ->and($codes->issue($this->owner, $this->service))->toBe('BBB-333');
});

it('refuses a connection for a minute after five wrong codes, also with the right one', function () {
    $code = $this->codes->issue($this->owner, $this->service);
    foreach (range(1, 5) as $ignored) {
        expect(($this->error)(fn () => $this->codes->use($this->ai, 'WRONG', $this->service))['code'])->toBe('code_invalid');
    }

    expect(($this->error)(fn () => $this->codes->use($this->ai, $code, $this->service)))->toMatchArray(['code' => 'code_limited', 'retry_after_seconds' => 60])
        ->and($this->codes->use(($this->connect)('other'), $code, $this->service)->client)->toBe('other');

    $this->clock += 60;
    expect($this->codes->use($this->ai, $code, $this->service)->client)->toBe('ai');
});

it('refuses everyone for a minute after thirty wrong codes, and warns the client that shows one', function () {
    $code = $this->codes->issue($this->owner, $this->service);
    foreach (range(1, 30) as $number) {
        ($this->error)(fn () => $this->codes->use(($this->connect)("guess {$number}"), 'WRONG', $this->service));
    }

    expect(($this->error)(fn () => $this->codes->use($this->ai, $code, $this->service))['code'])->toBe('code_limited')
        ->and($this->events)->toBe([['tui', 'code.limited', ['retry_after_seconds' => 60]]]);

    $this->clock += 60;
    expect($this->codes->use($this->ai, $code, $this->service)->client)->toBe('ai');
});

it('tells only the client that shows the code, and never the code', function () {
    $listener = ($this->connect)('listener', listens: true);
    $code = $this->codes->issue($this->owner, $this->service);
    $this->codes->use($this->ai, $code, $this->service);
    $this->codes->end($this->owner, 'locked', $this->service);

    expect(array_column($this->events, 1))->toBe(['code.used', 'code.left', 'code.ended'])
        ->and(array_unique(array_column($this->events, 0)))->toBe(['tui'])
        ->and(json_encode($this->events))->not->toContain($code)
        ->and(json_encode($this->events))->not->toContain(str_replace('-', '', $code))
        ->and($listener->id)->not->toBe($this->owner->id);
});

it('keeps no code in memory, with or without its dash', function () {
    $code = $this->codes->issue($this->owner, $this->service);
    $this->codes->use($this->ai, $code, $this->service);
    $kept = print_r($this->codes, true);

    expect($kept)->toContain('[hash]')
        ->not->toContain($code)
        ->not->toContain(str_replace('-', '', $code))
        ->not->toContain(hash('sha256', str_replace('-', '', $code)));
});

it('gives nothing to or through a client that went away, also when the tool forgot to say so', function () {
    // The tool's disconnected() works on its own codes; nobody calls forget() for these.
    $code = $this->codes->issue($this->owner, $this->service);
    $this->codes->use($this->ai, $code, $this->service);
    $late = ($this->connect)('late');
    $this->service->disconnect($this->owner);

    expect(($this->error)(fn () => $this->codes->use($late, $code, $this->service))['code'])->toBe('code_invalid')
        ->and(($this->error)(fn () => $this->codes->require($this->ai, $this->service)))->toMatchArray(['code' => 'code_ended', 'reason' => 'closed'])
        ->and(($this->error)(fn () => $this->codes->issue($this->owner, $this->service))['code'])->toBe('refused');

    $code = $this->codes->issue($late, $this->service);
    $this->service->disconnect($this->ai);
    expect(($this->error)(fn () => $this->codes->use($this->ai, $code, $this->service))['code'])->toBe('refused')
        ->and($this->codes->sessions($late))->toBe([]);
});

it('takes the rights of a client that went away', function () {
    $this->codes->use($this->ai, $this->codes->issue($this->owner, $this->service), $this->service);
    $this->codes->forget($this->ai, $this->service);

    expect($this->codes->sessions($this->owner))->toBe([])
        ->and($this->codes->sessionOf($this->ai))->toBeNull()
        ->and($this->events[1])->toMatchArray([1 => 'code.left'])
        ->and($this->events[1][2]['reason'])->toBe('closed');
});

it('leaves the old code when a client uses another, and tells its owner', function () {
    $second = ($this->connect)('second tui');
    $this->codes->use($this->ai, $this->codes->issue($this->owner, $this->service, 'numbers'), $this->service);
    $this->codes->use($this->ai, $this->codes->issue($second, $this->service, 'letters'), $this->service);

    expect($this->codes->sessions($this->owner))->toBe([])
        ->and($this->codes->require($this->ai, $this->service)->target)->toBe('letters')
        ->and($this->events[1][2]['reason'])->toBe('switched');
});

it('takes only a code for the target that is asked for', function () {
    $this->codes->use($this->ai, $this->codes->issue($this->owner, $this->service, 'numbers'), $this->service);

    expect($this->codes->require($this->ai, $this->service, 'numbers')->target)->toBe('numbers')
        ->and(($this->error)(fn () => $this->codes->require($this->ai, $this->service, 'letters'))['code'])->toBe('code_needed');
});

it('forgets why the last code ended once a new one is used', function () {
    $this->codes->use($this->ai, $this->codes->issue($this->owner, $this->service), $this->service);
    $new = $this->codes->issue($this->owner, $this->service);
    $this->codes->use($this->ai, $new, $this->service);
    $this->codes->forget($this->ai, $this->service);

    expect(($this->error)(fn () => $this->codes->require($this->ai, $this->service))['code'])->toBe('code_needed');
});

it('remembers when a session last did something', function () {
    $session = $this->codes->use($this->ai, $this->codes->issue($this->owner, $this->service), $this->service);
    $this->clock += 90;
    $this->codes->require($this->ai, $this->service);

    expect($session->describe())->toMatchArray(['since' => '1970-01-01T00:16:40Z', 'last_call' => '1970-01-01T00:18:10Z']);
});

it('counts wrong codes of the last minute only, and a good one does not start the count again', function () {
    $code = $this->codes->issue($this->owner, $this->service);
    $wrong = fn (): array => ($this->error)(fn () => $this->codes->use($this->ai, 'WRONG', $this->service));
    foreach (range(1, 4) as $ignored) {
        $wrong();
    }
    $this->clock += 60;
    foreach (range(1, 4) as $ignored) {
        expect($wrong()['code'])->toBe('code_invalid');
    }
    $this->codes->use($this->ai, $code, $this->service);
    $wrong();

    expect($wrong()['code'])->toBe('code_limited');
});

it('works through a service: its own methods, and the code ends with the connection', function () {
    $tui = new InProcessClient($this->service);
    $tui->call('hello', ['api' => 1, 'client' => 'cli', 'name' => 'test']);
    $ai = new InProcessClient($this->service);
    $ai->call('hello', ['api' => 1, 'client' => 'session', 'name' => 'test']);
    $tui->call('note.add', ['text' => 'first']);
    $needed = $ai->error('note.clear');
    $code = $tui->call('code.issue')['code'];
    $ai->call('code.use', ['code' => $code]);

    expect($needed['code'])->toBe('code_needed')
        ->and($ai->error('code.issue')['code'])->toBe('refused')
        ->and($tui->call('code.sessions')['sessions'][0]['client'])->toBe('test')
        ->and($ai->call('note.clear'))->toBe(['notes' => []]);

    foreach ($this->service->connections() as $connection) {
        if ($connection->kind === 'cli' && $connection->name === 'test') {
            $this->service->disconnect($connection);
        }
    }
    expect($ai->error('note.clear'))->toMatchArray(['code' => 'code_ended', 'reason' => 'closed']);
});
