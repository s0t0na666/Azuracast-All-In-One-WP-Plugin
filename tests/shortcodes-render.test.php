<?php
/**
 * CLI tests for shortcode rendering, embed URLs and accessibility attributes.
 * WordPress APIs are stubbed; this file is not loaded by WordPress itself.
 */
define('ABSPATH', __DIR__ . '/');

$GLOBALS['azns_shortcode_test_registered'] = [];
$GLOBALS['azns_shortcode_test_enqueued'] = [];
$GLOBALS['azns_shortcode_test_inline'] = [];

function add_shortcode($tag, $callback) {
    $GLOBALS['azns_shortcode_test_registered'][$tag] = $callback;
}
function shortcode_atts($pairs, $atts, $shortcode = '') {
    return array_merge($pairs, is_array($atts) ? $atts : []);
}
function current_user_can($capability) {
    return false;
}
function wp_generate_password($length = 12, $special_chars = true, $extra_special_chars = false) {
    return 'abcd';
}
function wp_enqueue_style($handle) {
    $GLOBALS['azns_shortcode_test_enqueued'][] = 'style:' . $handle;
}
function wp_enqueue_script($handle) {
    $GLOBALS['azns_shortcode_test_enqueued'][] = 'script:' . $handle;
}
function rest_url($path = '') {
    return '/wp-json/' . ltrim((string) $path, '/');
}
function wp_json_encode($value, $flags = 0) {
    return json_encode($value, $flags);
}
function wp_add_inline_script($handle, $data, $position = 'after') {
    $GLOBALS['azns_shortcode_test_inline'][] = [$handle, $data, $position];
    return true;
}
function esc_attr($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function esc_html($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function esc_url($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function trailingslashit($value) {
    return rtrim((string) $value, '/') . '/';
}
function add_query_arg($args, $url) {
    return $url . '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986);
}
function absint($value) {
    return abs((int) $value);
}
function wp_strip_all_tags($value) {
    return strip_tags((string) $value);
}

final class AZNS_Test_Shortcode_Stations {
    private $station = [
        'name' => 'Test Radio',
        'url' => 'https://radio.example.test/base-path',
        'shortcode' => 'test_station',
        'theme' => 'dark',
        'css' => '',
        'art' => true,
        'live_label' => 'In the studio',
    ];

    public function all() { return ['test_station'=>$this->station,'other_station'=>$this->get('other_station')]; }
    public function get($identifier = '') {
        if ($identifier === '' || $identifier === 'test_station') return $this->station;
        if ($identifier === 'other_station') return array_replace($this->station, ['shortcode'=>'other_station','theme'=>'light','css'=>'.azns-heart {color:red !important}']);
        return null;
    }
}

require_once __DIR__ . '/../includes/class-azns-stations.php';
require_once __DIR__ . '/../includes/class-azns-shortcodes.php';

function azns_shortcode_assert($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

$shortcodes = new AZNS_Shortcodes(new AZNS_Test_Shortcode_Stations(), null);
azns_shortcode_assert(
    isset($GLOBALS['azns_shortcode_test_registered']['azura_nowplaying'])
        && isset($GLOBALS['azns_shortcode_test_registered']['azura_next_track'])
        && isset($GLOBALS['azns_shortcode_test_registered']['azura_listeners'])
        && isset($GLOBALS['azns_shortcode_test_registered']['azura_broadcast_mode'])
        && isset($GLOBALS['azns_shortcode_test_registered']['azura_upcoming_show']),
    'The existing and new public shortcode tags must be registered.'
);

$shortcodes->render([], '', 'azura_broadcast_mode');
$inline = end($GLOBALS['azns_shortcode_test_inline']);
azns_shortcode_assert(
    str_contains($inline[1], '"liveLabel":"In the studio"')
        && str_contains($inline[1], '"autodjLabel":"AutoDJ"'),
    'Broadcast Mode must use custom labels with defaults for unset modes.'
);
$GLOBALS['azns_shortcode_test_enqueued'] = [];

$current = $shortcodes->render([], '', 'azura_nowplaying');
azns_shortcode_assert(strpos($current, 'data-type="nowplaying"') !== false, 'Now Playing must render the expected widget type.');
azns_shortcode_assert(
    strpos($current, 'class="azns-current" aria-live="polite" aria-atomic="true"') !== false,
    'Now Playing metadata must be exposed as an atomic polite live region.'
);

$next = $shortcodes->render(['station' => 'test_station'], '', 'azura_next_track');
azns_shortcode_assert(strpos($next, 'data-type="next"') !== false, 'Playing Next must render the expected widget type.');
azns_shortcode_assert(
    strpos($next, 'class="azns-next" aria-live="polite" aria-atomic="true"') !== false,
    'Playing Next metadata must be exposed as an atomic polite live region.'
);

$upcoming = $shortcodes->render([], '', 'azura_upcoming_show');
azns_shortcode_assert(
    strpos($upcoming, 'data-type="upcoming"') !== false
        && strpos($upcoming, '<div class="azns-upcoming" aria-live="polite" aria-atomic="true"></div>') !== false
        && strpos($upcoming, '<iframe') === false,
    'The Upcoming Show shortcode must render a native component that loads public schedule data.'
);

$listeners = $shortcodes->render([], '', 'azura_listeners');
azns_shortcode_assert(
    strpos($listeners, 'class="azns-indicator" aria-live="polite" aria-atomic="true"') !== false,
    'Listener count must be exposed as an atomic polite live region.'
);

azns_shortcode_assert(
    in_array('script:azns', $GLOBALS['azns_shortcode_test_enqueued'], true),
    'Native widgets must enqueue the frontend script.'
);
$GLOBALS['azns_shortcode_test_enqueued'] = [];
$player = $shortcodes->render([], '', 'azura_player');
azns_shortcode_assert(
    $GLOBALS['azns_shortcode_test_enqueued'] === ['style:azns'],
    'An iframe-only embed must enqueue the stylesheet without the native frontend script.'
);
azns_shortcode_assert(
    strpos($player, 'https://radio.example.test/base-path/public/test_station/embed?theme=dark') !== false,
    'The official Player iframe must retain the configured AzuraCast base path and station shortcode.'
);
azns_shortcode_assert(strpos($player, 'loading="lazy"') !== false, 'AzuraCast public-page embeds must load lazily.');

$history_embed = $shortcodes->render(['station' => 'test_station'], '', 'azura_history');
azns_shortcode_assert(
    strpos($history_embed, 'https://radio.example.test/base-path/public/test_station/history?theme=dark') !== false
        && strpos($history_embed, '<iframe') !== false,
    'The existing History shortcode must continue to use the official AzuraCast public-page embed.'
);

$history_block = $shortcodes->render([
    'station' => 'test_station',
    'limit' => 5,
    'native' => true,
], '', 'azura_history');
azns_shortcode_assert(
    strpos($history_block, 'data-type="history"') !== false
        && strpos($history_block, 'data-limit="5"') !== false
        && strpos($history_block, '<ol class="azns-history" aria-live="polite" aria-atomic="true"></ol>') !== false
        && strpos($history_block, '<iframe') === false,
    'The Gutenberg History renderer must output a native history list and preserve its configured limit.'
);

$missing = $shortcodes->render(['station' => 'unknown_station'], '', 'azura_next_track');
azns_shortcode_assert($missing === '', 'A shortcode with an unknown station must not render frontend error details.');

echo "Shortcode rendering and accessibility tests passed.\n";

// Production loads the likes module even when the feature is disabled.
function get_option($name, $default = false) { return $GLOBALS['likes_options'][$name] ?? $default; }
function sanitize_title($value) { return strtolower(trim($value)); }
function sanitize_hex_color($value) { return preg_match('/^#[a-f0-9]{6}$/i', $value) ? $value : null; }
require_once __DIR__ . '/../includes/class-azns-likes.php';
$GLOBALS['likes_options'] = [];
azns_shortcode_assert(!str_contains($shortcodes->render([], '', 'azura_player'), 'azns-like-button'), 'Upgrade must not enable voting by default.');
$GLOBALS['likes_options'][AZNS_Likes::OPT] = ['enabled'=>1,'stations'=>['test_station','other_station'],'color'=>'#12a7cc'];
$GLOBALS['likes_options'][AZNS_Likes::OPT]['hover_color'] = '#8f2447';
azns_shortcode_assert(AZNS_Likes::settings()['color'] === '#12a7cc' && !array_key_exists('hover_color', AZNS_Likes::settings()), 'Existing hover settings must be ignored while preserving the selected normal color.');
$player_likes = $shortcodes->render([], '', 'azura_player');
$other_player = $shortcodes->render(['station'=>'other_station'], '', 'azura_player');
foreach ([$player_likes,$other_player] as $rendered) azns_shortcode_assert(str_contains($rendered,'class="azns-heart" aria-hidden="true" style="color:#12a7cc !important;background:transparent !important;box-shadow:none !important"'), 'Saved heart color must apply to every individual player, including station custom CSS.');

foreach ([$player_likes,$other_player] as $rendered) azns_shortcode_assert(str_contains($rendered, 'class="azns-like-button" style="background:transparent !important;box-shadow:none !important;') && !str_contains($rendered,'#8f2447'), 'Legacy hover color may not paint either player background.');

azns_shortcode_assert(str_contains($player_likes, 'azns-player-likes azns-dark azns-like-top') && str_contains($player_likes, 'azns-like-button') && str_contains($player_likes, '<iframe'), 'Enabled player embeds integrate the controls within their wrapper.');
azns_shortcode_assert(!str_contains($shortcodes->render(['show_likes'=>'no'], '', 'azura_player'), 'azns-like-button'), 'Individual embeds can opt out.');
$chart = $shortcodes->render(['station'=>'all','limit'=>5,'period'=>'30d'], '', 'azura_top_tracks');
azns_shortcode_assert(str_contains($chart, 'data-type="charts" data-limit="5"') && str_contains($chart, 'value="30d" selected'), 'Top track shortcode supports filters and a custom limit.');

azns_shortcode_assert(!str_contains($player_likes, 'azns-like-track') && !str_contains($player_likes, 'azns-like-count'), 'Only the heart is visible in the player control slot.');
preg_match('~<iframe[^>]*></iframe>~', $player, $plain_iframe);
preg_match('~<iframe[^>]*></iframe>~', $player_likes, $likes_iframe);
azns_shortcode_assert(!empty($plain_iframe[0]) && $plain_iframe[0] === $likes_iframe[0], 'Enabling likes must preserve the original iframe markup, width and height.');

$sticky = $shortcodes->render(['sticky'=>'yes','player'=>'iframe'], '', 'azura_player');
azns_shortcode_assert(substr_count($sticky,'<audio') === 1 && substr_count($sticky,'<iframe') === 1 && str_contains($sticky,'azns-sticky-anchor') && str_contains($sticky,'azns-sticky-dismiss'), 'Opt-in must retain the public iframe and add separate native audio.');
preg_match('~<iframe[^>]*></iframe>~', $sticky, $sticky_iframe);
azns_shortcode_assert($sticky_iframe[0] === $likes_iframe[0], 'Sticky must preserve original iframe source and dimensions exactly.');
$inline_public = strstr($sticky, '<div id="', false);
$inline_public = substr($inline_public, 0, strpos($inline_public, '<div id="', 1));
azns_shortcode_assert(preg_replace('/id="azns-[^"]+"/', 'id="same"', $inline_public, 1) === preg_replace('/id="azns-[^"]+"/', 'id="same"', $player_likes, 1), 'Public player markup including Like must be identical with sticky on or off.');
$sticky_config = implode("\n", array_column(array_slice($GLOBALS['azns_shortcode_test_inline'], -2), 1));
azns_shortcode_assert(str_contains($sticky,'value="other_station"') && str_contains($sticky_config,'"initial":"test_station"') && str_contains($sticky_config,'"shortcode":"other_station"'), 'Station selector must include configured stations and start on requested station.');
$native = $shortcodes->render(['sticky'=>'yes'], '', 'azura_player');
$native_config = end($GLOBALS['azns_shortcode_test_inline'])[1];
azns_shortcode_assert(substr_count($native,'<audio') === 1 && !str_contains($native,'<iframe') && str_contains($native,'azns-native-player') && str_contains($native_config,'"native":true') && str_contains($native_config,'"dock":true'), 'Seamless sticky mode must use one native stream and public-style inline view.');
$inline_only = $shortcodes->render(['player'=>'native','sticky'=>'no'], '', 'azura_player');
$inline_only_config = end($GLOBALS['azns_shortcode_test_inline'])[1];
azns_shortcode_assert(str_contains($inline_only,'azns-native-player') && str_contains($inline_only_config,'"dock":false'), 'Standalone native player disables sticky docking.');
$GLOBALS['likes_options'][AZNS_Stations::OPT] = ['sticky_player'=>true];
azns_shortcode_assert(str_contains($shortcodes->render([], '', 'azura_player'), '<audio'), 'Site default must enable native player.');
azns_shortcode_assert(!str_contains($shortcodes->render(['sticky'=>'no'], '', 'azura_player'), 'azns-sticky-anchor'), 'Explicit opt-out must retain the official iframe.');
azns_shortcode_assert(str_contains($shortcodes->render(['sticky'=>'yes','show_likes'=>'no'], '', 'azura_player'), 'azns-sticky-like" hidden'), 'Native player must initially hide heart until enabled for selected station.');
unset($GLOBALS['likes_options'][AZNS_Stations::OPT]);
azns_shortcode_assert(!str_contains($player_likes,'azns-sticky-anchor'), 'Sticky mode must be opt-in.');
// Optional temporary fixture for real-browser regression testing in CI.
if ($fixture = getenv('AZNS_HOVER_FIXTURE')) {
    file_put_contents($fixture, $player_likes . $other_player);
    file_put_contents($fixture . '.sticky', $sticky);
    file_put_contents($fixture . '.sticky.config', $sticky_config);
    file_put_contents($fixture . '.native', $native);
    file_put_contents($fixture . '.native.config', $native_config);
}
