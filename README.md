# mcp-suite service

`thevoscache/mcp-suite-service`: the base backend service of an mcp-suite tool. One process per user owns the
tool's data and listens on a Unix socket; every client of the tool (its MCP processes, CLI commands, a TUI, a web
app) talks to it with one API standard ([docs/standard.md](docs/standard.md)). Each tool extends it with its own
client kinds and methods. Part of the mcp-suite workspace (`theVosCache/mcp-suite-workspace`, plan in its
`docs/packages/plan/packages.md`).

| Part | Class | What |
|---|---|---|
| Extension point | `Server\ServiceDefinition` | What a tool tells the package: socket, API version, client kinds and their methods, error codes, handlers, status fields, boot/stop hooks, launchd and start defaults. |
| Methods | `Server\Handler`, `Server\Call`, `Server\ServiceError`, `Server\Deferred` | A tool's methods in handler classes; errors with a code; answers that come later. |
| Codes | `Server\Codes\SessionCodes` | A short code one client shows (a TUI) and another uses (an AI session) to be allowed more, until it ends. The tool calls `require()` in the methods that need one, and `forget()` from its definition's `disconnected()`. |
| Socket path | `Server\SocketPath` | Where the socket goes (`socketIn()`): `<home>/run/` as a PHAR and in tests; `~/.dev/<tool>/` in the dev build (`APP_ENV=local`), with `<file>-<hash>.sock` in a git worktree. |
| Core | `Server\Service` | The standard without a socket: hello, the client-kind check, base methods, events (with a filter), long-polls, handing a connection over. |
| Socket | `Server\SocketServer` | ReactPHP; the lock, umask 0077, the path check, signals; buffered writes so a slow client holds up nobody. |
| Own file | `Server\OwnFile` | Keeps the running PHAR readable after its file is gone, and sees that it is gone. |
| Timers | `Server\Timers`, `LoopTimers`, `ManualTimers` | The loop's timers, or timers a test runs by hand. |
| Client | `Client\ServiceClient`, `Client\DetachedCommand` | Blocking: hello, call with a timeout, events, start the service when missing, reconnect and a resume hook. |
| Stop | `Client\ServiceStopper` | Asks the service to stop and waits until its process is gone (`serve:stop`). |
| Homebrew | `Install\StablePaths` | Paths that survive an upgrade: the tool's link and PHP's fixed path. |
| launchd | `Launchd\LaunchAgent`, `Launchctl` | The user agent with RunAtLoad and KeepAlive. |
| Laravel | `ServiceServiceProvider`, `serve:start`, `serve:stop`, `service:install`, `service:uninstall` | The only part that uses Laravel. |
| Testing | `Testing\InProcessClient` | A client of a `Service` in the same process. |

## Use it in a tool

```php
final class GatewayService extends ServiceDefinition
{
    public function name(): string { return 'mcp-suite'; }
    public function socketPath(): string { return $this->socketIn($this->home, 'gateway.sock'); }
    public function apiVersion(): int { return 1; }
    public function version(): string { return (string) config('app.version'); }
    public function clientKinds(): array { return ['cli' => ['*'], 'worker' => ['token.get', 'cache.tools']]; }
    public function handlers(): array { return [new ServerMethods(...), new TokenMethods(...)]; }
}
```

Bind it in the tool's service provider (`$this->app->singleton(ServiceDefinition::class, GatewayService::class)`)
and list `TheVosCache\McpSuite\Service\ServiceServiceProvider::class` in `config/app.php` (Laravel Zero does not
discover package providers); the package registers `serve:start`, `serve:stop`, `service:install` and `service:uninstall`. A client:
`$definition->client(['client' => 'cli', 'name' => 'status'])->call('status')`.

## Updates by something else (Homebrew)

A service built as a PHAR looks every 2 seconds whether its own file is still there. When it is removed, renamed or replaced,
twice in a row, the service stops as with `service.stop`, so `stopping()` runs. launchd or the next client then starts the
version that is installed.

PHP opens a PHAR again for every class it still has to load, and dies when the file is gone. So the service keeps one handle
open on a file in its PHAR (`OwnFile::hold()`); then every class and file in it stays readable until the process ends. That
file is the package's own `src/Server/unread.php`, which nothing else reads: PHP takes a file it read before from memory, and
that keeps nothing open. A PHAR must not leave it out; without it the process says so on stderr and works as before 0.5.0.
`ServiceServiceProvider` does the same in every command of the
tool, from its start, so an MCP process that did nothing yet survives too; a `ServiceClient` that may start the service does it
without Laravel. For a tool this means:
- `stopping()` needs no list of classes to load early.
- It cannot start a new process of its own version any more: that path is gone.
- What `stopping()` may take goes in `stopTimeout()` (30 seconds by default), which is how long `serve:stop` waits.

`serve:stop` waits until the process that it asked to stop is gone. It fails when that still runs, and succeeds when nothing
runs, also when the tool was never set up. With a launchd agent it says that launchd starts the service again.

In a Homebrew cask `service:install`, and `DetachedCommand` (a client that starts the service), use `<prefix>/bin/<tool>`; `service:install` refuses
when that link is not the tool's. With Homebrew's PHP, `service:install` uses `<prefix>/opt/<formula>/bin/php`, also outside a cask.

Put a new PHAR in place with a rename (`mv`, `self-update`), not with `cp` over the old file. The service notices `cp` too and
stops, but the open handle then reads the new content, so `stopping()` may fail at a class that was not loaded yet.

`serve:stop` also stops a service that speaks another API version, such as one of an older version that still runs.

## Fit for aibus (checked against `ai-bus-mcp/docs/api/v1.md`)

aibus moves to this package later. Every method of its API v1 has a place:

| aibus | In the package |
|---|---|
| `hello` (kinds `mcp`, `wait`, `tui`, `gui`, `cli`; for `mcp` a session at once) | base `hello` and client kinds; the default session in `ServiceDefinition::connected()` + a handler, or a `session.open` call right after hello |
| `status` (buses, sessions, watchers, prune, remotes) | base `status` + `ServiceDefinition::status()` |
| `subscribe` (per bus) | the tool's own `subscribe` handler (a base method may be replaced) storing buses in `Connection::$attributes`, and `emit(..., $to)` with a filter |
| `server.stop` | base `service.stop` (or a handler named `server.stop` for the old name) |
| `wait` (the doorbell, long-poll) | a handler returning a `Deferred`, with `Timers::after()` for its timeout |
| `bus.list`, `bus.add`, `bus.remove`, `bus.default`, `bus.remote`, `bus.remote.set`, `bus.remote.remove`, `bus.sync`, `remote.drivers` | handlers; kinds per method in `clientKinds()` (an `mcp` client may not remove a bus: not listed for it) |
| `session.open`, `session.resume`, `session.list` | handlers; sessions in the tool's state and `Connection::$attributes`; `ServiceClient::onReconnect()` calls `session.resume` |
| `watch`, `unwatch`, `inbox`, `seen` | handlers |
| `message.list`, `message.get`, `message.post`, `message.reply`, `message.close`, `history`, `prune` | handlers; `not_standard` and its `problems` as `new ServiceError('not_standard', $message, ['problems' => [...]])` (a tool's own code with data) |
| events `message.posted`, `session.*`, `watch.*`, `bus.changed`, `remote.*` | `Service::emit()` |
| the every-minute watching rules, remote sync, daily prune | `Timers::every()` in `ServiceDefinition::boot()` |
| `serve:start`, `serve:stop` / `service:install` | the same names (since 0.2.0) |

## Develop

```bash
composer install
./vendor/bin/pest
./vendor/bin/pint
```

Tests run on PHP 8.3, 8.4, 8.5 and 8.6 (CI). The socket tests start the demo service (`tests/Fixtures`) as real processes
in short `/tmp/mss-*` folders.

## License

MIT, see [LICENSE](LICENSE).
