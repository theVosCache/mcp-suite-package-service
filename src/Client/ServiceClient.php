<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Client;

use Closure;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\OwnFile;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * A plain blocking client of a tool's service: hello, then one request and its answer at a time, with a timeout.
 * Events that come in meanwhile are kept for nextEvent(). With a Starter it starts the service when there is no
 * socket; after the service restarted it connects again, says hello again and runs the reconnect hook (to resume the
 * tool's own state).
 */
class ServiceClient
{
    /** @var resource|null */
    private $stream = null;

    private int $nextId = 1;

    /** @var array<string, mixed> */
    private array $hello = [];

    /** @var list<array<string, mixed>> */
    private array $events = [];

    /** @var list<Closure(self): void> */
    private array $onReconnect = [];

    private bool $connectedBefore = false;

    /**
     * @param  array<string, mixed>  $identity  the hello parameters besides api: client, name, and what the tool adds
     */
    public function __construct(
        private readonly string $socketPath,
        private readonly array $identity,
        private readonly int $api,
        private readonly ?Starter $starter = null,
        private readonly string $serviceName = 'tool',
        private readonly float $startTimeout = 10.0,
        private readonly float $helloTimeout = 10.0,
    ) {
        if ($starter !== null) {
            // Such a client lives as long as its session: it must still work after an update replaced its PHAR.
            OwnFile::hold();
        }
    }

    /**
     * @return array<string, mixed> the answer to hello
     */
    public function hello(): array
    {
        $this->connect();

        return $this->hello;
    }

    /**
     * @param  Closure(self): void  $callback  runs after the client connected again to a restarted service
     */
    public function onReconnect(Closure $callback): void
    {
        $this->onReconnect[] = $callback;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws ServiceError with the service's code, message and data
     * @throws RuntimeException when the service cannot be reached or does not answer in time
     */
    public function call(string $method, array $params = [], float $timeout = 15.0): array
    {
        try {
            return $this->send($method, $params, $timeout);
        } catch (ConnectionLost) {
            $this->close();

            return $this->send($method, $params, $timeout);
        }
    }

    /**
     * The next event: one that came in already, or one that comes within the timeout; null when none did.
     *
     * @return array<string, mixed>|null
     */
    public function nextEvent(float $timeout = 0.0): ?array
    {
        if ($this->events !== []) {
            return array_shift($this->events);
        }

        $this->connect();
        $deadline = microtime(true) + $timeout;
        while (true) {
            $message = $this->readLine($deadline);
            if ($message === null) {
                return null;
            }
            if (isset($message['event'])) {
                return $message;
            }
        }
    }

    /**
     * The socket, for the tool's own use after the service handed the connection over.
     *
     * @return resource
     */
    public function stream()
    {
        $this->connect();

        return $this->stream;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function send(string $method, array $params, float $timeout): array
    {
        $this->connect();

        return $this->exchange($method, $params, $timeout);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function exchange(string $method, array $params, float $timeout): array
    {
        $id = $this->nextId++;
        $line = json_encode(['id' => $id, 'method' => $method, 'params' => (object) $params], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        set_error_handler(static fn (): bool => true);
        try {
            $written = fwrite($this->stream, $line);
        } finally {
            restore_error_handler();
        }
        if ($written === false || $written < strlen($line)) {
            throw new ConnectionLost;
        }

        $deadline = microtime(true) + $timeout;
        while (true) {
            $message = $this->readLine($deadline);
            if ($message === null) {
                throw new RuntimeException("The {$this->serviceName} service did not answer {$method} within {$timeout} seconds.");
            }
            if (isset($message['event'])) {
                $this->events[] = $message;

                continue;
            }
            if (($message['id'] ?? null) !== $id) {
                continue;
            }
            if (isset($message['error'])) {
                $error = (array) $message['error'];
                $code = (string) ($error['code'] ?? ServiceError::INTERNAL);
                $text = (string) ($error['message'] ?? 'Error');
                unset($error['code'], $error['message']);

                throw new ServiceError($code, $text, $error);
            }

            return (array) ($message['result'] ?? []);
        }
    }

    /**
     * @return array<string, mixed>|null null when the deadline passed
     */
    private function readLine(float $deadline): ?array
    {
        while (true) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }
            stream_set_timeout($this->stream, (int) floor($left), (int) (($left - floor($left)) * 1_000_000));
            $line = fgets($this->stream);
            if ($line === false) {
                if (feof($this->stream)) {
                    throw new ConnectionLost;
                }

                continue;
            }
            $message = json_decode($line, true);
            if (is_array($message)) {
                return $message;
            }
        }
    }

    /**
     * @return resource|false
     */
    private function open()
    {
        set_error_handler(static fn (): bool => true);
        try {
            return stream_socket_client('unix://'.$this->socketPath, $errno, $error, 2);
        } finally {
            restore_error_handler();
        }
    }

    private function connect(): void
    {
        if (is_resource($this->stream)) {
            return;
        }

        $stream = $this->open();
        if ($stream === false && $this->starter !== null) {
            $this->starter->start();
            $until = microtime(true) + $this->startTimeout;
            while ($stream === false && microtime(true) < $until) {
                usleep(50_000);
                $stream = $this->open();
            }
        }
        if ($stream === false) {
            throw new RuntimeException("The {$this->serviceName} service is not running (no socket at {$this->socketPath}).");
        }

        $this->stream = $stream;
        $this->hello = $this->exchange('hello', ['api' => $this->api, ...$this->identity], $this->helloTimeout);

        if ($this->connectedBefore) {
            foreach ($this->onReconnect as $callback) {
                $callback($this);
            }
        }
        $this->connectedBefore = true;
    }
}
