<?php
if (!defined('ABSPATH')) { exit; }

/** Opt-in voting for embedded players; all writes are authoritative on WordPress. */
final class AZNS_Likes {
    const OPT = 'azns_likes_settings';
    const SCHEMA = 'azns_likes_schema';
    const PERIODS = ['24h' => 86400, '7d' => 604800, '30d' => 2592000, '90d' => 7776000, '365d' => 31536000, 'all' => 0];
    private $stations;
    private $api;

    public function __construct($stations, $api) {
        $this->stations = $stations;
        $this->api = $api;
        add_action('init', [self::class, 'install']);
        add_action('rest_api_init', [$this, 'routes']);
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_init', [$this, 'register_settings']);
    }

    public static function settings() {
        $value = get_option(self::OPT, []);
        return self::sanitize(is_array($value) ? $value : []);
    }

    public static function sanitize($value) {
        $value = is_array($value) ? $value : [];
        return [
            'enabled' => !empty($value['enabled']),
            'stations' => array_values(array_unique(array_filter(array_map(
                static fn($v) => is_string($v) ? sanitize_title($v) : '',
                is_array($value['stations'] ?? null) ? $value['stations'] : []
            )))),
            'verification' => ($value['verification'] ?? '') === 'browser' ? 'browser' : 'server',
            'color' => sanitize_hex_color(is_string($value['color'] ?? null) ? $value['color'] : '') ?: '#e54870',
            'position' => ($value['position'] ?? '') === 'bottom' ? 'bottom' : 'top',
        ];
    }

    public static function enabled($station) {
        $settings = self::settings();
        return $settings['enabled'] && in_array($station['shortcode'], $settings['stations'], true);
    }

    public static function source_key($station) {
        return hash('sha256', rtrim($station['url'], '/') . '|' . $station['shortcode']);
    }

    public static function song_id($value) {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $value) ? $value : '';
    }

    public static function track_key($station, $song_id) {
        return hash('sha256', self::source_key($station) . '|' . $song_id);
    }

    public static function period($value) {
        return is_string($value) && array_key_exists($value, self::PERIODS) ? $value : '7d';
    }

    public static function install() {
        if (get_option(self::SCHEMA) === '1') return;
        // Do not run migrations on ordinary public requests for an unused feature.
        if (!is_admin() && !self::settings()['enabled']) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $tracks = $wpdb->prefix . 'azns_tracks';
        $votes = $wpdb->prefix . 'azns_votes';
        dbDelta("CREATE TABLE $tracks (
            track_key char(64) NOT NULL,
            source_key char(64) NOT NULL,
            song_id varchar(128) NOT NULL,
            station varchar(200) NOT NULL,
            artist text NOT NULL,
            title text NOT NULL,
            art_url text NOT NULL,
            PRIMARY KEY  (track_key),
            KEY source_key (source_key)
        ) $collate;");
        dbDelta("CREATE TABLE $votes (
            track_key char(64) NOT NULL,
            voter_hash char(64) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (track_key,voter_hash),
            KEY created_at (created_at,track_key)
        ) $collate;");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($tracks))) === $tracks
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($votes))) === $votes) {
            update_option(self::SCHEMA, '1', false);
        }
    }

    public function menu() {
        add_submenu_page('azns', 'Track Likes & Charts', 'Track Likes & Charts', 'manage_options', 'azns-likes', [$this, 'page']);
    }

    public function register_settings() {
        register_setting('azns_likes', self::OPT, ['type' => 'array', 'sanitize_callback' => [self::class, 'sanitize']]);
    }

    public function page() {
        if (!current_user_can('manage_options')) return;
        $s = self::settings();
        ?>
        <div class="wrap"><h1>Track Likes &amp; Charts</h1>
        <p>Add voting controls to the official player embed. Votes are stored on this WordPress site.</p>
        <form method="post" action="options.php">
            <?php settings_fields('azns_likes'); ?>
            <p><label><input type="checkbox" name="azns_likes_settings[enabled]" value="1" <?php checked($s['enabled']); ?>> Enable track likes</label></p>
            <fieldset><legend>Enabled stations</legend>
            <?php foreach ($this->stations->all() as $station) : ?>
                <label style="display:block"><input type="checkbox" name="azns_likes_settings[stations][]" value="<?php echo esc_attr($station['shortcode']); ?>" <?php checked(in_array($station['shortcode'], $s['stations'], true)); ?>> <?php echo esc_html($station['name']); ?></label>
            <?php endforeach; ?>
            </fieldset>
            <p><label>Track verification <select name="azns_likes_settings[verification]"><option value="server" <?php selected($s['verification'], 'server'); ?>>Server verified (recommended)</option><option value="browser" <?php selected($s['verification'], 'browser'); ?>>Browser compatibility mode</option></select></label></p>
            <p class="description">Choose browser compatibility only if the WordPress host cannot reach the AzuraCast API. The browser supplies the song ID and metadata from the live feed. This cannot independently prove the track is on air; manipulated votes are possible. Duplicate-vote protection and rate limits still apply.</p>
            <p><label>Heart color <input type="color" name="azns_likes_settings[color]" value="<?php echo esc_attr($s['color']); ?>"></label></p>
            <p><label>Controls position <select name="azns_likes_settings[position]"><option value="top" <?php selected($s['position'], 'top'); ?>>Top right</option><option value="bottom" <?php selected($s['position'], 'bottom'); ?>>Bottom right</option></select></label></p>
            <?php submit_button(); ?>
        </form>
        <h2>Voting rules</h2><p>One active vote per track, station and browser. Listeners can undo a vote while the track is playing. Clearing cookies can bypass browser identity; rate limits help reduce abuse. Server verified mode checks the track against AzuraCast before writing a vote. Browser compatibility mode uses unverified browser metadata.</p>
        <h2>Top tracks shortcode</h2>
        <p><code>[azura_top_tracks station="all" limit="10" period="7d" show_filters="yes"]</code></p>
        <p>Periods: 24h, 7d, 30d, 90d, 365d, all. Limit: 1–50. Use a configured station shortcode instead of all to show one station.</p>
        </div>
        <?php
    }

    private function error($code, $message, $status) {
        return new WP_Error('azns_' . $code, $message, ['status' => $status]);
    }

    private function response($data) {
        $response = rest_ensure_response($data);
        $response->header('Cache-Control', 'private, no-store, max-age=0');
        return $response;
    }

    private function cookie_name() {
        return 'azns_voter_' . substr(hash('sha256', home_url()), 0, 12);
    }

    private function voter($create = false) {
        $name = $this->cookie_name();
        $id = $_COOKIE[$name] ?? '';
        if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/D', $id)) {
            if (!$create) return '';
            $id = bin2hex(random_bytes(32));
            if (!setcookie($name, $id, ['expires' => time() + YEAR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'])) return '';
            $_COOKIE[$name] = $id;
        }
        return hash_hmac('sha256', 'voter|' . $id, wp_salt('auth'));
    }

    private function token($voter) {
        return hash_hmac('sha256', 'vote|' . $voter, wp_salt('nonce'));
    }

    private function valid_origin($request) {
        // WP REST can reflect CORS origins. Do not expose a voting session to another origin.
        $origin = $request->get_header('origin');
        if (!$origin) return true;
        $parts = wp_parse_url(home_url());
        $expected = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $origin === $expected;
    }

    private function ready() {
        return get_option(self::SCHEMA) === '1' && self::settings()['enabled'];
    }

    public function session($request) {
        if (!$this->ready() || !$this->valid_origin($request)) return $this->error('disabled', 'Voting unavailable.', 403);
        $voter = $this->voter(true);
        if (!$voter) return $this->error('cookie', 'Voting needs cookies.', 503);
        return $this->response(['token' => $this->token($voter)]);
    }

    private function station($request) {
        if (!is_string($request['station']) || $request['station'] === '') return null;
        $station = $this->stations->get($request['station']);
        return $station && self::enabled($station) ? $station : null;
    }

    private function state_data($key, $voter) {
        global $wpdb;
        $table = $wpdb->prefix . 'azns_votes';
        $row = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS votes, COALESCE(MAX(voter_hash = %s), 0) AS liked FROM $table WHERE track_key = %s", $voter, $key), ARRAY_A);
        if (!is_array($row)) return $this->error('database', 'Voting temporarily unavailable.', 503);
        return ['votes' => (int) $row['votes'], 'liked' => (bool) $row['liked']];
    }

    public function state($request) {
        $station = $this->station($request);
        $song = self::song_id($request['song']);
        if (!$this->ready() || !$station || !$song || !$this->valid_origin($request)) return $this->error('invalid', 'Voting unavailable.', 400);
        $data = $this->state_data(self::track_key($station, $song), $this->voter());
        return is_wp_error($data) ? $data : $this->response($data);
    }

    private function rate_allowed($voter) {
        // Best-effort throttling. The database unique key independently prevents duplicate votes.
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $keys = ['azns_vr_' . substr($voter, 0, 40)];
        if ($ip !== '') $keys[] = 'azns_vi_' . substr(hash_hmac('sha256', $ip, wp_salt('auth')), 0, 40);
        foreach ($keys as $index => $key) {
            if ((int) get_transient($key) >= ($index === 0 ? 12 : 60)) return false;
        }
        foreach ($keys as $key) set_transient($key, (int) get_transient($key) + 1, MINUTE_IN_SECONDS);
        return true;
    }

    // Only allow bounded metadata, and never load an arbitrary third-party image supplied by voters.
    private function browser_song($station, $song_id, $data) {
        if (!is_array($data) || self::song_id($data['id'] ?? null) !== $song_id) return null;
        $song = ['id' => $song_id, 'artist' => '', 'title' => '', 'art' => ''];
        foreach (['artist', 'title'] as $field) {
            $value = $data[$field] ?? '';
            if (!is_string($value) || strlen($value) > 1024) return null;
            $song[$field] = sanitize_text_field($value);
        }
        if ($song['artist'] === '' && $song['title'] === '') return null;
        $art = $data['art'] ?? '';
        if (is_string($art) && strlen($art) <= 2048) {
            $base = wp_parse_url($station['url']);
            $parts = wp_parse_url($art);
            if (is_array($parts) && is_array($base)
                && !isset($parts['user']) && !isset($parts['pass'])
                && ($parts['scheme'] ?? '') === ($base['scheme'] ?? '')
                && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                && strtolower($parts['host'] ?? '') === strtolower($base['host'] ?? '')
                && ($parts['port'] ?? null) === ($base['port'] ?? null)
                && preg_match('~^' . preg_quote(rtrim($base['path'] ?? '', '/') . '/api/station/', '~') . '[a-zA-Z0-9_-]+/art/[a-zA-Z0-9_.-]+$~D', $parts['path'] ?? '') && !isset($parts['query'])) {
                $song['art'] = esc_url_raw($art, ['https', 'http']);
            }
        }
        return $song;
    }

    public function vote($request) {
        global $wpdb;
        $station = $this->station($request);
        $song_id = self::song_id($request['song']);
        $liked = $request['liked'];
        $voter = $this->voter();
        if (!$this->ready() || !$station || !$song_id || !is_bool($liked)) return $this->error('invalid', 'Invalid vote.', 400);
        if (!$this->valid_origin($request) || !$voter || !hash_equals($this->token($voter), (string) $request->get_header('x-azns-vote-token'))) {
            return $this->error('token', 'Voting session expired; refresh the page.', 403);
        }
        if (!$this->rate_allowed($voter)) return $this->error('rate', 'Too many requests. Try again later.', 429);
        $browser = self::settings()['verification'] === 'browser';
        if ($browser) {
            $song = $this->browser_song($station, $song_id, $request['track'] ?? null);
            if ($liked && !$song) return $this->error('metadata', 'Invalid track information.', 400);
        } else {
            $np = $this->api->fetch($station);
            if (is_wp_error($np)) return $this->error('upstream', 'Unable to verify the current track. Check server connectivity or enable browser compatibility in Track Likes & Charts.', 503);
            $song = $np['now_playing']['song'] ?? [];
            if (self::song_id($song['id'] ?? null) !== $song_id) return $this->error('changed', 'The current track has changed.', 409);
        }
        $key = self::track_key($station, $song_id);
        $tracks = $wpdb->prefix . 'azns_tracks';
        $votes = $wpdb->prefix . 'azns_votes';
        if ($liked) {
            $clean = static fn($v) => is_string($v) ? sanitize_text_field($v) : '';
            $art = is_string($song['art'] ?? null) ? esc_url_raw($song['art'], ['https', 'http']) : '';
            // Unverified browser metadata must not overwrite existing track records.
            $update = $browser ? 'track_key=VALUES(track_key)' : 'artist=VALUES(artist), title=VALUES(title), art_url=VALUES(art_url)';
            $result = $wpdb->query($wpdb->prepare("INSERT INTO $tracks (track_key,source_key,song_id,station,artist,title,art_url) VALUES (%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE $update",
                $key, self::source_key($station), $song_id, $station['shortcode'], $clean($song['artist'] ?? ''), $clean($song['title'] ?? ''), $art));
            if ($result === false) return $this->error('database', 'Unable to save track.', 503);
            $result = $wpdb->query($wpdb->prepare("INSERT INTO $votes (track_key,voter_hash,created_at) VALUES (%s,%s,%s) ON DUPLICATE KEY UPDATE voter_hash=VALUES(voter_hash)", $key, $voter, gmdate('Y-m-d H:i:s')));
        } else {
            $result = $wpdb->delete($votes, ['track_key' => $key, 'voter_hash' => $voter], ['%s', '%s']);
        }
        if ($result === false) return $this->error('database', 'Unable to save vote.', 503);
        $data = $this->state_data($key, $voter);
        return is_wp_error($data) ? $data : $this->response($data);
    }

    public function charts($request) {
        global $wpdb;
        if (!$this->ready()) return $this->error('disabled', 'Charts unavailable.', 403);
        $stations = $request['station'] === 'all' ? $this->stations->all() : [$this->station($request)];
        $keys = [];
        foreach ($stations as $station) if ($station && self::enabled($station)) $keys[] = self::source_key($station);
        if (!$keys) return $this->response([]);
        $period = self::period($request['period']);
        $limit = max(1, min(50, is_numeric($request['limit']) ? (int) $request['limit'] : 10));
        $tracks = $wpdb->prefix . 'azns_tracks';
        $votes = $wpdb->prefix . 'azns_votes';
        $placeholders = implode(',', array_fill(0, count($keys), '%s'));
        $args = $keys;
        $where = "t.source_key IN ($placeholders)";
        if (self::PERIODS[$period]) {
            $where .= ' AND v.created_at >= %s';
            $args[] = gmdate('Y-m-d H:i:s', time() - self::PERIODS[$period]);
        }
        $args[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT t.track_key,t.station,t.artist,t.title,t.art_url,COUNT(*) AS votes FROM $tracks t INNER JOIN $votes v ON t.track_key=v.track_key WHERE $where GROUP BY t.track_key,t.station,t.artist,t.title,t.art_url ORDER BY votes DESC,t.track_key ASC LIMIT %d", $args), ARRAY_A);
        return is_array($rows) ? $this->response($rows) : $this->error('database', 'Charts temporarily unavailable.', 503);
    }

    public function routes() {
        foreach (['session' => ['GET', 'session'], 'state' => ['GET', 'state'], 'vote' => ['POST', 'vote'], 'charts' => ['GET', 'charts']] as $route => [$method, $callback]) {
            register_rest_route('azns/v1', '/likes/' . $route, ['methods' => $method, 'permission_callback' => '__return_true', 'callback' => [$this, $callback]]);
        }
    }
}
