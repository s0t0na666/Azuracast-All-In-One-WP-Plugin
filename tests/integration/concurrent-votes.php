<?php
/** Disposable CI only: two independent WP-CLI processes share a database. */
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'https://wp.example.test') throw new RuntimeException('Isolated CI WordPress expected.');
global $wpdb;
$mode = $args[0] ?? '';
$dir = getenv('AZNS_RACE_DIR');
if (!$dir || !is_dir($dir)) throw new RuntimeException('Race directory required');
$station = AZNS::get()->stations->get('ci_radio');
$key = AZNS_Likes::track_key($station, 'race_song');
$tracks = $wpdb->prefix . 'azns_tracks';
$votes = $wpdb->prefix . 'azns_votes';
$windows = $wpdb->prefix . 'azns_vote_windows';
$likes = new AZNS_Likes(AZNS::get()->stations, AZNS::get()->api);
if ($mode === 'assert-votes' || $mode === 'assert-reset') {
    $expected = $mode === 'assert-votes' ? 1 : 0;
    foreach ([$votes,$windows,$tracks] as $table) {
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE track_key=%s', $table,$key)) !== $expected) throw new RuntimeException('Race integrity failed: ' . $table);
    }
    echo "Concurrent operation integrity passed ($mode).\n";
    return;
}
if ($mode === 'reset') {
    wp_set_current_user((int)get_user_by('login','ciadmin')->ID);
    $result = $likes->reset_votes('track',$key);
    if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
    return;
}
if (!in_array($mode,['first','second','hold'],true)) throw new RuntimeException('Unexpected mode');
$_SERVER['REMOTE_ADDR'] = '192.0.2.50';
$cookie = str_repeat($mode === 'second' ? 'e' : 'f',64);
$_COOKIE['azns_voter_' . substr(hash('sha256',home_url()),0,12)] = $cookie;
$voter = hash_hmac('sha256','voter|' . $cookie,wp_salt('auth'));
$token = hash_hmac('sha256','vote|' . $voter,wp_salt('nonce'));
if ($mode !== 'second') {
    // The first connection holds the track lock while the second starts.
    add_filter('query', static function($sql) use ($dir,$windows) {
        if (str_starts_with($sql, 'INSERT INTO `' . $windows . '`')) {
            touch($dir . '/locked');
            usleep(2500000);
        }
        return $sql;
    });
}
$request = new WP_REST_Request('POST','/azns/v1/likes/vote');
$request->set_header('Content-Type','application/json');
$request->set_header('X-AZNS-Vote-Token',$token);
$request->set_header('Origin',home_url());
$request->set_body(wp_json_encode(['station'=>'ci_radio','song'=>'race_song','liked'=>true,'track'=>['id'=>'race_song','title'=>'Race Track','artist'=>'CI']]));
$response = rest_do_request($request);
if ($response->get_status() !== 200 || (int)$response->get_data()['votes'] > 1) throw new RuntimeException('Concurrent vote failed: ' . wp_json_encode($response->get_data()));
