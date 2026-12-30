# The service API standard, version 1

Every mcp-suite tool's service speaks this standard; the tool adds its own client kinds, methods, error codes and
events on top. Built in this package (`Server\Service`, `Server\SocketServer`, `Client\ServiceClient`).

## Transport
- A Unix socket in the tool's home, only for this user (made under umask 0077), path under about 100 bytes.
- One JSON object per line, UTF-8, both ways.
- One service per home: a lock file next to the socket. A client that finds no socket may start the service
  (detached); when several do at once, the lock lets one run and the others connect to it.

## Hello first
```json
{"id": 1, "method": "hello", "params": {"api": 1, "client": "cli", "name": "mcp-suite status"}}
{"id": 1, "result": {"api": 1, "version": "0.4.0+2026.12.16.3", "service": {"pid": 4242, "started_at": "2026-12-16T09:00:00Z"}}}
```
- `api` must be the tool's API version; `client` one of the tool's client kinds; `name` is for logs, never trusted.
- A hello with another `api` is refused (`invalid`), with the service's own version in the error's `api`.
- One hello per connection. Every other method before it is refused (`invalid`).

## Requests, answers, errors, events
```json
{"id": 2, "method": "note.add", "params": {"text": "hi"}}
{"id": 2, "result": {"notes": ["hi"]}}
{"id": 3, "error": {"code": "refused", "message": "A 'reader' client may not call note.add."}}
{"event": "note.added", "data": {"text": "hi"}}
```
- `id` ties an answer to its request; an answer may come later (a long-poll). Events have no `id` and go only to
  clients that subscribed.
- Error codes: `invalid` (a bad request), `not_found` (no such method or thing), `refused` (not for this client kind,
  or not allowed), `internal` (the service failed; the message says no more), plus the tool's own. An error may
  carry extra fields next to `code` and `message`.
- Messages are plain sentences for the user or the AI. Never a secret.

## Base methods
| Method | Who | Params | Answer |
|---|---|---|---|
| `hello` | every kind, once | `api`, `client`, `name` | `api`, `version`, `service` |
| `status` | every kind | | `version`, `pid`, `started_at`, `clients`, and the tool's fields |
| `subscribe` | every kind | `events`: names, or `*` (default) | `events` |
| `unsubscribe` | every kind | | `events: []` |
| `service.stop` | kinds the tool allows | | `stopping: true`; the service stops right after |

A tool may replace `status`, `subscribe`, `unsubscribe` or `service.stop` with its own handler; never `hello`.

## Codes
A tool may ask for a code for some methods (`Server\Codes\SessionCodes`). One client shows it, the user passes it on, and
the client that uses it is allowed more until the code ends. The names of the methods are the tool's own.
- Error codes: `code_needed`, `code_ended` (with `reason`; said once), `code_invalid`, `code_limited` (with
  `retry_after_seconds`).
- Events, only to the client that shows the code, once it subscribed. They never hold the code.

  | Event | Data |
  |---|---|
  | `code.used` | `session`, `client` |
  | `code.left` | `session`, `client`, `reason`: `closed`, `switched`, or why the code ended |
  | `code.ended` | `code_id`, `reason` |
  | `code.limited` | `retry_after_seconds` |
- A code ends with the client that shows it: the tool calls `forget()` from `disconnected()`. A code for one target gives
  nothing for another: the tool names the target in `require()`.
- An answer that comes later checks the code again before it is sent.

## Handing a connection over
A handler may ask, during a request, for the connection's socket after the answer: the service writes the answer,
stops reading the connection and gives the open socket to the handler (to pass it to another process). Not for a
connection that subscribed to events.

## Versions
The tool's API version is in `hello`. A change that breaks clients is a new version; a tool may keep serving the old
one for a while (its definition decides).
