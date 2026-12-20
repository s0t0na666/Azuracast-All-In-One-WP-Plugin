<?php
if (!defined('ABSPATH')) { exit; }

final class AZNS_Shortcodes {
    private $stations;

    public const CATALOG = [
        'Player & history' => [
            'azura_top_tracks' => ['Top Tracks', 'Rank tracks by listener votes. Supports limit, period and station.'],
            'azura_player' => ['Player', 'Embed the AzuraCast radio player. Use sticky="yes" for seamless native + mini player; player="iframe" retains the official embed.'],
            'azura_history' => ['History', 'Embed recently played tracks. Use the Gutenberg History block for a configurable track limit.'],
        ],
        'Live information' => [
            'azura_nowplaying' => ['Now Playing', 'Display the current track.'],
            'azura_next_track' => ['Playing Next', 'Display the next track when available.'],
            'azura_listeners' => ['Listener Count', 'Display the current listener count.'],
            'azura_broadcast_mode' => ['Broadcast Mode', 'Show whether the station is live or using AutoDJ.'],
        ],
        'Podcasts & schedule' => [
            'azura_podcasts' => ['Podcasts', 'Embed the AzuraCast podcast list.'],
            'azura_schedule' => ['Schedule', 'Embed the station’s broadcast schedule.'],
            'azura_upcoming_show' => ['Upcoming Show', 'Display the next scheduled show.'],
        ],
    ];
    public const LEGACY_TAGS = ['azuracast_playing_next', 'azura_playing_next'];

    public function __construct($stations, $api) {
        $this->stations = $stations;
        $tags = array_merge(...array_map('array_keys', array_values(self::CATALOG)));
        foreach (array_merge($tags, self::LEGACY_TAGS) as $tag) {
            add_shortcode($tag, [$this, 'render']);
        }
    }

    public function render($attributes, $content = '', $tag = '') {
        $attributes = shortcode_atts(['station' => '', 'limit' => 10, 'native' => false, 'show_likes' => 'yes', 'period' => '7d', 'show_filters' => 'yes', 'show_art' => 'yes', 'show_votes' => 'yes', 'theme' => '', 'sticky' => '', 'player' => 'auto', 'group' => 'track', 'chart_style' => 'classic', 'show_movement' => 'yes'], (array) $attributes, $tag);
        if ($tag === 'azura_top_tracks') return $this->render_charts($attributes);
        $station = $this->stations->get($attributes['station']);
        if (!$station) { return current_user_can('manage_options') ? '<p>Configure an AzuraCast station first.</p>' : ''; }

        $type = match ($tag) {
            'azura_player' => 'player',
            'azura_history' => 'history',
            'azura_podcasts' => 'podcasts',
            'azura_schedule' => 'schedule',
            'azura_upcoming_show' => 'upcoming',
            'azura_listeners' => 'listeners',
            'azura_broadcast_mode' => 'broadcast',
            'azura_next_track', 'azuracast_playing_next', 'azura_playing_next' => 'next',
            default => 'nowplaying',
        };

        static $counter = 0;
        $id = 'azns-' . (++$counter) . '-' . wp_generate_password(4, false, false);
        wp_enqueue_style('azns');

        $settings = $type === 'player' ? get_option(AZNS_Stations::OPT, []) : [];
        $sticky = $type === 'player' && ($attributes['sticky'] === 'yes' || ($attributes['sticky'] === '' && !empty($settings['sticky_player'])));
        // Auto selects the shared-audio player when seamless sticky is requested.
        // The official iframe remains available with player="iframe".
        if ($type === 'player' && ($attributes['player'] === 'native' || ($sticky && $attributes['player'] !== 'iframe'))) {
            return $this->render_native($id, $station, $attributes) . $this->render_sticky($id . '-sticky', $id, $station, $attributes, true, $sticky);
        }

        $native_history = ($type === 'history' && in_array($attributes['native'], [true, 1, '1', 'true'], true));

        if (in_array($type, ['player', 'history', 'podcasts', 'schedule'], true) && !$native_history) {
            $public_base = trailingslashit($station['url']) . 'public/' . rawurlencode($station['shortcode']);
            $heights = [
                'player' => 150,
                'history' => 300,
                'podcasts' => 400,
                'schedule' => 800,
            ];
            $paths = [
                'player' => '/embed',
                'history' => '/history',
                'podcasts' => '/podcasts',
                'schedule' => '/schedule/embed',
            ];
            $query = ['theme' => $station['theme']];
            if ($type === 'podcasts') { $query = ['embed' => 'true', 'theme' => $station['theme']]; }
            $embed_url = add_query_arg($query, $public_base . $paths[$type]);
            $height = $heights[$type];
            $titles = [
                'player' => 'radio player',
                'history' => 'recent playback history',
                'podcasts' => 'podcasts',
                'schedule' => 'broadcast schedule',
            ];
            $html = '<div id="' . esc_attr($id) . '" class="azns azns-' . esc_attr($type) . '-embed">';
            $html .= '<iframe src="' . esc_url($embed_url) . '" title="' . esc_attr($station['name'] . ' ' . $titles[$type]) . '" frameborder="0" allowtransparency="true" loading="lazy" style="display:block;width:100%;min-height:' . $height . 'px;height:' . $height . 'px;border:0" allow="autoplay"></iframe>';
            if ($type === 'player' && class_exists('AZNS_Likes') && AZNS_Likes::enabled($station) && $attributes['show_likes'] !== 'no') {
                $s = AZNS_Likes::settings();
                $config = [
                    'server' => $station['url'], 'shortcode' => $station['shortcode'],
                    'rest' => rest_url('azns/v1/station/' . rawurlencode($station['shortcode']) . '/'),
                    'likes' => $this->likes_urls(),
                ];
                $this->register_config($id, $config);
                // The heart overlays the unmodified, full-width iframe without participating in its layout.
                $html = str_replace('class="azns azns-player-embed"', 'class="azns azns-player-embed azns-player-likes azns-' . esc_attr($station['theme']) . ' azns-like-' . esc_attr($s['position']) . '" data-type="likes" style="--azns-heart:' . esc_attr($s['color']) . '"', $html);
                $html .= '<div class="azns-like-slot"><button type="button" class="azns-like-button" style="background:transparent !important;box-shadow:none !important;-webkit-tap-highlight-color:transparent" aria-label="Like current track" aria-pressed="false" disabled><span class="azns-heart" aria-hidden="true" style="color:' . esc_attr($s['color']) . ' !important;background:transparent !important;box-shadow:none !important">♡</span></button><small class="azns-status azns-like-feedback" role="status">Loading track…</small></div>';
                if ($station['css'] !== '') $html .= '<style>' . wp_strip_all_tags($station['css']) . '</style>';
            }
            $html .= '</div>';
            // Preserve the exact public embed markup. Sticky is separate and hidden until scrolling.
            if ($sticky) $html .= $this->render_sticky($id . '-sticky', $id, $station, $attributes);
            return $html;
        }

        wp_enqueue_script('azns');
        $config = [
            'server' => $station['url'],
            'shortcode' => $station['shortcode'],
            'rest' => rest_url('azns/v1/station/' . rawurlencode($station['shortcode']) . '/'),
            'art' => $station['art'],
        ];
        if ($type === 'broadcast') {
            $config['liveLabel'] = $station['live_label'] ?? AZNS_Stations::DISPLAY_LABELS['live_label'];
            $config['autodjLabel'] = $station['autodj_label'] ?? AZNS_Stations::DISPLAY_LABELS['autodj_label'];
        }
        if ($type === 'upcoming') {
            $config['upcomingLabel'] = $station['upcoming_label'] ?? AZNS_Stations::DISPLAY_LABELS['upcoming_label'];
        }
        wp_add_inline_script('azns', 'window.AZNS=window.AZNS||{};window.AZNS[' . wp_json_encode($id) . ']=' . wp_json_encode($config, JSON_HEX_TAG) . ';', 'before');

        $html = '<section id="' . esc_attr($id) . '" class="azns azns-' . esc_attr($type) . ' azns-' . esc_attr($station['theme']) . '" data-type="' . esc_attr($type) . '" data-limit="' . max(1, min(50, absint($attributes['limit']))) . '">';
        if ($type === 'history') {
            $html .= '<ol class="azns-history" aria-live="polite" aria-atomic="true"></ol>';
        } elseif ($type === 'upcoming') {
            $html .= '<div class="azns-upcoming" aria-live="polite" aria-atomic="true"></div>';
        } elseif ($type === 'next') {
            $html .= '<div class="azns-next" aria-live="polite" aria-atomic="true"></div>';
        } elseif (in_array($type, ['listeners', 'broadcast'], true)) {
            $html .= '<div class="azns-indicator" aria-live="polite" aria-atomic="true"></div>';
        } else {
            $html .= '<div class="azns-current" aria-live="polite" aria-atomic="true"></div>';
        }
        $html .= '<small class="azns-status" role="status" aria-atomic="true">Loading ' . esc_html($station['name']) . '…</small>';
        $html .= '</section>';

        // Custom CSS is an administrator-controlled field and applies only to WordPress-rendered components.
        if ($station['css'] !== '') { $html .= '<style>' . wp_strip_all_tags($station['css']) . '</style>'; }
        return $html;
    }

    private function render_native($id, $station, $attributes) {
        $settings = class_exists('AZNS_Likes') ? AZNS_Likes::settings() : [];
        $heart = $settings['color'] ?? '#e54870';
        $position = ($settings['position'] ?? 'top') === 'bottom' ? 'bottom' : 'top';
        $html = '<section id="' . esc_attr($id) . '" class="azns azns-native-player azns-' . esc_attr($station['theme']) . ' azns-like-' . esc_attr($position) . '" aria-label="' . esc_attr($station['name'] . ' radio player') . '" style="--azns-heart:' . esc_attr($heart) . '">';
        $html .= '<div class="azns-native-art"><img alt="" hidden decoding="async" referrerpolicy="no-referrer"></div>';
        $html .= '<div class="azns-native-meta"><strong class="azns-native-title">Loading track…</strong><span class="azns-native-artist"></span><div class="azns-native-timeline"><small class="azns-native-elapsed">—</small><div class="azns-native-progress" role="progressbar" aria-label="Track progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div><small class="azns-native-duration">—</small></div></div>';
        $html .= '<button type="button" class="azns-native-play" aria-label="Play radio" disabled style="background:var(--sp-play-bg) !important;color:var(--sp-play-fg) !important;box-shadow:var(--sp-play-shadow) !important;border-color:var(--sp-play-border) !important"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path class="azns-native-icon-play" d="M9 5.5 19 12 9 18.5Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><g class="azns-native-icon-pause" fill="currentColor"><rect x="7" y="5" width="4" height="14" rx="1.5"/><rect x="14" y="5" width="4" height="14" rx="1.5"/></g></svg></button>';
        $html .= '<label class="azns-native-volume"><svg viewBox="0 0 24 24" width="19" height="19" aria-hidden="true" focusable="false"><path d="M3 9v6h4l5 4V5L7 9H3Z" fill="currentColor"/><path d="M15 8a6 6 0 0 1 0 8m3-11a10 10 0 0 1 0 14" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg><input type="range" min="0" max="1" step="0.01" value="1" aria-label="Volume"></label>';
        $html .= '<div class="azns-like-slot azns-native-like" hidden><button type="button" class="azns-like-button" aria-label="Like current track" aria-pressed="false" disabled style="background:transparent !important;box-shadow:none !important"><span class="azns-heart" aria-hidden="true" style="color:' . esc_attr($heart) . ' !important;background:transparent !important;box-shadow:none !important">♡</span></button><small class="azns-status azns-like-feedback" role="status"></small></div>';
        $html .= '<small class="azns-native-status" role="status"></small></section>';
        if ($station['css'] !== '') $html .= '<style>' . wp_strip_all_tags($station['css']) . '</style>';
        return $html;
    }

    private function render_sticky($id, $player_id, $station, $attributes, $native = false, $dock = true) {
        $options = [];
        $likes_settings = class_exists('AZNS_Likes') ? AZNS_Likes::settings() : [];
        foreach ($this->stations->all() as $item) {
            $config = [
                'server' => $item['url'], 'shortcode' => $item['shortcode'],
                'name' => $item['name'], 'theme' => $item['theme'],
                'rest' => rest_url('azns/v1/station/' . rawurlencode($item['shortcode']) . '/'),
            ];
            if ($attributes['show_likes'] !== 'no' && class_exists('AZNS_Likes') && AZNS_Likes::enabled($item)) {
                $config['likes'] = $this->likes_urls();
            }
            $options[] = $config;
        }
        $this->register_config($id, ['stations' => $options, 'initial' => $station['shortcode'], 'native' => $native, 'dock' => $dock, 'palette' => AZNS_Stations::palette(get_option(AZNS_Stations::OPT, [])['sticky_palette'] ?? [])]);
        wp_enqueue_script('azns-sticky');
        $heart = $likes_settings['color'] ?? '#e54870';
        $html = '<div id="' . esc_attr($id) . '" class="azns-sticky-anchor" data-player-id="' . esc_attr($player_id) . '" hidden><audio class="azns-sticky-audio" preload="none" hidden></audio>';
        $html .= '<section class="azns azns-sticky-panel azns-' . esc_attr($station['theme']) . '" aria-label="Mini radio player" hidden style="--azns-heart:' . esc_attr($heart) . '">';
        $html .= '<div class="azns-sticky-progress" role="progressbar" aria-label="Track progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>';
        $html .= '<div class="azns-sticky-station"><select aria-label="Radio station">';
        foreach ($options as $option) {
            $html .= '<option value="' . esc_attr($option['shortcode']) . '"' . ($option['shortcode'] === $station['shortcode'] ? ' selected' : '') . '>' . esc_html($option['name']) . '</option>';
        }
        $html .= '</select></div><div class="azns-sticky-track"><div class="azns-sticky-disc"><img alt="" hidden decoding="async" referrerpolicy="no-referrer"></div>';
        $html .= '<div class="azns-sticky-meta"><strong class="azns-sticky-title">Loading track…</strong><span class="azns-sticky-artist"></span><small class="azns-sticky-time">— / —</small></div></div>';
        $html .= '<button type="button" class="azns-sticky-play" aria-label="Play radio" disabled style="background:var(--sp-play-bg) !important;color:var(--sp-play-fg) !important;box-shadow:var(--sp-play-shadow) !important;border-color:var(--sp-play-border) !important"><svg class="azns-sticky-glyph" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path class="azns-sticky-icon-play" d="M9 5.5 19 12 9 18.5Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><g class="azns-sticky-icon-pause" fill="currentColor"><rect x="7" y="5" width="4" height="14" rx="1.5"/><rect x="14" y="5" width="4" height="14" rx="1.5"/></g></svg></button>';
        $html .= '<div class="azns-sticky-controls"><div class="azns-sticky-like" hidden><button type="button" class="azns-like-button" aria-label="Like current track" aria-pressed="false" disabled style="background:transparent !important;box-shadow:none !important"><span class="azns-heart" aria-hidden="true" style="color:' . esc_attr($heart) . ' !important;background:transparent !important;box-shadow:none !important">♡</span></button><small class="azns-status azns-like-feedback" role="status"></small></div>';
        $html .= '<label class="azns-sticky-volume"><svg viewBox="0 0 24 24" width="19" height="19" aria-hidden="true" focusable="false"><path d="M3 9v6h4l5 4V5L7 9H3Z" fill="currentColor"/><path d="M15 8a6 6 0 0 1 0 8m3-11a10 10 0 0 1 0 14" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg><input type="range" min="0" max="1" step="0.01" value="1" aria-label="Volume"></label><button type="button" class="azns-sticky-dismiss" aria-label="Close mini player" hidden>×</button></div>';
        $html .= '<small class="azns-sticky-status" role="status"></small></section>';
        // When likes are disabled the original iframe has no custom CSS block.
        if (!$native && $station['css'] !== '' && (!class_exists('AZNS_Likes') || !AZNS_Likes::enabled($station) || $attributes['show_likes'] === 'no')) {
            $html .= '<style>' . wp_strip_all_tags($station['css']) . '</style>';
        }
        $html .= '</div>';
        return $html;
    }

    private function likes_urls() {
        return array_combine(['session', 'state', 'vote', 'charts'], array_map(
            static fn($route) => rest_url('azns/v1/likes/' . $route), ['session', 'state', 'vote', 'charts']
        ));
    }

    private function register_config($id, $config) {
        wp_enqueue_script('azns');
        wp_add_inline_script('azns', 'window.AZNS=window.AZNS||{};window.AZNS[' . wp_json_encode($id) . ']=' . wp_json_encode($config, JSON_HEX_TAG) . ';', 'before');
    }

    private function render_charts($attributes) {
        if (!class_exists('AZNS_Likes') || !AZNS_Likes::settings()['enabled']) return '';
        $all = $attributes['station'] === 'all';
        $station = $all ? null : $this->stations->get($attributes['station']);
        if (!$all && (!$station || !AZNS_Likes::enabled($station))) return '';
        $id = 'azns-charts-' . wp_generate_password(12, false, false);
        $period = AZNS_Likes::chart_period($attributes['period']);
        $group = AZNS_Likes::chart_group($attributes['group']);
        $style = in_array($attributes['chart_style'], ['compact','bars'],true) ? $attributes['chart_style'] : 'classic';
        $theme = in_array($attributes['theme'], ['dark', 'light'], true) ? $attributes['theme'] : ($station['theme'] ?? 'dark');
        wp_enqueue_style('azns');
        $this->register_config($id, [
            'shortcode' => $all ? 'all' : $station['shortcode'], 'likes' => $this->likes_urls(),
            'art' => $attributes['show_art'] !== 'no', 'showVotes' => $attributes['show_votes'] !== 'no',
            'period' => $period, 'group' => $group, 'movement' => $attributes['show_movement'] !== 'no', 'chartStyle' => $style,
        ]);
        $html = '<section id="' . esc_attr($id) . '" class="azns azns-charts azns-chart-' . esc_attr($style) . ' azns-' . esc_attr($theme) . '" data-type="charts" data-limit="' . max(1, min(50, absint($attributes['limit']))) . '">';
        if ($attributes['show_filters'] !== 'no') {
            $html .= '<label>Period <select class="azns-chart-period">';
            foreach (['24h'=>'Last 24 hours','7d'=>'Last 7 days','30d'=>'Last 30 days','90d'=>'Last 90 days','365d'=>'Last year','last-week'=>'Previous calendar week (UTC)','last-month'=>'Previous calendar month (UTC)','all'=>'All time'] as $value => $label) {
                $html .= '<option value="' . esc_attr($value) . '"' . ($period === $value ? ' selected' : '') . '>' . esc_html($label) . '</option>';
            }
            $html .= '</select></label>';
        }
        $html .= '<ol class="azns-chart-list"></ol><small class="azns-status" role="status">Loading top tracks…</small></section>';
        if ($station && $station['css'] !== '') $html .= '<style>' . wp_strip_all_tags($station['css']) . '</style>';
        return $html;
    }
}
