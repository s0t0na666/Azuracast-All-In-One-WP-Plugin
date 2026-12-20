<?php
if (!defined('ABSPATH')) { exit; }

/** Administrator-only reports. Deliberately never export IP or voter fingerprints. */
final class AZNS_Reports {
    const EXPORT_LIMIT = 5000;
    private $stations;
    private $screen;

    public function __construct($stations) {
        $this->stations = $stations;
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        add_action('admin_post_azns_export_votes', [$this, 'download']);
    }

    public function menu() {
        $this->screen = add_submenu_page('azns', 'Vote Analytics', 'Vote Analytics', 'manage_options', 'azns-analytics', [$this, 'page']);
    }

    public function enqueue($screen) {
        if ($screen === $this->screen) AZNS_Admin::enqueue_assets();
    }

    public static function filters($input, $default_period = 'all') {
        $get = static fn($key, $default = '') => isset($input[$key]) && is_string($input[$key]) ? sanitize_text_field(wp_unslash($input[$key])) : $default;
        return [
            'view' => $get('view') === 'tracks' ? 'tracks' : 'votes',
            'station' => sanitize_title($get('station')),
            'period' => AZNS_Likes::period($get('period', $default_period)),
            's' => substr($get('s'), 0, 200),
        ];
    }

    private static function query_args($f) {
        global $wpdb;
        $like = '%' . $wpdb->esc_like($f['s']) . '%';
        $interval = AZNS_Likes::PERIODS[$f['period']];
        $cutoff = $interval ? gmdate('Y-m-d H:i:s', time() - $interval) : '1970-01-01 00:00:00';
        return [$wpdb->prefix . 'azns_votes', $wpdb->prefix . 'azns_tracks', $f['station'], $f['station'], $f['s'], $like, $like, $like, $cutoff];
    }

    private const FILTER_SQL = "FROM %i v INNER JOIN %i t ON t.track_key=v.track_key WHERE (%s='' OR t.station=%s) AND (%s='' OR t.artist LIKE %s OR t.title LIKE %s OR t.song_id LIKE %s) AND v.created_at >= %s";

    /** Spreadsheet formula injection protection, including leading whitespace/control characters. */
    public static function csv_cell($value) {
        $value = (string) $value;
        if (preg_match('/^(?:[\p{Z}\x00-\x20\x{FEFF}]*[=+\-@＝＋－＠]|[\t\r\n])/u', $value)) return "'" . $value;
        return $value;
    }

    public static function export_rows($filters) {
        global $wpdb;
        $args = array_merge(self::query_args($filters), [self::EXPORT_LIMIT + 1]);
        if ($filters['view'] === 'tracks') {
            return $wpdb->get_results($wpdb->prepare('SELECT t.station,t.song_id,t.artist,t.title,COUNT(*) AS votes,MAX(v.created_at) AS last_vote ' . self::FILTER_SQL . ' GROUP BY t.track_key,t.station,t.song_id,t.artist,t.title ORDER BY votes DESC,t.track_key ASC LIMIT %d', $args), ARRAY_A);
        }
        return $wpdb->get_results($wpdb->prepare('SELECT t.station,t.song_id,t.artist,t.title,v.created_at ' . self::FILTER_SQL . ' ORDER BY v.created_at DESC,v.track_key ASC,v.voter_hash ASC LIMIT %d', $args), ARRAY_A);
    }

    public static function export_form($filters) {
        ?>
        <form method="post" class="azns-admin-filter" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="azns_export_votes">
            <?php wp_nonce_field('azns_export_votes'); ?>
            <?php foreach (['view','station','period','s'] as $field) : ?>
                <input type="hidden" name="<?php echo esc_attr($field); ?>" value="<?php echo esc_attr($filters[$field]); ?>">
            <?php endforeach; ?>
            <button class="button" type="submit">Download CSV</button>
            <span class="description">Current filters, up to <?php echo esc_html((string) self::EXPORT_LIMIT); ?> rows. Votes newest first; rankings by votes. No IP or voter identifiers.</span>
        </form>
        <?php
    }

    public function download() {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('Invalid export request.', '', ['response'=>400]);
        check_admin_referer('azns_export_votes');
        if (get_option(AZNS_Likes::SCHEMA) !== AZNS_Likes::SCHEMA_VERSION) wp_die('Voting storage unavailable.', '', ['response'=>503]);
        global $wpdb;
        $f = self::filters($_POST);
        $rows = self::export_rows($f);
        if (!is_array($rows) || $wpdb->last_error) wp_die('Unable to export votes.', '', ['response'=>503]);
        if (count($rows) > self::EXPORT_LIMIT) wp_die('Too many results. Return to the Vote Log and select a narrower station, period or search.', '', ['response'=>400]);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="azns-' . $f['view'] . '-' . gmdate('Y-m-d') . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $stream = fopen('php://output', 'wb');
        if ($stream === false) exit;
        // UTF-8 BOM helps spreadsheet applications retain Unicode track names.
        fwrite($stream, "\xEF\xBB\xBF");
        $header = ['Station','Song ID','Artist','Track'];
        $header = array_merge($header, $f['view'] === 'tracks' ? ['Votes','Latest vote UTC'] : ['Vote UTC']);
        fputcsv($stream, $header, ',', '"', '');
        foreach ($rows as $row) fputcsv($stream, array_map([self::class,'csv_cell'], array_values($row)), ',', '"', '');
        fclose($stream);
        exit;
    }

    /** Bounded result sets. The aggregated data is historical, including removed stations. */
    public static function analytics($filters) {
        global $wpdb;
        $args = self::query_args($filters);
        $summary = $wpdb->get_row($wpdb->prepare('SELECT COUNT(*) AS votes,COUNT(DISTINCT t.track_key) AS tracks,COUNT(DISTINCT t.station) AS stations ' . self::FILTER_SQL, $args), ARRAY_A);
        if ($wpdb->last_error || !is_array($summary)) return null;
        $stations = $wpdb->get_results($wpdb->prepare('SELECT t.station,COUNT(*) AS votes,COUNT(DISTINCT t.track_key) AS tracks ' . self::FILTER_SQL . ' GROUP BY t.station ORDER BY votes DESC,t.station ASC LIMIT 100', $args), ARRAY_A);
        if ($wpdb->last_error || !is_array($stations)) return null;
        $format = match ($filters['period']) {
            '24h' => '%Y-%m-%d %H:00',
            '365d', 'all' => '%Y-%m',
            default => '%Y-%m-%d',
        };
        $history = $wpdb->get_results($wpdb->prepare('SELECT DATE_FORMAT(v.created_at,%s) AS bucket,COUNT(*) AS votes ' . self::FILTER_SQL . ' GROUP BY bucket ORDER BY bucket DESC LIMIT 120', array_merge([$format], $args)), ARRAY_A);
        if ($wpdb->last_error || !is_array($history)) return null;
        $top = $wpdb->get_results($wpdb->prepare('SELECT t.station,t.artist,t.title,COUNT(*) AS votes ' . self::FILTER_SQL . ' GROUP BY t.track_key,t.station,t.artist,t.title ORDER BY votes DESC,t.track_key ASC LIMIT 10', $args), ARRAY_A);
        if ($wpdb->last_error || !is_array($top)) return null;
        return ['summary'=>$summary,'stations'=>$stations,'history'=>array_reverse($history),'top'=>$top];
    }

    public function page() {
        if (!current_user_can('manage_options')) return;
        $f = self::filters($_GET, '7d');
        $f['s'] = '';
        $data = get_option(AZNS_Likes::SCHEMA) === AZNS_Likes::SCHEMA_VERSION ? self::analytics($f) : null;
        ?>
        <div class="wrap azns-admin">
            <div class="azns-admin-heading"><div><h1>Vote Analytics</h1><p>Compare station engagement and track popularity.</p></div><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=azns-vote-log')); ?>">Vote log</a></div>
            <?php AZNS_Admin::navigation('azns-analytics'); ?>
            <section class="azns-admin-panel">
                <form method="get" class="azns-admin-filter">
                    <input type="hidden" name="page" value="azns-analytics">
                    <label>Station <select name="station"><option value="">All stations</option>
                        <?php foreach ($this->stations->all() as $station) : ?>
                            <option value="<?php echo esc_attr($station['shortcode']); ?>" <?php selected($f['station'],$station['shortcode']); ?>><?php echo esc_html($station['name']); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Period <select name="period">
                        <?php foreach (['24h'=>'Last 24 hours','7d'=>'Last 7 days','30d'=>'Last 30 days','90d'=>'Last 90 days','365d'=>'Last year','all'=>'All time'] as $value=>$label) : ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($f['period'],$value); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <button type="submit" class="button button-primary">Apply filters</button>
                </form>
            </section>
            <?php if ($data === null) : ?><div class="notice notice-error inline"><p>Vote analytics are currently unavailable.</p></div>
            <?php else : ?>
            <div class="azns-report-kpis">
                <?php foreach (['votes'=>'Votes','tracks'=>'Distinct tracks','stations'=>'Stations with votes'] as $key=>$label) : ?>
                    <section class="azns-admin-panel"><h2><?php echo esc_html($label); ?></h2><strong><?php echo esc_html(number_format_i18n((int)$data['summary'][$key])); ?></strong></section>
                <?php endforeach; ?>
            </div>
            <div class="azns-admin-grid">
                <section class="azns-admin-panel"><h2>Votes over time (UTC)</h2><p class="description">Only periods with votes are shown; monthly buckets for long periods (latest 120).</p>
                    <?php self::bars($data['history'],'bucket'); ?>
                </section>
                <section class="azns-admin-panel"><h2>Votes by station</h2><p class="description">Includes historical station shortcodes; top 100.</p>
                    <?php self::bars($data['stations'],'station'); ?>
                </section>
                <section class="azns-admin-panel azns-admin-wide"><h2>Top 10 tracks</h2>
                    <div class="azns-admin-table-scroll"><table class="widefat striped"><thead><tr><th scope="col">Station</th><th scope="col">Artist</th><th scope="col">Track</th><th scope="col">Votes</th></tr></thead><tbody>
                    <?php if (!$data['top']) : ?><tr><td colspan="4">No votes in this period.</td></tr><?php endif; ?>
                    <?php foreach ($data['top'] as $row) : ?><tr><?php foreach (['station','artist','title','votes'] as $field) : ?><td><?php echo esc_html((string)$row[$field]); ?></td><?php endforeach; ?></tr><?php endforeach; ?>
                    </tbody></table></div>
                </section>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function bars($rows, $key) {
        if (!$rows) { echo '<p>No votes in this period.</p>'; return; }
        $max = max(1, max(array_map(static fn($row) => (int)$row['votes'], $rows)));
        echo '<ul class="azns-report-bars">';
        foreach ($rows as $row) {
            $value = (int)$row['votes'];
            printf('<li><span>%s</span><progress aria-label="%s" value="%s" max="%s"></progress><strong>%s</strong></li>', esc_html($row[$key]), esc_attr($row[$key]), esc_attr((string)$value), esc_attr((string)$max), esc_html(number_format_i18n($value)));
        }
        echo '</ul>';
    }
}
