(() => {
    'use strict';
    const api = window.AZNSPlayer;
    if (!api) return;
    const players = new Map();
    let frame = null, active = null, observer;
    const validUrl = value => {
        try {
            const url = new URL(value);
            return ['https:', 'http:'].includes(url.protocol) && !url.username && !url.password &&
                !(location.protocol === 'https:' && url.protocol === 'http:') ? url.href : '';
        } catch { return ''; }
    };
    const streamUrl = station => {
        const mounts = Array.isArray(station?.mounts) ? station.mounts : [];
        return validUrl(station?.listen_url) || validUrl(mounts.find(mount => mount?.is_default)?.url) ||
            mounts.map(mount => validUrl(mount?.url)).find(Boolean) || '';
    };
    const finiteTime = value => Number.isFinite(Number(value)) ? Math.max(0, Number(value)) : 0;
    const time = value => {
        const seconds = Math.max(0, Math.floor(value));
        return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
    };
    const schedule = () => {
        if (frame === null) frame = requestAnimationFrame(update);
    };
    const colors = ['accent', 'accent-end', 'background', 'foreground', 'muted'];
    function undock(p) {
        if (!p.docked) return;
        p.docked = false;
        p.panel.classList.remove('azns-sticky-docked');
        p.anchor.append(p.panel);
        p.anchor.style.minHeight = '';
        p.dismiss.hidden = true;
        colors.forEach(key => p.panel.style.removeProperty('--azns-sticky-' + key));
    }
    function dock(p) {
        if (p.docked) return;
        const rect = p.anchor.getBoundingClientRect();
        if (!rect.height) return;
        const styles = getComputedStyle(p.anchor);
        const values = colors.map(key => [key, styles.getPropertyValue('--azns-sticky-' + key).trim()]);
        values.forEach(([key,value]) => { if (value) p.panel.style.setProperty('--azns-sticky-' + key, value); });
        p.anchor.style.minHeight = Math.ceil(rect.height) + 'px';
        p.panel.classList.add('azns-sticky-docked');
        // Move UI only; the audio remains in the original DOM and keeps its connection.
        document.body.append(p.panel);
        p.dismiss.hidden = false;
        p.docked = true;
    }
    function update() {
        frame = null;
        for (const [anchor,p] of players) {
            if (!anchor.isConnected) {
                p.destroy(); p.panel.remove(); players.delete(anchor);
                if (active === p) active = null;
            }
        }
        const candidates = [...players.values()].filter(p => {
            const rect = p.anchor.getBoundingClientRect();
            if (rect.bottom > 0 && rect.top < innerHeight && rect.width > 0) p.dismissed = false;
            return rect.width > 0 && rect.height > 0 && rect.bottom <= 0 && !p.dismissed;
        });
        const selected = active?.wanted ? (candidates.includes(active) ? active : null) :
            (candidates.includes(active) ? active : candidates.at(-1));
        players.forEach(p => { if (p !== selected) undock(p); });
        if (selected) dock(selected);
    }
    function init(anchor, config) {
        const panel = anchor.querySelector('.azns-sticky-panel');
        const audio = anchor.querySelector('audio');
        if (!panel || !audio || !Array.isArray(config.stations) || !config.stations.length) return;
        const find = selector => panel.querySelector(selector);
        const select = find('select'), play = find('.azns-sticky-play'), dismiss = find('.azns-sticky-dismiss');
        const like = find('.azns-sticky-like'), volume = find('input[type=range]');
        const image = find('img'), title = find('.azns-sticky-title'), artist = find('.azns-sticky-artist');
        const clock = find('.azns-sticky-time'), progress = find('.azns-sticky-progress'), bar = progress.firstElementChild;
        const status = find('.azns-sticky-status');
        let unsubscribe, station, url = '', duration = 0, elapsed = 0, updated = 0, generation = 0;
        let error = '', feedStatus = '', waiting = false, playing = false, pendingResume = false;
        const lifecycle = new AbortController();
        const on = (element,event,handler) => element.addEventListener(event,handler,{signal:lifecycle.signal});
        const p = {anchor,panel,dismiss,docked:false,dismissed:false,wanted:false,stop,destroy};
        const renderState = () => {
            panel.classList.toggle('azns-sticky-playing', playing);
            play.setAttribute('aria-label', p.wanted ? 'Pause radio' : 'Play radio');
            play.firstElementChild.textContent = p.wanted ? 'Ⅱ' : '▶';
            play.disabled = !url && !p.wanted;
            status.textContent = error || (waiting ? 'Connecting…' : feedStatus);
        };
        function tick() {
            const seconds = duration > 0 ? Math.min(duration, elapsed + Math.max(0,(Date.now()-updated)/1000)) : 0;
            const percent = duration > 0 ? 100 * seconds / duration : 0;
            bar.style.width = percent + '%';
            progress.setAttribute('aria-valuenow', String(Math.round(percent)));
            clock.textContent = duration > 0 ? time(seconds) + ' / ' + time(duration) : (url ? 'LIVE' : '— / —');
        }
        function stop() {
            generation++; pendingResume = false; p.wanted = false; waiting = false; playing = false;
            audio.pause(); audio.removeAttribute('src'); audio.load();
            renderState();
        }
        function startAudio() {
            if (!url) return;
            players.forEach(other => { if (other !== p && other.wanted) other.stop(); });
            active = p; pendingResume = false; p.wanted = true; waiting = true; playing = false; error = '';
            const token = ++generation;
            audio.src = url;
            renderState(); schedule();
            Promise.resolve(audio.play()).catch(() => {
                if (token !== generation) return;
                stop(); error = 'Unable to play stream. Try again.'; renderState();
            });
        }
        on(audio,'playing', () => { if (p.wanted) { playing = true; waiting = false; renderState(); } });
        on(audio,'waiting', () => { if (p.wanted) { playing = false; waiting = true; renderState(); } });
        on(audio,'pause', () => { playing = false; renderState(); });
        on(audio,'error', () => {
            if (p.wanted && audio.error) { stop(); error = 'Stream unavailable. Try again.'; renderState(); }
        });
        on(play,'click', () => p.wanted ? stop() : startAudio());
        on(volume,'input', () => {
            audio.volume = Number(volume.value);
            volume.style.setProperty('--azns-volume', (audio.volume * 100) + '%');
        });
        on(image,'error', () => { image.hidden = true; });
        on(image,'load', () => { image.hidden = false; });
        function switchStation(slug) {
            const next = config.stations.find(item => item.shortcode === slug);
            if (!next) return;
            const resume = p.wanted;
            stop(); unsubscribe?.(); like._aznsClose?.();
            station = next; url = ''; error = ''; feedStatus = 'Loading station…';
            title.textContent = 'Loading track…'; artist.textContent = ''; image.hidden = true;
            image.removeAttribute('src'); duration = 0; elapsed = 0; updated = Date.now(); tick();
            panel.classList.toggle('azns-light', next.theme === 'light');
            panel.classList.toggle('azns-dark', next.theme !== 'light');
            like.hidden = !next.likes; like.querySelector('button').disabled = true;
            like.querySelector('.azns-heart').textContent = '♡';
            if (next.likes) api.mountLikes(like,next);
            pendingResume = resume;
            if (resume) { p.wanted = true; waiting = true; }
            unsubscribe = api.subscribe(next, {
                onData(data) {
                    if (station !== next) return;
                    url = streamUrl(data.station) || url;
                    // Keep the current stream during metadata refresh; only station changes reconnect.
                    const row = data.now_playing, song = row?.song;
                    title.textContent = song?.title || song?.text || 'No track information';
                    artist.textContent = song?.artist || '';
                    const art = validUrl(song?.art);
                    if (art && image.getAttribute('src') !== art) { image.hidden = true; image.src = art; }
                    if (!art) { image.hidden = true; image.removeAttribute('src'); }
                    duration = finiteTime(row?.duration);
                    elapsed = finiteTime(row?.elapsed);
                    updated = Date.now();
                    feedStatus = url ? '' : 'Stream URL unavailable';
                    tick(); renderState();
                    if (pendingResume && url) startAudio();
                },
                onStatus(message) { if (station === next) { feedStatus = message; renderState(); } },
            });
            renderState();
        }
        on(select,'change', () => switchStation(select.value));
        on(dismiss,'click', () => { p.dismissed = true; stop(); undock(p); schedule(); });
        function destroy() {
            stop(); station = null; unsubscribe?.(); like._aznsClose?.(); lifecycle.abort(); clearInterval(timer); undock(p);
            observer?.unobserve(anchor);
        }
        const timer = setInterval(tick,1000);
        players.set(anchor,p);
        observer?.observe(anchor);
        switchStation(config.initial);
    }
    function scan() {
        document.querySelectorAll('.azns-sticky-anchor').forEach(anchor => {
            const config = window.AZNS?.[anchor.id];
            if (!players.has(anchor) && config) init(anchor,config);
        });
        schedule();
    }
    function start() {
        if (typeof ResizeObserver === 'function') observer = new ResizeObserver(schedule);
        scan();
        // Capture nested scrolling containers and builder DOM changes.
        document.addEventListener('scroll',schedule,{capture:true,passive:true});
        window.addEventListener('scroll',schedule,{passive:true});
        window.addEventListener('resize',schedule);
        window.addEventListener('pageshow',scan);
        new MutationObserver(records => {
            if (records.some(record => [...record.addedNodes,...record.removedNodes].some(node =>
                node.nodeType === 1 && (node.matches('.azns-sticky-anchor') || node.querySelector('.azns-sticky-anchor'))))) scan();
        }).observe(document.body,{childList:true,subtree:true});
        window.addEventListener('pagehide', () => {
            players.forEach(p => { p.destroy(); }); players.clear(); active = null;
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',start);
    else start();
})();
