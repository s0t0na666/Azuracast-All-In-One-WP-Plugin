<?php
if (!defined('ABSPATH')) { exit; }

/** Opt-in voting for embedded players; all writes are authoritative on WordPress. */
final class AZNS_Likes {
    const OPT = 'azns_likes_settings';
    const SCHEMA = 'azns_likes_schema';
    const SCHEMA_VERSION = '3';
    const CLEANUP_HOOK = 'azns_cleanup_vote_windows';
    const CLEANUP_BATCH = 500;
    const VOTE_WINDOW = 86400;
    const PERIODS = ['24h' => 86400, '7d' => 604800, '30d' => 2592000, '90d' => 7776000, '365d' => 31536000, 'all' => 0];
    private $stations;
    private $api;
    private $screens = [];

    public function __construct($stations, $api) {
        $this->stations = $stations;
        $this->api = $api;
        add_action('init', [self::class, 'install']);
        add_action('init', [self::class, 'schedule_cleanup'], 20);
        add_action(self::CLEANUP_HOOK, [self::class, 'cleanup_windows']);
        add_action('rest_api_init', [$this, 'routes']);
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_azns_reset_votes', [$this, 'handle_reset']);
    }

    public static function settings() {
        $value = get_option(self::OPT, []);
        return self::sanitize(is_array($value) ? $value : []);
    }

    public static function sanitize($value) {
        $value = is_array($value) ? $value : [];
        $color = self::hex_color($value['color'] ?? null, '#e54870');
        return [
            'enabled' => !empty($value['enabled']),
            'stations' => array_values(array_unique(array_filter(array_map(
                static fn($v) => is_string($v) ? sanitize_title($v) : '',
                is_array($value['stations'] ?? null) ? $value['stations'] : []
            )))),
            'verification' => ($value['verification'] ?? '') === 'browser' ? 'browser' : 'server',
            'color' => $color,
            'position' => ($value['position'] ?? '') === 'bottom' ? 'bottom' : 'top',
        ];
    }

    private static function hex_color($value, $fallback) {
        $color = sanitize_hex_color(is_string($value) ? $value : '') ?: $fallback;
        // HTML color inputs require six digits; accept legacy shorthand as well.
        if (strlen($color) === 4) $color = '#' . $color[1] . $color[1] . $color[2] . $color[2] . $color[3] . $color[3];
        return $color;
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
            PRIMARY KEY  (track_key,ip_hash),
            KEY created_at (created_at)
        ) ENGINE=InnoDB $collate;");
        // Row locking and rollback require transactional tables.
        foreach ([$tracks, $votes, $windows] as $table) {
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($status) || strtolower($status['Engine'] ?? '') !== 'innodb') return;
        }
        if ($wpdb->get_var("SHOW COLUMNS FROM $votes LIKE 'ip_hash'") === 'ip_hash'
            && $wpdb->get_row($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name=%s', $windows, 'created_at'), ARRAY_A)) {
            update_option(self::SCHEMA, self::SCHEMA_VERSION, false);
        }
    }

    /** WP-Cron needs no external service; inactive sites may run the job late. */
    public static function schedule_cleanup() {
        if (get_option(self::SCHEMA) === self::SCHEMA_VERSION && !wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK);
        }
    }

    /** Delete only expired windows, never historical likes or metadata.
     * The cutoff is evaluated again by the atomic DELETE under the row lock.
     * A concurrently renewed window is therefore retained.
     */
    public static function cleanup_windows() {
        if (get_option(self::SCHEMA) !== self::SCHEMA_VERSION) return 0;
        global $wpdb;
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::VOTE_WINDOW);
        return $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE created_at <= %s ORDER BY created_at,track_key,ip_hash LIMIT %d',
            $wpdb->prefix . 'azns_vote_windows', $cutoff, self::CLEANUP_BATCH
        ));
    }

    public function menu() {
        $this->screens[] = add_submenu_page('azns', 'Track Likes & Charts', 'Track Likes & Charts', 'manage_options', 'azns-likes', [$this, 'page']);
        $this->screens[] = add_submenu_page('azns', 'Vote Log', 'Vote Log', 'manage_options', 'azns-vote-log', [$this, 'log_page']);
    }

    public function enqueue($screen) {
        if (in_array($screen, $this->screens, true)) AZNS_Admin::enqueue_assets();
    }

    public function register_settings() {
        register_setting('azns_likes', self::OPT, ['type' => 'array', 'sanitize_callback' => [self::class, 'sanitize']]);
    }

    public function page() {
        if (!current_user_can('manage_options')) return;
        $s = self::settings();
        $stations = $this->stations->all();
        ?>
        <div class="wrap azns-admin">
            <div class="azns-admin-heading">
                <div><h1>Track Likes &amp; Charts</h1><p>Manage listener voting and how the heart appears in your players.</p></div>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=azns-vote-log')); ?>">View vote log</a>
            </div>
            <?php AZNS_Admin::navigation('azns-likes'); ?>
            <?php settings_errors(); ?>
            <?php if (get_option(self::SCHEMA) !== self::SCHEMA_VERSION) : ?><div class="notice notice-error inline"><p>Voting storage is unavailable. The database migration requires three InnoDB tables.</p></div><?php endif; ?>
            <form method="post" action="options.php">
                <?php settings_fields('azns_likes'); ?>
                <div class="azns-admin-grid">
                    <section class="azns-admin-panel">
                        <h2><span class="dashicons dashicons-heart" aria-hidden="true"></span> Voting</h2>
                        <label class="azns-admin-toggle"><input type="checkbox" name="azns_likes_settings[enabled]" value="1" <?php checked($s['enabled']); ?>><span><strong>Enable track likes</strong><small>Show a heart on enabled stations.</small></span></label>
                        <fieldset class="azns-admin-station-list"><legend>Enabled stations</legend>
                            <?php if (!$stations) : ?><p>Configure a station first.</p><?php endif; ?>
                            <?php foreach ($stations as $station) : ?>
                                <label class="azns-admin-choice"><input type="checkbox" name="azns_likes_settings[stations][]" value="<?php echo esc_attr($station['shortcode']); ?>" <?php checked(in_array($station['shortcode'], $s['stations'], true)); ?>><span><strong><?php echo esc_html($station['name']); ?></strong><small><?php echo esc_html($station['shortcode']); ?></small></span></label>
                            <?php endforeach; ?>
                        </fieldset>
                    </section>
                    <section class="azns-admin-panel">
                        <h2><span class="dashicons dashicons-art" aria-hidden="true"></span> Player appearance</h2>
                        <div class="azns-admin-heart-preview" aria-hidden="true">
                            <div class="azns-admin-preview-art"></div><div class="azns-admin-preview-bars"><span></span><span></span></div>
                            <span id="azns-heart-preview" style="--azns-preview-color:<?php echo esc_attr($s['color']); ?>">♥</span>
                        </div>
                        <div class="azns-admin-fields">
                            <label>Heart color <input type="color" id="azns-heart-color" name="azns_likes_settings[color]" value="<?php echo esc_attr($s['color']); ?>"></label>
                            <label>Heart position <select name="azns_likes_settings[position]"><option value="top" <?php selected($s['position'], 'top'); ?>>Top right</option><option value="bottom" <?php selected($s['position'], 'bottom'); ?>>Bottom right</option></select></label>
                        </div>
                        <p class="description">The same color applies to the outline and filled heart on every enabled station. The button background stays transparent.</p>
                    </section>
                    <section class="azns-admin-panel azns-admin-wide">
                        <h2><span class="dashicons dashicons-shield" aria-hidden="true"></span> Track verification</h2>
                        <div class="azns-admin-grid">
                            <label class="azns-admin-choice"><input type="radio" name="azns_likes_settings[verification]" value="server" <?php checked($s['verification'], 'server'); ?>><span><strong>Server verified (recommended)</strong><small>WordPress checks the current track with AzuraCast before accepting votes.</small></span></label>
                            <label class="azns-admin-choice"><input type="radio" name="azns_likes_settings[verification]" value="browser" <?php checked($s['verification'], 'browser'); ?>><span><strong>Browser compatibility</strong><small>Use when the hosting server cannot reach AzuraCast. Track authenticity cannot be independently verified.</small></span></label>
                        </div>
                    </section>
                </div>
                <div class="azns-admin-actions azns-admin-save"><?php submit_button('Save voting settings', 'primary', 'submit', false); ?></div>
            </form>
            <div class="azns-admin-grid">
                <section class="azns-admin-panel">
                    <h2>Voting rules</h2>
                    <ul class="azns-admin-rules"><li>One vote per track, station and IP every 24 hours, for all visitors.</li><li>The original browser can undo or restore its vote during that window.</li><li>Historical likes remain in charts. Shared IPs share a window; only salted IP fingerprints are stored.</li></ul>
                </section>
                <section class="azns-admin-panel">
                    <h2>Top tracks shortcode</h2>
                    <div class="azns-admin-copy"><code>[azura_top_tracks station="all" limit="10" period="7d" show_filters="yes"]</code></div>
                    <p class="description">Limit 1–50. Periods: 24h, 7d, 30d, 90d, 365d, all. Set a station shortcode to show one station.</p>
                </section>
            </div>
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
        $search = substr($param('s'), 0, 200);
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
                $rows = $wpdb->get_results($wpdb->prepare("SELECT t.track_key,t.station,t.artist,t.title,v.ip_hash,v.created_at FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s ORDER BY %i ASC,v.track_key ASC,v.voter_hash ASC LIMIT %d OFFSET %d", $row_args), ARRAY_A);
            } else {
                $rows = $wpdb->get_results($wpdb->prepare("SELECT t.track_key,t.station,t.artist,t.title,v.ip_hash,v.created_at FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s ORDER BY %i DESC,v.track_key ASC,v.voter_hash ASC LIMIT %d OFFSET %d", $row_args), ARRAY_A);
            }
        }
        $params = ['page'=>'azns-vote-log','view'=>$view,'period'=>$period,'station'=>$station,'s'=>$search,'sort'=>$sort,'order'=>strtolower($direction)];
        $link = static fn($changes) => add_query_arg(array_merge($params, $changes), admin_url('admin.php'));
        $headers = ['date'=>'Date (UTC)', 'station'=>'Station','artist'=>'Artist','title'=>'Track'];
        if ($view === 'tracks') $headers = ['votes'=>'Votes','date'=>'Latest vote (UTC)','station'=>'Station','artist'=>'Artist','title'=>'Track'];
        else $headers['ip'] = 'IP fingerprint';
        ?>
        <div class="wrap azns-admin">
            <div class="azns-admin-heading"><div><h1>Vote Log &amp; Rankings</h1><p>Review listener activity, track rankings and manage votes.</p></div><a class="button" href="#azns-reset-zone">Reset votes</a></div>
            <?php AZNS_Admin::navigation('azns-vote-log'); ?>
            <?php $this->reset_notice(); ?>
            <section class="azns-admin-panel">
            <div class="azns-admin-section-heading"><h2>Voting activity</h2><span class="azns-admin-badge"><?php echo esc_html((string)$total . ' ' . ($view === 'tracks' ? 'tracks' : 'votes')); ?></span></div>
            <div class="azns-admin-tabs"><a class="button <?php echo $view === 'votes' ? 'button-primary' : ''; ?>" href="<?php echo esc_url($link(['view'=>'votes','sort'=>'date','order'=>'desc'])); ?>">Individual votes</a>
                <a class="button <?php echo $view === 'tracks' ? 'button-primary' : ''; ?>" href="<?php echo esc_url($link(['view'=>'tracks','sort'=>'votes','order'=>'desc'])); ?>">Track rankings</a></div>
            <form method="get" class="azns-admin-filter">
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
            <?php if (class_exists('AZNS_Reports')) AZNS_Reports::export_form($params); ?>
            <p><?php echo esc_html((string) $total); ?> <?php echo $view === 'tracks' ? 'tracks' : 'votes'; ?> · Page <?php echo esc_html("$page / $pages"); ?></p>
            <div class="azns-admin-table-scroll"><table class="widefat striped azns-admin-table"><thead><tr>
                <?php foreach ($headers as $column=>$label) : ?>
                    <th scope="col" <?php if ($sort === $column) echo 'aria-sort="' . ($direction === 'ASC' ? 'ascending' : 'descending') . '"'; ?>><a href="<?php echo esc_url($link(['sort'=>$column,'order'=>$sort === $column && $direction === 'DESC' ? 'asc' : 'desc'])); ?>"><?php echo esc_html($label . ($sort === $column ? ($direction === 'ASC' ? ' ↑' : ' ↓') : '')); ?></a></th>
                <?php endforeach; ?><th scope="col">Actions</th>
            </tr></thead><tbody>
                <?php if (!$rows) : ?><tr><td colspan="<?php echo esc_attr((string) (count($headers) + 1)); ?>"><?php echo is_array($rows) ? 'No votes found.' : 'Unable to read votes.'; ?></td></tr>
                <?php else : foreach ($rows as $row) : ?><tr>
                    <?php if ($view === 'tracks') : ?><td><?php echo esc_html($row['vote_count']); ?></td><?php endif; ?>
                    <td><?php echo esc_html($view === 'tracks' ? $row['last_vote'] : $row['created_at']); ?></td>
                    <td><?php echo esc_html($row['station']); ?></td><td><?php echo esc_html($row['artist']); ?></td><td><?php echo esc_html($row['title']); ?></td>
                    <?php if ($view === 'votes') : ?><td><?php echo esc_html($row['ip_hash'] !== '' ? substr($row['ip_hash'], 0, 12) : 'Legacy vote'); ?></td><?php endif; ?>
                    <td><?php $this->reset_track_form($row); ?></td>
                </tr><?php endforeach; endif; ?>
            </tbody></table></div>
            <p class="azns-admin-pagination"><?php if ($page > 1) : ?><a class="button" href="<?php echo esc_url($link(['paged'=>$page-1])); ?>">Previous</a> <?php endif; ?>
                <?php if ($page < $pages) : ?><a class="button" href="<?php echo esc_url($link(['paged'=>$page+1])); ?>">Next</a><?php endif; ?></p>
            </section>
            <?php $this->reset_controls(); ?>
        </div>
        <?php
    }

    private static function valid_reset_scope($scope, $target) {
        if (!is_string($scope) || !is_string($target)) return false;
        return match ($scope) {
            'all' => $target === '',
            'station' => (bool) preg_match('/^[a-z0-9_-]{1,200}$/D', $target),
            'track' => (bool) preg_match('/^[a-f0-9]{64}$/D', $target),
            default => false,
        };
    }

    private function reset_nonce_action($scope, $target) {
        return 'azns_reset_votes_' . $scope . ($scope === 'track' ? '_' . $target : '');
    }

    private function reset_fields($scope, $target = '') {
        ?>
        <input type="hidden" name="action" value="azns_reset_votes">
        <input type="hidden" name="reset_scope" value="<?php echo esc_attr($scope); ?>">
        <?php if ($scope !== 'station') : ?><input type="hidden" name="reset_target" value="<?php echo esc_attr($target); ?>"><?php endif; ?>
        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce($this->reset_nonce_action($scope,$target))); ?>">
        <?php
    }

    private function reset_confirmation($label) {
        ?>
        <label class="azns-admin-confirm">Type RESET to confirm <input type="text" name="reset_confirm" required autocomplete="off" pattern="RESET" placeholder="RESET"></label>
        <button type="submit" class="button azns-admin-danger-button"><?php echo esc_html($label); ?></button>
        <?php
    }

    private function reset_track_form($row) {
        ?>
        <details class="azns-admin-track-reset">
            <summary>Reset track</summary>
            <form method="post" class="azns-admin-reset-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php $this->reset_fields('track',$row['track_key']); ?>
                <p>Delete all votes and IP windows for <strong><?php echo esc_html($row['title']); ?></strong> (<?php echo esc_html($row['station']); ?>).</p>
                <?php $this->reset_confirmation('Permanently reset votes'); ?>
            </form>
        </details>
        <?php
    }

    private function reset_notice() {
        $result = isset($_GET['reset_result']) && is_string($_GET['reset_result']) ? sanitize_text_field(wp_unslash($_GET['reset_result'])) : '';
        $count = isset($_GET['reset_count']) && is_string($_GET['reset_count']) ? absint($_GET['reset_count']) : 0;
        if ($result === 'success') {
            echo '<div class="notice notice-success inline"><p>' . esc_html(sprintf('Reset complete. %d historical votes removed and matching IP windows cleared.', $count)) . '</p></div>';
        } elseif ($result === 'error') {
            echo '<div class="notice notice-error inline"><p>Reset failed. No changes were committed. Check database availability and try again.</p></div>';
        }
    }

    private function reset_controls() {
        global $wpdb;
        $tracks = $wpdb->prefix . 'azns_tracks';
        $station_codes = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT station FROM %i ORDER BY station ASC', $tracks));
        ?>
        <section id="azns-reset-zone" class="azns-admin-panel azns-admin-danger">
            <h2><span class="dashicons dashicons-warning" aria-hidden="true"></span> Reset votes</h2>
            <p>Permanent deletion of history and matching 24-hour IP windows. Filters do not limit a reset; station settings are preserved.</p>
            <div class="azns-admin-grid">
                <details class="azns-admin-reset-card">
                    <summary>Reset station</summary>
                    <form method="post" class="azns-admin-reset-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php $this->reset_fields('station'); ?>
                        <label>Station <select name="reset_target" required><option value="">Choose station</option>
                            <?php foreach ($station_codes as $code) : ?><option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($code); ?></option><?php endforeach; ?>
                        </select></label>
                        <p>Includes all stored server URLs for the selected shortcode.</p>
                        <?php $this->reset_confirmation('Reset station'); ?>
                    </form>
                </details>
                <details class="azns-admin-reset-card">
                    <summary>Reset all votes</summary>
                    <form method="post" class="azns-admin-reset-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php $this->reset_fields('all'); ?>
                        <p>Includes every station, including previously configured stations.</p>
                        <?php $this->reset_confirmation('Reset all votes'); ?>
                    </form>
                </details>
            </div>
        </section>
        <?php
    }

    public function handle_reset() {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        $posted = static fn($key) => isset($_POST[$key]) && is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
        $scope = $posted('reset_scope');
        $target = $posted('reset_target');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::valid_reset_scope($scope, $target) || $posted('reset_confirm') !== 'RESET') {
            wp_die('Invalid reset request.', '', ['response'=>400]);
        }
        check_admin_referer($this->reset_nonce_action($scope,$target));
        $result = $this->reset_votes($scope, $target);
        wp_safe_redirect(add_query_arg(['page'=>'azns-vote-log','reset_result'=>is_wp_error($result) ? 'error' : 'success','reset_count'=>is_wp_error($result) ? 0 : $result['votes']], admin_url('admin.php')));
        exit;
    }

    /** Internal admin operation; HTTP requests go through handle_reset() for nonce and confirmation. */
    public function reset_votes($scope, $target) {
        global $wpdb;
        if (!current_user_can('manage_options')) return $this->error('forbidden', 'Access denied.', 403);
        if (!self::valid_reset_scope($scope, $target)) return $this->error('invalid', 'Invalid reset scope.', 400);
        if (get_option(self::SCHEMA) !== self::SCHEMA_VERSION) return $this->error('database', 'Voting storage unavailable.', 503);
        $tracks = $wpdb->prefix . 'azns_tracks';
        $votes = $wpdb->prefix . 'azns_votes';
        $windows = $wpdb->prefix . 'azns_vote_windows';
        $rollback = function () use ($wpdb) {
            $wpdb->query('ROLLBACK');
            return $this->error('database', 'Unable to reset votes.', 503);
        };
        if ($wpdb->query('START TRANSACTION') === false) return $rollback();
        // Lock existing parent rows first, in key order. A concurrent vote either
        // commits before this reset or waits and may create a fresh vote afterwards.
        $keys = match ($scope) {
            'track' => $wpdb->get_col($wpdb->prepare('SELECT track_key FROM %i WHERE track_key=%s FOR UPDATE', $tracks, $target)),
            'station' => $wpdb->get_col($wpdb->prepare('SELECT track_key FROM %i WHERE station=%s ORDER BY track_key FOR UPDATE', $tracks, $target)),
            'all' => $wpdb->get_col($wpdb->prepare('SELECT track_key FROM %i ORDER BY track_key FOR UPDATE', $tracks)),
        };
        if ($wpdb->last_error || !is_array($keys)) return $rollback();
        $removed = 0;
        // Delete children before parents; use bounded parameter lists, one transaction.
        foreach (array_chunk($keys, 250) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            foreach ([$votes, $windows, $tracks] as $table) {
                // All identifiers/values are parameters; only placeholder tokens are constructed.
                $sql = $wpdb->prepare("DELETE FROM %i WHERE track_key IN ($placeholders)", array_merge([$table], $chunk));
                $count = $wpdb->query($sql);
                if ($count === false) return $rollback();
                if ($table === $votes) $removed += $count;
            }
        }
        if ($wpdb->query('COMMIT') === false) return $rollback();
        return ['votes'=>$removed, 'tracks'=>count($keys)];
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
        $row = $wpdb->get_row($wpdb->prepare("SELECT (SELECT COUNT(*) FROM %i WHERE track_key=%s) AS vote_count,w.vote_key,w.owner_hash,w.created_at,w.cancelled FROM (SELECT 1) AS anchor LEFT JOIN %i w ON w.track_key=%s AND w.ip_hash=%s", $table, $key, $windows, $key, $ip), ARRAY_A);
        if ($wpdb->last_error || !is_array($row)) return $this->error('database', 'Voting temporarily unavailable.', 503);
        $count = $row['vote_count'];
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
        // Lock the parent track before windows/votes. Reset uses the same lock order.
        if ($liked) {
            $clean = static fn($v) => is_string($v) ? sanitize_text_field($v) : '';
            $art = is_string($song['art'] ?? null) ? esc_url_raw($song['art'], ['https', 'http']) : '';
            if ($wpdb->query($wpdb->prepare("INSERT INTO %i (track_key,source_key,song_id,station,artist,title,art_url) VALUES (%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE track_key=track_key",
                $tracks, $key, self::source_key($station), $song_id, $station['shortcode'], $clean($song['artist'] ?? ''), $clean($song['title'] ?? ''), $art)) === false) return $rollback();
        }
        $parent = $wpdb->get_var($wpdb->prepare("SELECT track_key FROM %i WHERE track_key=%s FOR UPDATE", $tracks, $key));
        if ($wpdb->last_error || ($liked && $parent !== $key)) return $rollback();
        if ($parent === null) {
            if ($wpdb->query('COMMIT') === false) return $rollback();
            $data = $this->state_data($key, $voter, $ip);
            return is_wp_error($data) ? $data : $this->response($data);
        }
        // The unique key independently prevents duplicate votes for the same IP.
        if ($liked && $wpdb->query($wpdb->prepare("INSERT INTO %i (track_key,ip_hash,vote_key,owner_hash,created_at,cancelled) VALUES (%s,%s,'','','1970-01-01 00:00:00',0) ON DUPLICATE KEY UPDATE ip_hash=ip_hash", $windows, $key, $ip)) === false) return $rollback();
        $row = $wpdb->get_row($wpdb->prepare("SELECT vote_key,owner_hash,created_at,cancelled FROM %i WHERE track_key=%s AND ip_hash=%s FOR UPDATE", $windows, $key, $ip), ARRAY_A);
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
            if (!$browser && $wpdb->update($tracks, ['artist'=>$clean($song['artist'] ?? ''), 'title'=>$clean($song['title'] ?? ''), 'art_url'=>$art], ['track_key'=>$key], ['%s','%s','%s'], ['%s']) === false) return $rollback();
            if ($wpdb->query($wpdb->prepare("INSERT INTO %i (track_key,voter_hash,ip_hash,created_at) VALUES (%s,%s,%s,%s) ON DUPLICATE KEY UPDATE voter_hash=voter_hash", $votes, $key, $vote_key, $ip, $created)) === false) return $rollback();
            $result = $wpdb->query($wpdb->prepare("UPDATE %i SET vote_key=%s,owner_hash=%s,created_at=%s,cancelled=0 WHERE track_key=%s AND ip_hash=%s", $windows, $vote_key, $voter, $created, $key, $ip));
        } else {
            // Preserve the window on unlike: restoring the like reuses its original timestamp.
            if ($wpdb->delete($votes, ['track_key' => $key, 'voter_hash' => $row['vote_key']], ['%s', '%s']) === false) return $rollback();
            $result = $wpdb->query($wpdb->prepare("UPDATE %i SET cancelled=1 WHERE track_key=%s AND ip_hash=%s", $windows, $key, $ip));
        }
        if ($result === false || $wpdb->query('COMMIT') === false) return $rollback();
        $data = $this->state_data($key, $voter, $ip);
        return is_wp_error($data) ? $data : $this->response($data);
    }

    public static function chart_period($value) {
        return in_array($value, ['last-week','last-month'], true) ? $value : self::period($value);
    }

    public static function chart_group($value) {
        return in_array($value, ['combined','artist'], true) ? $value : 'track';
    }

    /** UTC calendar periods match the stored vote timestamps. Return [start,end] for current and prior. */
    public static function chart_ranges($period, $now) {
        $period = self::chart_period($period);
        $date = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('UTC'));
        if ($period === 'last-week') {
            $end = $date->modify('monday this week')->setTime(0,0);
            $start = $end->modify('-1 week');
            return [[$start->getTimestamp(),$end->getTimestamp()], [$start->modify('-1 week')->getTimestamp(),$start->getTimestamp()]];
        }
        if ($period === 'last-month') {
            $end = $date->modify('first day of this month')->setTime(0,0);
            $start = $end->modify('-1 month');
            return [[$start->getTimestamp(),$end->getTimestamp()], [$start->modify('-1 month')->getTimestamp(),$start->getTimestamp()]];
        }
        $span = self::PERIODS[$period];
        return $span ? [[$now-$span,$now+1],[$now-2*$span,$now-$span]] : [[null,null],null];
    }

    private function chart_rows($keys, $group, $range, $limit) {
        global $wpdb;
        $tracks = $wpdb->prefix . 'azns_tracks';
        $votes = $wpdb->prefix . 'azns_votes';
        $placeholders = implode(',', array_fill(0, count($keys), '%s'));
        $args = array_merge([$tracks, $votes], $keys);
        $where = "t.source_key IN ($placeholders)";
        if ($range[0] !== null) {
            $where .= ' AND v.created_at >= %s AND v.created_at < %s';
            $args[] = gmdate('Y-m-d H:i:s', $range[0]);
            $args[] = gmdate('Y-m-d H:i:s', $range[1]);
        }
        $args[] = $limit;
        // Each grouping uses its own fixed prepared SQL statement.
        if ($group === 'artist') {
            $where .= " AND TRIM(t.artist)<>''";
            $rows = $wpdb->get_results($wpdb->prepare("SELECT SHA2(LOWER(TRIM(t.artist)),256) AS track_key,'' AS station,'' AS artist,MIN(t.artist) AS title,'' AS art_url,COUNT(*) AS votes FROM %i t INNER JOIN %i v ON t.track_key=v.track_key WHERE $where GROUP BY SHA2(LOWER(TRIM(t.artist)),256) ORDER BY votes DESC,track_key ASC LIMIT %d", $args), ARRAY_A);
        } elseif ($group === 'combined') {
            // Group only known matching normalized artist/title. Unknown metadata stays separate.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT CASE WHEN TRIM(t.title)='' OR TRIM(t.artist)='' THEN t.track_key ELSE SHA2(CONCAT(LOWER(TRIM(t.artist)),CHAR(31),LOWER(TRIM(t.title))),256) END AS track_key,'' AS station,MIN(t.artist) AS artist,MIN(t.title) AS title,MIN(t.art_url) AS art_url,COUNT(*) AS votes FROM %i t INNER JOIN %i v ON t.track_key=v.track_key WHERE $where GROUP BY CASE WHEN TRIM(t.title)='' OR TRIM(t.artist)='' THEN t.track_key ELSE SHA2(CONCAT(LOWER(TRIM(t.artist)),CHAR(31),LOWER(TRIM(t.title))),256) END ORDER BY votes DESC,track_key ASC LIMIT %d", $args), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT t.track_key,t.station,t.artist,t.title,t.art_url,COUNT(*) AS votes FROM %i t INNER JOIN %i v ON t.track_key=v.track_key WHERE $where GROUP BY t.track_key,t.station,t.artist,t.title,t.art_url ORDER BY votes DESC,t.track_key ASC LIMIT %d", $args), ARRAY_A);
        }
        return !$wpdb->last_error && is_array($rows) ? $rows : null;
    }

    public function charts($request) {
        if (!$this->ready()) return $this->error('disabled', 'Charts unavailable.', 403);
        $stations = $request['station'] === 'all' ? $this->stations->all() : [$this->station($request)];
        $keys = [];
        foreach ($stations as $station) if ($station && self::enabled($station)) $keys[] = self::source_key($station);
        if (!$keys) return $this->response([]);
        $period = self::chart_period($request['period']);
        $group = self::chart_group($request['group']);
        $limit = max(1, min(50, is_numeric($request['limit']) ? (int) $request['limit'] : 10));
        [$range,$previous] = self::chart_ranges($period,time());
        $rows = $this->chart_rows($keys,$group,$range,$limit);
        if ($rows === null) return $this->error('database', 'Charts temporarily unavailable.', 503);
        if ($request['movement'] === 'yes' && $previous !== null && $rows) {
            $prior = $this->chart_rows($keys,$group,$previous,50);
            if ($prior === null) return $this->error('database', 'Charts temporarily unavailable.', 503);
            $positions = array_flip(array_column($prior,'track_key'));
            foreach ($rows as $i=>&$row) {
                $row['movement'] = isset($positions[$row['track_key']]) ? $positions[$row['track_key']] - $i : null;
            }
            unset($row);
        }
        return $this->response($rows);
    }

    public function routes() {
        foreach (['session' => ['GET', 'session'], 'state' => ['GET', 'state'], 'vote' => ['POST', 'vote'], 'charts' => ['GET', 'charts']] as $route => [$method, $callback]) {
            register_rest_route('azns/v1', '/likes/' . $route, ['methods' => $method, 'permission_callback' => '__return_true', 'callback' => [$this, $callback]]);
        }
    }
}
