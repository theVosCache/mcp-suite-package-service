<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use TheVosCache\McpSuite\Common\Install\HomebrewCask;
use TheVosCache\McpSuite\Service\Client\DetachedCommand;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Install\StablePaths;

/**
 * What a tool tells the package about its service: where its socket is, its API version, its client kinds and the
 * methods each may call, its own error codes, the handlers of its methods, extra status fields, timers and hooks.
 * A tool extends this class and binds it; the package does the rest (the socket, hello, the checks, events).
 */
abstract class ServiceDefinition
{
    /** The tool's name, for messages ("The demo service could not ..."). */
    abstract public function name(): string;

    /**
     * The Unix socket, under about 100 bytes. A tool gives socketIn($home, '<tool>.sock'): `<home>/run/` as a PHAR
     * and in tests, `~/.dev/<name>/` in the dev build (`APP_ENV=local`).
     */
    abstract public function socketPath(): string;

    /** The version of the tool's API; a client's hello must name it. */
    abstract public function apiVersion(): int;

    /** The tool's own version (shown in hello and status). */
    abstract public function version(): string;

    /**
     * Client kinds and the methods each may call: ['cli' => ['*'], 'worker' => ['token.get']]. '*' means every
     * method. hello, status, subscribe and unsubscribe are for every kind; service.stop needs '*' or naming it.
     *
     * @return array<string, list<string>>
     */
    abstract public function clientKinds(): array;

    /**
     * @return list<Handler>
     */
    abstract public function handlers(): array;

    /**
     * Where the socket file goes for a home (see SocketPath).
     */
    protected function socketIn(string $home, string $file): string
    {
        return SocketPath::current($this->name(), $home, $file);
    }

    /** The lock file that keeps one service per home. */
    public function lockPath(): string
    {
        return dirname($this->socketPath()).DIRECTORY_SEPARATOR.basename($this->socketPath(), '.sock').'.lock';
    }

    /**
     * Error codes of the tool, on top of the standard ones.
     *
     * @return list<string>
     */
    public function errorCodes(): array
    {
        return [];
    }

    /**
     * Fields the tool adds to status.
     *
     * @return array<string, mixed>
     */
    public function status(Service $service): array
    {
        return [];
    }

    /** Runs when the service starts: timers, loading state. */
    public function boot(Service $service): void {}

    /**
     * Runs once when the service stops, whatever stops it, also when the PHAR was removed. Files inside the PHAR and
     * classes still load then; a new process of this version (the PHAR's path) does not start any more.
     */
    public function stopping(Service $service): void {}

    /** How many seconds `serve:stop` waits for the service to end: longer than stopping() may take. */
    public function stopTimeout(): float
    {
        return 30.0;
    }

    /** A client connected (before its hello). */
    public function connected(Connection $connection, Service $service): void {}

    /** A client went away (also one whose socket was handed over). */
    public function disconnected(Connection $connection, Service $service): void {}

    /** The client kind the package's own commands (stop) use. It must be allowed service.stop. */
    public function managementKind(): string
    {
        return 'cli';
    }

    /**
     * The command that runs the service in the foreground: the built PHAR, or php with the checkout's entry script,
     * with `serve:start`. launchd and the detached start run it.
     *
     * @return list<string>
     */
    public function serveCommand(): array
    {
        $phar = \Phar::running(false);
        if ($phar !== '') {
            return [$phar, 'serve:start'];
        }

        $script = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');

        return [PHP_BINARY, $script, 'serve:start'];
    }

    /**
     * Environment the service gets when launchd or a client starts it (its home, so both use the same).
     *
     * @return array<string, string>
     */
    public function serviceEnvironment(): array
    {
        return [];
    }

    public function launchAgentLabel(): string
    {
        return 'nl.thevoscache.'.$this->name();
    }

    /** Where launchd writes the service's output. */
    public function logPath(): string
    {
        return dirname($this->socketPath()).DIRECTORY_SEPARATOR.$this->name().'-service.log';
    }

    /**
     * A blocking client of this service; with $autostart it starts the service when it is not running. In a Homebrew
     * cask it starts the version that is installed then, so an open AI session goes on after an upgrade.
     *
     * @param  array<string, mixed>  $identity  client, name, and what the tool adds
     */
    public function client(array $identity, bool $autostart = true): ServiceClient
    {
        if ($autostart) {
            // Such a client lives as long as its session: it must still work after the PHAR was replaced.
            OwnFile::hold();
        }

        return new ServiceClient(
            $this->socketPath(),
            $identity,
            $this->apiVersion(),
            $autostart ? new DetachedCommand(StablePaths::command($this->serveCommand(), HomebrewCask::running()), $this->serviceEnvironment()) : null,
            $this->name(),
        );
    }
}
