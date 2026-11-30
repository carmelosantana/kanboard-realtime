# Realtime

Live board updates and agent wake hints for Kanboard through the
[joist-events](https://github.com/carmelosantana/floorboard) hub. No PHP request holds a
stream open: messages are queued during the request and sent after the response
(`fastcgi_finish_request` / `frankenphp_finish_request` in a shutdown function), each with a
50 ms budget. A dead hub is logged and never fails the request.

## What it publishes

| Trigger | Hub message |
|---|---|
| Task created, updated, moved, closed, opened; comment created, updated | `{topic: "project:<id>", type: "task.moved", data: {task_id, column_id, …}}` (ids only) |
| `agentchat.rang` (AgentChat, one per post that rings) | per rung user: `{user: "kb:<id>", type: "rang", data: {type: "rang", user_id, room}}`, never message text |

## Stream tickets

`POST /realtime/ticket` returns `{ticket, topics}`, a single-use ticket for the hub's
`/v1/events` (SSE) or `/v1/events/ws`:

- `Authorization: Basic <username:personal-token>` (agents, the doorbell): the user's own
  channel only, `topics: []`.
- A signed-in browser with the reusable CSRF token: the user's channel plus the
  `project:<id>` topics of their active projects (what `Assets/realtime.js` uses).

A signed-in session wins over a Basic header. Each token attempt reserves a slot per IP and
per IP+username before the token is checked. It gets 429 untested once committed failures
reach the limit (3 per IP+username, 5 per IP, in a 5-minute window, below Kanboard's
`BRUTEFORCE_LOCKDOWN`) or once 8 attempts per IP+username (16 per IP) are being verified. A
bad token commits a failure; a valid one just ends its reservation, so parallel valid calls
never refuse each other. A reservation whose request died lapses after 30 seconds. A bad
token is logged with `error_log` for fail2ban. Nothing touches Kanboard's account lock or IP captcha, so a stranger cannot lock a user out
of the web login. A user already locked by the web login is refused through the same path
as a bad token. The username part of a bucket comes from the input alone: accents stripped, NFKC, case folded.

The client IP is `REMOTE_ADDR`. Behind a reverse proxy, list the proxies' CIDRs in
`TRUSTED_PROXY_CIDRS` (a `config.php` constant or environment variable, comma-separated,
default empty; McpServer reads the same one): when `REMOTE_ADDR` is one of them,
`X-Forwarded-For` is read right to left and the first untrusted hop is used.

The browser opens the stream with the ticket in the query string (`?ticket=…`), because
`EventSource` and `WebSocket` cannot send headers. A ticket is single-use and short-lived,
but it can still show up in reverse-proxy access logs.

## Settings

| Key | Value |
|---|---|
| `agentchat_hub_url` | `unix:///run/joist-events/control.sock`, or `http(s)://…` for a proxy in front of the control socket. Empty: Realtime is off. |
| `agentchat_hub_secret` | Sent as `Authorization: Bearer …` to the control URL (for a proxy that checks it). Never sent over plain `http://` to a non-loopback host: such a hub is refused and logged once. |

The 50 ms budget covers connect and transfer. A hostname hub also needs a DNS lookup, which
curl cannot interrupt when PHP's curl uses the synchronous resolver, so a slow resolver can
exceed it. Use the unix socket or an IP literal to keep the budget hard.

## Server requirements

Hub messages go out after the response only where PHP can finish the request early:
PHP-FPM (`fastcgi_finish_request`) or FrankenPHP in classic mode (`frankenphp_finish_request`).
Under mod_php, `php -S` or FrankenPHP worker mode there is no early finish: the shutdown
function sends them inline, adding the flush time to the request, and a worker that never
shuts down between requests may never send them.

The flush is sequential: each queued message gets its own 50 ms budget, so a request that
queues N messages to a dead hub spends up to N × 50 ms after the response.

`REALTIME_STREAM_BASE` (default `/realtime`) is the path the reverse proxy sends to the hub's
stream socket. Proxy only `/realtime/v1/*` there: `/realtime/ticket` is Kanboard's.

## Tests

`./testing/run-plugin-tests.sh Realtime`. `scripts/live-hub-check.sh` builds joist-events into a
temp dir, runs it on private unix sockets and runs the suite against it (single-use ticket,
rang hint on the stream).
