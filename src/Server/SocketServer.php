<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Closure;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Socket\Connection as ReactConnection;
use React\Socket\ConnectionInterface;
use React\Socket\UnixServer;
use RuntimeException;

/**
 * The service on its Unix socket: one JSON object per line, one service per home (a lock file), the socket only for
 * this user (umask 0077 before it is made), stopped by SIGTERM, SIGINT or service.stop. Runs on the ReactPHP loop;
 * writes to clients are buffered, so a client that does not read holds up nobody.
 */
final class SocketServer
{
    public const MAX_SOCKET_PATH = 100;

    /** @var resource|null */
    private $lock = null;

    private ?UnixServer $socket = null;

    private readonly LoopInterface $loop;

    private readonly Service $service;

    public function __construct(private readonly ServiceDefinition $definition, ?LoopInterface $loop = null)
    {
        $this->loop = $loop ?? Loop::get();
        $this->service = new Service($definition, new LoopTimers($this->loop));
    }

    public function service(): Service
    {
        return $this->service;
    }

    public function loop(): LoopInterface
    {
        return $this->loop;
    }

    /**
     * Runs until the service stops.
     *
     * @throws RuntimeException when another service runs for this home, or the socket cannot be made
     */
    public function run(): void
    {
        $this->start();
        $this->loop->run();
    }

    public function start(): void
    {
        $path = $this->definition->socketPath();
        $folder = dirname($path);
        if (strlen($path) > self::MAX_SOCKET_PATH) {
            throw new RuntimeException("The socket path is too long for a Unix socket ({$path}). Use a shorter home folder.");
        }
        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new RuntimeException("Cannot create the folder {$folder}.");
        }

        $lock = @fopen($this->definition->lockPath(), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException("The {$this->definition->name()} service already runs for {$folder}.");
        }
        $this->lock = $lock;

        if (file_exists($path)) {
            @unlink($path);
        }

        $umask = umask(0077);
        try {
            $this->socket = new UnixServer($path, $this->loop);
        } finally {
            umask($umask);
        }

        $this->socket->on('connection', fn (ConnectionInterface $connection) => $this->accept($connection));
        $this->service->onStop(fn () => $this->stop());

        if (function_exists('pcntl_signal')) {
            foreach ([SIGTERM, SIGINT] as $signal) {
                $this->loop->addSignal($signal, fn () => $this->service->stop());
            }
        }

        $this->service->start();
    }

    public function stop(): void
    {
        $this->socket?->close();
        $this->socket = null;
        $path = $this->definition->socketPath();
        if (file_exists($path)) {
            @unlink($path);
        }
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
        $this->loop->stop();
    }

    private function accept(ConnectionInterface $stream): void
    {
        $write = static function (array $message) use ($stream): void {
            $stream->write(self::line($message));
        };
        $connection = $this->service->connect($write, $this->handOver($stream));

        $buffer = '';
        $stream->on('data', function (string $data) use (&$buffer, $connection) {
            $buffer .= $data;
            while (($end = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $end));
                $buffer = substr($buffer, $end + 1);
                if ($line !== '') {
                    $this->service->receive($connection, $line);
                }
                if (! isset($this->service->connections()[$connection->id])) {
                    return; // handed over: the rest is for the new owner
                }
            }
        });

        $stream->on('close', function () use ($connection) {
            if (isset($this->service->connections()[$connection->id])) {
                $this->service->disconnect($connection);
            }
        });
    }

    /**
     * @return Closure(array<string, mixed>, Closure(resource): void): void
     */
    private function handOver(ConnectionInterface $stream): Closure
    {
        return function (array $answer, Closure $receiver) use ($stream): void {
            if (! $stream instanceof ReactConnection || ! is_resource($stream->stream)) {
                throw new RuntimeException('This connection has no socket to hand over.');
            }
            $raw = $stream->stream;
            $stream->pause();
            $stream->removeAllListeners();
            $this->loop->removeWriteStream($raw);
            stream_set_blocking($raw, true);
            fwrite($raw, self::line($answer));
            $receiver($raw);
        };
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private static function line(array $message): string
    {
        return json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
    }
}
