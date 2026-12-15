<?php

declare(strict_types=1);

use Tests\Fixtures\DemoService;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ManualTimers;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Testing\InProcessClient;

beforeEach(function () {
    $this->demo = new DemoService('/tmp/demo-unused');
    $this->timers = new ManualTimers;
    $this->service = new Service($this->demo, $this->timers);
});

function client(Service $service, ?string $kind = 'cli'): InProcessClient
{
    $client = new InProcessClient($service);
    if ($kind !== null) {
        $client->call('hello', ['api' => 1, 'client' => $kind, 'name' => 'test']);
    }

    return $client;
}

it('answers hello with the API, the tool\'s version and the service', function () {
    $answer = client($this->service, null)->call('hello', ['api' => 1, 'client' => 'cli', 'name' => 'test']);

    expect($answer['api'])->toBe(1)
        ->and($answer['version'])->toBe('0.1.0')
        ->and($answer['service']['pid'])->toBe(getmypid())
        ->and($answer['service'])->toHaveKey('started_at');
});

it('refuses everything before hello', function () {
    expect(client($this->service, null)->error('status'))->toMatchArray(['code' => 'invalid'])
        ->and(client($this->service, null)->error('status')['message'])->toContain('hello');
});

it('refuses another API version and an unknown client kind', function () {
    expect(client($this->service, null)->error('hello', ['api' => 2, 'client' => 'cli'])['message'])->toContain('API version 1')
        ->and(client($this->service, null)->error('hello', ['api' => 1, 'client' => 'robot'])['message'])->toContain('cli, reader, session');
});

it('says hello only once per connection', function () {
    expect(client($this->service)->error('hello', ['api' => 1, 'client' => 'cli'])['code'])->toBe('invalid');
});

it('runs a tool method through its handler', function () {
    $answer = client($this->service)->call('note.add', ['text' => 'first']);

    expect($answer)->toBe(['notes' => ['first']]);
});

it('refuses a method the client kind may not call', function () {
    $error = client($this->service, 'reader')->error('note.add', ['text' => 'x']);

    expect($error['code'])->toBe('refused')
        ->and($error['message'])->toContain("'reader'");
});

it('says an unknown method is unknown', function () {
    expect(client($this->service)->error('nope')['code'])->toBe('not_found');
});

it('passes a tool\'s own error code and data', function () {
    $client = client($this->service);
    foreach (['a', 'b', 'c'] as $text) {
        $client->call('note.add', ['text' => $text]);
    }

    expect($client->error('note.add', ['text' => 'd']))->toBe(['code' => 'full', 'message' => 'There are three notes already.', 'max' => 3]);
});

it('says invalid when a required parameter is missing', function () {
    expect(client($this->service)->error('note.add')['message'])->toContain("'text'");
});

it('hides what went wrong inside, and keeps serving', function () {
    $client = client($this->service);

    expect($client->error('boom'))->toBe(['code' => 'internal', 'message' => 'The demo service could not handle boom.'])
        ->and($client->call('note.list'))->toBe(['notes' => []]);
});

it('answers status with the base fields and the tool\'s own', function () {
    client($this->service);
    $status = client($this->service)->call('status');

    expect($status)->toMatchArray(['version' => '0.1.0', 'pid' => getmypid(), 'clients' => 2, 'notes' => 0, 'ticks' => 0])
        ->and($status)->toHaveKey('started_at');
});

it('sends events only to clients that subscribed to them', function () {
    $all = client($this->service);
    $all->call('subscribe', ['events' => ['*']]);
    $notes = client($this->service);
    $notes->call('subscribe', ['events' => ['note.added']]);
    $other = client($this->service);
    $other->call('subscribe', ['events' => ['something.else']]);
    $none = client($this->service);

    client($this->service)->call('note.add', ['text' => 'hi']);

    expect($all->events())->toBe([['event' => 'note.added', 'data' => ['text' => 'hi']]])
        ->and($notes->events())->toHaveCount(1)
        ->and($other->events())->toBe([])
        ->and($none->events())->toBe([]);
});

it('stops sending events after unsubscribe', function () {
    $client = client($this->service);
    $client->call('subscribe', ['events' => ['*']]);
    $client->call('unsubscribe');

    client($this->service)->call('note.add', ['text' => 'hi']);

    expect($client->events())->toBe([]);
});

it('answers a long-poll when its event comes', function () {
    $waiter = client($this->service, 'reader');
    $id = $waiter->send('wait', ['timeout' => 30]);

    expect($waiter->answer($id))->toBeNull();

    client($this->service)->call('note.add', ['text' => 'news']);

    expect($waiter->answer($id))->toBe(['result' => ['note' => 'news']]);
});

it('ends a long-poll at its timeout', function () {
    $waiter = client($this->service, 'reader');
    $id = $waiter->send('wait', ['timeout' => 1]);

    $this->timers->fire();

    expect($waiter->answer($id))->toBe(['result' => ['note' => null]]);
});

it('cancels a long-poll when its client goes away', function () {
    $waiter = client($this->service, 'reader');
    $waiter->send('wait', ['timeout' => 30]);

    $waiter->disconnect();

    expect($this->timers->pending)->toBe([]);
});

it('runs the tool\'s timers', function () {
    $this->service->start();
    $this->timers->tick();
    $this->timers->tick();

    expect(client($this->service)->call('status')['ticks'])->toBe(2);
});

it('stops on service.stop for a kind that may, and tells the tool', function () {
    $stopped = false;
    $this->service->onStop(function () use (&$stopped) {
        $stopped = true;
    });

    expect(client($this->service, 'reader')->error('service.stop')['code'])->toBe('refused');

    expect(client($this->service)->call('service.stop'))->toBe(['stopping' => true])
        ->and($stopped)->toBeFalse();

    $this->timers->fire();

    expect($stopped)->toBeTrue()
        ->and($this->demo->stopped)->toBeTrue();
});

it('refuses a line that is not a request', function () {
    $client = new InProcessClient($this->service);

    expect($client->raw('not json'))->toMatchArray(['error' => ['code' => 'invalid', 'message' => 'A request is one JSON object per line: {"id": 1, "method": "...", "params": {...}}.']]);
});

it('lets a tool send an event only to the connections it picks', function () {
    $mine = client($this->service);
    $mine->call('subscribe', ['events' => ['*']]);
    $mine->connectionAttributes(['bus' => 'local']);
    $other = client($this->service);
    $other->call('subscribe', ['events' => ['*']]);

    $this->service->emit('bus.changed', ['bus' => 'local'], fn ($connection) => ($connection->attributes['bus'] ?? null) === 'local');

    expect($mine->events())->toHaveCount(1)
        ->and($other->events())->toBe([]);
});

it('lets a tool replace a base method, but never hello', function () {
    $definition = new class('/tmp/x') extends DemoService
    {
        public function handlers(): array
        {
            return [...parent::handlers(), new class implements Handler
            {
                public function methods(): array
                {
                    return ['subscribe', 'hello'];
                }

                public function handle(Call $call): array
                {
                    $call->connection->subscribed = ['*'];
                    $call->connection->attributes['buses'] = $call->params['buses'] ?? [];

                    return ['mine' => true];
                }
            }];
        }
    };
    $service = new Service($definition, new ManualTimers);

    $answer = client($service, null)->call('hello', ['api' => 1, 'client' => 'cli']);

    expect($answer)->toHaveKey('version')
        ->and(client($service)->call('subscribe', ['buses' => ['local']]))->toBe(['mine' => true]);
});
