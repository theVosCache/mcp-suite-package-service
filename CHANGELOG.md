# Changelog

All notable changes to this package. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [semantic versioning](https://semver.org/).

## [Unreleased]

## [0.5.1] - 2026-12-30

### Fixed
- Every process of a tool holds its PHAR from its start (`ServiceServiceProvider`). In 0.5.0 that began with the first client,
  so an MCP process that had done only `initialize` died when its PHAR was removed.
- `OwnFile::hold()` keeps the PHAR readable in every process. In 0.5.0 it opened a file that PHP had in memory already, so
  the PHAR stayed readable only when the process read another new file from it afterwards. A service always did; a client
  that was quiet, such as an MCP process between two calls, still died with "Cannot open phar archive". It now opens
  `src/Server/unread.php`, which nothing else reads.

## [0.5.0] - 2026-12-30

### Added
- A service whose own PHAR is removed, renamed or replaced stops itself within about 4 seconds, with its `stopping()` hook.
  Homebrew needs this: launchd can start the old version again during an upgrade.
- The service, and a client that may start it, keep their PHAR readable after its file is gone (`Server\OwnFile`). Before,
  PHP died at the first class it still had to load.
- `Client\ServiceStopper`: stop a service and wait until its process is gone, also one that speaks another API version.
- The refusal of a `hello` with another API version has the service's version in `api`.
- `ServiceClient` takes a `helloTimeout`.
- `ServiceDefinition::stopTimeout()`: how long `serve:stop` waits, 30 seconds by default.
- The tests run on PHP 8.6 too.

### Changed
- `serve:stop` waits until the service's process is gone, up to `stopTimeout()`, and fails when it still runs. It said
  "Stopped" after 5 seconds, whatever happened. It succeeds when nothing runs. With a launchd agent it says that launchd
  starts the service again.
- `service:install` saves paths that survive an upgrade by Homebrew: `<prefix>/bin/<tool>` in a cask, and
  `<prefix>/opt/<formula>/bin/php` with Homebrew's PHP. A client in a cask starts the service through that link too.
- The package now needs `thevoscache/mcp-suite-common` (0.6 or later), for the class that knows a cask.
- The license is MIT, see `LICENSE`. It was `proprietary`.

### Fixed
- A stop signal that comes while the service is stopping no longer runs `stopping()` a second time inside the first.
- When `stopping()` fails, the socket and the lock are still released.

### What a tool must change
- Require `"thevoscache/mcp-suite-service": "^0.5"` and `"thevoscache/mcp-suite-common": "^0.6"`, with the repositories of
  both in `composer.json`.
- Run `service:install` again after the update, where it was used with Homebrew's PHP or a cask.

## [0.4.1] - 2026-12-24

### Fixed
- A service that a client started (`DetachedCommand`) no longer stops when the terminal of that client closes, or at
  Ctrl+C there: it gets a session of its own.

## [0.4.0] - 2026-12-24

### Added
- `Server\Codes\SessionCodes`: short codes (`XXX-YYY`) that one client shows and the user gives to another, which may then
  do more until the code ends. Codes are kept as a keyed hash in memory, end with the client that shows them, and wrong
  codes are limited. What a code is for and what it allows stay with the tool.

## [0.3.0] - 2026-12-21

### Added
- `ServiceDefinition::socketIn($home, $file)` and `SocketPath`, as the suite decided (`docs/plan/socket_paths.md`):
  in the dev build (`APP_ENV=local`) the socket goes in `~/.dev/<tool>/`, so a deep checkout stays under the socket
  path limit, and a git worktree gets its own `<file>-<hash>.sock` there; as a PHAR and in tests it stays in
  `<home>/run/`. A tool opts in by building its `socketPath()` with `socketIn()`.

## [0.2.0] - 2026-12-19

### Changed (breaking)
- The commands are grouped, as the suite decided (`docs/plan/command_names.md`): `serve` is now `serve:start` and
  `stop` is now `serve:stop`. `ServiceDefinition::serveCommand()`, which launchd and a client's detached start run,
  runs `serve:start`. A tool that moves to 0.2.0 reinstalls its launchd agent (`service:install`) so the agent runs
  the new name; a client starting the service runs the new name by itself.

## [0.1.3] - 2026-12-19

### Fixed
- `service:install` from a built PHAR wrote an agent that never started: launchd's PATH has no `php`, so the PHAR's
  `#!/usr/bin/env php` failed (exit 127) and launchd restarted it in a loop. The agent now runs a PHP script that
  starts itself with the PHP that installed it in front (`LaunchAgent::program()`).
- The agent gets the PATH of the shell that installed it (unless the tool sets `PATH` in `serviceEnvironment()`), so
  what the service starts finds the user's tools.

## [0.1.2] - 2026-12-16

### Fixed
- `serve` (the command) had the same start-up race as `SocketServer::run()` in 0.1.1: a stop during the start left
  its loop running. It now ends then. `SocketServer::isStopped()` says whether the service was stopped.
- A stopped `SocketServer` removes its signal listeners, which kept a shared event loop running.

## [0.1.1] - 2026-12-16

### Fixed
- A service now stops on SIGHUP too, like SIGTERM and SIGINT: the definition's `stopping()` hook runs and the socket
  is removed.
- A stop signal that came right after the socket was made and before the loop ran left the service running until its
  next timer; the service now ends then. The stop signals are handled before the socket exists.

## [0.1.0] - 2026-12-16

### Added
- The service API standard, version 1 (`docs/standard.md`).
- `ServiceDefinition`, `Handler`, `Call`, `ServiceError`, `Deferred`: the extension points for a tool's service.
- `Service`: hello, the client-kind check, base methods, events with a filter, long-polls, handing a connection over.
- `SocketServer` on ReactPHP: one service per home, a private socket, signals.
- `ServiceClient`: blocking calls, events, start when missing, reconnect with a resume hook.
- `LaunchAgent` and the `serve`, `stop`, `service:install`, `service:uninstall` commands.
- `InProcessClient` and `ManualTimers` for tests.

[Unreleased]: https://github.com/theVosCache/mcp-suite-package-service/compare/0.3.0...HEAD
[0.3.0]: https://github.com/theVosCache/mcp-suite-package-service/releases/tag/0.3.0
[0.2.0]: https://github.com/theVosCache/mcp-suite-package-service/releases/tag/0.2.0
[0.1.3]: https://github.com/theVosCache/mcp-suite-package-service/releases/tag/0.1.3
[0.1.2]: https://github.com/theVosCache/mcp-suite-package-service/releases/tag/0.1.2
[0.1.1]: https://github.com/theVosCache/mcp-suite-package-service/releases/tag/0.1.1
[0.1.0]: https://github.com/theVosCache/mcp-suite-package-service/releases/tag/0.1.0
