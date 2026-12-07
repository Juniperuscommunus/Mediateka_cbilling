<?php
/* Run with php -n: deterministic HTTP transcripts exercise the actual relay callbacks. */
if (extension_loaded('curl')) throw new Exception('Run this test with php -n');
$names = array('CURLOPT_URL','CURLOPT_RETURNTRANSFER','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT',
    'CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_CAINFO','CURLOPT_HTTPHEADER',
    'CURLOPT_WRITEFUNCTION','CURLINFO_HTTP_CODE','CURLOPT_LOW_SPEED_LIMIT','CURLOPT_LOW_SPEED_TIME',
    'CURLOPT_FOLLOWLOCATION','CURLOPT_MAXREDIRS','CURLOPT_NOBODY','CURLOPT_HEADERFUNCTION','CURLINFO_EFFECTIVE_URL');
foreach ($names as $i => $name) define($name, $i + 1);
function cbml_get($a, $k, $d = null) { return is_array($a) && isset($a[$k]) ? $a[$k] : $d; }
require dirname(__FILE__) . '/../plugin/lib/menu.php';
require dirname(__FILE__) . '/../plugin/lib/api.php';
require dirname(__FILE__) . '/../plugin/lib/native.php';
require dirname(__FILE__) . '/../plugin/lib/relay.php';
$scenario = 'range'; $stream_calls = 0; $api_calls = 0; $checks = 0;
function rc($value, $name) { global $checks; if (!$value) throw new Exception($name); ++$checks; }
function curl_init() { return (object)array('options' => array(), 'status' => 0); }
function curl_setopt($h, $key, $value) { $h->options[$key] = $value; return true; }
function curl_getinfo($h, $key) { return $key === CURLINFO_EFFECTIVE_URL ? $h->options[CURLOPT_URL] : $h->status; }
function curl_close($h) { }
function curl_exec($h) {
    global $scenario, $stream_calls, $api_calls;
    $o = $h->options; $url = $o[CURLOPT_URL];
    if (strpos($url, 'https://protected-api.com') === 0) {
        ++$api_calls; $path = substr($url, strlen('https://protected-api.com'));
        $fixture = json_decode(file_get_contents(dirname(__FILE__) . '/fixtures/api_responses.json'), true);
        if ($path === '/auth/info') rc($o[CURLOPT_HTTPHEADER][1] === 'x-public-key: fixture-public', 'API auth header');
        $h->status = 200; $body = json_encode($fixture[$path]);
        rc(call_user_func($o[CURLOPT_WRITEFUNCTION], $h, $body) === strlen($body), 'bounded API body callback'); return true;
    }
    ++$stream_calls;
    rc($url === 'https://media.invalid/vod/s2e3.mp4?token=fixture-private-token', 'provider URL resolved privately');
    rc($o[CURLOPT_SSL_VERIFYPEER] === true && $o[CURLOPT_SSL_VERIFYHOST] === 2, 'relay verifies TLS');
    $header = $o[CURLOPT_HEADERFUNCTION]; $write = $o[CURLOPT_WRITEFUNCTION];
    if ($scenario === 'hls') {
        foreach (array("HTTP/1.1 200 OK\r\n", "Content-Type: application/vnd.apple.mpegurl\r\n", "\r\n") as $line) call_user_func($header, $h, $line);
        if (empty($o[CURLOPT_NOBODY])) call_user_func($write, $h, "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1000000\nvariant/index.m3u8?token=fixture-private-token\n");
    } elseif ($scenario === 'range') {
        rc($o[CURLOPT_HTTPHEADER] === array('Range: bytes=100-107'), 'seek forwarded without public key');
        foreach (array("HTTP/1.1 302 Found\r\n", "Location: https://cdn.invalid/?token=fixture-private-token\r\n", "Content-Length: 21\r\n", "\r\n") as $line) call_user_func($header, $h, $line);
        call_user_func($write, $h, 'fixture-private-token');
        foreach (array("HTTP/1.1 206 Partial Content\r\n", "Content-Type: video/mp4\r\n", "Content-Range: bytes 100-107/1000\r\n", "Content-Length: 8\r\n", "\r\n") as $line) call_user_func($header, $h, $line);
        if (empty($o[CURLOPT_NOBODY])) call_user_func($write, $h, "\x00\x01VIDEO!");
    } elseif ($scenario === 'error') {
        foreach (array("HTTP/1.1 500 Error\r\n", "Content-Type: text/html\r\n", "\r\n") as $line) call_user_func($header, $h, $line);
        call_user_func($write, $h, 'fixture-private-token');
    } elseif ($scenario === 'unsatisfiable') {
        foreach (array("HTTP/1.1 416 Range Not Satisfiable\r\n", "Content-Range: bytes */1000\r\n", "Content-Length: 21\r\n", "\r\n") as $line) call_user_func($header, $h, $line);
        call_user_func($write, $h, 'fixture-private-token');
    }
    return true;
}
function capture_relay($data, $server, $q) { ob_start(); CbmlRelay::serve($data, $server, $q); return ob_get_clean(); }
$data = str_replace('\\', '/', realpath(dirname(__FILE__) . '/../test-work')) . '/relay';
CbmlStore::write($data . '/access.json', array('key' => 'fixture-public'));
$api = new CbmlApi($data, 'fixture-public');
$q = array('scope' => $api->scope(), 'id' => '200', 's' => '2', 'e' => '3');
$server = array('REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => 'GET', 'HTTP_RANGE' => 'bytes=100-107');
rc(capture_relay($data, $server, $q) === "\x00\x01VIDEO!", 'relay returns only final video bytes after redirect');
$head = $server; $head['REQUEST_METHOD'] = 'HEAD';
rc(capture_relay($data, $head, $q) === '', 'HEAD has no video body');
$scenario = 'error'; rc(capture_relay($data, $server, $q) === '', 'upstream error body stays private');
$scenario = 'unsatisfiable'; rc(capture_relay($data, $server, $q) === '', '416 error body stays private');
$before = $stream_calls + $api_calls; $lan = $server; $lan['REMOTE_ADDR'] = '192.168.1.20';
rc(capture_relay($data, $lan, $q) === '' && $before === $stream_calls + $api_calls, 'LAN request rejected before networking');
$wrong = $q; $wrong['scope'] = '000000000000';
rc(capture_relay($data, $server, $wrong) === '' && $before === $stream_calls + $api_calls, 'old account URL rejected before networking');
$scenario = 'hls'; $bracketed = $server; $bracketed['REMOTE_ADDR'] = '[::ffff:127.0.0.1]';
$body = capture_relay($data, $bracketed, $q);
rc(strpos($body, '#EXTM3U') === 0 && strpos($body, 'fixture-private-token') === false, 'Dune bracketed loopback gets rewritten HLS without provider token');
preg_match('~stream\?([^\n]+)~', $body, $m); parse_str($m[1], $resource);
rc(strlen($resource['g']) === 64 && strlen($resource['r']) === 64, 'HLS resource uses opaque local identifiers');
$map = CbmlStore::read($data . '/cache/' . $api->scope() . '-hls-' . $resource['g'] . '.json');
rc($map['urls'][$resource['r']] === 'https://media.invalid/vod/variant/index.m3u8?token=fixture-private-token', 'relative HLS URI resolves against final manifest URL');
rc(capture_relay($data, array_merge($bracketed, array('REQUEST_METHOD' => 'HEAD')), $q) === '', 'HLS HEAD has no manifest body');
$manifest = CbmlRelay::rewriteManifest("#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"../keys/key.bin?token=fixture-private-token\"\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:6,\nsegment.ts\n", 'https://cdn.invalid/vod/a/index.m3u8', $data, $q);
rc(substr_count($manifest, '/cgi-bin/plugins/') === 3 && strpos($manifest, 'fixture-private-token') === false, 'keys init segments and media segments all stay behind local relay');
rc(CbmlRelay::resolveUri('https://cdn.invalid/a/b/index.m3u8', '../c.ts?x=1') === 'https://cdn.invalid/a/c.ts?x=1', 'parent URI resolved');
rc(CbmlRelay::resolveUri('https://cdn.invalid/a/b/index.m3u8', '/c.ts') === 'https://cdn.invalid/c.ts', 'absolute path resolved');
$invalidUri = false; try { CbmlRelay::resolveUri('https://cdn.invalid/a', 'file:///secret'); } catch (Exception $e) { $invalidUri = true; }
rc($invalidUri, 'non HTTP HLS resource rejected');
echo 'PASS relay ' . $checks . " checks\n";
