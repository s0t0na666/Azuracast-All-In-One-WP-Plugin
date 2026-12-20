<?php
/** CLI regression checks. DB and WordPress APIs are stubbed; run WordPress staging tests separately. */
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
define('MINUTE_IN_SECONDS', 60);
$options = ['azns_likes_schema' => '3', 'azns_likes_settings' => ['enabled' => 1, 'stations' => ['first', 'second']]];
$transients = [];
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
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
    public $tracks = [];
    public $windows = [];
    public $last_error = '';
    public $prepared = [];
    public $writes = 0;
    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        return $this->prepared = [$query, $args];
    }
    public function query($statement) {
        if (is_string($statement)) return 1; // transaction controls
        [$q,$a] = $statement;
        $this->writes++;
        if (str_contains($q, "%i")) { $q = preg_replace("/%i/", array_shift($a), $q, 1); }
        if (str_contains($q, "INSERT INTO wp_azns_tracks")) { $this->tracks[$a[0]] = true; return 1; }
        if (str_contains($q, 'INSERT INTO wp_azns_vote_windows')) {
            $this->windows[$a[0]][$a[1]] ??= ['vote_key'=>'','owner_hash'=>'','created_at'=>'1970-01-01 00:00:00','cancelled'=>0];
        } elseif (str_contains($q, 'UPDATE wp_azns_vote_windows SET vote_key')) {
            $this->windows[$a[3]][$a[4]] = ['vote_key'=>$a[0],'owner_hash'=>$a[1],'created_at'=>$a[2],'cancelled'=>0];
        } elseif (str_contains($q, 'UPDATE wp_azns_vote_windows SET cancelled')) {
            $this->windows[$a[0]][$a[1]]['cancelled'] = 1;
        } elseif (str_contains($q, 'INSERT INTO wp_azns_votes')) {
            $this->votes[$a[0]][$a[1]] ??= ['ip_hash'=>$a[2],'created_at'=>$a[3]];
        }
        return 1;
    }
    public function update(...$args) { return 1; }
    public function delete($table, $where, $format) {
        unset($this->votes[$where['track_key']][$where['voter_hash']]);
        return 1;
    }
    public function get_var($statement) {
        [$q,$a] = $statement;
        if (str_contains($q, "SELECT track_key FROM %i")) return isset($this->tracks[$a[1]]) ? $a[1] : null;
        return count($this->votes[$a[0]] ?? []);
    }
    public function get_row($statement, $format) {
        [$q,$a] = $statement;
        if (str_contains($q, 'AS vote_count')) return ['vote_count'=>count($this->votes[$a[1]] ?? [])] + ($this->windows[$a[3]][$a[4]] ?? []);
        return $this->windows[$a[1]][$a[2]] ?? null;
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
check($r instanceof Response && $r->data['votes'] === 1 && $r->data['liked'] && $r->data['can_toggle'], 'Save the verified vote.');
$r = $likes->vote(new Request($base, $headers));
check($r->data['votes'] === 1, 'Repeated like is idempotent.');
$r = $likes->vote(new Request(array_merge($base, ['liked'=>false]), $headers));
check($r->data['votes'] === 0 && !$r->data['liked'] && $r->data['can_toggle'], 'Unlike removes the vote.');
$api->song = 'song2';
check($likes->vote(new Request($base, $headers))->data['status'] === 409, 'Reject stale song.');
$api->fail = true;
check($likes->vote(new Request($base, $headers))->data['status'] === 503, 'Fail closed if upstream cannot verify track.');
$GLOBALS['options']['azns_likes_settings']['verification'] = 'browser';
$before_calls = $api->calls;
$browser = array_merge($base, ['track'=>['id'=>'song1','title'=>'Track','artist'=>'Artist','art'=>'https://radio.example.test/api/station/first/art/abc.jpg']]);
$r = $likes->vote(new Request($browser, $headers));
check($r->data['votes'] === 1 && $r->data['liked'], 'Explicit compatibility mode saves when upstream is unavailable.');
check($likes->vote(new Request(array_merge($base, ['track'=>['id'=>'other','title'=>'Invalid']]), $headers))->data['status'] === 400, 'Reject mismatched metadata ID.');
$r = $likes->vote(new Request(array_merge($browser, ['liked'=>false]), $headers));
check($r->data['votes'] === 0 && !$r->data['liked'], 'Browser-mode unlike removes active vote.');
check($api->calls === $before_calls, 'Browser mode must not make any upstream requests.');
// Reset best-effort rate counters; identity and database windows must still enforce the rule.
$GLOBALS['transients'] = [];
$r = $likes->vote(new Request($browser, $headers));
$original_expiry = $r->data['expires_at'];
$original_key = AZNS_Likes::track_key($first, 'song1');
$ip_hash = array_key_first($wpdb->windows[$original_key]);
$original_cookie = $_COOKIE;
$_COOKIE['azns_voter_' . substr(hash('sha256', home_url()), 0, 12)] = str_repeat('b', 64);
$other = hash_hmac('sha256', 'voter|' . str_repeat('b', 64), wp_salt('auth'));
$other_headers = ['origin'=>home_url(),'x-azns-vote-token'=>hash_hmac('sha256', 'vote|' . $other, wp_salt('nonce'))];
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.44';
$r = $likes->vote(new Request($browser, $other_headers));
check($r->data['votes'] === 1 && $r->data['liked'] && !$r->data['can_toggle'], 'Another browser on the same IP cannot add a vote, including with forged forwarded headers.');
$r = $likes->vote(new Request(array_merge($browser, ['liked'=>false]), $other_headers));
check($r->data['votes'] === 1 && !$r->data['can_toggle'], 'Another browser cannot remove the original vote.');
$_COOKIE = $original_cookie;
$r = $likes->vote(new Request(array_merge($browser, ['liked'=>false]), $headers));
check($r->data['votes'] === 0 && $r->data['expires_at'] === $original_expiry, 'Unlike preserves the voting window.');
$r = $likes->vote(new Request($browser, $headers));
check($r->data['votes'] === 1 && $r->data['expires_at'] === $original_expiry, 'Re-like restores the original timestamp, not a new vote.');
$wpdb->windows[$original_key][$ip_hash]['created_at'] = gmdate('Y-m-d H:i:s', time() - AZNS_Likes::VOTE_WINDOW);
$wpdb->votes[$original_key][$wpdb->windows[$original_key][$ip_hash]['vote_key']]['created_at'] = $wpdb->windows[$original_key][$ip_hash]['created_at'];
$r = $likes->vote(new Request($browser, $headers));
check($r->data['votes'] === 2 && $r->data['liked'], 'New vote allowed at 24 hours, old vote retained for charts.');
$_SERVER['REMOTE_ADDR'] = '192.0.2.2';
$r = $likes->vote(new Request($browser, $headers));
check($r->data['votes'] === 3, 'Another IP can vote on the same track.');
$_SERVER['REMOTE_ADDR'] = '::ffff:192.0.2.2';
$r = $likes->vote(new Request($browser, $headers));
check($r->data['votes'] === 3, 'IPv4-mapped IPv6 must not create a duplicate.');
$likes->charts(new Request(['station'=>'all','period'=>'24h','limit'=>500]));
check(str_contains($wpdb->prepared[0], 'v.created_at >= %s') && end($wpdb->prepared[1]) === 50, 'Bounded period and limit.');
$likes->charts(new Request(['station'=>'all','period'=>'all','limit'=>5]));
check(!str_contains($wpdb->prepared[0], 'v.created_at >= %s'), 'All time must omit cutoff.');
$now = strtotime('2026-12-20 12:00:00 UTC');
[$range,$prior] = AZNS_Likes::chart_ranges('last-week',$now);
check($range === [strtotime('2026-12-07 UTC'),strtotime('2026-12-14 UTC')] && $prior[0] === strtotime('2026-11-30 UTC'),'Completed week boundaries.');
[$range,$prior] = AZNS_Likes::chart_ranges('last-month',$now);
check($range === [strtotime('2026-11-01 UTC'),strtotime('2026-12-01 UTC')] && $prior[0] === strtotime('2026-10-01 UTC'),'Completed month boundaries.');
check(AZNS_Likes::chart_group('invalid')==='track','Invalid chart grouping falls back.');
echo "Track likes tests passed.\n";
