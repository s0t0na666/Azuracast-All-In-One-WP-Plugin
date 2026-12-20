const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'blocks.js'), 'utf8');

function createHarness() {
    const registered = {};
    const wp = {
        blocks: {
            registerBlockType: (name, settings) => { registered[name] = settings; },
        },
        element: {
            Fragment: 'Fragment',
            createElement: (type, props, ...children) => ({ type, props: props || {}, children }),
        },
        blockEditor: {
            InspectorControls: 'InspectorControls',
            useBlockProps: () => ({ className: 'wp-block-azns' }),
        },
        components: {
            PanelBody: 'PanelBody',
            SelectControl: 'SelectControl',
            RangeControl: 'RangeControl',
            Placeholder: 'Placeholder',
            ToggleControl: 'ToggleControl',
        },
    };
    const window = {
        wp,
        AZNS_BLOCKS_CONFIG: {
            stations: [{ label: 'Mugadavanje (mugadavanje)', value: 'mugadavanje' }],
        },
    };
    vm.runInNewContext(source, { window, wp }, { filename: 'blocks.js' });
    return registered;
}

test('registers all ten dynamic AzuraCast blocks', () => {
    const registered = createHarness();
    assert.deepEqual(Object.keys(registered).sort(), [
        'azns/broadcast-mode',
        'azns/history',
        'azns/listeners',
        'azns/now-playing',
        'azns/player',
        'azns/playing-next',
        'azns/podcasts',
        'azns/schedule',
        'azns/top-tracks',
        'azns/upcoming-show',
    ]);
    for (const block of Object.values(registered)) {
        assert.equal(block.category, 'widgets');
        assert.equal(block.save(), null);
        assert.equal(block.attributes.station.default, block === registered['azns/top-tracks'] ? 'all' : '');
    }
});

test('history block exposes a configurable entry limit', () => {
    const registered = createHarness();
    const history = registered['azns/history'];
    const tree = history.edit({
        attributes: { station: 'mugadavanje', limit: 15 },
        setAttributes() {},
    });
    assert.equal(tree.type, 'Fragment');
    const inspector = tree.children[0];
    const panel = inspector.children[0];
    assert.equal(panel.type, 'PanelBody');
    assert.equal(panel.props.title, 'AzuraCast settings');
    assert.equal(panel.children.some(child => child.type === 'RangeControl'), true);
});

test('non-history blocks do not expose the history limit control', () => {
    const registered = createHarness();
    const player = registered['azns/player'];
    const tree = player.edit({
        attributes: { station: '', limit: 10 },
        setAttributes() {},
    });
    const panel = tree.children[0].children[0];
    assert.equal(panel.children.some(child => child.type === 'RangeControl'), false);
});

test('Top Tracks block exposes all station, period, limit and display controls', () => {
    const block = createHarness()['azns/top-tracks'];
    const changes = [];
    const tree = block.edit({attributes:{station:'all',period:'30d',limit:5,showVotes:false},setAttributes:v=>changes.push(v)});
    const controls = tree.children[0].children[0].children;
    assert.equal(controls.length,9);
    assert.equal(controls[0].props.options[0].value,'all');
    assert.equal(controls[1].props.max,50);
    assert.equal(controls[2].props.value,'30d');
    assert.equal(controls[7].props.checked,false);
    controls[2].props.onChange('90d');
    controls[7].props.onChange(true);
    assert.equal(changes[0].period,'90d');
    assert.equal(changes[1].showVotes,true);
});
