<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Closure;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Socket\Connection as ReactConnection;
use React\Socket\ConnectionInterface;
use React\Socket\UnixServer;
use RuntimeException;
use TheVosCache\McpSuite\Service\Client\DetachedCommand;

/**
 * The service on its Unix socket: one JSON object per line, one service per home (a lock file), the socket only for
 * this user (umask 0077 before it is made), stopped by SIGTERM, SIGINT, SIGHUP, service.stop, or when the PHAR it runs
 * from is gone. Runs on the ReactPHP loop; writes to clients are buffered, so a client that does not read holds up nobody.
 */
final class SocketServer
{
    public const MAX_SOCKET_PATH = 100;

    /** How often the service looks whether its own file is still there. */
    private const OWN_FILE_SECONDS = 2.0;

    /** @var resource|null */
    private $lock = null;

    private ?UnixServer $socket = null;

    private readonly LoopInterface $loop;

    private readonly Service $service;

    private bool $stopped = false;

    private ?Closure $onSignal = null;

    private ?TimerInterface $ownFileTimer = null;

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
        // A stop that came before the loop ran (a signal right after the socket appeared) already happened: the loop's
        // own stop() does not carry over to a later run(), so it must not start then.
        if (! $this->isStopped()) {
            $this->loop->run();
        }
    }

    /** Whether the service was stopped (also before its loop ran). */
    public function isStopped(): bool
    {
        return $this->stopped;
    }

    public function start(): void
    {
        // Before anything else: from here on every class loads, also when the PHAR is removed meanwhile.
        OwnFile::hold();
        $ownFile = OwnFile::running();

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
        self::leaveTerminal();

        if (file_exists($path)) {
            @unlink($path);
        }

        // The stop signals are handled before the socket exists, so a client never finds a socket whose service a
        // signal would still kill without its stopping hook.
        $this->service->onStop(fn () => $this->stop());
        if (function_exists('pcntl_signal')) {
            $this->onSignal = fn () => $this->service->stop();
            foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
                $this->loop->addSignal($signal, $this->onSignal);
            }
        }

        $umask = umask(0077);
        try {
            $this->socket = new UnixServer($path, $this->loop);
        } finally {
            umask($umask);
        }
        if ($this->stopped) {
            $this->stop();

            return;
        }

        $this->socket->on('connection', fn (ConnectionInterface $connection) => $this->accept($connection));

        if ($ownFile !== null) {
            $this->watch($ownFile);
        }

        $this->service->start();
    }

    /**
     * Stops the service when its file is gone, because then something else updated or removed the tool: launchd or the
     * next client starts the new version. Gone twice in a row, so a file that is put in place in two steps does not
     * count.
     */
    public function watch(OwnFile $file, float $seconds = self::OWN_FILE_SECONDS): void
    {
        $gone = 0;
        $this->ownFileTimer = $this->loop->addPeriodicTimer($seconds, function () use ($file, &$gone): void {
            $gone = $file->isGone() ? $gone + 1 : 0;
            if ($gone < 2) {
                return;
            }
            fwrite(STDERR, "The {$this->definition->name()} service stops: {$file->path} was updated or removed.".PHP_EOL);
            $this->service->stop();
        });
    }

    /**
     * A service that a client started belongs to nobody's terminal: with a session of its own, closing the client's
     * terminal or Ctrl+C there does not stop it. `nohup` alone is not enough, because the service handles SIGHUP itself.
     */
    private static function leaveTerminal(): void
    {
        if (getenv(DetachedCommand::DETACHED) !== '1') {
            return;
        }
        // Not for the commands that the service runs.
        putenv(DetachedCommand::DETACHED);
        unset($_ENV[DetachedCommand::DETACHED], $_SERVER[DetachedCommand::DETACHED]);
        if (function_exists('posix_setsid')) {
            posix_setsid();
        }
    }

    public function stop(): void
    {
        $this->stopped = true;
        // A signal listener keeps a loop running: removed, so a shared loop (tests, an in-process serve) can end.
        if ($this->onSignal instanceof Closure) {
            foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
                $this->loop->removeSignal($signal, $this->onSignal);
            }
            $this->onSignal = null;
        }
        if ($this->ownFileTimer !== null) {
            $this->loop->cancelTimer($this->ownFileTimer);
            $this->ownFileTimer = null;
        }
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
