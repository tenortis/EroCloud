<?php

/**
 * URL zum Film X
 */

define('SAFE_INC', 1);

include_once("../config.inc.php");
include_once(API_DIR."/common.inc.php");

$api = array();

// Prüfen ob der user_streaming_key angegeben wurde
if (!isset($_GET['user_streaming_key']) || !is_string($_GET['user_streaming_key'])) {
    $api['error'] = 'no user_streaming_key received';
    print_xml($api);
}

// Prüfen ob der movie_id existiert
if (!isset($_GET['movie_id']) || !is_string($_GET['movie_id'])) {
    $api['error'] = 'no movie_id received';
    print_xml($api);
}


// Prüfen URL für Streaming oder Download generiert werden soll
if (!isset($_GET['buy_as']) OR !is_string($_GET['buy_as']) OR ($_GET['buy_as'] != 'streaming' AND $_GET['buy_as'] != 'download')) {
    $api['error'] = 'no buy_as received';
    print_xml($api);
}

$user_streaming_key = trim((string)$_GET['user_streaming_key']);
$movie_id = trim((string)$_GET['movie_id']);

if (
    preg_match('/^[A-Za-z0-9._-]{8,160}$/', $user_streaming_key) !== 1
    || preg_match('/^[A-Za-z0-9._-]{1,128}$/', $movie_id) !== 1
) {
    $api['error'] = 'access denid';
    print_xml($api);
}

// Prüfen ob der user_streaming_key existiert
$rs_user_streaming_key = p4c_query("SELECT * FROM `movies_access` WHERE `user_streaming_key` = '". p4c_escape_string($user_streaming_key)."' LIMIT 1;",__FILE__,__LINE__);
if (!$rs_user_streaming_key || p4c_num_rows($rs_user_streaming_key) == 0) {
    $api['error'] = 'access denid';
    print_xml($api);
}
$access_obj = p4c_fetch_object($rs_user_streaming_key);
if (!$access_obj) {
    $api['error'] = 'access denid';
    print_xml($api);
}

$rs_movie = p4c_query("SELECT * FROM `movies` WHERE `file_id`='".p4c_escape_string($movie_id)."' LIMIT 1;",__FILE__,__LINE__);
if (p4c_num_rows($rs_movie) == 0) {
    $api['error'] = 'movie_id not exists';
    print_xml($api);
}

$movie_obj = p4c_fetch_object($rs_movie);
if (!$movie_obj) {
    $api['error'] = 'movie_id not exists';
    print_xml($api);
}
$resolution = explode('x', (string)($movie_obj->resolution ?? ''));

// Bestehendes gültiges Access-Token wiederverwenden (damit ein bereits aktiver TV-/AirPlay-/Chromecast-Stream
// bei einem erneuten Seitenaufruf nicht abgebrochen wird) und Gültigkeit auf 6 Stunden verlängern.
if (isset($access_obj->access_token) && $access_obj->access_token !== '' && isset($access_obj->access_token_datetime) && (string)$access_obj->access_token_datetime > date("Y-m-d H:i:s")) {
    $access_token = $access_obj->access_token;
} else {
    $access_token = randomString(10);
}

p4c_query("UPDATE `movies_access` SET 
    `access_token` = '".p4c_escape_string($access_token)."',
    `access_token_datetime` = '".date("Y-m-d H:i:s", strtotime("+6 hours"))."'
WHERE `user_streaming_key` = '". p4c_escape_string($user_streaming_key)."' LIMIT 1;",__FILE__,__LINE__);

if ($_GET['buy_as'] == 'download') {
    $api['movie_url'] = API_URL.'/Downloader/'.$user_streaming_key.'/'.$movie_id.'/'.$access_token;
} else {
    $api['movie_url']           = API_URL.'/Player/'.$user_streaming_key.'/'.$movie_id.'/'.$access_token;
    $api['movie_url_mobil_mp4'] = $api['movie_url'];
    $api['poster_url_fsk16']    = API_URL.'/PlayerPoster/FSK16/'.$movie_id;
    $api['poster_url_fsk18']    = API_URL.'/PlayerPoster/FSK18/'.$movie_id;
    $api['width']               = isset($resolution[0]) ? $resolution[0] : '';
    $api['height']              = isset($resolution[1]) ? $resolution[1] : '';

}

// Garbage Collection
p4c_close(DB_HOST);
	
// PHP Fehlermeldung loggen
p4c_errorlog(error_get_last());

print_xml($api);

?>
