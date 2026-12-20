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
    const readPreference = key => {
        try { return localStorage.getItem(key); } catch { return null; }
    };
    const writePreference = (key,value) => {
        try { localStorage.setItem(key,String(value)); } catch { /* storage unavailable */ }
    };
    const volumePreference = value => value !== null && value !== '' && Number.isFinite(Number(value))
        ? Math.max(0,Math.min(1,Number(value))) : 1;
    const retryDelay = attempt => Math.min(30000,1000 * 2 ** attempt);
    const media = typeof navigator === 'undefined' ? null : navigator.mediaSession;
    const mediaHandler = (action,handler) => {
        try { media?.setActionHandler(action,handler); } catch { /* optional browser feature */ }
    };
    const schedule = () => {
        if (frame === null) frame = requestAnimationFrame(update);
    };
    const colors = ['accent', 'accent-end', 'background', 'foreground', 'muted'];
    function undock(p) {
        if (!p.docked) return;
        p.docked = false;
        // Returning to the public player stops native audio before restoring the iframe.
        if (!p.native) p.stop();
        p.panel.hidden = true;
        p.panel.classList.remove('azns-sticky-docked');
        p.anchor.append(p.panel);
        p.dismiss.hidden = true;
        colors.forEach(key => p.panel.style.removeProperty('--azns-sticky-' + key));
    }
    function dock(p) {
        if (p.docked) return;
        const rect = p.target.getBoundingClientRect();
        if (!rect.height) return;
        const styles = getComputedStyle(p.target);
        const values = colors.map(key => [key, p.palette[key] || styles.getPropertyValue('--azns-sticky-' + key).trim() || (key === 'accent' ? styles.getPropertyValue('--wp--preset--color--primary').trim() : '')]);
        values.forEach(([key,value]) => { if (value) p.panel.style.setProperty('--azns-sticky-' + key, value); });
        p.panel.classList.add('azns-sticky-docked');
        // Move UI only; the audio remains in the original DOM and keeps its connection.
        document.body.append(p.panel);
        p.panel.hidden = false;
        p.dismiss.hidden = false;
        p.docked = true;
    }
    function update() {
        frame = null;
        for (const [anchor,p] of players) {
            if (!anchor.isConnected || !p.target.isConnected) {
                p.destroy(); p.panel.remove(); players.delete(anchor);
                if (active === p) active = null;
            }
        }
        const candidates = [...players.values()].filter(p => {
            const rect = p.target.getBoundingClientRect();
            if (rect.bottom > 0 && rect.top < innerHeight && rect.width > 0) p.dismissed = false;
            return p.canDock && rect.width > 0 && rect.height > 0 && rect.bottom <= 0 && !p.dismissed;
        });
        const selected = active?.wanted ? (candidates.includes(active) ? active : null) :
            (candidates.includes(active) ? active : candidates.at(-1));
        players.forEach(p => { if (p !== selected) undock(p); });
        if (selected) dock(selected);
    }
    function init(anchor, config) {
        const target = document.getElementById(anchor.dataset.playerId);
        const embed = target?.querySelector('iframe');
        const panel = anchor.querySelector('.azns-sticky-panel');
        const audio = anchor.querySelector('audio');
        const native = config.native === true && target?.classList.contains('azns-native-player');
        if ((!embed && !native) || !panel || !audio || !Array.isArray(config.stations) || !config.stations.length) return;
        const find = selector => panel.querySelector(selector);
        const select = find('select'), play = find('.azns-sticky-play'), dismiss = find('.azns-sticky-dismiss');
        const like = find('.azns-sticky-like'), volume = find('input[type=range]');
        const image = find('img'), title = find('.azns-sticky-title'), artist = find('.azns-sticky-artist');
        const clock = find('.azns-sticky-time'), progress = find('.azns-sticky-progress'), bar = progress.firstElementChild;
        const status = find('.azns-sticky-status');
        const publicFind = selector => native ? target.querySelector(selector) : null;
        const publicPlay = publicFind('.azns-native-play'), publicVolume = publicFind('input[type=range]');
        const publicLike = publicFind('.azns-native-like'), publicTitle = publicFind('.azns-native-title'), publicArtist = publicFind('.azns-native-artist');
        const publicImages = native ? [...target.querySelectorAll('img')] : [];
        const publicProgress = publicFind('.azns-native-progress'), publicStatus = publicFind('.azns-native-status');
        const likes = [like, publicLike].filter(Boolean);
        let unsubscribe, station, url = '', duration = 0, elapsed = 0, updated = 0, generation = 0;
        let embedSource = null;
        let error = '', feedStatus = '', waiting = false, playing = false, pendingResume = false;
        let retryTimer = null, stallTimer = null, retryAttempt = 0, artwork = '', metadataKey = '';
        const prefKey = 'azns:player:' + config.stations.find(item => item.shortcode === config.initial)?.rest + ':';
        const palette = Object.fromEntries(colors.filter(key => /^#[0-9a-f]{6}$/i.test(config.palette?.[key] || '')).map(key => [key,config.palette[key]]));
        if (native) Object.entries(palette).forEach(([key,value]) => target.style.setProperty('--azns-sticky-' + key,value));
        const lifecycle = new AbortController();
        const on = (element,event,handler) => element.addEventListener(event,handler,{signal:lifecycle.signal});
        const p = {anchor,target,panel,dismiss,native,palette,canDock:config.dock !== false,docked:false,dismissed:false,wanted:false,stop,destroy};
        const renderState = () => {
            if (media && active === p) {
                try { media.playbackState = playing ? 'playing' : (p.wanted ? 'none' : 'paused'); } catch {}
            }
            panel.classList.toggle('azns-sticky-playing', playing);
            play.setAttribute('aria-label', p.wanted ? 'Pause radio' : 'Play radio');
            panel.classList.toggle('azns-sticky-wanted', p.wanted);
            play.disabled = !url && !p.wanted;
            status.textContent = error || (waiting ? 'Connecting…' : feedStatus);
            if (native) {
                target.classList.toggle('azns-native-wanted',p.wanted);
                publicPlay.setAttribute('aria-label',p.wanted ? 'Pause radio' : 'Play radio');
                publicPlay.disabled = play.disabled;
                publicStatus.textContent = status.textContent;
            }
        };
        function tick() {
            const seconds = duration > 0 ? Math.min(duration, elapsed + Math.max(0,(Date.now()-updated)/1000)) : 0;
            const percent = duration > 0 ? 100 * seconds / duration : 0;
            bar.style.width = percent + '%';
            progress.setAttribute('aria-valuenow', String(Math.round(percent)));
            clock.textContent = duration > 0 ? time(seconds) + ' / ' + time(duration) : (url ? 'LIVE' : '— / —');
            if (native) {
                publicProgress.firstElementChild.style.width = percent + '%';
                publicProgress.setAttribute('aria-valuenow',String(Math.round(percent)));
                publicFind('.azns-native-elapsed').textContent = duration > 0 ? time(seconds) : (url ? 'LIVE' : '—');
                publicFind('.azns-native-duration').textContent = duration > 0 ? time(duration) : '—';
            }
        }
        function restoreEmbed() {
            if (embedSource === null) return;
            embed.setAttribute('src',embedSource);
            embedSource = null;
        }
        function suspendEmbed() {
            if (!embed || embedSource !== null) return;
            const src = embed.getAttribute('src');
            if (!src) return;
            embedSource = src;
            // Cross-origin iframe has no playback control API. Only on explicit mini-player
            // Play, unload its stream; scrolling alone never touches the original iframe.
            embed.setAttribute('src','about:blank');
        }
        function cancelRetry() {
            clearTimeout(retryTimer); clearTimeout(stallTimer); retryTimer = stallTimer = null;
        }
        function updateMedia() {
            if (!media || active !== p) return;
            const key = JSON.stringify([station?.name,title.textContent,artist.textContent,artwork]);
            if (metadataKey === key) return;
            metadataKey = key;
            try {
                if (typeof MediaMetadata === 'function') media.metadata = new MediaMetadata({
                    title:title.textContent,artist:artist.textContent,album:station?.name || '',
                    artwork:artwork ? [{src:artwork}] : [],
                });
            } catch {}
        }
        function claimMedia() {
            metadataKey = '';
            mediaHandler('play', () => { if (active === p && !p.wanted) startAudio(); });
            mediaHandler('pause', () => { if (active === p) stop(); });
            mediaHandler('stop', () => { if (active === p) stop(); });
            updateMedia();
        }
        function stop(restore = true) {
            cancelRetry(); retryAttempt = 0; error = '';
            generation++; pendingResume = false; p.wanted = false; waiting = false; playing = false;
            audio.pause(); audio.removeAttribute('src'); audio.load();
            if (restore) restoreEmbed();
            renderState();
        }
        function scheduleReconnect() {
            if (!p.wanted || pendingResume || retryTimer !== null) return;
            clearTimeout(stallTimer); stallTimer = null;
            if (retryAttempt >= 6) { stop(); error = 'Stream unavailable. Try again.'; renderState(); return; }
            playing = false; waiting = true; error = 'Reconnecting…'; renderState();
            const token = ++generation;
            audio.pause(); audio.removeAttribute('src'); audio.load();
            retryTimer = setTimeout(() => {
                retryTimer = null;
                if (!p.wanted || token !== generation) return;
                if (navigator.onLine === false) { scheduleReconnect(); return; }
                retryAttempt++; startAudio(true);
            },navigator.onLine === false ? 30000 : retryDelay(retryAttempt));
        }
        function watchStall() {
            clearTimeout(stallTimer);
            if (p.wanted && !pendingResume) stallTimer = setTimeout(scheduleReconnect,15000);
        }
        function startAudio(retry = false) {
            if (!url) return;
            cancelRetry();
            if (!retry) retryAttempt = 0;
            players.forEach(other => { if (other !== p && other.wanted) other.stop(); });
            suspendEmbed();
            active = p; claimMedia(); pendingResume = false; p.wanted = true; waiting = true; playing = false; error = '';
            const token = ++generation;
            audio.src = url;
            renderState(); schedule(); watchStall();
            Promise.resolve(audio.play()).catch(reason => {
                if (token !== generation) return;
                if (reason?.name === 'NotAllowedError' || reason?.name === 'NotSupportedError') {
                    stop(); error = 'Unable to play stream. Try again.'; renderState();
                } else scheduleReconnect();
            });
        }
        on(audio,'playing', () => { if (p.wanted) { cancelRetry(); retryAttempt = 0; playing = true; waiting = false; error = ''; renderState(); } });
        on(audio,'waiting', () => { if (p.wanted) { playing = false; waiting = true; renderState(); watchStall(); } });
        on(audio,'pause', () => { playing = false; renderState(); });
        on(audio,'ended', () => { if (p.wanted) scheduleReconnect(); });
        on(audio,'stalled',watchStall);
        on(window,'online', () => { if (p.wanted && retryTimer !== null) { clearTimeout(retryTimer); retryTimer = null; startAudio(true); } });
        on(audio,'error', () => {
            if (p.wanted && audio.error) scheduleReconnect();
        });
        [play,publicPlay].filter(Boolean).forEach(button => on(button,'click', () => p.wanted ? stop() : startAudio()));
        const sliders = [volume,publicVolume].filter(Boolean);
        const setVolume = value => {
            audio.volume = volumePreference(value);
            sliders.forEach(control => { control.value = String(audio.volume); control.style.setProperty('--azns-volume', (audio.volume * 100) + '%'); });
        };
        setVolume(readPreference(prefKey+'volume'));
        sliders.forEach(slider => on(slider,'input', () => {
            setVolume(slider.value); writePreference(prefKey+'volume',audio.volume);
        }));
        const images = [image,...publicImages];
        images.forEach(img => {
            on(img,'error', () => { img.hidden = true; });
            on(img,'load', () => { img.hidden = false; });
        });
        function switchStation(slug) {
            const next = config.stations.find(item => item.shortcode === slug);
            if (!next) return;
            const resume = p.wanted;
            stop(!resume); unsubscribe?.(); likes.forEach(view => view._aznsClose?.());
            station = next; select.value = slug; artwork = ''; metadataKey = ''; url = ''; error = ''; feedStatus = 'Loading station…';
            title.textContent = 'Loading track…'; artist.textContent = '';
            if (native) { publicTitle.textContent = title.textContent; publicArtist.textContent = ''; }
            images.forEach(img => { img.hidden = true; img.removeAttribute('src'); }); duration = 0; elapsed = 0; updated = Date.now(); tick();
            panel.classList.toggle('azns-light', next.theme === 'light');
            panel.classList.toggle('azns-dark', next.theme !== 'light');
            if (native) {
                target.classList.toggle('azns-light',next.theme === 'light');
                target.classList.toggle('azns-dark',next.theme !== 'light');
            }
            likes.forEach(view => {
                view.hidden = !next.likes; view.querySelector('button').disabled = true;
                view.querySelector('.azns-heart').textContent = '♡';
                if (next.likes) api.mountLikes(view,next);
            });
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
                    const art = validUrl(song?.art); artwork = art; updateMedia();
                    if (native) { publicTitle.textContent = title.textContent; publicArtist.textContent = artist.textContent; }
                    images.forEach(img => {
                        if (art && img.getAttribute('src') !== art) { img.hidden = true; img.src = art; }
                        if (!art) { img.hidden = true; img.removeAttribute('src'); }
                    });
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
        on(select,'change', () => { writePreference(prefKey+'station',select.value); switchStation(select.value); });
        on(dismiss,'click', () => { p.dismissed = true; stop(); undock(p); schedule(); });
        function destroy() {
            stop(); station = null; unsubscribe?.(); likes.forEach(view => view._aznsClose?.()); lifecycle.abort(); clearInterval(timer); undock(p);
            observer?.unobserve(target);
            if (active === p) {
                ['play','pause','stop'].forEach(action=>mediaHandler(action,null));
                if (media) { try { media.metadata=null; media.playbackState='none'; } catch {} }
                active = null;
            }
        }
        const timer = setInterval(tick,1000);
        players.set(anchor,p);
        observer?.observe(target);
        const remembered = readPreference(prefKey+'station');
        switchStation(config.stations.some(item=>item.shortcode===remembered) ? remembered : config.initial);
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
