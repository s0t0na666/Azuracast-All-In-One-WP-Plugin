(() => {
    'use strict';
    const configs = window.AZNS || {};
    const make = (tag, className, text) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = String(text ?? '');
        return element;
    };
    const trackLabel = song => {
        if (!song) return 'No track information available';
        if (typeof song.text === 'string' && song.text) return song.text;
        const artist = typeof song.artist === 'string' ? song.artist.trim() : '';
        const title = typeof song.title === 'string' ? song.title.trim() : '';
        if (!artist) return title || 'Unknown track';
        if (!title || title.toLowerCase().includes(artist.toLowerCase())) return title || artist;
        return `${artist} — ${title}`;
    };

    // Bound browser requests too, especially the WordPress fallback on busy hosts.
    const requestTimeout = ms => typeof AbortSignal === 'undefined' ? undefined : AbortSignal.timeout?.(ms);

    function renderTrack(target, row, showArt) {
        target.replaceChildren();
        const song = row?.song;
        if (!song) {
            target.append(make('span', '', 'No track available'));
            return;
        }
        const artUrl = (typeof song.art === 'string') ? song.art.trim() : '';
        if (showArt) {
            const fallback = make('span', 'azns-art-placeholder', 'No artwork');
            fallback.setAttribute('role', 'img');
            fallback.setAttribute('aria-label', 'Album artwork unavailable');
            target.append(fallback);

            if (/^https?:\/\//i.test(artUrl)) {
                const image = make('img', 'azns-art');
                image.alt = 'Album artwork';
                image.loading = 'lazy';
                image.decoding = 'async';
                image.referrerPolicy = 'no-referrer';
                image.onload = () => fallback.remove();
                image.onerror = () => image.remove();
                image.src = artUrl;
                target.append(image);
            }
        }
        const meta = make('div', 'azns-track-meta');
        meta.append(make('strong', 'azns-title', trackLabel(song)));
        target.append(meta);
    }

    function renderNextTrack(target, nowPlaying, showArt) {
        target.replaceChildren();
        if (!Object.prototype.hasOwnProperty.call(nowPlaying, 'playing_next')) {
            target.append(make('span', '', 'Next track information is not available from AzuraCast.'));
            return;
        }

        const next = nowPlaying.playing_next;
        if (!next || !next.song) {
            target.append(make('span', '', 'No upcoming track is currently queued.'));
            return;
        }

        renderTrack(target, next, showArt);
    }

    function renderPodcastList(widget, podcasts, config) {
        const target = widget.querySelector('.azns-podcasts');
        target.replaceChildren();
        if (!Array.isArray(podcasts) || podcasts.length === 0) {
            target.append(make('p', '', 'No public podcasts are available.'));
            return;
        }
        podcasts.forEach(podcast => {
            const card = make('article', 'azns-item');
            card.append(make('strong', '', podcast.title || 'Untitled podcast'));
            if (podcast.description_short || podcast.description) {
                card.append(make('p', '', podcast.description_short || podcast.description));
            }
            if (podcast.author) card.append(make('small', '', podcast.author));
            const episodes = make('div', 'azns-episodes');
            episodes.append(make('small', '', 'Loading episodes…'));
            card.append(episodes);
            target.append(card);

            if (!podcast.id) {
                episodes.replaceChildren(make('small', '', 'Episode listing unavailable: podcast ID is missing.'));
                return;
            }
            const endpoint = config.rest + 'podcast-episodes';
            const url = endpoint + (endpoint.includes('?') ? '&' : '?') + 'podcast_id=' + encodeURIComponent(podcast.id);
            fetch(url, { signal: requestTimeout(20000) }).then(response => {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return response.json();
            }).then(items => {
                episodes.replaceChildren();
                if (!Array.isArray(items) || items.length === 0) {
                    episodes.append(make('small', '', 'No published episodes.'));
                    return;
                }
                const list = make('ol', 'azns-episode-list');
                items.forEach(episode => {
                    const entry = make('li', 'azns-episode');
                    entry.append(make('strong', '', episode.title || 'Untitled episode'));
                    if (episode.description_short || episode.description) {
                        entry.append(make('p', '', episode.description_short || episode.description));
                    }
                    const publishedAt = Number(episode.publish_at);
                    const publishedDate = new Date(publishedAt * 1000);
                    if (Number.isFinite(publishedAt) && Number.isFinite(publishedDate.getTime())) {
                        const time = make('time', '');
                        time.dateTime = publishedDate.toISOString();
                        time.textContent = publishedDate.toLocaleDateString();
                        entry.append(time);
                    }
                    // The 0.24.0 schema exposes media metadata/path but does not define a public media URL field.
                    // Do not synthesize an audio URL from a storage path.
                    list.append(entry);
                });
                episodes.append(list);
            }).catch(() => {
                episodes.replaceChildren(make('small', '', 'Unable to load podcast episodes.'));
            });
        });
    }

    function renderSchedule(widget, entries) {
        const target = widget.querySelector('.azns-schedule');
        target.replaceChildren();
        if (!Array.isArray(entries) || entries.length === 0) {
            target.append(make('p', '', 'No schedule entries available.'));
            return;
        }
        entries.forEach(item => {
            const card = make('article', 'azns-item');
            card.append(make('strong', '', item.title || item.name || 'Untitled schedule entry'));
            if (item.description) card.append(make('p', '', item.description));
            if (item.start) {
                const time = make('time', '');
                time.dateTime = item.start;
                time.textContent = item.start;
                card.append(time);
            }
            if (item.is_now) card.append(make('small', 'azns-live', 'Happening now'));
            target.append(card);
        });
    }

    function renderUpcomingShow(widget, entries, upcomingLabel) {
        const target = widget.querySelector('.azns-upcoming');
        if (!target) return;
        target.replaceChildren();

        if (!Array.isArray(entries) || entries.length === 0) {
            target.append(make('p', '', 'No upcoming show is scheduled.'));
            return;
        }

        // AzuraCast returns ongoing and future entries in schedule order.
        // Prefer the first future entry; fall back to the current entry when no future one exists.
        const upcoming = entries.find(item => item && item.is_now === false);
        const current = entries.find(item => item && item.is_now === true);
        const selected = upcoming || current;
        if (!selected) {
            target.append(make('p', '', 'No upcoming show is scheduled.'));
            return;
        }

        const card = make('article', 'azns-item azns-upcoming-card');
        const label = selected.is_now === true
            ? 'On air now'
            : (upcomingLabel || 'Upcoming Show');
        card.append(make('small', 'azns-upcoming-label azns-live', label));
        card.append(make('strong', 'azns-upcoming-title', selected.title || selected.name || 'Untitled schedule entry'));
        if (selected.description) card.append(make('p', '', selected.description));

        const rawTimestamp = selected.start_timestamp;
        const timestamp = (typeof rawTimestamp === 'number' || (typeof rawTimestamp === 'string' && rawTimestamp.trim() !== ''))
            ? Number(rawTimestamp)
            : NaN;
        let startDate = Number.isFinite(timestamp) && timestamp > 0
            ? new Date(timestamp * 1000)
            : null;
        if ((!startDate || !Number.isFinite(startDate.getTime())) && typeof selected.start === 'string') {
            const parsed = new Date(selected.start);
            if (Number.isFinite(parsed.getTime())) startDate = parsed;
        }
        if (startDate && Number.isFinite(startDate.getTime())) {
            const time = make('time', 'azns-upcoming-time');
            time.dateTime = (typeof selected.start === 'string' && selected.start.trim())
                ? selected.start
                : startDate.toISOString();
            time.textContent = startDate.toLocaleString(undefined, {
                dateStyle: 'medium',
                timeStyle: 'short',
            });
            card.append(time);
        }

        target.append(card);
    }

    // Components for the same station share one snapshot request and one live WebSocket.
    const stationFeeds = new Map();
    const upcomingFeeds = new Map();
    const LIVE_DATA_TIMEOUT = 90000;
    const SCHEDULE_REFRESH_INTERVAL = 300000;

    function isNowPlaying(data) {
        return data && typeof data === 'object' && !Array.isArray(data)
            && ['now_playing', 'playing_next', 'song_history', 'listeners', 'live']
                .some(field => Object.hasOwn(data, field));
    }

    async function fetchStationData(config, resource, isValid) {
        async function read(url, options) {
            const response = await fetch(url, options);
            if (!response.ok) throw new Error('HTTP ' + response.status);
            const data = await response.json();
            if (!isValid(data)) throw new Error('Invalid ' + resource + ' data');
            return data;
        }

        try {
            const server = new URL(config.server);
            const basePath = server.pathname.replace(/\/+$/, '');
            const station = encodeURIComponent(config.shortcode);
            const path = resource === 'schedule'
                ? '/api/station/' + station + '/schedule'
                : '/api/nowplaying/' + station;
            return await read(server.origin + basePath + path, {
                credentials: 'omit',
                signal: requestTimeout(5000),
            });
        } catch {
            return read(config.rest + resource, { credentials: 'same-origin', signal: requestTimeout(20000) });
        }
    }

    function stationFeedKey(config) {
        try {
            const server = new URL(config.server);
            const basePath = server.pathname.replace(/\/+$/, '');
            return server.origin + basePath + '|' + config.shortcode;
        } catch (error) {
            return String(config.server || '') + '|' + String(config.shortcode || '');
        }
    }

    function createStationFeed(config) {
        const subscribers = new Set();
        let active = false;
        let socket = null;
        let retryTimer = null;
        let liveDataTimer = null;
        let retryDelay = 1000;
        let realtimeRevision = 0;
        let snapshotSequence = 0;
        let latestData = null;
        let lastStatus = '';

        const notifyStatus = message => {
            lastStatus = message;
            subscribers.forEach(subscriber => subscriber.onStatus?.(message));
        };

        const publish = data => {
            latestData = data;
            notifyStatus('');
            subscribers.forEach(subscriber => subscriber.onData?.(data));
        };

        const loadSnapshot = async () => {
            const revisionAtRequest = realtimeRevision;
            const requestId = ++snapshotSequence;
            try {
                const data = await fetchStationData(config, 'nowplaying', isNowPlaying);
                if (!active || requestId !== snapshotSequence) return;
                // A WebSocket publication is newer than any snapshot request already in flight.
                if (realtimeRevision === revisionAtRequest) publish(data);
            } catch (error) {
                if (active && requestId === snapshotSequence && realtimeRevision === revisionAtRequest) {
                    notifyStatus('Unable to load nowplaying');
                }
            }
        };

        const handlePayload = payload => {
            const data = payload?.data?.np;
            if (isNowPlaying(data)) {
                retryDelay = 1000;
                waitForLiveData();
                realtimeRevision += 1;
                publish(data);
            }
        };

        const scheduleRetry = () => {
            clearTimeout(liveDataTimer);
            if (!active) return;
            notifyStatus('Connection lost; reconnecting…');
            clearTimeout(retryTimer);
            retryTimer = setTimeout(() => {
                loadSnapshot();
                connect();
            }, retryDelay);
            retryDelay = Math.min(retryDelay * 2, 30000);
        };

        const waitForLiveData = () => {
            clearTimeout(liveDataTimer);
            liveDataTimer = setTimeout(() => {
                if (!active || !socket) return;
                socket.onclose = null;
                socket.onerror = null;
                socket.onopen = null;
                socket.onmessage = null;
                socket.close();
                scheduleRetry();
            }, LIVE_DATA_TIMEOUT);
        };

        const connect = () => {
            if (!active) return;
            try {
                const server = new URL(config.server);
                const protocol = server.protocol === 'https:' ? 'wss:' : 'ws:';
                const basePath = server.pathname.replace(/\/+$/, '');
                socket = new WebSocket(protocol + '//' + server.host + basePath + '/api/live/nowplaying/websocket');
            } catch (error) {
                scheduleRetry();
                return;
            }

            socket.onopen = () => {
                const subscriptions = {};
                subscriptions['station:' + config.shortcode] = { recover: true };
                socket.send(JSON.stringify({ subs: subscriptions }));
            };
            socket.onmessage = event => {
                try {
                    const message = JSON.parse(event.data);
                    if (message.pub) handlePayload(message.pub);
                    if (Array.isArray(message.connect?.data)) {
                        message.connect.data.forEach(handlePayload);
                    } else {
                        Object.values(message.connect?.subs || {}).forEach(subscription => {
                            (subscription.publications || []).forEach(handlePayload);
                        });
                    }
                } catch (error) {
                    // Ignore malformed frames and empty ping messages.
                }
            };
            socket.onerror = () => notifyStatus('WebSocket reconnecting');
            socket.onclose = scheduleRetry;
            waitForLiveData();
        };

        return {
            subscribe(subscriber) {
                subscribers.add(subscriber);
                if (latestData) subscriber.onData?.(latestData);
                if (lastStatus) subscriber.onStatus?.(lastStatus);
                if (!active) {
                    active = true;
                    loadSnapshot();
                    connect();
                }
            },
            unsubscribe(subscriber) {
                subscribers.delete(subscriber);
                if (subscribers.size !== 0) return false;
                active = false;
                clearTimeout(retryTimer);
                clearTimeout(liveDataTimer);
                if (socket) {
                    socket.onclose = null;
                    socket.onerror = null;
                    socket.onmessage = null;
                    socket.onopen = null;
                    socket.close();
                    socket = null;
                }
                return true;
            },
        };
    }

    function subscribeNowPlaying(config, subscriber) {
        const key = stationFeedKey(config);
        let feed = stationFeeds.get(key);
        if (!feed) {
            feed = createStationFeed(config);
            stationFeeds.set(key, feed);
        }
        feed.subscribe(subscriber);

        return () => {
            if (feed.unsubscribe(subscriber)) stationFeeds.delete(key);
        };
    }

    function subscribeUpcoming(config, subscriber) {
        const key = config.rest;
        let feed = upcomingFeeds.get(key);
        if (!feed) {
            feed = { subscribers: new Set(), data: null, timer: null };
            upcomingFeeds.set(key, feed);
            const refresh = async () => {
                try {
                    const data = await fetchStationData(config, 'schedule', Array.isArray);
                    feed.data = data;
                    feed.subscribers.forEach(render => render(data));
                } catch (error) {
                    feed.subscribers.forEach(render => render(null));
                } finally {
                    if (feed.subscribers.size) {
                        feed.timer = setTimeout(refresh, SCHEDULE_REFRESH_INTERVAL);
                    }
                }
            };
            feed.subscribers.add(subscriber);
            refresh();
        } else {
            feed.subscribers.add(subscriber);
            if (feed.data) subscriber(feed.data);
        }

        return () => {
            feed.subscribers.delete(subscriber);
            if (feed.subscribers.size) return;
            clearTimeout(feed.timer);
            upcomingFeeds.delete(key);
        };
    }

    // Voting rides the existing shared station feed, never a second WebSocket.
    const voteFeeds = new Map();
    const sessions = new Map();
    const chartRefreshers = new Set();

    async function likesRequest(url, params = {}, options = {}) {
        const endpoint = new URL(url, window.location.href);
        Object.entries(params).forEach(([key, value]) => endpoint.searchParams.set(key, String(value)));
        const response = await fetch(endpoint.toString(), { credentials: 'same-origin', cache: 'no-store', signal: requestTimeout(20000), ...options });
        const data = await response.json();
        if (!response.ok) throw new Error(data?.message || 'Voting service unavailable');
        return data;
    }

    function votingSession(config) {
        const url = config.likes.session;
        if (!sessions.has(url)) {
            sessions.set(url, likesRequest(url).then(data => {
                if (typeof data.token !== 'string' || !data.token) throw new Error('Voting session unavailable');
                return data.token;
            }).catch(error => { sessions.delete(url); throw error; }));
        }
        return sessions.get(url);
    }

    function createVoteFeed(config) {
        const views = new Set();
        let song = '', label = '', track = null, state = null, busy = false, message = 'Loading track…';
        let revision = 0, unsubscribe, timer, active = true;
        const emit = () => views.forEach(view => view({ song, label, state, busy, message }));
        const refresh = async () => {
            if (!song || busy || !active) return;
            const seq = ++revision;
            try {
                await votingSession(config);
                const data = await likesRequest(config.likes.state, { station: config.shortcode, song });
                if (!active || seq !== revision) return;
                state = data; message = '';
            } catch (error) {
                if (!active || seq !== revision) return;
                state = null; message = error.message;
            }
            emit();
        };
        const connect = () => {
            unsubscribe = subscribeNowPlaying(config, {
                onData(data) {
                    const id = data?.now_playing?.song?.id;
                    const next = typeof id === 'string' && /^[a-zA-Z0-9_-]{1,128}$/.test(id) ? id : '';
                    const info = data?.now_playing?.song;
                    track = next ? { id: next, artist: typeof info.artist === 'string' ? info.artist : '', title: typeof info.title === 'string' ? info.title : '', art: typeof info.art === 'string' ? info.art : '' } : null;
                    if (next === song && state) return;
                    if (next !== song) {
                        revision++; song = next; state = null; busy = false;
                        label = next ? trackLabel(data.now_playing.song) : '';
                    }
                    message = song ? 'Loading vote…' : 'Track unavailable';
                    emit(); refresh();
                },
                onStatus(status) {
                    if (status) {
                        revision++; song = ''; label = ''; track = null; state = null; busy = false; message = status; emit();
                    }
                },
            });
            timer = setInterval(refresh, 30000);
        };
        return {
            add(view) {
                views.add(view); emit();
                if (views.size === 1) connect();
            },
            remove(view) {
                views.delete(view);
                if (views.size) return false;
                active = false; revision++; unsubscribe?.(); clearInterval(timer);
                return true;
            },
            async toggle() {
                if (!song || !state || state.can_toggle === false || busy || !active) return;
                const selected = song, selectedTrack = track, desired = !state.liked, seq = ++revision;
                busy = true; message = ''; emit();
                try {
                    const token = await votingSession(config);
                    if (!active || seq !== revision) return;
                    const data = await likesRequest(config.likes.vote, {}, {
                        method: 'POST', headers: { 'Content-Type': 'application/json', 'X-AZNS-Vote-Token': token },
                        body: JSON.stringify({ station: config.shortcode, song: selected, liked: desired, track: selectedTrack }),
                    });
                    chartRefreshers.forEach(refreshChart => refreshChart());
                    if (active && seq === revision) { state = data; message = ''; }
                } catch (error) {
                    sessions.delete(config.likes.session);
                    if (active && seq === revision) message = error.message;
                } finally {
                    if (active && seq === revision) { busy = false; emit(); }
                }
            },
        };
    }

    function initLikes(widget, config) {
        const key = stationFeedKey(config);
        let feed = voteFeeds.get(key);
        if (!feed) { feed = createVoteFeed(config); voteFeeds.set(key, feed); }
        const button = widget.querySelector('.azns-like-button');
        const heart = widget.querySelector('.azns-heart');
        const status = widget.querySelector('.azns-status');
        const view = ({ song, label, state, busy, message }) => {
            const liked = !!state?.liked;
            const locked = state?.can_toggle === false;
            button.disabled = !song || !state || locked || busy;
            button.setAttribute('aria-pressed', String(liked));
            button.setAttribute('aria-label', locked ? 'This IP has already voted within 24 hours' : (liked ? 'Unlike ' : 'Like ') + (label || 'current track'));
            heart.textContent = liked ? '♥' : '♡';
            button.title = message || (locked ? 'This IP has already voted within 24 hours' : (liked ? 'Unlike current track' : 'Like current track'));
            status.textContent = message; status.hidden = !message;
        };
        const click = () => feed.toggle();
        button.addEventListener('click', click);
        feed.add(view);
        widget._aznsClose = () => {
            button.removeEventListener('click', click);
            if (feed.remove(view)) voteFeeds.delete(key);
            widget._aznsClose = null;
        };
    }

    function initCharts(widget, config) {
        const list = widget.querySelector('.azns-chart-list');
        const status = widget.querySelector('.azns-status');
        const select = widget.querySelector('.azns-chart-period');
        let active = true, revision = 0;
        const refresh = async () => {
            const seq = ++revision;
            try {
                const rows = await likesRequest(config.likes.charts, {
                    station: config.shortcode, period: select?.value || config.period, limit: widget.dataset.limit,
                    group: config.group || 'track', movement: config.movement ? 'yes' : 'no',
                });
                if (!active || seq !== revision) return;
                if (!Array.isArray(rows)) throw new Error('Invalid chart response');
                list.replaceChildren();
                rows.forEach(row => {
                    const item = make('li', '');
                    const content = make('div', 'azns-chart-row');
                    if (config.art && typeof row.art_url === 'string' && /^https?:\/\//i.test(row.art_url)) {
                        const img = make('img', 'azns-art');
                        img.src = row.art_url; img.alt = ''; img.loading = 'lazy'; img.referrerPolicy = 'no-referrer';
                        img.onerror = () => img.remove();
                        content.append(img);
                    }
                    const meta = make('div', 'azns-track-meta');
                    meta.append(make('strong', '', row.title || 'Unknown track'), make('small', '', row.artist || ''));
                    if (config.shortcode === 'all' && row.station) meta.append(make('small', '', row.station));
                    content.append(meta);
                    if (config.movement && Object.hasOwn(row,'movement')) {
                        const diff = row.movement;
                        const movement = make('span','azns-chart-movement',diff === null ? '—' : diff > 0 ? '↑ '+diff : diff < 0 ? '↓ '+Math.abs(diff) : '–');
                        const label = diff === null ? 'Outside previous top 50' : diff > 0 ? 'Up '+diff+' positions' : diff < 0 ? 'Down '+Math.abs(diff)+' positions' : 'Unchanged rank';
                        movement.setAttribute('aria-label',label); movement.title=label;
                        content.append(movement);
                    }
                    if (config.showVotes) content.append(make('span', 'azns-chart-votes', '♥ ' + row.votes));
                    if (config.chartStyle === 'bars') {
                        const meter = make('span','azns-chart-meter');
                        const fill = make('span','');
                        fill.style.width = Math.max(0,Math.min(100,100*Number(row.votes)/Math.max(1,Number(rows[0].votes))))+'%';
                        meter.append(fill); content.append(meter);
                    }
                    item.append(content); list.append(item);
                });
                status.textContent = rows.length ? '' : 'No votes in this period.';
                status.hidden = rows.length > 0;
            } catch (error) {
                if (!active || seq !== revision) return;
                list.replaceChildren();
                status.textContent = 'Unable to load top tracks.'; status.hidden = false;
            }
        };
        select?.addEventListener('change', refresh);
        chartRefreshers.add(refresh);
        const timer = setInterval(refresh, 60000);
        refresh();
        widget._aznsClose = () => {
            active = false; revision++; clearInterval(timer);
            select?.removeEventListener('change', refresh); chartRefreshers.delete(refresh);
            widget._aznsClose = null;
        };
    }

    function init(widget) {
        const config = configs[widget.id];
        if (!config) return;
        const type = widget.dataset.type;
        if (type === 'likes') return initLikes(widget, config);
        if (type === 'charts') return initCharts(widget, config);
        const status = widget.querySelector('.azns-status');
        const limit = Number(widget.dataset.limit) || 10;
        let active = true;

        const setStatus = message => {
            if (!status) return;
            status.textContent = message;
            status.hidden = !message;
        };
        const applyNowPlaying = data => {
            if (!data || typeof data !== 'object') return;
            setStatus('');
            if (type === 'history') {
                const list = widget.querySelector('.azns-history');
                list.replaceChildren();
                (Array.isArray(data.song_history) ? data.song_history : [])
                    .filter(row => row?.song && typeof row.song === 'object').slice(0, limit).forEach(row => {
                    list.append(make('li', '', trackLabel(row.song)));
                });
                if (!list.children.length) list.append(make('li', '', 'No recent tracks'));
            } else if (type === 'next') {
                renderNextTrack(widget.querySelector('.azns-next'), data, config.art);
            } else if (type === 'listeners') {
                const target = widget.querySelector('.azns-indicator');
                target.replaceChildren();
                const rawCount = data.listeners?.current ?? data.listeners?.total;
                const count = Number(rawCount);
                if (Number.isFinite(count) && count >= 0) {
                    target.append(make('strong', 'azns-indicator-value', Math.floor(count) + ' listening'));
                } else {
                    target.append(make('span', '', 'Listener count unavailable'));
                }
            } else if (type === 'broadcast') {
                const target = widget.querySelector('.azns-indicator');
                target.replaceChildren();
                if (!data.live || typeof data.live.is_live !== 'boolean') {
                    target.append(make('span', '', 'Broadcast mode unavailable'));
                } else if (data.live.is_live) {
                    const streamer = (typeof data.live.streamer_name === 'string' && data.live.streamer_name.trim())
                        ? ' — ' + data.live.streamer_name.trim()
                        : '';
                    target.append(make('strong', 'azns-indicator-value', (config.liveLabel || 'Live DJ') + streamer));
                } else {
                    target.append(make('strong', 'azns-indicator-value', config.autodjLabel || 'AutoDJ'));
                }
            } else {
                const target = widget.querySelector('.azns-current');
                renderTrack(target, data.now_playing, config.art);
                if (data.listeners) {
                    target.append(make('small', 'azns-listeners', (data.listeners.current ?? data.listeners.total ?? 0) + ' listening'));
                }
                if (data.live?.is_live) {
                    target.append(make('small', 'azns-live', 'Live: ' + (data.live.streamer_name || 'DJ')));
                }
            }
        };

        const load = async resource => {
            try {
                const response = await fetch(config.rest + resource, { credentials: 'same-origin', signal: requestTimeout(20000) });
                if (!response.ok) throw new Error('HTTP ' + response.status);
                const data = await response.json();
                if (!active) return;
                setStatus('');
                if (resource === 'podcasts') {
                    renderPodcastList(widget, data, config);
                } else if (resource === 'schedule') {
                    renderSchedule(widget, data);
                }
            } catch (error) {
                if (active) setStatus('Unable to load ' + resource);
            }
        };

        if (type === 'upcoming') {
            const unsubscribe = subscribeUpcoming(config, data => {
                setStatus(data ? '' : 'Unable to load schedule');
                if (data) renderUpcomingShow(widget, data, config.upcomingLabel);
            });
            widget._aznsClose = () => {
                unsubscribe();
                widget._aznsClose = null;
            };
            return;
        }

        if (type === 'podcasts' || type === 'schedule') {
            widget._aznsClose = () => {
                active = false;
                widget._aznsClose = null;
            };
            load(type);
            return;
        }

        const unsubscribe = subscribeNowPlaying(config, {
            onData: data => {
                if (active) applyNowPlaying(data);
            },
            onStatus: message => {
                if (active) setStatus(message);
            },
        });

        widget._aznsClose = () => {
            active = false;
            unsubscribe();
            widget._aznsClose = null;
        };
    }

    // Native opt-in player uses the same connection and vote state as all other widgets.
    window.AZNSPlayer = { subscribe: subscribeNowPlaying, mountLikes: initLikes };

    const start = () => document.querySelectorAll('.azns[data-type]').forEach(widget => {
        if (typeof widget._aznsClose !== 'function') init(widget);
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
    window.addEventListener('pagehide', () => {
        document.querySelectorAll('.azns[data-type]').forEach(widget => widget._aznsClose?.());
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) start();
    });
})();
