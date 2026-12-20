<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Registers dynamic Gutenberg blocks that reuse the existing shortcode renderer.
 */
final class AZNS_Blocks {
    private $stations;
    private $shortcodes;

    private const BLOCKS = [
        'azns/player' => 'azura_player',
        'azns/now-playing' => 'azura_nowplaying',
        'azns/playing-next' => 'azura_next_track',
        'azns/history' => 'azura_history',
        'azns/podcasts' => 'azura_podcasts',
        'azns/schedule' => 'azura_schedule',
        'azns/upcoming-show' => 'azura_upcoming_show',
        'azns/listeners' => 'azura_listeners',
        'azns/broadcast-mode' => 'azura_broadcast_mode',
        'azns/top-tracks' => 'azura_top_tracks',
    ];

    public function __construct($stations, $shortcodes) {
        $this->stations = $stations;
        $this->shortcodes = $shortcodes;
        add_action('init', [$this, 'register'], 5);
    }

    public function register() {
        if (!function_exists('register_block_type') || !function_exists('wp_register_script')) {
            return;
        }

        wp_register_script(
            'azns-blocks-editor',
            AZNS_URL . 'assets/js/blocks.js',
            ['wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor'],
            AZNS_VER,
            true
        );

        $station_options = [];
        foreach ($this->stations->all() as $station) {
            $station_options[] = [
                'label' => $station['name'] . ' (' . $station['shortcode'] . ')',
                'value' => $station['shortcode'],
            ];
        }

        wp_add_inline_script(
            'azns-blocks-editor',
            'window.AZNS_BLOCKS_CONFIG = ' . wp_json_encode(['stations' => $station_options]) . ';',
            'before'
        );

        foreach (self::BLOCKS as $block_name => $shortcode_tag) {
            $chart = $block_name === 'azns/top-tracks';
            $extra = $chart ? [
                'period' => ['type'=>'string','default'=>'7d'],
                'group' => ['type'=>'string','default'=>'track'],
                'chartStyle' => ['type'=>'string','default'=>'classic'],
                'showMovement' => ['type'=>'boolean','default'=>true],
                'showArt' => ['type'=>'boolean','default'=>true],
                'showVotes' => ['type'=>'boolean','default'=>true],
                'showFilters' => ['type'=>'boolean','default'=>true],
            ] : ($block_name === 'azns/player' ? ['sticky'=>['type'=>'boolean','default'=>false]] : []);
            register_block_type($block_name, [
                'api_version' => 2,
                'editor_script' => 'azns-blocks-editor',
                'attributes' => [
                    'station' => [
                        'type' => 'string',
                        'default' => $chart ? 'all' : '',
                    ],
                    'limit' => [
                        'type' => 'number',
                        'default' => 10,
                    ],
                ] + $extra,
                'render_callback' => function ($attributes) use ($shortcode_tag, $block_name) {
                    $attributes = is_array($attributes) ? $attributes : [];
                    $raw_station = $attributes['station'] ?? ($block_name === 'azns/top-tracks' ? 'all' : '');
                    $station = is_scalar($raw_station) ? sanitize_title((string) $raw_station) : '';
                    $raw_limit = $attributes['limit'] ?? 10;
                    $limit = is_numeric($raw_limit) ? (int) $raw_limit : 10;

                    $render_attributes = [
                        'station' => $station,
                        'limit' => max(1, min(50, $limit)),
                    ];
                    if ($block_name === 'azns/history') {
                        $render_attributes['native'] = true;
                    }

                    if ($block_name === 'azns/player') $render_attributes['sticky'] = ($attributes['sticky'] ?? false) === true ? 'yes' : 'no';
                    if ($block_name === 'azns/top-tracks') {
                        $render_attributes['period'] = AZNS_Likes::chart_period($attributes['period'] ?? '7d');
                        $render_attributes['group'] = AZNS_Likes::chart_group($attributes['group'] ?? 'track');
                        $render_attributes['chart_style'] = in_array($attributes['chartStyle'] ?? '', ['compact','bars'],true) ? $attributes['chartStyle'] : 'classic';
                        $render_attributes['show_movement'] = ($attributes['showMovement'] ?? true) === false ? 'no' : 'yes';
                        foreach (['showArt'=>'show_art','showVotes'=>'show_votes','showFilters'=>'show_filters'] as $block_attr=>$shortcode_attr) {
                            $render_attributes[$shortcode_attr] = ($attributes[$block_attr] ?? true) === false ? 'no' : 'yes';
                        }
                    }

                    return $this->shortcodes->render($render_attributes, '', $shortcode_tag);
                },
            ]);
        }
    }
}
