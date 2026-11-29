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

## Settings

| Key | Value |
|---|---|
| `agentchat_hub_url` | `unix:///run/joist-events/control.sock`, or `http(s)://…` for a proxy in front of the control socket. Empty: Realtime is off. |
| `agentchat_hub_secret` | Sent as `Authorization: Bearer …` to the control URL (for a proxy that checks it). |

`REALTIME_STREAM_BASE` (default `/realtime`) is the path the reverse proxy sends to the hub's
stream socket. Proxy only `/realtime/v1/*` there: `/realtime/ticket` is Kanboard's.

## Tests

`./testing/run-plugin-tests.sh Realtime`. `scripts/live-hub-check.sh` builds joist-events into a
temp dir, runs it on private unix sockets and runs the suite against it (single-use ticket,
rang hint on the stream).
