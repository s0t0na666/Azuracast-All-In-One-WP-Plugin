(() => {
    'use strict';
    // A single opt-in player may dock at a time. Never move/recreate its iframe.
    const start = () => {
        const anchors = [...document.querySelectorAll('.azns-sticky-anchor')];
        const players = anchors.map(anchor => ({
            anchor, panel:anchor.querySelector('.azns-sticky-panel'),
            dismiss:anchor.querySelector('.azns-sticky-dismiss'), docked:false, dismissed:false,
        })).filter(p => p.panel && p.dismiss);
        if (!players.length) return;
        let frame = null;
        const undock = p => {
            if (!p.docked) return;
            p.docked = false;
            p.anchor.classList.remove('azns-sticky-docked');
            p.anchor.style.minHeight = '';
            p.dismiss.hidden = true;
        };
        const dock = p => {
            if (p.docked) return;
            const height = p.panel.getBoundingClientRect().height;
            if (height <= 0) return;
            p.anchor.style.minHeight = Math.ceil(height) + 'px';
            p.anchor.classList.add('azns-sticky-docked');
            p.dismiss.hidden = false;
            p.docked = true;
        };
        const update = () => {
            frame = null;
            const candidates = players.filter(p => {
                const rect = p.anchor.getBoundingClientRect();
                // Reset the dismissal after the original player is visible again.
                if (rect.bottom > 0 && rect.top < window.innerHeight) p.dismissed = false;
                return rect.width > 0 && rect.height > 0 && rect.bottom <= 0 && !p.dismissed;
            });
            // Last opt-in player passed wins; a second panel never covers the first.
            const selected = candidates[candidates.length - 1];
            players.forEach(p => { if (p !== selected) undock(p); });
            if (selected) dock(selected);
        };
        const schedule = () => {
            if (frame === null) frame = window.requestAnimationFrame(update);
        };
        players.forEach(p => p.dismiss.addEventListener('click', () => {
            p.dismissed = true;
            undock(p);
            schedule();
        }));
        window.addEventListener('scroll', schedule, {passive:true});
        window.addEventListener('resize', schedule);
        window.addEventListener('pageshow', schedule);
        window.addEventListener('pagehide', () => {
            if (frame !== null) window.cancelAnimationFrame(frame);
            frame = null;
            players.forEach(undock);
        });
        schedule();
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
