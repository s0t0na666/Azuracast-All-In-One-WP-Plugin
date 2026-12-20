<?php
/** Run only through WP-CLI in the disposable CI database, never on a live site. */
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'https://wp.example.test') {
    throw new RuntimeException('Isolated CI WordPress expected.');
}
global $wpdb;
function azns_ci_check($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
}
function azns_ci_request($method, $route, $params = [], $headers = []) {
    $req = new WP_REST_Request($method, '/azns/v1/' . $route);
    foreach ($headers as $name => $value) $req->set_header($name, $value);
    if ($method === 'POST') {
        $req->set_header('Content-Type', 'application/json');
        $req->set_body(wp_json_encode($params));
    } else {
        $req->set_query_params($params);
    }
    return rest_do_request($req);
}
function azns_ci_response($response, $status = 200) {
    azns_ci_check($response->get_status() === $status, 'Unexpected REST status: ' . wp_json_encode($response->get_data()));
    return $response->get_data();
}
function azns_ci_voter($cookie, $ip) {
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_COOKIE['azns_voter_' . substr(hash('sha256', home_url()), 0, 12)] = str_repeat($cookie, 64);
    $session = azns_ci_response(azns_ci_request('GET', 'likes/session'));
    return ['X-AZNS-Vote-Token' => $session['token'], 'Origin' => home_url()];
}

update_option(AZNS_Stations::OPT, ['default'=>'ci_radio','stations'=>[
    ['name'=>'CI Radio','shortcode'=>'ci_radio','url'=>'https://radio.example.test','theme'=>'dark'],
    ['name'=>'Second','shortcode'=>'second','url'=>'https://radio.example.test','theme'=>'dark'],
]]);
update_option(AZNS_Likes::OPT, ['enabled'=>true,'stations'=>['ci_radio','second'],'verification'=>'browser']);
AZNS_Likes::install();
azns_ci_check(get_option(AZNS_Likes::SCHEMA) === AZNS_Likes::SCHEMA_VERSION, 'Schema install did not complete: ' . $wpdb->last_error);
$tracks = $wpdb->prefix . 'azns_tracks';
$votes = $wpdb->prefix . 'azns_votes';
$windows = $wpdb->prefix . 'azns_vote_windows';
$station = AZNS::get()->stations->get('ci_radio');
$key = AZNS_Likes::track_key($station,'legacy_song');
// Simulate upgrade from v1 vote storage, then prove the legacy vote survives.
$wpdb->insert($tracks, ['track_key'=>$key,'source_key'=>AZNS_Likes::source_key($station),'song_id'=>'legacy_song','station'=>'ci_radio','artist'=>'Legacy','title'=>'Old Song','art_url'=>'']);
$wpdb->insert($votes, ['track_key'=>$key,'voter_hash'=>str_repeat('a',64),'created_at'=>gmdate('Y-m-d H:i:s',time()-172800)]);
azns_ci_check($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $votes)) == 1,'Legacy fixture failed');
azns_ci_check($wpdb->query($wpdb->prepare("ALTER TABLE %i DROP COLUMN ip_hash", $votes)) !== false,'Version 1 simulation failed');
azns_ci_check($wpdb->query($wpdb->prepare("DROP TABLE %i", $windows)) !== false,'Version 1 simulation failed');
update_option(AZNS_Likes::SCHEMA,'1');
AZNS_Likes::install();
azns_ci_check(get_option(AZNS_Likes::SCHEMA) === AZNS_Likes::SCHEMA_VERSION, 'Schema upgrade failed: ' . $wpdb->last_error);
azns_ci_check($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE track_key=%s", $votes,$key)) == 1,'Legacy record lost');

$base = ['station'=>'ci_radio','song'=>'song1','liked'=>true,'track'=>['id'=>'song1','artist'=>'CI Artist','title'=>'CI Track','art'=>'']];
$headers = azns_ci_voter('b','192.0.2.1');
$cast = static fn($params,$h) => azns_ci_response(azns_ci_request('POST','likes/vote',$params,$h));
$r = $cast($base,$headers);
azns_ci_check($r['votes'] === 1 && $r['liked'] && $r['can_toggle'],'Like did not persist');
$expiry = $r['expires_at'];
$r = $cast($base,$headers);
azns_ci_check($r['votes'] === 1,'Duplicate vote inserted');
$other = azns_ci_voter('c','192.0.2.1');
$r = $cast($base,$other);
azns_ci_check($r['votes'] === 1 && !$r['can_toggle'],'Same-IP vote not locked');
$headers = azns_ci_voter('b','192.0.2.1');
$r = $cast(array_replace($base,['liked'=>false]),$headers);
azns_ci_check($r['votes'] === 0 && !$r['liked'] && $r['expires_at'] === $expiry,'Unlike failed');
$r = $cast($base,$headers);
azns_ci_check($r['votes'] === 1 && $r['expires_at'] === $expiry,'Restore changed original window');
$track_key = AZNS_Likes::track_key($station,'song1');
$old = gmdate('Y-m-d H:i:s',time()-86401);
$wpdb->update($windows,['created_at'=>$old],['track_key'=>$track_key]);
$wpdb->update($votes,['created_at'=>$old],['track_key'=>$track_key]);
$r = $cast($base,$headers);
azns_ci_check($r['votes'] === 2,'Expired window not renewed');
$headers = azns_ci_voter('d','192.0.2.2');
$r = $cast($base,$headers);
azns_ci_check($r['votes'] === 3,'Different IP could not vote');
$charts = azns_ci_response(azns_ci_request('GET','likes/charts',['station'=>'ci_radio','period'=>'24h','limit'=>10]));
azns_ci_check(count($charts) === 1 && (int)$charts[0]['votes'] === 2,'24h chart failed');
$charts = azns_ci_response(azns_ci_request('GET','likes/charts',['station'=>'all','period'=>'all','limit'=>10]));
azns_ci_check(count($charts) === 2 && (int)$charts[0]['votes'] === 3,'Historical chart failed');

// Exercise server verification without relying on external DNS in CI.
update_option(AZNS_Likes::OPT, ['enabled'=>true,'stations'=>['ci_radio','second'],'verification'=>'server']);
$mock = static fn($pre,$args,$url) => str_contains($url,'radio.example.test') ? new WP_Error('http_request_failed','CI outbound blocked') : $pre;
add_filter('pre_http_request',$mock,10,3);
azns_ci_response(azns_ci_request('POST','likes/vote',array_replace($base,['station'=>'second']),$headers),503);
remove_filter('pre_http_request',$mock,10);
$mock = static fn($pre,$args,$url) => str_contains($url,'radio.example.test') ? ['headers'=>[],'body'=>wp_json_encode(['now_playing'=>['song'=>['id'=>'song1','artist'=>'CI Artist','title'=>'CI Track']]]),'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[]] : $pre;
add_filter('pre_http_request',$mock,10,3);
$r = $cast(array_replace($base,['station'=>'second']),$headers);
azns_ci_check($r['votes'] === 1,'Server verified mode or station isolation failed');
remove_filter('pre_http_request',$mock,10);

// Actual SQL in admin log, both sort directions; no untrusted SQL fragments.
wp_set_current_user((int)get_user_by('login','ciadmin')->ID);
require_once ABSPATH . 'wp-admin/includes/template.php';
$likes = new AZNS_Likes(AZNS::get()->stations,AZNS::get()->api);
foreach (['votes','tracks'] as $view) {
    foreach (['asc','desc'] as $order) {
        $_GET = ['view'=>$view,'order'=>$order,'sort'=>$view === 'tracks' ? 'votes' : 'date','s'=>'CI','period'=>'all'];
        ob_start(); $likes->log_page(); $html=ob_get_clean();
        azns_ci_check($wpdb->last_error === '' && str_contains($html,'CI Track'),'Admin log query failed: ' . $wpdb->last_error);
    }
}
// Confirm reset links, confirmation scope and nonce render for administrators.
$_GET = ['view'=>'tracks','reset_scope'=>'track','reset_target'=>$track_key];
ob_start(); $likes->log_page(); $html=ob_get_clean();
azns_ci_check(str_contains($html,'Permanently reset votes') && str_contains($html,'_wpnonce') && str_contains($html,$track_key),'Reset confirmation missing');
$settings_before = get_option(AZNS_Likes::OPT);
$stations_before = get_option(AZNS_Stations::OPT);
wp_set_current_user(0);
azns_ci_check(is_wp_error($likes->reset_votes('all','')),'Anonymous reset accepted');
wp_set_current_user((int)get_user_by('login','ciadmin')->ID);
azns_ci_check(is_wp_error($likes->reset_votes('all','unexpected')),'Invalid scope accepted');
$count = static fn($table,$k) => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE track_key=%s',$table,$k));
$second_key = AZNS_Likes::track_key(AZNS::get()->stations->get('second'),'song1');
$before = [$count($votes,$track_key),$count($windows,$track_key),$count($tracks,$track_key)];
// Force a genuine database failure after deleting votes, before deleting IP windows.
$failure = static fn($sql) => str_starts_with($sql,'DELETE FROM `' . $windows . '`') ? 'DELETE FROM non_existent_ci_table' : $sql;
add_filter('query',$failure);
$previous_suppress = $wpdb->suppress_errors(true);
$failed = $likes->reset_votes('track',$track_key);
$wpdb->suppress_errors($previous_suppress);
remove_filter('query',$failure);
azns_ci_check(is_wp_error($failed) && $before === [$count($votes,$track_key),$count($windows,$track_key),$count($tracks,$track_key)],'Reset rollback lost data');
$r = $likes->reset_votes('track',$track_key);
azns_ci_check(!is_wp_error($r) && $r['votes'] === 3 && $count($votes,$track_key) === 0 && $count($windows,$track_key) === 0 && $count($tracks,$track_key) === 0,'Track reset failed');
azns_ci_check($count($votes,$key) === 1 && $count($votes,$second_key) === 1,'Track reset touched unrelated votes');
$r = azns_ci_response(azns_ci_request('GET','likes/state',['station'=>'ci_radio','song'=>'song1'],$headers));
azns_ci_check(!$r['liked'] && $r['can_toggle'] && $r['votes'] === 0 && $r['expires_at'] === null,'Heart state stale after reset');
$charts = azns_ci_response(azns_ci_request('GET','likes/charts',['station'=>'ci_radio','period'=>'all','limit'=>10]));
azns_ci_check(count($charts) === 1 && $charts[0]['track_key'] === $key,'Chart stale after reset');
$r = $likes->reset_votes('station','ci_radio');
azns_ci_check(!is_wp_error($r) && $count($votes,$key) === 0 && $count($tracks,$key) === 0 && $count($votes,$second_key) === 1,'Station reset scope failed');
$r = $likes->reset_votes('all','');
azns_ci_check(!is_wp_error($r),'All reset failed');
foreach ([$votes,$windows,$tracks] as $table) azns_ci_check((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i',$table)) === 0,'Records left after reset');
azns_ci_check($settings_before === get_option(AZNS_Likes::OPT) && $stations_before === get_option(AZNS_Stations::OPT),'Reset changed settings');
update_option(AZNS_Likes::OPT, array_replace($settings_before,['verification'=>'browser']));
$r = $cast($base,$headers);
azns_ci_check($r['votes'] === 1 && $r['liked'],'Could not vote again after reset');
$likes->reset_votes('all','');
echo 'WordPress ' . get_bloginfo('version') . ', PHP ' . PHP_VERSION . ', database ' . $wpdb->db_version() . ": real database/REST checks passed.\n";
