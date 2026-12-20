<?php
define('ABSPATH', __DIR__);
define('ARRAY_A','ARRAY_A');
function sanitize_text_field($v) { return trim(strip_tags($v)); }
function sanitize_title($v) { return strtolower(preg_replace('/[^a-zA-Z0-9_-]/','', $v)); }
function wp_unslash($v) { return stripslashes($v); }
require __DIR__ . '/../includes/class-azns-likes.php';
require __DIR__ . '/../includes/class-azns-reports.php';
function verify($ok,$message) { if (!$ok) throw new RuntimeException($message); }
foreach (['=1+1','+1','-foo','@foo',"  =SUM(A1)", "\tformula","\rformula","＝1","\xEF\xBB\xBF=1"] as $value) {
    verify(AZNS_Reports::csv_cell($value) === "'" . $value,'Spreadsheet formula not escaped: ' . $value);
}
foreach (['Artist','Track name','1','2026-12-20 10:00:00','a=b'] as $value) verify(AZNS_Reports::csv_cell($value) === $value,'Ordinary cell changed');
$f=AZNS_Reports::filters(['view'=>'tracks','period'=>'30d','station'=>'Station_1','s'=>'Artist']);
verify($f === ['view'=>'tracks','station'=>'station_1','period'=>'30d','s'=>'Artist'],'Filter normalization failed');
$f=AZNS_Reports::filters(['view'=>[],'period'=>[],'station'=>[],'s'=>[]]);
verify($f === ['view'=>'votes','station'=>'','period'=>'all','s'=>''],'Malformed filters must safely default');
class ReportDatabase {
    public $prefix='wp_';
    public $last_error='';
    public $queries=[];
    function esc_like($s) {return addcslashes($s,'_%\\');}
    function prepare($sql,$args) {return [$sql,$args];}
    function get_results($q,$format) {$this->queries[]=$q;return [];}
    function get_row($q,$format) {$this->queries[]=$q;return ['votes'=>0,'tracks'=>0,'stations'=>0];}
}
$wpdb = new ReportDatabase();
AZNS_Reports::export_rows($f);
[$sql,$args]=$wpdb->queries[0];
verify(!str_contains($sql,'ip_hash') && !str_contains($sql,'SELECT t.station,t.song_id,t.artist,t.title,v.voter_hash') && end($args)===5001,'CSV must not select private identifiers and must bound results');
$f['view']='tracks';AZNS_Reports::export_rows($f);
verify(str_contains($wpdb->queries[1][0],'ORDER BY votes DESC'),'Track ranking sort failed');
verify(AZNS_Reports::analytics($f)['summary']['votes']===0,'Empty analytics result failed');
echo "CSV safety and report query tests passed.\n";
