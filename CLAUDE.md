# CLAUDE.md

## What this is
`thevoscache/mcp-suite-service`, the service package of the mcp-suite (`../../`, the workspace repository
`theVosCache/mcp-suite-workspace`). Its plan is `../../docs/packages/plan/packages.md` and its build plan
`../../docs/packages/build_plan/packages/phase-2-service.md`. The suite's rules are in `../../docs/code_standards.md`.

## Working rules (from the user)
- Commit and push only when asked. Conventional Commit messages.
- Short, plain answers. Say what was verified and what was not.
- A package never knows a tool: no tool names, paths or methods in `src/`. Everything tool-specific comes from
  `Tool` or an interface the tool binds.

## Commands
- `./vendor/bin/pest` must pass before anything is reported as done (CI runs it on PHP 8.3, 8.4, 8.5 and 8.6).
- `./vendor/bin/pint` formats; CI runs `pint --test`.

## Conventions
- PHP 8.3 to 8.6: `config.platform.php` is 8.3.0; no 8.4-only language features. `declare(strict_types=1)` in every
  file (a test checks it). `final` classes, except `ServiceDefinition` (a tool extends it).
- The core (`Server`, `Client`, `Launchd`) uses no Laravel (a test checks it); only `Commands` and the provider do.
- It needs the common package for one class, `Install\HomebrewCask`; both change together only when that class does, so the
  version range is wide (`>=0.6 <1.0`).
- The standard is `docs/standard.md`; change it together with the code.
- Tests: `tests/Fixtures/DemoService.php` is a tool built only on the extension points; `tests/Fixtures/serve.php`
  runs it on a real socket; `makeServicePhar()` puts it in a real PHAR (`tests/Fixtures/phar-main.php`). Socket paths stay short (`temporaryFolder()` gives `/tmp/mss-*`).
- Releases: move `[Unreleased]` in `CHANGELOG.md` to a version section, commit, tag (`0.2.0`); the release workflow
  publishes it.
