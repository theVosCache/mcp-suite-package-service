<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Client;

use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * Stops a tool's service and waits until its process is gone. It follows that one process, so a new service that
 * launchd starts right after is not taken for the old one.
 */
final class ServiceStopper
{
    private const POLL_MICROSECONDS = 100_000;

    /** The process that was asked to stop. */
    private ?int $pid = null;

    public function __construct(private readonly ServiceDefinition $definition) {}

    /**
     * @throws ServiceError when the service refuses to stop
     */
    public function stop(?float $timeout = null): StopResult
    {
        $until = microtime(true) + ($timeout ?? $this->definition->stopTimeout());
        while (! $this->ask($until)) {
            // No service answers. Without the lock there is none; with it, one is starting, stopping or stuck.
            if (! $this->isLocked()) {
                return StopResult::NotRunning;
            }
            if (microtime(true) >= $until) {
                return StopResult::StillRunning;
            }
            usleep(self::POLL_MICROSECONDS);
        }

        while ($this->isAlive((int) $this->pid)) {
            if (microtime(true) >= $until) {
                return StopResult::StillRunning;
            }
            usleep(self::POLL_MICROSECONDS);
        }

        return StopResult::Stopped;
    }

    /**
     * Whether a service got the request.
     */
    private function ask(float $until): bool
    {
        $client = $this->definition->client(['client' => $this->definition->managementKind(), 'name' => 'stop'], autostart: false);
        try {
            $this->pid = (int) ($client->hello()['service']['pid'] ?? 0);
            // The answer comes after the tool's stopping hook, which may take a while.
            $client->call('service.stop', timeout: max(1.0, $until - microtime(true)));
        } catch (ServiceError $error) {
            throw $error;
        } catch (RuntimeException) {
            // The service may be gone before its answer is out: then only its process tells.
            return $this->pid !== null;
        } finally {
            $client->close();
        }

        return true;
    }

    public function pid(): ?int
    {
        return $this->pid;
    }

    private function isLocked(): bool
    {
        $lock = @fopen($this->definition->lockPath(), 'r');
        if ($lock === false) {
            return false;
        }
        $free = flock($lock, LOCK_SH | LOCK_NB);
        fclose($lock);

        return ! $free;
    }

    private function isAlive(int $pid): bool
    {
        if (function_exists('posix_kill') && ! posix_kill($pid, 0)) {
            return posix_get_last_error() === 1; // EPERM: it runs, as another user
        }

        // A process that ended but that its parent did not collect yet still has its number.
        exec('ps -o stat= -p '.$pid.' 2>/dev/null', $output, $code);

        return match ($code) {
            0 => ! str_starts_with(trim($output[0] ?? ''), 'Z'),
            1 => false,
            default => true,
        };
    }
}
