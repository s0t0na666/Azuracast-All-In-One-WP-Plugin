const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const css = fs.readFileSync(path.join(__dirname, '../assets/css/front.css'), 'utf8');
function rule(selector) {
    const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const found = css.match(new RegExp('^' + escaped + '\\s*\\{([^}]+)\\}', 'm'));
    assert.ok(found, 'Missing CSS rule: ' + selector);
    return found[1];
}
test('like overlay preserves player layout and reduces heart by 10%', () => {
    const wrapper = rule('.azns.azns-player-likes');
    assert.match(wrapper, /position:relative/);
    assert.match(wrapper, /display:block/);
    assert.doesNotMatch(wrapper, /grid|flex|padding:|border:|width:/);
    const slot = rule('.azns-player-likes>.azns-like-slot');
    assert.match(slot, /position:absolute/);
    assert.match(slot, /pointer-events:none/);
    const button = rule('.azns-like-button');
    assert.match(button, /pointer-events:auto/);
    assert.match(rule('.azns-heart'), /font-size:22\.5px/);
});

test('player has compact vertical spacing without changing iframe dimensions', () => {
    assert.match(rule('.azns.azns-player-embed'), /margin-block:var\(--azns-player-spacing,4px\)/);
    assert.doesNotMatch(rule('.azns.azns-player-embed'), /height|width|transform|padding/);
});

test('heart button stays transparent in all states without changing its dimensions', () => {
    const button = rule('.azns.azns-player-likes>.azns-like-slot>.azns-like-button');
    assert.match(button, /background:transparent !important/);
    assert.match(button, /box-shadow:none !important/);
    assert.doesNotMatch(button, /height|width|padding|transform/);
    assert.doesNotMatch(css, /--azns-heart-hover/);
    assert.match(rule('.azns.azns-player-likes>.azns-like-slot>.azns-like-button:focus-visible'), /outline:2px solid/);
});
