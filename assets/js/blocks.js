(() => {
    'use strict';

    if (!window.wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components) {
        return;
    }

    const { registerBlockType } = wp.blocks;
    const { createElement, Fragment } = wp.element;
    const { InspectorControls, useBlockProps } = wp.blockEditor;
    const { PanelBody, SelectControl, RangeControl, Placeholder, ToggleControl } = wp.components;

    const stationOptions = [
        { label: 'Use default station', value: '' },
        ...((window.AZNS_BLOCKS_CONFIG && Array.isArray(window.AZNS_BLOCKS_CONFIG.stations))
            ? window.AZNS_BLOCKS_CONFIG.stations
            : []),
    ];

    const definitions = [
        {
            name: 'azns/player',
            title: 'AzuraCast Player',
            description: 'Embed the official AzuraCast player.',
            icon: 'controls-volumeon',
            preview: 'The official AzuraCast player is rendered on the published page.',
        },
        {
            name: 'azns/now-playing',
            title: 'AzuraCast Now Playing',
            description: 'Show the current track and live DJ information.',
            icon: 'format-audio',
            preview: 'Current track information is rendered on the published page.',
        },
        {
            name: 'azns/playing-next',
            title: 'AzuraCast Playing Next',
            description: 'Show the next queued track from AzuraCast.',
            icon: 'playlist-audio',
            preview: 'The next queued track is rendered on the published page.',
        },
        {
            name: 'azns/history',
            title: 'AzuraCast History',
            description: 'Show recent tracks reported by AzuraCast.',
            icon: 'list-view',
            preview: 'A WordPress-rendered list of recent station tracks is shown on the published page.',
            hasLimit: true,
        },
        {
            name: 'azns/podcasts',
            title: 'AzuraCast Podcasts',
            description: 'Embed the station podcast listing.',
            icon: 'microphone',
            preview: 'The AzuraCast podcast listing is rendered on the published page.',
        },
        {
            name: 'azns/schedule',
            title: 'AzuraCast Schedule',
            description: 'Embed the station broadcast schedule.',
            icon: 'calendar',
            preview: 'The official AzuraCast schedule is rendered on the published page.',
        },
        {
            name: 'azns/upcoming-show',
            title: 'AzuraCast Upcoming Show',
            description: 'Show the next scheduled streamer or playlist from AzuraCast.',
            icon: 'clock',
            preview: 'The next schedule entry reported by AzuraCast is rendered on the published page.',
        },
        {
            name: 'azns/listeners',
            title: 'AzuraCast Listener Count',
            description: 'Show the current listener count reported by AzuraCast.',
            icon: 'groups',
            preview: 'The current listener count is rendered on the published page.',
        },
        {
            name: 'azns/broadcast-mode',
            title: 'AzuraCast Broadcast Mode',
            description: 'Show whether the station is using a live DJ or AutoDJ.',
            icon: 'radio',
            preview: 'Live DJ or AutoDJ mode is rendered on the published page.',
        },
        {
            name: 'azns/top-tracks',
            title: 'AzuraCast Top Tracks',
            description: 'Rank tracks by listener votes.',
            icon: 'chart-bar',
            preview: 'Track rankings are rendered on the published page.',
            hasLimit: true,
            chart: true,
        },
    ];

    const periods = [
        ['24h','Last 24 hours'], ['7d','Last 7 days'], ['30d','Last 30 days'],
        ['90d','Last 90 days'], ['365d','Last year'], ['last-week','Previous calendar week (UTC)'], ['last-month','Previous calendar month (UTC)'], ['all','All time'],
    ].map(([value,label]) => ({value,label}));

    definitions.forEach(definition => {
        registerBlockType(definition.name, {
            title: definition.title,
            description: definition.description,
            icon: definition.icon,
            category: 'widgets',
            attributes: {
                station: { type: 'string', default: definition.chart ? 'all' : '' },
                limit: { type: 'number', default: 10 },
                ...(definition.name === 'azns/player' ? {sticky:{type:'boolean',default:false}} : {}),
                ...(definition.chart ? {
                    period: {type:'string',default:'7d'},
                    group: {type:'string',default:'track'},
                    chartStyle: {type:'string',default:'classic'},
                    showMovement: {type:'boolean',default:true},
                    showArt: {type:'boolean',default:true},
                    showVotes: {type:'boolean',default:true},
                    showFilters: {type:'boolean',default:true},
                } : {}),
            },
            edit: props => {
                const options = definition.chart ? [{label:'All enabled stations',value:'all'}, ...stationOptions] : stationOptions;
                const selectedStation = options.find(option => option.value === props.attributes.station);
                const stationLabel = selectedStation ? selectedStation.label : 'Use default station';
                const controls = [
                    createElement(SelectControl, {
                        key: 'station',
                        label: 'AzuraCast station',
                        value: props.attributes.station ?? (definition.chart ? 'all' : ''),
                        options,
                        help: 'Choose a configured station or use the default station from plugin settings.',
                        onChange: value => props.setAttributes({ station: value }),
                    }),
                ];

                if (definition.hasLimit) {
                    controls.push(createElement(RangeControl, {
                        key: 'limit',
                        label: definition.chart ? 'Maximum tracks' : 'Maximum history entries',
                        value: props.attributes.limit || 10,
                        min: 1,
                        max: 50,
                        help: definition.chart ? 'Number of ranked tracks to display.' : 'AzuraCast may return fewer entries according to the station API history setting.',
                        onChange: value => props.setAttributes({ limit: value }),
                    }));
                }

                if (definition.name === 'azns/player') {
                    controls.push(createElement(ToggleControl,{key:'sticky',label:'Sticky player on scroll',
                        checked:props.attributes.sticky === true,onChange:value=>props.setAttributes({sticky:value}),
                        help:'Keep the original player visible after scrolling past it.'}));
                }
                if (definition.chart) {
                    controls.push(createElement(SelectControl, {
                        key:'period', label:'Chart period', value:props.attributes.period || '7d',
                        options:periods, onChange:value => props.setAttributes({period:value}),
                    }));
                    for (const [key,label,values] of [
                        ['group','Chart ranking',[['track','Tracks by station'],['combined','Combined tracks'],['artist','Artists']]],
                        ['chartStyle','Chart style',[['classic','Classic'],['compact','Compact'],['bars','Vote bars']]],
                    ]) controls.push(createElement(SelectControl,{key,label,value:props.attributes[key] || values[0][0],
                        options:values.map(([value,label])=>({value,label})),onChange:value=>props.setAttributes({[key]:value})}));
                    for (const [key,label] of [['showMovement','Show rank movement'],['showArt','Show artwork'],['showVotes','Show vote counts'],['showFilters','Show period filter']]) {
                        controls.push(createElement(ToggleControl, {
                            key,label,checked:props.attributes[key] !== false,
                            onChange:value => props.setAttributes({[key]:value}),
                        }));
                    }
                }
                return createElement(
                    Fragment,
                    null,
                    createElement(
                        InspectorControls,
                        null,
                        createElement(PanelBody, { title: 'AzuraCast settings', initialOpen: true }, ...controls)
                    ),
                    createElement(
                        'div',
                        useBlockProps(),
                        createElement(Placeholder, {
                            icon: definition.icon,
                            label: definition.title,
                            instructions: definition.preview,
                        }, createElement('p', null, 'Station: ' + stationLabel))
                    )
                );
            },
            save: () => null,
        });
    });
})();
