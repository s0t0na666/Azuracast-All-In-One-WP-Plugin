<?php
/** Disposable CI only. Seed data for actual HTTP administration form tests. */
if (!defined('WP_CLI') || !WP_CLI || !in_array(home_url(), ['https://wp.example.test','http://127.0.0.1:8877'], true)) throw new RuntimeException('Isolated CI site required.');
global $wpdb;
$tracks = $wpdb->prefix . 'azns_tracks';
$votes = $wpdb->prefix . 'azns_votes';
$windows = $wpdb->prefix . 'azns_vote_windows';
if (($args[0] ?? '') === 'assert-empty') {
    foreach ([$tracks,$votes,$windows] as $table) {
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i',$table)) !== 0) throw new RuntimeException('Reset left data in ' . $table);
    }
    $s = AZNS_Likes::settings();
    if ($s['color'] !== '#1da5cc' || array_key_exists('hover_color', get_option(AZNS_Likes::OPT)) || count($s['stations']) !== 2) throw new RuntimeException('Saved color/stations not retained');
    foreach (['ci_radio','second'] as $slug) {
        $player = do_shortcode('[azura_player station="' . $slug . '"]');
        if (!str_contains($player, 'style="color:#1da5cc !important;background:transparent !important;box-shadow:none !important"')) throw new RuntimeException('Saved color not applied to ' . $slug);
    }
    return;
}
// A cacheable public page must not contain any visitor-specific voting secret.
$page_id = wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_name'=>'azns-cache-fixture','post_title'=>'Voting cache fixture','post_content'=>'<!-- wp:shortcode -->[azura_player station="ci_radio"]<!-- /wp:shortcode -->'], true);
if (is_wp_error($page_id) || !$page_id) throw new RuntimeException('Public page fixture failed.');
// Simulate the previous test build storing a hover color. It must disappear after saving.
update_option(AZNS_Likes::OPT, array_merge(AZNS_Likes::settings(), ['hover_color'=>'#8f2447']));
foreach (['ci_radio'=>['HTTP Track A','HTTP Track B'],'second'=>['HTTP Track C','HTTP Track D']] as $code=>$titles) {
    $station = AZNS::get()->stations->get($code);
    foreach ($titles as $title) {
        $song = strtolower(str_replace(' ','_',$title));
        $key = AZNS_Likes::track_key($station,$song);
        $ip = hash('sha256',$song);
        $voter = hash('sha256','vote'.$song);
        $data = ['track_key'=>$key,'source_key'=>AZNS_Likes::source_key($station),'song_id'=>$song,'station'=>$code,'artist'=>'HTTP CI','title'=>$title,'art_url'=>''];
        $now = gmdate('Y-m-d H:i:s');
        if ($wpdb->insert($tracks,$data) !== 1 || $wpdb->insert($votes,['track_key'=>$key,'voter_hash'=>$voter,'ip_hash'=>$ip,'created_at'=>$now]) !== 1 || $wpdb->insert($windows,['track_key'=>$key,'ip_hash'=>$ip,'vote_key'=>$voter,'owner_hash'=>$voter,'created_at'=>$now,'cancelled'=>0]) !== 1) throw new RuntimeException('Fixture insert failed');
    }
}
