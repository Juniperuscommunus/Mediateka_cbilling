<?php
/* Loopback-only streaming relay: private provider tokens never enter GUI URLs or logs. */
class CbmlRelay {
    public static function requestParams($server, $get) {
        $remote = cbml_get($server, 'REMOTE_ADDR', '');
        if (is_string($remote) && preg_match('/^\[([^\[\]]+)\]$/D', $remote, $m)) $remote = $m[1];
        if (!in_array($remote, array('127.0.0.1', '::1', '::ffff:127.0.0.1'), true)) throw new Exception('RELAY_FORBIDDEN');
        $method = cbml_get($server, 'REQUEST_METHOD', 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') throw new Exception('RELAY_METHOD_INVALID');
        $id = cbml_get($get, 'id', ''); $scope = cbml_get($get, 'scope', '');
        if (!is_string($id) || !preg_match('/^[0-9]{1,12}$/D', $id) || !is_string($scope) || !preg_match('/^[a-f0-9]{12}$/D', $scope)) throw new Exception('RELAY_REQUEST_INVALID');
        $s = cbml_get($get, 's', '-1'); $e = cbml_get($get, 'e', '-1');
        if (!is_scalar($s) || !is_scalar($e) || !preg_match('/^(?:-1|[0-9]{1,6})$/D', (string)$s) || !preg_match('/^(?:-1|[0-9]{1,6})$/D', (string)$e)) throw new Exception('RELAY_REQUEST_INVALID');
        $range = cbml_get($server, 'HTTP_RANGE', '');
        if (!is_string($range) || ($range !== '' && !preg_match('/^bytes=(?:[0-9]+-[0-9]*|-[0-9]+)$/D', $range))) throw new Exception('RELAY_RANGE_INVALID');
        $group = cbml_get($get, 'g', ''); $resource = cbml_get($get, 'r', '');
        if (($group !== '' || $resource !== '') && (!is_string($group) || !is_string($resource) ||
            !preg_match('/^[a-f0-9]{64}$/D', $group) || !preg_match('/^[a-f0-9]{64}$/D', $resource))) throw new Exception('RELAY_REQUEST_INVALID');
        return array('id' => $id, 'scope' => $scope, 's' => (int)$s, 'e' => (int)$e, 'head' => $method === 'HEAD', 'range' => $range, 'g' => $group, 'r' => $resource);
    }
    public static function resolveUri($base, $uri) {
        if (!is_string($uri) || preg_match('/[\x00-\x20]/', $uri)) throw new Exception('HLS_URI_INVALID');
        $b = parse_url($base);
        if (substr($uri, 0, 2) === '//') $uri = $b['scheme'] . ':' . $uri;
        elseif (!preg_match('~^[a-z][a-z0-9+.-]*:~i', $uri)) {
            $authority = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
            $path = cbml_get($b, 'path', '/');
            if (substr($uri, 0, 1) === '?') $uri = $authority . $path . $uri;
            elseif (substr($uri, 0, 1) === '/') $uri = $authority . $uri;
            else $uri = $authority . substr($path, 0, strrpos($path, '/') + 1) . $uri;
        }
        $p = parse_url($uri);
        if (!$p || !in_array(cbml_get($p, 'scheme'), array('http', 'https'), true) || empty($p['host']) ||
            isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) throw new Exception('HLS_URI_INVALID');
        $parts = array();
        foreach (explode('/', cbml_get($p, 'path', '/')) as $part) {
            if ($part === '..') array_pop($parts);
            elseif ($part !== '.') $parts[] = $part;
        }
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') .
            implode('/', $parts) . (isset($p['query']) ? '?' . $p['query'] : '');
    }
    public static function rewriteManifest($body, $source, $data, $request) {
        if (strlen($body) > 4194304 || strpos(ltrim($body, "\xEF\xBB\xBF\r\n "), '#EXTM3U') !== 0) throw new Exception('HLS_INVALID');
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body);
        $group = hash('sha256', $source); $urls = array();
        $query = '/cgi-bin/plugins/' . CbmlMenu::PLUGIN . '/stream?id=' . $request['id'] . '&scope=' . $request['scope'] .
            '&s=' . $request['s'] . '&e=' . $request['e'] . '&g=' . $group . '&r=';
        $rewrite = function($uri) use ($source, &$urls, $query) {
            $url = CbmlRelay::resolveUri($source, $uri); $id = hash('sha256', $url); $urls[$id] = $url;
            return $query . $id;
        };
        $lines = preg_split('/\r?\n/', $body); $out = array();
        foreach ($lines as $line) {
            if ($line !== '' && $line[0] !== '#') $line = $rewrite(trim($line));
            else $line = preg_replace_callback('/URI="([^"]*)"/', function($m) use ($rewrite) { return 'URI="' . $rewrite($m[1]) . '"'; }, $line);
            $out[] = $line;
        }
        CbmlStore::write($data . '/cache/' . $request['scope'] . '-hls-' . $group . '.json', array(
            'time' => time(), 'id' => $request['id'], 's' => $request['s'], 'e' => $request['e'], 'urls' => $urls));
        return implode("\n", $out);
    }
    public static function safeHeader($line) {
        if (!preg_match('/^(Content-Type|Content-Length|Content-Range|Accept-Ranges):\s*([^\r\n]+)\r?\n?$/iD', $line, $m)) return null;
        if (stripos($m[1], 'Content-Type') === 0 && preg_match('/dash\+xml/i', $m[2])) throw new Exception('STREAM_FORMAT_UNSUPPORTED');
        return $m[1] . ': ' . trim($m[2]);
    }
    public static function serve($data, $server, $get) {
        $started = false;
        try {
            $r = self::requestParams($server, $get); $config = CbmlStore::read($data . '/access.json');
            $api = new CbmlApi($data, cbml_get($config, 'key', ''));
            if ($api->scope() !== $r['scope']) throw new Exception('RELAY_FORBIDDEN');
            if ($r['g'] !== '') {
                $map = CbmlStore::read($data . '/cache/' . $r['scope'] . '-hls-' . $r['g'] . '.json');
                if (!$map || $map['id'] !== $r['id'] || $map['s'] !== $r['s'] || $map['e'] !== $r['e'] ||
                    time() - $map['time'] > 21600 || empty($map['urls'][$r['r']])) throw new Exception('HLS_RESOURCE_EXPIRED');
                $url = $map['urls'][$r['r']];
            } else {
                $d = $api->movie($r['id']); $url = $api->streamUrl(CbmlNative::selectFile($d, $r['s'], $r['e']));
            }
            $knownManifest = (bool)preg_match('~\.m3u8$~i', parse_url($url, PHP_URL_PATH));
            $c = curl_init(); $status = 0; $headers = array(); $blocked = false;
            $manifest = $knownManifest; $body = '';
            curl_setopt($c, CURLOPT_URL, $url);
            curl_setopt($c, CURLOPT_LOW_SPEED_LIMIT, 1); curl_setopt($c, CURLOPT_LOW_SPEED_TIME, 30);
            curl_setopt($c, CURLOPT_CONNECTTIMEOUT, 10); curl_setopt($c, CURLOPT_TIMEOUT, 0);
            curl_setopt($c, CURLOPT_FOLLOWLOCATION, true); curl_setopt($c, CURLOPT_MAXREDIRS, 4);
            curl_setopt($c, CURLOPT_SSL_VERIFYPEER, true); curl_setopt($c, CURLOPT_SSL_VERIFYHOST, 2);
            if (is_file('/firmware/certs/ca-bundle.crt')) curl_setopt($c, CURLOPT_CAINFO, '/firmware/certs/ca-bundle.crt');
            if (defined('CURLOPT_PROTOCOLS')) curl_setopt($c, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            if (defined('CURLOPT_REDIR_PROTOCOLS')) curl_setopt($c, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            if ($r['range'] !== '' && !$knownManifest) curl_setopt($c, CURLOPT_HTTPHEADER, array('Range: ' . $r['range']));
            curl_setopt($c, CURLOPT_NOBODY, $r['head']); curl_setopt($c, CURLOPT_RETURNTRANSFER, false);
            curl_setopt($c, CURLOPT_HEADERFUNCTION, function($h, $line) use (&$status, &$headers, &$started, &$blocked, &$manifest, &$body, $knownManifest) {
                if (preg_match('~^HTTP/[^ ]+ ([0-9]{3})~', $line, $m)) { $status = (int)$m[1]; $headers = array(); $manifest = $knownManifest; $body = ''; return strlen($line); }
                if (trim($line) === '') {
                    if (in_array($status, array(200, 206, 416), true) && !$blocked && !$manifest) {
                        header('HTTP/1.1 ' . $status . ($status === 206 ? ' Partial Content' : ($status === 416 ? ' Range Not Satisfiable' : ' OK'))); header('Cache-Control: no-store');
                        foreach ($headers as $v) header($v);
                        if ($status === 416) header('Content-Length: 0');
                        $started = true;
                    }
                    return strlen($line);
                }
                if (preg_match('~^Content-Type:.*mpegurl~i', $line)) $manifest = true;
                try { $v = CbmlRelay::safeHeader($line); if ($v !== null) $headers[] = $v; }
                catch (Exception $e) { $blocked = true; return 0; }
                return strlen($line);
            });
            curl_setopt($c, CURLOPT_WRITEFUNCTION, function($h, $chunk) use (&$started, &$status, &$manifest, &$body, &$blocked) {
                if ($manifest && !$blocked && $status === 200) {
                    if (strlen($body) + strlen($chunk) > 4194304) return 0;
                    $body .= $chunk; return strlen($chunk);
                }
                if (!$started || $status === 416) return strlen($chunk);
                echo $chunk; flush(); return connection_aborted() ? 0 : strlen($chunk);
            });
            $ok = curl_exec($c);
            $effective = curl_getinfo($c, CURLINFO_EFFECTIVE_URL); curl_close($c);
            if ($manifest && !$blocked && $status === 200 && $ok !== false) {
                if (!$r['head']) $body = self::rewriteManifest($body, $effective, $data, $r);
                header('HTTP/1.1 200 OK'); header('Content-Type: application/vnd.apple.mpegurl'); header('Cache-Control: no-store');
                if (!$r['head']) { header('Content-Length: ' . strlen($body)); echo $body; }
                $started = true;
            }
            if (!$started) throw new Exception('STREAM_UNAVAILABLE');
        } catch (Exception $e) {
            if (!$started) { header('HTTP/1.1 503 Service Unavailable'); header('Content-Length: 0'); header('Cache-Control: no-store'); }
        }
    }
}
