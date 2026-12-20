const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'front.js'), 'utf8');

class FakeElement {
    constructor(tagName) {
        this.tagName = tagName;
        this.className = '';
        this.children = [];
        this._text = '';
    }

    append(...nodes) {
        nodes.forEach(node => {
            node.parentNode = this;
            this.children.push(node);
        });
    }

    replaceChildren(...nodes) {
        this.children.forEach(child => { child.parentNode = null; });
        this._text = '';
        this.children = [];
        this.append(...nodes);
    }

    addEventListener(name, handler) { this['on' + name] = handler; }
    removeEventListener(name, handler) { if (this['on' + name] === handler) delete this['on' + name]; }

    setAttribute(name, value) {
        this[name] = value;
    }

    remove() {
        if (!this.parentNode) return;
        this.parentNode.children = this.parentNode.children.filter(child => child !== this);
        this.parentNode = null;
    }

    set textContent(value) {
        this._text = String(value ?? '');
        this.children = [];
    }

    get textContent() {
        return this._text + this.children.map(child => child.textContent || '').join('');
    }
}

function response(data) {
    return {
        ok: true,
        json: async () => data,
    };
}

function createHarness(fetchImpl, type = 'next', art = false, extraWidgets = [], initialLimit = 10) {
    const sockets = [];
    const timers = [];
    let nextTimerId = 0;
    const definitions = [{ id: 'azns-test', type, art, shortcode: 'test_station', limit: initialLimit }, ...extraWidgets];
    const states = definitions.map((definition, index) => {
        const id = definition.id || 'azns-test-' + (index + 1);
        const shortcode = definition.shortcode || 'test_station';
        const target = new FakeElement('div');
        const status = new FakeElement('small');
        const controls = Object.fromEntries(['.azns-like-button', '.azns-heart', '.azns-chart-list', '.azns-chart-period'].map(k => [k, new FakeElement('div')]));
        const widget = {
            id,
            dataset: { type: definition.type || 'next', limit: String(definition.limit || 10) },
            querySelector(selector) {
                if (selector === '.azns-next' || selector === '.azns-indicator' || selector === '.azns-current' || selector === '.azns-history' || selector === '.azns-upcoming') return target;
                if (selector === '.azns-status') return status;
                if (controls[selector]) return controls[selector];
                return null;
            },
        };
        return { id, shortcode, target, status, widget, controls, art: definition.art ?? false, definition };
    });

    const document = {
        readyState: 'complete',
        createElement: tagName => new FakeElement(tagName),
        querySelectorAll: () => states.map(state => state.widget),
    };
    const configurations = {};
    states.forEach(state => {
        const definition = state.definition;
        configurations[state.id] = {
            server: definition.server || 'https://radio.example.test/radio-proxy',
            shortcode: state.shortcode,
            rest: definition.rest || '/wp-json/azns/v1/station/' + state.shortcode + '/',
            art: state.art,
            liveLabel: definition.liveLabel,
            upcomingLabel: definition.upcomingLabel,
            likes: definition.likes || { session: '/wp-json/azns/v1/likes/session', state: '/wp-json/azns/v1/likes/state', vote: '/wp-json/azns/v1/likes/vote', charts: '/wp-json/azns/v1/likes/charts' },
            showVotes: true, period: '7d',
            autodjLabel: definition.autodjLabel,
        };
    });
    const windowListeners = {};
    const window = {
        AZNS: configurations,
        location: { href: 'https://wp.example.test/' },
        addEventListener(name, callback) {
            windowListeners[name] = callback;
        },
    };

    class FakeWebSocket {
        constructor(url) {
            this.url = url;
            this.sent = [];
            this.closed = false;
            sockets.push(this);
        }

        send(value) {
            this.sent.push(value);
        }

        close() {
            this.closed = true;
        }
    }

    const sandbox = {
        window,
        document,
        URL,
        AbortSignal,
        WebSocket: FakeWebSocket,
        fetch: fetchImpl,
        setTimeout: (callback, delay) => {
            const timer = { id: ++nextTimerId, callback, delay, cleared: false };
            timers.push(timer);
            return timer.id;
        },
        clearTimeout: id => {
            const timer = timers.find(item => item.id === id);
            if (timer) timer.cleared = true;
        },
        setInterval: () => 99, clearInterval: () => {},
        console,
    };

    vm.runInNewContext(source, sandbox, { filename: 'front.js' });
    return {
        target: states[0].target,
        status: states[0].status,
        widget: states[0].widget,
        sockets,
        timers,
        states,
        windowListeners,
    };
}

function nextData(title, artist = 'Test Artist') {
    return {
        playing_next: {
            song: {
                artist,
                title,
                text: `${artist} - ${title}`,
                art: 'https://radio.example.test/art.jpg',
            },
        },
    };
}

async function flushPromises() {
    await new Promise(resolve => setImmediate(resolve));
    await Promise.resolve();
}

test('renders Playing Next from the initial Now Playing JSON snapshot', async () => {
    const harness = createHarness(async () => response(nextData('From JSON')));
    await flushPromises();

    assert.match(harness.target.textContent, /Test Artist - From JSON/);
    assert.equal(harness.sockets.length, 1);
    assert.equal(
        harness.sockets[0].url,
        'wss://radio.example.test/radio-proxy/api/live/nowplaying/websocket'
    );
});

test('updates Playing Next from an AzuraCast WebSocket publication', () => {
    const harness = createHarness(() => new Promise(() => {}));
    const socket = harness.sockets[0];

    socket.onopen();
    const subscription = JSON.parse(socket.sent[0]);
    assert.deepEqual(
        JSON.parse(JSON.stringify(subscription)),
        { subs: { 'station:test_station': { recover: true } } }
    );

    socket.onmessage({
        data: JSON.stringify({ pub: { data: { np: nextData('From WebSocket') } } }),
    });

    assert.match(harness.target.textContent, /Test Artist - From WebSocket/);
});

test('shows an explicit empty-queue state when playing_next is null', async () => {
    const harness = createHarness(async () => response({ playing_next: null }));
    await flushPromises();

    assert.match(harness.target.textContent, /No upcoming track is currently queued/);
});

test('does not let a delayed REST snapshot overwrite a newer WebSocket publication', async () => {
    let resolveFetch;
    const pendingFetch = new Promise(resolve => {
        resolveFetch = resolve;
    });
    const harness = createHarness(() => pendingFetch);

    harness.sockets[0].onmessage({
        data: JSON.stringify({ pub: { data: { np: nextData('Fresh WebSocket') } } }),
    });
    assert.match(harness.target.textContent, /Fresh WebSocket/);

    resolveFetch(response(nextData('Stale REST')));
    await flushPromises();

    assert.match(harness.target.textContent, /Fresh WebSocket/);
    assert.doesNotMatch(harness.target.textContent, /Stale REST/);
});

test('renders current listener count from the AzuraCast Now Playing payload', async () => {
    const harness = createHarness(async () => response({
        listeners: { current: 9, total: 12 },
    }), 'listeners');
    await flushPromises();

    assert.match(harness.target.textContent, /9 listening/);
    assert.doesNotMatch(harness.target.textContent, /12 listening/);
});

test('renders Live DJ and AutoDJ from the authoritative live flag', async () => {
    const live = createHarness(async () => response({
        live: { is_live: true, streamer_name: 'Test DJ' },
    }), 'broadcast');
    await flushPromises();
    assert.match(live.target.textContent, /Live DJ — Test DJ/);

    const autodj = createHarness(async () => response({
        live: { is_live: false, streamer_name: '' },
    }), 'broadcast');
    await flushPromises();
    assert.match(autodj.target.textContent, /AutoDJ/);
});

test('provides an accessible artwork fallback for missing, invalid and failed images', async () => {
    const missing = createHarness(async () => response({
        playing_next: { song: { artist: 'Test Artist', title: 'Missing Art' } },
    }), 'next', true);
    await flushPromises();
    assert.match(missing.target.textContent, /No artwork/);
    assert.equal(missing.target.children.some(child => child.tagName === 'img'), false);

    const invalid = createHarness(async () => response({
        playing_next: { song: { artist: 'Test Artist', title: 'Invalid Art', art: 'data:image/png;base64,abcd' } },
    }), 'next', true);
    await flushPromises();
    assert.match(invalid.target.textContent, /No artwork/);
    assert.equal(invalid.target.children.some(child => child.tagName === 'img'), false);

    const failed = createHarness(async () => response(nextData('Image Fails')), 'next', true);
    await flushPromises();
    const image = failed.target.children.find(child => child.tagName === 'img');
    const fallback = failed.target.children.find(child => child.className === 'azns-art-placeholder');
    assert.ok(image, 'A valid artwork URL should create an image element.');
    assert.ok(fallback, 'The fallback should remain visible while the image loads.');
    assert.equal(fallback.role, 'img');
    assert.equal(fallback['aria-label'], 'Album artwork unavailable');
    image.onerror();
    assert.equal(failed.target.children.includes(image), false);
    assert.equal(failed.target.children.includes(fallback), true);
});

test('removes the artwork fallback after a successful image load', async () => {
    const harness = createHarness(async () => response(nextData('Image Loads')), 'next', true);
    await flushPromises();
    const image = harness.target.children.find(child => child.tagName === 'img');
    const fallback = harness.target.children.find(child => child.className === 'azns-art-placeholder');
    assert.ok(image);
    assert.ok(fallback);
    image.onload();
    assert.equal(harness.target.children.includes(fallback), false);
    assert.equal(harness.target.children.includes(image), true);
});

test('refreshes the Now Playing snapshot and reconnects after the WebSocket closes', async () => {
    let fetchCount = 0;
    const harness = createHarness(async () => {
        fetchCount += 1;
        return response(nextData(`Snapshot ${fetchCount}`));
    });
    await flushPromises();

    assert.equal(fetchCount, 1);
    assert.equal(harness.sockets.length, 1);

    harness.sockets[0].onclose();
    const retryTimer = harness.timers.find(timer => !timer.cleared);
    assert.ok(retryTimer, 'A reconnect timer should be scheduled after the socket closes.');
    assert.equal(retryTimer.delay, 1000);

    retryTimer.callback();
    await flushPromises();

    assert.equal(fetchCount, 2, 'The REST snapshot should refresh during reconnection.');
    assert.equal(harness.sockets.length, 2, 'A new WebSocket connection should be created.');
    assert.match(harness.target.textContent, /Snapshot 2/);

    harness.sockets[1].onopen();
    assert.equal(harness.status.hidden, true, 'A recovered WebSocket should clear the stale reconnect warning.');
});

test('shows an unavailable status when the AzuraCast API cannot be reached', async () => {
    const harness = createHarness(async () => ({
        ok: false,
        status: 503,
        json: async () => ({ error: 'Service unavailable' }),
    }));
    await flushPromises();

    assert.equal(harness.status.textContent, 'Unable to load nowplaying');
    assert.equal(harness.status.hidden, false);
});


test('shares one REST snapshot and one WebSocket across components for the same station', async () => {
    let fetchCount = 0;
    const harness = createHarness(async () => {
        fetchCount += 1;
        return response({
            playing_next: { song: { artist: 'Shared Artist', title: 'Shared Snapshot' } },
            listeners: { current: 14 },
            live: { is_live: true, streamer_name: 'Shared DJ' },
            now_playing: { song: { artist: 'Current Artist', title: 'Current Track' } },
        });
    }, 'next', false, [
        { type: 'listeners' },
        { type: 'broadcast' },
        { type: 'now-playing' },
    ]);
    await flushPromises();

    assert.equal(fetchCount, 1, 'Widgets for one station should share a single initial REST request.');
    assert.equal(harness.sockets.length, 1, 'Widgets for one station should share a single WebSocket.');
    assert.match(harness.states[0].target.textContent, /Shared Artist — Shared Snapshot/);
    assert.match(harness.states[1].target.textContent, /14 listening/);
    assert.match(harness.states[2].target.textContent, /Live DJ — Shared DJ/);
    assert.match(harness.states[3].target.textContent, /Current Artist — Current Track/);

    harness.sockets[0].onmessage({
        data: JSON.stringify({
            pub: {
                data: {
                    np: {
                        playing_next: { song: { artist: 'Live Artist', title: 'Live Update' } },
                        listeners: { current: 21 },
                        live: { is_live: false },
                        now_playing: { song: { artist: 'Current Artist', title: 'Live Track' } },
                    },
                },
            },
        }),
    });

    assert.match(harness.states[0].target.textContent, /Live Artist — Live Update/);
    assert.match(harness.states[1].target.textContent, /21 listening/);
    assert.match(harness.states[2].target.textContent, /AutoDJ/);
    assert.match(harness.states[3].target.textContent, /Current Artist — Live Track/);
});

test('keeps separate live connections for different configured stations', async () => {
    let fetchCount = 0;
    const harness = createHarness(async () => {
        fetchCount += 1;
        return response(nextData('Station snapshot ' + fetchCount));
    }, 'next', false, [
        { type: 'listeners', shortcode: 'other_station' },
    ]);
    await flushPromises();

    assert.equal(fetchCount, 2);
    assert.equal(harness.sockets.length, 2);
    harness.sockets[0].onopen();
    harness.sockets[1].onopen();
    assert.deepEqual(
        JSON.parse(harness.sockets[0].sent[0]).subs,
        { 'station:test_station': { recover: true } }
    );
    assert.deepEqual(
        JSON.parse(harness.sockets[1].sent[0]).subs,
        { 'station:other_station': { recover: true } }
    );
});

test('keeps a shared WebSocket alive until the final component unsubscribes', async () => {
    const harness = createHarness(async () => response(nextData('Shared cleanup')), 'next', false, [
        { type: 'listeners' },
    ]);
    await flushPromises();

    assert.equal(harness.sockets.length, 1);
    harness.states[0].widget._aznsClose();
    assert.equal(harness.sockets[0].closed, false, 'One remaining component must keep the shared connection alive.');
    harness.states[1].widget._aznsClose();
    assert.equal(harness.sockets[0].closed, true, 'The connection should close after its last component unsubscribes.');
});


test('renders only the configured number of recent history entries', async () => {
    const harness = createHarness(async () => response({
        song_history: [
            { song: { artist: 'Artist One', title: 'First Track' } },
            { song: { artist: 'Artist Two', title: 'Second Track' } },
            { song: { artist: 'Artist Three', title: 'Third Track' } },
        ],
    }), 'history', false, [], 2);
    await flushPromises();

    assert.match(harness.target.textContent, /Artist One — First Track/);
    assert.match(harness.target.textContent, /Artist Two — Second Track/);
    assert.doesNotMatch(harness.target.textContent, /Artist Three — Third Track/);
});


test('renders the next scheduled show from AzuraCast schedule data, not the current item', async () => {
    const requests = [];
    const startTimestamp = 1794330000;
    const harness = createHarness(async url => {
        requests.push(url);
        return response([
            {
                type: 'streamer',
                title: 'Current DJ',
                name: 'Current DJ',
                is_now: true,
                start: '2026-11-10T15:00:00+01:00',
                start_timestamp: 1794319200,
            },
            {
                type: 'streamer',
                title: 'Next DJ',
                name: 'Next DJ',
                description: 'Upcoming live set',
                is_now: false,
                start: '2026-11-10T18:00:00+01:00',
                start_timestamp: startTimestamp,
            },
        ]);
    }, 'upcoming');
    await flushPromises();

    assert.deepEqual(requests, ['https://radio.example.test/radio-proxy/api/station/test_station/schedule']);
    assert.match(harness.target.textContent, /Upcoming Show/);
    assert.match(harness.target.textContent, /Next DJ/);
    assert.match(harness.target.textContent, /Upcoming live set/);
    assert.doesNotMatch(harness.target.textContent, /Current DJ/);
    const time = harness.target.children[0].children.find(child => child.tagName === 'time');
    assert.ok(time, 'The schedule entry start time should be displayed.');
    assert.equal(time.dateTime, '2026-11-10T18:00:00+01:00');
    assert.equal(harness.sockets.length, 0, 'Upcoming Show uses the schedule endpoint, not the Now Playing WebSocket.');
});

test('shows the current scheduled entry when AzuraCast has no future entry', async () => {
    const harness = createHarness(async () => response([
        {
            type: 'streamer',
            title: 'Live Now',
            is_now: true,
            start: '2026-11-10T15:00:00+01:00',
            start_timestamp: 1794328800,
        },
    ]), 'upcoming');
    await flushPromises();

    assert.match(harness.target.textContent, /On air now/);
    assert.match(harness.target.textContent, /Live Now/);
});

test('shows an explicit empty state when AzuraCast has no schedule entries', async () => {
    const harness = createHarness(async () => response([]), 'upcoming');
    await flushPromises();

    assert.match(harness.target.textContent, /No upcoming show is scheduled/);
});

test('clears the loading status and reloads Upcoming Show after BFCache restoration', async () => {
    let fetchCount = 0;
    const harness = createHarness(async () => {
        fetchCount += 1;
        return response([{
            type: 'streamer',
            title: 'Restored DJ',
            name: 'Restored DJ',
            is_now: false,
            start: '2026-11-10T18:00:00+01:00',
            start_timestamp: 1794330000,
        }]);
    }, 'upcoming');
    await flushPromises();

    assert.equal(fetchCount, 1);
    assert.equal(harness.status.hidden, true, 'A successful schedule response should clear the loading status.');
    assert.match(harness.target.textContent, /Restored DJ/);

    harness.windowListeners.pagehide();
    assert.equal(harness.widget._aznsClose, null, 'Page hide should release the static widget lifecycle.');

    harness.windowListeners.pageshow({ persisted: true });
    await flushPromises();

    assert.equal(fetchCount, 2, 'A BFCache restore should load a fresh schedule response.');
    assert.equal(harness.status.hidden, true);
    assert.match(harness.target.textContent, /Restored DJ/);
});

test('refreshes the REST snapshot when an open socket stops providing valid updates', async () => {
    let requests = 0;
    const harness = createHarness(async () => response(nextData('Snapshot ' + ++requests)));
    const socket = harness.sockets[0];
    socket.onopen();
    const watchdog = harness.timers.find(timer => timer.delay === 90000 && !timer.cleared);
    socket.onmessage({ data: JSON.stringify({ pub: { data: { np: { unexpected: true } } } }) });
    assert.equal(watchdog.cleared, false);

    watchdog.callback();
    assert.equal(socket.closed, true);
    harness.timers.find(timer => timer.delay === 1000 && !timer.cleared).callback();
    await flushPromises();
    assert.equal(requests, 2);
    assert.match(harness.target.textContent, /Snapshot 2/);
});

test('skips malformed history rows without preventing other widgets from updating', async () => {
    const harness = createHarness(async () => response({
        ...nextData('Queued track'),
        song_history: [null, { song: { title: 'Previous track' } }],
    }), 'history', false, [{ type: 'next' }]);
    await flushPromises();
    assert.match(harness.target.textContent, /Previous track/);
    assert.match(harness.states[1].target.textContent, /Queued track/);
});

test('shares schedule refreshes and stops scheduling after the final widget closes', async () => {
    let requests = 0;
    const harness = createHarness(async () => response([
        { title: 'Show ' + ++requests, is_now: false },
    ]), 'upcoming', false, [{ type: 'upcoming' }]);
    await flushPromises();
    assert.equal(requests, 1);

    harness.timers[0].callback();
    await flushPromises();
    assert.equal(requests, 2);
    for (const state of harness.states) assert.match(state.target.textContent, /Show 2/);

    harness.windowListeners.pagehide();
    assert.equal(harness.timers[1].cleared, true);
});

test('loads Now Playing snapshots directly without sending credentials or calling WordPress', async () => {
    const requests = [];
    const harness = createHarness(async (url, options) => {
        requests.push([url, options.credentials]);
        return response(nextData('Direct track'));
    });
    await flushPromises();
    assert.deepEqual(requests, [['https://radio.example.test/radio-proxy/api/nowplaying/test_station', 'omit']]);
    assert.match(harness.target.textContent, /Direct track/);
});

test('falls back to WordPress if the direct schedule request is blocked', async () => {
    const requests = [];
    const harness = createHarness(async (url, options) => {
        requests.push([url, options.credentials]);
        if (options.credentials === 'omit') throw new TypeError('CORS blocked the request');
        return response([{ title: 'Proxy show', is_now: false }]);
    }, 'upcoming');
    await flushPromises();
    assert.deepEqual(requests, [
        ['https://radio.example.test/radio-proxy/api/station/test_station/schedule', 'omit'],
        ['/wp-json/azns/v1/station/test_station/schedule', 'same-origin'],
    ]);
    assert.match(harness.target.textContent, /Proxy show/);
});

test('bounds direct and proxy fetches and handles malformed track metadata', async () => {
    const signals = [];
    const harness = createHarness(async (url, options) => {
        signals.push(options.signal);
        if (options.credentials === 'omit') throw new Error('Direct route failed');
        return response({ playing_next: { song: { artist: 42, title: 'Valid title', text: {} } } });
    });
    await flushPromises();
    assert.equal(signals.length, 2);
    assert.ok(signals.every(signal => signal instanceof AbortSignal));
    assert.match(harness.target.textContent, /Valid title/);
});

test('falls back to WordPress if the direct Now Playing payload is invalid', async () => {
    const requests = [];
    const harness = createHarness(async url => {
        requests.push(url);
        return response(requests.length === 1 ? {} : nextData('Proxy track'));
    });
    await flushPromises();
    assert.deepEqual(requests, [
        'https://radio.example.test/radio-proxy/api/nowplaying/test_station',
        '/wp-json/azns/v1/station/test_station/nowplaying',
    ]);
    assert.match(harness.target.textContent, /Proxy track/);
});

test('uses station-specific broadcast labels while keeping unavailable data separate', async () => {
    const harness = createHarness(async () => response({ live: { is_live: false } }), 'broadcast', false, [
        { type: 'broadcast', shortcode: 'custom', autodjLabel: 'Studio Mix', liveLabel: 'In the studio' },
    ]);
    await flushPromises();
    const custom = harness.states[1].target;
    assert.match(harness.target.textContent, /AutoDJ/);
    assert.match(custom.textContent, /Studio Mix/);
    const publish = live => harness.sockets[1].onmessage({
        data: JSON.stringify({ pub: { data: { np: { live } } } }),
    });
    publish({ is_live: true, streamer_name: 'Test DJ' });
    assert.match(custom.textContent, /In the studio — Test DJ/);
    publish({});
    assert.match(custom.textContent, /Broadcast mode unavailable/);
});

test('labels future playlists Upcoming Show and supports station-specific text', async () => {
    const harness = createHarness(async () => response([{ type: 'playlist', title: 'Radio set', is_now: false }]), 'upcoming', false, [
        { type: 'upcoming', shortcode: 'second', upcomingLabel: 'Next on air' },
    ]);
    await flushPromises();
    assert.match(harness.target.textContent, /Upcoming Show/);
    assert.match(harness.states[1].target.textContent, /Next on air/);
});


test('likes are shared across players and one live feed, reset on a new song', async () => {
    let liked = false;
    let current = 'track_a';
    let sessions = 0;
    let writes = 0;
    const np = () => ({ now_playing: { song: { id: current, title: current } } });
    const h = createHarness(async (url, options) => {
        if (url.includes('/likes/session')) { sessions++; return response({ token: 'server-token' }); }
        if (url.includes('/likes/state')) return response({ liked, votes: liked ? 1 : 0 });
        if (url.includes('/likes/vote')) {
            writes++;
            assert.equal(options.headers['X-AZNS-Vote-Token'], 'server-token');
            const body = JSON.parse(options.body);
            assert.equal(body.song, 'track_a');
            assert.equal(body.track.id, 'track_a');
            assert.equal(body.track.title, 'track_a');
            liked = body.liked;
            return response({ liked, votes: liked ? 1 : 0 });
        }
        return response(np());
    }, 'likes', false, [{type: 'likes'}]);
    await flushPromises();
    assert.equal(h.sockets.length, 1);
    assert.equal(sessions, 1);
    const buttons = h.states.map(s => s.controls['.azns-like-button']);
    assert.equal(buttons[0].disabled, false);
    await buttons[0].onclick();
    await flushPromises();
    assert.equal(writes, 1);
    assert.deepEqual(buttons.map(b => b['aria-pressed']), ['true', 'true']);
    await buttons[1].onclick();
    await flushPromises();
    assert.deepEqual(buttons.map(b => b['aria-pressed']), ['false', 'false']);
    current = 'track_b';
    h.sockets[0].onmessage({data: JSON.stringify({pub:{data:{np:np()}}})});
    await flushPromises();
    assert.match(buttons[0]['aria-label'], /track_b/);
    assert.equal(h.states[0].controls['.azns-heart'].textContent, '♡');
    h.windowListeners.pagehide();
    assert.equal(h.sockets[0].closed, true);
});

test('charts accept period and limit, render votes and update on filter selection', async () => {
    const requests = [];
    const h = createHarness(async url => {
        requests.push(new URL(url));
        return response([{title:'Track', artist:'Artist', station:'test_station', votes:7}]);
    }, 'charts', false, [], 5);
    await flushPromises();
    assert.equal(requests[0].searchParams.get('period'), '7d');
    assert.equal(requests[0].searchParams.get('limit'), '5');
    assert.match(h.states[0].controls['.azns-chart-list'].textContent, /TrackArtist♥ 7/);
    const select = h.states[0].controls['.azns-chart-period'];
    select.value = '24h'; await select.onchange();
    assert.equal(requests.at(-1).searchParams.get('period'), '24h');
    assert.equal(h.sockets.length, 0);
});


test('a vote locked by another browser on the same IP cannot be toggled', async () => {
    let writes = 0;
    const h = createHarness(async (url) => {
        if (url.includes('/likes/session')) return response({token:'server-token'});
        if (url.includes('/likes/state')) return response({liked:true,votes:1,can_toggle:false});
        if (url.includes('/likes/vote')) { writes++; return response({liked:true,votes:1,can_toggle:false}); }
        return response({now_playing:{song:{id:'song1',title:'A track'}}});
    }, 'likes');
    await flushPromises();
    const button = h.states[0].controls['.azns-like-button'];
    assert.equal(button.disabled, true);
    assert.match(button['aria-label'], /24 hours/);
    await button.onclick();
    assert.equal(writes, 0);
});
