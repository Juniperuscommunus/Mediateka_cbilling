<?php
/* Private state and a bounded cbilling API client. Never log response bodies or URLs. */
class CbmlStore {
    public static function read($path) {
        if (!is_file($path)) return null;
        $raw = @file_get_contents($path);
        return $raw === false ? null : json_decode($raw, true);
    }
    public static function write($path, $value, $private = true) {
        $disabled=rtrim(str_replace('\\','/',(string)getenv('FS_PREFIX')),'/').'/flashdata/plugins_data/cbilling_media_library_test/safety.disabled';
        $normalized=str_replace('\\','/',$path);
        if(preg_match('~^(.*?/flashdata/plugins_data/cbilling_media_library_test)(?:/|$)~',$normalized,$match))$disabled=$match[1].'/safety.disabled';
        clearstatcache();
        if (is_file($disabled)) throw new Exception('SAFETY_DISABLED');
        CbmlMenu::assertMutable($path);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true)) throw new Exception('STATE_WRITE_FAILED');
        $raw = json_encode($value);
        if ($raw === false) throw new Exception('STATE_ENCODE_FAILED');
        if (is_file($path) && @file_get_contents($path) === $raw) return false;
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $raw, LOCK_EX) !== strlen($raw)) throw new Exception('STATE_WRITE_FAILED');
        if ($private) @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) { @unlink($tmp); throw new Exception('STATE_WRITE_FAILED'); }
        return true;
    }
}
class CbmlApi {
    private $data;
    private $key;
    private $transport;
    private $timeoutMs;
    public function __construct($data, $key, $transport = null, $timeoutMs = 0) {
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{6,128}$/D', $key)) throw new Exception('KEY_REQUIRED');
        $this->data = $data; $this->key = $key; $this->transport = $transport;
        $this->timeoutMs = (int)$timeoutMs;
    }
    public function scope() { return substr(sha1($this->key), 0, 12); }
    public static function request($path, $key = null, $timeoutMs = 0) {
        if (!function_exists('curl_init')) throw new Exception('CURL_UNAVAILABLE');
        $c = curl_init(); $body = ''; $overflow = false;
        curl_setopt($c, CURLOPT_URL, 'https://protected-api.com' . $path);
        curl_setopt($c, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($c, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($c, CURLOPT_TIMEOUT, getenv('CBML_CATALOG_WORKER') === '1' ? 20 : 6);
        if ($timeoutMs > 0 && defined('CURLOPT_TIMEOUT_MS')) curl_setopt($c,CURLOPT_TIMEOUT_MS,$timeoutMs);
        curl_setopt($c, CURLOPT_SSL_VERIFYPEER, true); curl_setopt($c, CURLOPT_SSL_VERIFYHOST, 2);
        if (is_file('/firmware/certs/ca-bundle.crt')) curl_setopt($c, CURLOPT_CAINFO, '/firmware/certs/ca-bundle.crt');
        curl_setopt($c, CURLOPT_HTTPHEADER, $key === null ? array('Accept: application/json') : array('Accept: application/json', 'x-public-key: ' . $key));
        curl_setopt($c, CURLOPT_WRITEFUNCTION, function($h, $chunk) use (&$body, &$overflow) {
            if (strlen($body) + strlen($chunk) > 8388608) { $overflow = true; return 0; }
            $body .= $chunk; return strlen($chunk);
        });
        $ok = curl_exec($c); $status = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
        if ($overflow) throw new Exception('API_RESPONSE_TOO_LARGE');
        if ($status === 401 || $status === 403) throw new Exception('ACCESS_DENIED');
        if ($ok === false || $status !== 200) throw new Exception('API_UNAVAILABLE');
        $j = json_decode($body, true);
        if (!is_array($j) || !isset($j['data']) || !is_array($j['data'])) throw new Exception('API_BAD_RESPONSE');
        return $j;
    }
    private function fetch($path, $ttl, $auth = false, $force = false) {
        $file = $this->data . '/cache/' . $this->scope() . '-' . sha1($path) . '.json';
        $cached = CbmlStore::read($file);
        if (!$force && is_array($cached) && isset($cached['time'], $cached['value']) && time() - $cached['time'] < $ttl) return $cached['value'];
        try {
            $j = $this->transport ? call_user_func($this->transport, $path, $auth ? $this->key : null) : self::request($path, $auth ? $this->key : null,$this->timeoutMs);
        } catch (Exception $e) {
            if ($this->transport || getenv('CBML_CATALOG_WORKER') !== '1' || $e->getMessage() !== 'API_UNAVAILABLE') throw $e;
            $j = self::request($path, $auth ? $this->key : null);
        }
        if (!is_array($j) || !isset($j['data']) || !is_array($j['data'])) throw new Exception('API_BAD_RESPONSE');
        CbmlStore::write($file, array('time' => time(), 'value' => $j));
        return $j;
    }
    public function account($force = false) {
        $j = $this->fetch('/auth/info', 300, true, $force); $a = $j['data'];
        if (empty($a['private_token']) || empty($a['server'])) throw new Exception('ACCESS_DENIED');
        if (empty($a['vod'])) throw new Exception('VOD_NOT_ENABLED');
        if (!preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/D', $a['server'])) throw new Exception('API_BAD_SERVER');
        return $a;
    }
    public function categories($tab) {
        if ($tab !== 'movies' && $tab !== 'series') throw new Exception('TAB_INVALID');
        $a = $this->account(); $j = $this->fetch('/', 3600); $out = array();
        foreach ($j['data'] as $c) {
            if (!isset($c['id'], $c['name']) || !ctype_digit((string)$c['id'])) continue;
            if (!empty($c['adult']) && !empty($a['disable_adult'])) continue;
            $series = preg_match('/tv_shows|serial|tv.shou|сериал|тв.шоу/iu', cbml_get($c, 'alias', '') . ' ' . $c['name']);
            if (($tab === 'series') !== (bool)$series) continue;
            $out[] = $c;
        }
        return $out;
    }
    public function category($id, $page) {
        if (!ctype_digit((string)$id) || (int)$page < 1 || (int)$page > 10000) throw new Exception('CATEGORY_INVALID');
        $this->account();
        return $this->fetch('/cat/' . $id . '?page=' . (int)$page . '&per_page=24', 86400);
    }
    public function genres($id) {
        if (!ctype_digit((string)$id)) throw new Exception('CATEGORY_INVALID');
        $this->account(); return $this->fetch('/cat/' . $id . '/genres', 86400);
    }
    public function genrePage($id, $page) {
        if (!ctype_digit((string)$id) || $page < 1 || $page > 10000) throw new Exception('CATEGORY_INVALID');
        $this->account(); return $this->fetch('/genres/' . $id . '?page=' . (int)$page . '&per_page=24', 86400);
    }
    public function search($name, $page = 1) {
        if (!is_string($name) || trim($name) === '' || strlen($name) > 400 || $page < 1 || $page > 10000) throw new Exception('SEARCH_INVALID');
        $this->account();
        return $this->fetch('/filter/by_name?name=' . urlencode(trim($name)) . '&page=' . (int)$page . '&per_page=24', 86400);
    }
    public function cachedMovie($id) {
        if (!ctype_digit((string)$id)) return null;
        $c = CbmlStore::read($this->data.'/cache/'.$this->scope().'-'.sha1('/video/'.$id).'.json');
        $d = cbml_get(cbml_get($c,'value',array()),'data');
        return is_array($d) && (string)cbml_get($d,'id') === (string)$id ? $d : null;
    }
    public function previewMovie($id) {
        $client = new self($this->data,$this->key,$this->transport,800);
        return $client->movie($id);
    }
    public function movie($id) {
        if (!ctype_digit((string)$id) || strlen((string)$id) > 12) throw new Exception('ITEM_UNKNOWN');
        $a = $this->account(); $j = $this->fetch('/video/' . $id, 900); $d = $j['data'];
        if (!isset($d['id'], $d['name']) || (string)$d['id'] !== (string)$id) throw new Exception('API_BAD_MOVIE');
        if (!empty($d['adult']) && !empty($a['disable_adult'])) throw new Exception('ACCESS_DENIED');
        return $d;
    }
    public function streamUrl($file) {
        $a = $this->account();
        if (!is_string($file) || !preg_match('~^/[^\x00-\x20]*$~D', $file) || substr($file,0,2)==='//' || strpos($file,'?')!==false || strpos($file,'#')!==false) throw new Exception('STREAM_PATH_INVALID');
        return (!empty($a['ssl']) ? 'https://' : 'http://') . $a['server'] . $file . '?token=' . rawurlencode($a['private_token']);
    }
}
