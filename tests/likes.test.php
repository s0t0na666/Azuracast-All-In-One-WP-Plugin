<?php
/** CLI regression checks. DB and WordPress APIs are stubbed; run WordPress staging tests separately. */
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
define('MINUTE_IN_SECONDS', 60);
$options = ['azns_likes_schema' => '1', 'azns_likes_settings' => ['enabled' => 1, 'stations' => ['first', 'second']]];
$transients = [];
function add_action(...$args) {}
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function sanitize_title($v) { return strtolower(trim($v)); }
function sanitize_text_field($v) { return strip_tags($v); }
function sanitize_hex_color($v) { return preg_match('/^#[a-f0-9]{6}$/i', $v) ? $v : null; }
function esc_url_raw($v, $protocols) { return $v; }
function wp_salt($name) { return 'test-' . $name; }
function home_url() { return 'https://wp.example.test'; }
function wp_parse_url($v) { return parse_url($v); }
function get_transient($v) { return $GLOBALS['transients'][$v] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function rest_ensure_response($v) { return new Response($v); }
class WP_Error {
    public function __construct(public $code, public $message, public $data) {}
}
class Response {
    public $headers = [];
    public function __construct(public $data) {}
    public function header($k, $v) { $this->headers[$k] = $v; }
}
class Request extends ArrayObject {
    public function __construct($data, private $headers = []) { parent::__construct($data); }
    public function get_header($k) { return $this->headers[$k] ?? ''; }
}
class Stations {
    public function all() { return ['first' => ['url'=>'https://radio.example.test','shortcode'=>'first'], 'second' => ['url'=>'https://radio.example.test','shortcode'=>'second']]; }
    public function get($name) { return $this->all()[$name] ?? null; }
}
class Api {
    public $song = 'song1';
    public $fail = false;
    public $calls = 0;
    public function fetch($station) {
        $this->calls++;
        return $this->fail ? new WP_Error('api', 'offline', []) : ['now_playing'=>['song'=>['id'=>$this->song,'artist'=>'Artist','title'=>'Title']]];
    }
}
class Database {
    public $prefix = 'wp_';
    public $votes = [];
    public $prepared = [];
    public $writes = 0;
    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        return $this->prepared = [$query, $args];
    }
    public function query($statement) {
        [$q,$a] = $statement;
        $this->writes++;
        if (str_contains($q, 'INSERT INTO wp_azns_votes')) $this->votes[$a[0]][$a[1]] ??= $a[2];
        return 1;
    }
    public function delete($table, $where, $format) {
        unset($this->votes[$where['track_key']][$where['voter_hash']]);
        return 1;
    }
    public function get_row($statement, $format) {
        [$q,$a] = $statement;
        $rows = $this->votes[$a[1]] ?? [];
        return ['votes'=>count($rows),'liked'=>isset($rows[$a[0]]) ? 1 : 0];
    }
    public function get_results($statement, $format) { return []; }
}
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
require __DIR__ . '/../includes/class-azns-likes.php';
$stations = new Stations();
$api = new Api();
$wpdb = new Database();
$likes = new AZNS_Likes($stations, $api);
$first = $stations->get('first');
check(AZNS_Likes::enabled($first), 'Configured station must be enabled.');
check(!AZNS_Likes::enabled(['shortcode'=>'third']), 'Unselected station must be disabled.');
check(AZNS_Likes::track_key($first, 'song1') !== AZNS_Likes::track_key($stations->get('second'), 'song1'), 'Station scope must not collide.');
check(AZNS_Likes::track_key($first, 'song1') !== AZNS_Likes::track_key(['url'=>'https://other.example','shortcode'=>'first'], 'song1'), 'Server scope must not collide.');
check(AZNS_Likes::song_id(['bad']) === '' && AZNS_Likes::song_id('x/../') === '', 'Reject malformed IDs.');
check(AZNS_Likes::period('bogus') === '7d' && AZNS_Likes::period('all') === 'all', 'Validate chart period.');
$cookie = str_repeat('a', 64);
$_COOKIE['azns_voter_' . substr(hash('sha256', home_url()), 0, 12)] = $cookie;
$voter = hash_hmac('sha256', 'voter|' . $cookie, wp_salt('auth'));
$headers = ['origin'=>home_url(),'x-azns-vote-token'=>hash_hmac('sha256', 'vote|' . $voter, wp_salt('nonce'))];
$base = ['station'=>'first','song'=>'song1','liked'=>true];
check($likes->vote(new Request($base))->data['status'] === 403, 'Reject missing CSRF token.');
check($likes->vote(new Request($base, array_merge($headers, ['origin'=>'https://foreign.test'])))->data['status'] === 403, 'Reject foreign origins.');
check($wpdb->writes === 0, 'Unauthorized requests cannot write.');
$r = $likes->vote(new Request($base, $headers));
check($r instanceof Response && $r->data === ['votes'=>1,'liked'=>true], 'Save the verified vote.');
$r = $likes->vote(new Request($base, $headers));
check($r->data['votes'] === 1, 'Repeated like is idempotent.');
$r = $likes->vote(new Request(array_merge($base, ['liked'=>false]), $headers));
check($r->data === ['votes'=>0,'liked'=>false], 'Unlike removes the vote.');
$api->song = 'song2';
check($likes->vote(new Request($base, $headers))->data['status'] === 409, 'Reject stale song.');
$api->fail = true;
check($likes->vote(new Request($base, $headers))->data['status'] === 503, 'Fail closed if upstream cannot verify track.');
$GLOBALS['options']['azns_likes_settings']['verification'] = 'browser';
$before_calls = $api->calls;
$browser = array_merge($base, ['track'=>['id'=>'song1','title'=>'Track','artist'=>'Artist','art'=>'https://radio.example.test/api/station/first/art/abc.jpg']]);
check($likes->vote(new Request($browser, $headers))->data === ['votes'=>1,'liked'=>true], 'Explicit compatibility mode saves when upstream is unavailable.');
check($likes->vote(new Request(array_merge($base, ['track'=>['id'=>'other','title'=>'Invalid']]), $headers))->data['status'] === 400, 'Reject mismatched metadata ID.');
check($likes->vote(new Request(array_merge($browser, ['liked'=>false]), $headers))->data === ['votes'=>0,'liked'=>false], 'Browser-mode unlike removes active vote.');
check($api->calls === $before_calls, 'Browser mode must not make any upstream requests.');
$likes->charts(new Request(['station'=>'all','period'=>'24h','limit'=>500]));
check(str_contains($wpdb->prepared[0], 'v.created_at >= %s') && end($wpdb->prepared[1]) === 50, 'Bounded period and limit.');
$likes->charts(new Request(['station'=>'all','period'=>'all','limit'=>5]));
check(!str_contains($wpdb->prepared[0], 'v.created_at >= %s'), 'All time must omit cutoff.');
echo "Track likes tests passed.\n";
