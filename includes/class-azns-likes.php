<?php
if (!defined('ABSPATH')) { exit; }

/** Opt-in voting for embedded players; all writes are authoritative on WordPress. */
final class AZNS_Likes {
    const OPT = 'azns_likes_settings';
    const SCHEMA = 'azns_likes_schema';
    const SCHEMA_VERSION = '2';
    const VOTE_WINDOW = 86400;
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
        if (get_option(self::SCHEMA) === self::SCHEMA_VERSION) return;
        // Do not run migrations on ordinary public requests for an unused feature.
        if (!is_admin() && !self::settings()['enabled']) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $tracks = $wpdb->prefix . 'azns_tracks';
        $votes = $wpdb->prefix . 'azns_votes';
        $windows = $wpdb->prefix . 'azns_vote_windows';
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
        ) ENGINE=InnoDB $collate;");
        dbDelta("CREATE TABLE $votes (
            track_key char(64) NOT NULL,
            voter_hash char(64) NOT NULL,
            ip_hash char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (track_key,voter_hash),
            KEY created_at (created_at,track_key)
        ) ENGINE=InnoDB $collate;");
        dbDelta("CREATE TABLE $windows (
            track_key char(64) NOT NULL,
            ip_hash char(64) NOT NULL,
            vote_key char(64) NOT NULL,
            owner_hash char(64) NOT NULL,
            created_at datetime NOT NULL,
            cancelled tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (track_key,ip_hash)
        ) ENGINE=InnoDB $collate;");
        // Row locking and rollback require transactional tables.
        foreach ([$tracks, $votes, $windows] as $table) {
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($status) || strtolower($status['Engine'] ?? '') !== 'innodb') return;
        }
        if ($wpdb->get_var("SHOW COLUMNS FROM $votes LIKE 'ip_hash'") === 'ip_hash') {
            update_option(self::SCHEMA, self::SCHEMA_VERSION, false);
        }
    }

    public function menu() {
        add_submenu_page('azns', 'Track Likes & Charts', 'Track Likes & Charts', 'manage_options', 'azns-likes', [$this, 'page']);
        add_submenu_page('azns', 'Vote Log', 'Vote Log', 'manage_options', 'azns-vote-log', [$this, 'log_page']);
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
        <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=azns-vote-log')); ?>">View vote log and rankings</a></p>
        <?php if (get_option(self::SCHEMA) !== self::SCHEMA_VERSION) : ?><div class="notice notice-error inline"><p>Voting storage is unavailable. The database migration requires three InnoDB tables.</p></div><?php endif; ?>
        <h2>Voting rules</h2><p>One vote per track, station and IP address in a rolling 24-hour window, for all visitors regardless of login. The original browser may undo or restore its vote within that window. After 24 hours a new vote is permitted; historical votes remain in charts. Shared IP addresses share a window. Only a salted IP fingerprint is stored. Server verified mode checks the track against AzuraCast before writing a vote. Browser compatibility mode uses unverified browser metadata.</p>
        <h2>Top tracks shortcode</h2>
        <p><code>[azura_top_tracks station="all" limit="10" period="7d" show_filters="yes"]</code></p>
        <p>Periods: 24h, 7d, 30d, 90d, 365d, all. Limit: 1–50. Use a configured station shortcode instead of all to show one station.</p>
        </div>
        <?php
    }

    public function log_page() {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        if (get_option(self::SCHEMA) !== self::SCHEMA_VERSION) {
            echo '<div class="wrap"><h1>Vote Log</h1><p>Voting database migration is incomplete.</p></div>';
            return;
        }
        $param = static fn($name, $default = '') => isset($_GET[$name]) && is_string($_GET[$name]) ? sanitize_text_field(wp_unslash($_GET[$name])) : $default;
        $view = $param('view') === 'tracks' ? 'tracks' : 'votes';
        $period = self::period($param('period', 'all'));
        $station = sanitize_title($param('station'));
        $search = $param('s');
        $sorts = $view === 'tracks'
            ? ['votes' => 'vote_count', 'date' => 'last_vote', 'station' => 'station', 'artist' => 'artist', 'title' => 'title']
            : ['date' => 'created_at', 'station' => 'station', 'artist' => 'artist', 'title' => 'title', 'ip' => 'ip_hash'];
        $sort = $param('sort', $view === 'tracks' ? 'votes' : 'date');
        if (!isset($sorts[$sort])) $sort = array_key_first($sorts);
        $direction = $param('order') === 'asc' ? 'ASC' : 'DESC';
        $page = max(1, min(100000, (int) $param('paged', '1')));
        $size = 50;
        $tracks = $wpdb->prefix . 'azns_tracks';
        $votes = $wpdb->prefix . 'azns_votes';
        // WordPress 6.2+ supports %i for SQL identifiers. Keep all user-supplied
        // values and identifiers in placeholders and use fixed ASC/DESC SQL variants.
        $like = '%' . $wpdb->esc_like($search) . '%';
        $cutoff = self::PERIODS[$period] ? gmdate('Y-m-d H:i:s', time() - self::PERIODS[$period]) : '1970-01-01 00:00:00';
        $args = [$votes, $tracks, $station, $station, $search, $like, $like, $like, $cutoff];
        if ($view === 'tracks') {
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT t.track_key) FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s", $args));
        } else {
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s", $args));
        }
        $pages = max(1, (int) ceil($total / $size)); $page = min($page, $pages);
        $row_args = array_merge($args, [$sorts[$sort], $size, ($page - 1) * $size]);
        if ($view === 'tracks') {
            if ($direction === 'ASC') {
                $rows = $wpdb->get_results($wpdb->prepare("SELECT t.track_key,t.station,t.artist,t.title,COUNT(*) AS vote_count,MAX(v.created_at) AS last_vote FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s GROUP BY t.track_key,t.station,t.artist,t.title ORDER BY %i ASC,t.track_key ASC LIMIT %d OFFSET %d", $row_args), ARRAY_A);
            } else {
                $rows = $wpdb->get_results($wpdb->prepare("SELECT t.track_key,t.station,t.artist,t.title,COUNT(*) AS vote_count,MAX(v.created_at) AS last_vote FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s GROUP BY t.track_key,t.station,t.artist,t.title ORDER BY %i DESC,t.track_key ASC LIMIT %d OFFSET %d", $row_args), ARRAY_A);
            }
        } else {
            if ($direction === 'ASC') {
                $rows = $wpdb->get_results($wpdb->prepare("SELECT t.station,t.artist,t.title,v.ip_hash,v.created_at FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s ORDER BY %i ASC,v.track_key ASC,v.voter_hash ASC LIMIT %d OFFSET %d", $row_args), ARRAY_A);
            } else {
                $rows = $wpdb->get_results($wpdb->prepare("SELECT t.station,t.artist,t.title,v.ip_hash,v.created_at FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s ORDER BY %i DESC,v.track_key ASC,v.voter_hash ASC LIMIT %d OFFSET %d", $row_args), ARRAY_A);
            }
        }
        $params = ['page'=>'azns-vote-log','view'=>$view,'period'=>$period,'station'=>$station,'s'=>$search,'sort'=>$sort,'order'=>strtolower($direction)];
        $link = static fn($changes) => add_query_arg(array_merge($params, $changes), admin_url('admin.php'));
        $headers = ['date'=>'Date (UTC)', 'station'=>'Station','artist'=>'Artist','title'=>'Track'];
        if ($view === 'tracks') $headers = ['votes'=>'Votes','date'=>'Latest vote (UTC)','station'=>'Station','artist'=>'Artist','title'=>'Track'];
        else $headers['ip'] = 'IP fingerprint';
        ?>
        <div class="wrap"><h1>Vote Log &amp; Rankings</h1>
            <p>Votes stay in the historical charts after the 24-hour voting window expires. Unlike removes the vote from the ranking. IP fingerprints are pseudonymous, not raw addresses.</p>
            <p><a class="button <?php echo $view === 'votes' ? 'button-primary' : ''; ?>" href="<?php echo esc_url($link(['view'=>'votes','sort'=>'date','order'=>'desc'])); ?>">Individual votes</a>
                <a class="button <?php echo $view === 'tracks' ? 'button-primary' : ''; ?>" href="<?php echo esc_url($link(['view'=>'tracks','sort'=>'votes','order'=>'desc'])); ?>">Track rankings</a></p>
            <form method="get">
                <input type="hidden" name="page" value="azns-vote-log"><input type="hidden" name="view" value="<?php echo esc_attr($view); ?>">
                <input type="hidden" name="sort" value="<?php echo esc_attr($sort); ?>"><input type="hidden" name="order" value="<?php echo esc_attr(strtolower($direction)); ?>">
                <label>Station <select name="station"><option value="">All stations</option>
                <?php foreach ($this->stations->all() as $entry) : ?>
                    <option value="<?php echo esc_attr($entry['shortcode']); ?>" <?php selected($station, $entry['shortcode']); ?>><?php echo esc_html($entry['name']); ?></option>
                <?php endforeach; ?></select></label>
                <label>Period <select name="period">
                <?php foreach (['all'=>'All time','24h'=>'Last 24 hours','7d'=>'Last 7 days','30d'=>'Last 30 days','90d'=>'Last 90 days','365d'=>'Last year'] as $value=>$label) : ?>
                    <option value="<?php echo esc_attr($value); ?>" <?php selected($period, $value); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?></select></label>
                <label>Search <input type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Artist, title or song ID"></label>
                <?php submit_button('Filter', 'secondary', '', false); ?>
            </form>
            <p><?php echo esc_html((string) $total); ?> <?php echo $view === 'tracks' ? 'tracks' : 'votes'; ?> · Page <?php echo esc_html("$page / $pages"); ?></p>
            <table class="widefat striped"><thead><tr>
                <?php foreach ($headers as $column=>$label) : ?>
                    <th scope="col" <?php if ($sort === $column) echo 'aria-sort="' . ($direction === 'ASC' ? 'ascending' : 'descending') . '"'; ?>><a href="<?php echo esc_url($link(['sort'=>$column,'order'=>$sort === $column && $direction === 'DESC' ? 'asc' : 'desc'])); ?>"><?php echo esc_html($label . ($sort === $column ? ($direction === 'ASC' ? ' ↑' : ' ↓') : '')); ?></a></th>
                <?php endforeach; ?>
            </tr></thead><tbody>
                <?php if (!$rows) : ?><tr><td colspan="<?php echo esc_attr((string) count($headers)); ?>"><?php echo is_array($rows) ? 'No votes found.' : 'Unable to read votes.'; ?></td></tr>
                <?php else : foreach ($rows as $row) : ?><tr>
                    <?php if ($view === 'tracks') : ?><td><?php echo esc_html($row['vote_count']); ?></td><?php endif; ?>
                    <td><?php echo esc_html($view === 'tracks' ? $row['last_vote'] : $row['created_at']); ?></td>
                    <td><?php echo esc_html($row['station']); ?></td><td><?php echo esc_html($row['artist']); ?></td><td><?php echo esc_html($row['title']); ?></td>
                    <?php if ($view === 'votes') : ?><td><?php echo esc_html($row['ip_hash'] !== '' ? substr($row['ip_hash'], 0, 12) : 'Legacy vote'); ?></td><?php endif; ?>
                </tr><?php endforeach; endif; ?>
            </tbody></table>
            <p><?php if ($page > 1) : ?><a class="button" href="<?php echo esc_url($link(['paged'=>$page-1])); ?>">Previous</a> <?php endif; ?>
                <?php if ($page < $pages) : ?><a class="button" href="<?php echo esc_url($link(['paged'=>$page+1])); ?>">Next</a><?php endif; ?></p>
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
        return get_option(self::SCHEMA) === self::SCHEMA_VERSION && self::settings()['enabled'];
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

    // Use the address trusted by the web server; never trust arbitrary forwarded headers.
    private function ip_hash() {
        $raw = $_SERVER['REMOTE_ADDR'] ?? '';
        $packed = is_string($raw) && filter_var($raw, FILTER_VALIDATE_IP) ? inet_pton($raw) : false;
        if ($packed === false) return '';
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $packed = substr($packed, 12);
        return hash_hmac('sha256', 'ip|' . bin2hex($packed), wp_salt('auth'));
    }

    private function window_active($row, $now) {
        return is_array($row) && !empty($row['vote_key']) && strtotime($row['created_at'] . ' UTC') + self::VOTE_WINDOW > $now;
    }

    private function state_data($key, $voter, $ip) {
        global $wpdb;
        if ($ip === '') return $this->error('ip', 'Client IP unavailable.', 503);
        $table = $wpdb->prefix . 'azns_votes';
        $windows = $wpdb->prefix . 'azns_vote_windows';
        $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE track_key = %s", $key));
        if ($count === null) return $this->error('database', 'Voting temporarily unavailable.', 503);
        $row = $wpdb->get_row($wpdb->prepare("SELECT vote_key,owner_hash,created_at,cancelled FROM $windows WHERE track_key=%s AND ip_hash=%s", $key, $ip), ARRAY_A);
        if ($wpdb->last_error) return $this->error('database', 'Voting temporarily unavailable.', 503);
        $active = $this->window_active($row, time());
        return [
            'votes' => (int) $count,
            'liked' => $active && !(bool) $row['cancelled'],
            'can_toggle' => !$active || ($voter !== '' && hash_equals($row['owner_hash'], $voter)),
            'expires_at' => $active ? strtotime($row['created_at'] . ' UTC') + self::VOTE_WINDOW : null,
        ];
    }

    public function state($request) {
        $station = $this->station($request);
        $song = self::song_id($request['song']);
        if (!$this->ready() || !$station || !$song || !$this->valid_origin($request)) return $this->error('invalid', 'Voting unavailable.', 400);
        $data = $this->state_data(self::track_key($station, $song), $this->voter(), $this->ip_hash());
        return is_wp_error($data) ? $data : $this->response($data);
    }

    private function rate_allowed($voter) {
        // Best-effort throttling. The database unique key independently prevents duplicate votes.
        $ip = $this->ip_hash();
        $keys = ['azns_vr_' . substr($voter, 0, 40)];
        if ($ip !== '') $keys[] = 'azns_vi_' . substr($ip, 0, 40);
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
        $ip = $this->ip_hash();
        if ($ip === '') return $this->error('ip', 'Client IP unavailable.', 503);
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
        $windows = $wpdb->prefix . 'azns_vote_windows';
        $rollback = function () use ($wpdb) {
            $wpdb->query('ROLLBACK');
            return $this->error('database', 'Unable to save vote.', 503);
        };
        if ($wpdb->query('START TRANSACTION') === false) return $rollback();
        // The unique key serializes concurrent votes from the same IP for the same track.
        if ($liked && $wpdb->query($wpdb->prepare("INSERT INTO $windows (track_key,ip_hash,vote_key,owner_hash,created_at,cancelled) VALUES (%s,%s,'','','1970-01-01 00:00:00',0) ON DUPLICATE KEY UPDATE ip_hash=VALUES(ip_hash)", $key, $ip)) === false) return $rollback();
        $row = $wpdb->get_row($wpdb->prepare("SELECT vote_key,owner_hash,created_at,cancelled FROM $windows WHERE track_key=%s AND ip_hash=%s FOR UPDATE", $key, $ip), ARRAY_A);
        if ($wpdb->last_error || ($liked && !$row)) return $rollback();
        $now = time();
        $active = $this->window_active($row, $now);
        $owner = $active && hash_equals($row['owner_hash'], $voter);
        if (($active && !$owner) || (!$liked && !$active)) {
            if ($wpdb->query('COMMIT') === false) return $rollback();
            $data = $this->state_data($key, $voter, $ip);
            return is_wp_error($data) ? $data : $this->response($data);
        }
        if ($liked) {
            $vote_key = $active ? $row['vote_key'] : bin2hex(random_bytes(32));
            $created = $active ? $row['created_at'] : gmdate('Y-m-d H:i:s', $now);
            $clean = static fn($v) => is_string($v) ? sanitize_text_field($v) : '';
            $art = is_string($song['art'] ?? null) ? esc_url_raw($song['art'], ['https', 'http']) : '';
            $update = $browser ? 'track_key=VALUES(track_key)' : 'artist=VALUES(artist), title=VALUES(title), art_url=VALUES(art_url)';
            $result = $wpdb->query($wpdb->prepare("INSERT INTO $tracks (track_key,source_key,song_id,station,artist,title,art_url) VALUES (%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE $update",
                $key, self::source_key($station), $song_id, $station['shortcode'], $clean($song['artist'] ?? ''), $clean($song['title'] ?? ''), $art));
            if ($result === false) return $rollback();
            if ($wpdb->query($wpdb->prepare("INSERT INTO $votes (track_key,voter_hash,ip_hash,created_at) VALUES (%s,%s,%s,%s) ON DUPLICATE KEY UPDATE voter_hash=VALUES(voter_hash)", $key, $vote_key, $ip, $created)) === false) return $rollback();
            $result = $wpdb->query($wpdb->prepare("UPDATE $windows SET vote_key=%s,owner_hash=%s,created_at=%s,cancelled=0 WHERE track_key=%s AND ip_hash=%s", $vote_key, $voter, $created, $key, $ip));
        } else {
            // Preserve the window on unlike: restoring the like reuses its original timestamp.
            if ($wpdb->delete($votes, ['track_key' => $key, 'voter_hash' => $row['vote_key']], ['%s', '%s']) === false) return $rollback();
            $result = $wpdb->query($wpdb->prepare("UPDATE $windows SET cancelled=1 WHERE track_key=%s AND ip_hash=%s", $key, $ip));
        }
        if ($result === false || $wpdb->query('COMMIT') === false) return $rollback();
        $data = $this->state_data($key, $voter, $ip);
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
