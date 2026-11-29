// Realtime: refresh the open board when anyone (a user, an agent, the API)
// changes it. WebSocket first, SSE fallback; each connection uses a fresh
// single-use ticket and resumes from the last event id.
(() => {
    "use strict";

    const TYPES = [
        "hello", "reset", "revoked",
        "task.created", "task.updated", "task.closed", "task.opened", "task.moved",
        "comment.created", "comment.updated",
    ];
    const stats = { latencies: [], refreshes: [] };
    window.KanboardRealtime = stats;

    function start() {
        const config = document.getElementById("realtime-config");
        const board = document.getElementById("board");
        if (!config || !board?.dataset.projectId) {
            return;
        }
        const topic = `project:${board.dataset.projectId}`;
        let mode = config.dataset.mode === "sse" || typeof WebSocket === "undefined" ? "sse" : "ws";
        let cursor = "";
        let socket = null;
        let attempt = 0;
        let wsFailures = 0;
        let stopped = false;
        let pending = null; // newest event waiting for a board refresh

        async function ticket() {
            const body = new FormData();
            body.set("csrf_token", config.dataset.csrf);
            const response = await fetch(config.dataset.ticketUrl, {
                method: "POST", body, cache: "no-store", credentials: "same-origin",
                headers: { Accept: "application/json" },
            });
            if (!response.ok) {
                throw new Error("ticket");
            }
            return response.json();
        }

        function url(value) {
            const secure = window.location.protocol === "https:";
            const scheme = mode === "ws" ? (secure ? "wss" : "ws") : (secure ? "https" : "http");
            const path = mode === "ws" ? "/v1/events/ws" : "/v1/events";
            const after = cursor ? `&after=${encodeURIComponent(cursor)}` : "";
            return `${scheme}://${window.location.host}${config.dataset.base}${path}` +
                `?topics=${encodeURIComponent(topic)}&ticket=${encodeURIComponent(value)}${after}`;
        }

        function retry(delay) {
            if (stopped) {
                return;
            }
            socket?.close();
            socket = null;
            const backoff = Math.min(30000, 1000 * 2 ** attempt++);
            setTimeout(connect, delay ?? backoff / 2 + Math.random() * backoff / 2);
        }

        async function refresh() {
            const event = pending;
            pending = null;
            const app = window._KB?.get("BoardDragAndDrop");
            if (!app || app.savingInProgress) {
                pending = pending ?? event;
                setTimeout(refresh, 200);
                return;
            }
            // The board's own check URL with timestamp=0 always returns the
            // freshly rendered board, filters included.
            const current = document.getElementById("board") ?? board;
            const check = current.dataset.checkUrl.replace(/([?&]timestamp=)\d+/, "$10");
            const response = await fetch(check, {
                cache: "no-store", credentials: "same-origin",
                headers: { "X-Requested-With": "XMLHttpRequest" },
            });
            if (!response.ok) {
                return;
            }
            app.refresh(await response.text());
            stats.refreshes.push({ type: event.type, task: event.data?.task_id, ms: Date.now() - event.ts });
            const card = document.querySelector(`.task-board[data-task-id="${Number(event.data?.task_id)}"]`);
            if (card) {
                card.style.transition = "box-shadow .3s";
                card.style.boxShadow = "0 0 0 3px #f0ad4e";
                setTimeout(() => { card.style.boxShadow = ""; }, 1500);
            }
        }

        function deliver(event) {
            attempt = 0;
            if (event.id) {
                cursor = event.id;
            }
            if (event.ts) {
                stats.latencies.push(Date.now() - event.ts);
            }
            if (mode === "ws" && event.id && socket?.send) {
                socket.send(JSON.stringify({ op: "ack", id: event.id }));
            }
            if (event.type === "revoked") {
                stop();
                return;
            }
            if (event.type === "reset" || event.topic === topic) {
                // Bursts (a move fires several events) share one refresh.
                const first = pending === null;
                pending = event;
                if (first) {
                    setTimeout(refresh, 50);
                }
            }
        }

        async function connect() {
            if (stopped || socket) {
                return;
            }
            let granted;
            try {
                granted = await ticket();
            } catch {
                retry();
                return;
            }
            if (!granted.topics?.includes(topic)) {
                stop();
                return;
            }
            if (mode === "ws") {
                const ws = new WebSocket(url(granted.ticket));
                let opened = false;
                socket = ws;
                ws.onopen = () => { opened = true; wsFailures = 0; };
                ws.onmessage = message => {
                    const frame = JSON.parse(message.data);
                    if (frame.op === "event") {
                        deliver(frame);
                    }
                };
                ws.onclose = closed => {
                    if (socket !== ws) {
                        return;
                    }
                    if (closed.code === 1008) {
                        stop();
                        return;
                    }
                    // A proxy that refuses upgrades fails before open: after
                    // two of those, use SSE for the rest of the page's life.
                    if (!opened && ++wsFailures >= 2) {
                        mode = "sse";
                    }
                    retry(closed.code === 4001 ? 0 : undefined);
                };
                return;
            }
            const es = new EventSource(url(granted.ticket));
            socket = es;
            for (const type of TYPES) {
                es.addEventListener(type, message => deliver(JSON.parse(message.data)));
            }
            es.addEventListener("error", () => {
                if (socket === es) {
                    retry();
                }
            });
        }

        function stop() {
            stopped = true;
            socket?.close();
            socket = null;
        }

        const wake = () => {
            if (!stopped && !socket && !document.hidden) {
                attempt = 0;
                connect();
            }
        };
        document.addEventListener("visibilitychange", wake);
        window.addEventListener("online", wake);
        window.addEventListener("pagehide", stop);
        connect();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", start);
    } else {
        start();
    }
})();
