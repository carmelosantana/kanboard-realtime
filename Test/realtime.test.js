const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

const source = fs.readFileSync(`${__dirname}/../Assets/realtime.js`, "utf8");
const settle = () => new Promise(resolve => setImmediate(resolve));

function page({ websocket = true } = {}) {
    const world = { tickets: 0, sockets: [], fetches: [], refreshed: [], timers: [], ready: null };
    let board = {
        dataset: { projectId: "3", checkUrl: "/?controller=BoardAjaxController&action=check&project_id=3&timestamp=1700000000&csrf_token=c" },
    };
    const config = { dataset: { ticketUrl: "/ticket", csrf: "csrf-1", base: "/realtime", mode: "ws" } };
    class FakeWebSocket {
        constructor(url) { this.url = url; this.sent = []; world.sockets.push(this); }
        send(data) { this.sent.push(JSON.parse(data)); }
        close() { this.closed = true; }
        open() { this.onopen?.({}); }
        emit(frame) { this.onmessage({ data: JSON.stringify(frame) }); }
        fail(code = 1006) { this.onclose({ code }); }
    }
    class FakeEventSource {
        constructor(url) { this.url = url; this.handlers = {}; world.sockets.push(this); }
        addEventListener(type, fn) { (this.handlers[type] ||= []).push(fn); }
        close() { this.closed = true; }
        emit(frame) { for (const fn of this.handlers[frame.type] || []) fn({ data: JSON.stringify(frame) }); }
        fail() { for (const fn of this.handlers.error || []) fn({}); }
    }
    const context = {
        document: {
            getElementById: id => ({ "realtime-config": config, board }[id] ?? null),
            querySelector: () => null,
            addEventListener: (type, fn) => { if (type === "DOMContentLoaded") world.ready = fn; },
            readyState: "loading",
            hidden: false,
        },
        window: {
            location: { protocol: "https:", host: "kb.test" },
            addEventListener() {},
            _KB: { get: name => {
                assert.equal(name, "BoardDragAndDrop");
                return { savingInProgress: false, refresh: html => world.refreshed.push(html) };
            } },
        },
        EventSource: FakeEventSource,
        FormData: Map,
        Math, JSON, Date, encodeURIComponent, URL, URLSearchParams,
        fetch: async (url, options = {}) => {
            if (url === "/ticket") {
                assert.equal(options.method, "POST");
                assert.equal(options.body.get("csrf_token"), "csrf-1");
                world.tickets++;
                return { ok: true, json: async () => ({ ticket: `T${world.tickets}`, topics: ["project:3", "project:4"] }) };
            }
            world.fetches.push({ url, headers: options.headers });
            return { ok: true, text: async () => "<div id=board-container>new</div>" };
        },
        setTimeout: (fn, ms) => { world.timers.push({ fn, ms }); return world.timers.length; },
        clearTimeout() {},
    };
    if (websocket) {
        context.WebSocket = FakeWebSocket;
    }
    vm.runInNewContext(source, context);
    world.ready();
    world.flush = async () => {
        while (world.timers.length) {
            world.timers.shift().fn();
            await settle();
        }
    };
    return world;
}

async function websocketFirstRefreshesTheBoard() {
    const world = page();
    await settle();
    const ws = world.sockets[0];
    assert.equal(ws.url, "wss://kb.test/realtime/v1/events/ws?topics=project%3A3&ticket=T1");
    ws.open();
    ws.emit({ op: "event", id: "e-1", type: "hello", ts: Date.now() });
    ws.emit({ op: "event", id: "e-2", type: "task.moved", topic: "project:4", ts: Date.now(), data: { task_id: 1 } });
    await world.flush();
    assert.equal(world.fetches.length, 0, "other projects are ignored");

    ws.emit({ op: "ack", ref: "x" }); // non-event frames are ignored
    ws.emit({ op: "event", id: "e-3", type: "task.moved", topic: "project:3", ts: Date.now(), data: { task_id: 9 } });
    ws.emit({ op: "event", id: "e-4", type: "task.updated", topic: "project:3", ts: Date.now(), data: { task_id: 9 } });
    await world.flush();
    // Mutation: refresh with the page's old timestamp (304) or once per event.
    assert.equal(world.fetches.length, 1, "events in a burst share one refresh");
    assert.match(world.fetches[0].url, /timestamp=0/);
    assert.equal(world.fetches[0].headers["X-Requested-With"], "XMLHttpRequest");
    assert.deepEqual(world.refreshed, ["<div id=board-container>new</div>"]);
    assert.deepEqual(ws.sent.at(-1), { op: "ack", id: "e-4" });

    ws.fail();
    await world.flush();
    assert.equal(world.sockets[1].url, "wss://kb.test/realtime/v1/events/ws?topics=project%3A3&ticket=T2&after=e-4");
}

async function fallsBackToSSE() {
    const world = page();
    await settle();
    world.sockets[0].fail(); // never opened
    await world.flush();
    world.sockets[1].fail();
    await world.flush();
    const sse = world.sockets[2];
    assert.equal(sse.url, "https://kb.test/realtime/v1/events?topics=project%3A3&ticket=T3");
    sse.emit({ id: "e-1", type: "task.created", topic: "project:3", ts: Date.now(), data: { task_id: 2 } });
    await world.flush();
    assert.equal(world.refreshed.length, 1);
}

async function noWebSocketMeansSSE() {
    const world = page({ websocket: false });
    await settle();
    assert.match(world.sockets[0].url, /^https:\/\/kb\.test\/realtime\/v1\/events\?/);
}

async function revokedStops() {
    const world = page();
    await settle();
    world.sockets[0].open();
    world.sockets[0].fail(1008);
    await world.flush();
    assert.equal(world.sockets.length, 1);
}

(async () => {
    await websocketFirstRefreshesTheBoard();
    await fallsBackToSSE();
    await noWebSocketMeansSSE();
    await revokedStops();
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
