<?php
/* On-demand native metadata, following the Dune MDB lookup used by Melange.
   No credentials, provider configuration or playback publications are cached. */
class CbmlMetadata {
    const TTL = 604800;
    const TIMEOUT_MS = 1800;
    private $base; private $data; private $transport;
    public function __construct($base,$data,$transport = null) {
        $this->base = rtrim($base,'/'); $this->data = $data; $this->transport = $transport;
    }
    public static function isSeries($d) {
        return isset($d['seasons']) || cbml_get($d,'tab') === 'series';
    }
    public static function cleanTitle($name) {
        $name = trim((string)$name);
        for ($i=0;$i<3;$i++) $name = trim(preg_replace('/\s*[\[(](?:4K|UHD|2160p|1080p|HDR|Dolby[ _]Vision|Blu[- ]?ray|3D)[^\])]*[\])]\s*$/iu','',$name));
        return $name;
    }
    private static function titleKey($name) { return CbmlMatch::normalize(self::cleanTitle($name)); }
    public function path($d) {
        $key = json_encode(array((string)cbml_get($d,'id'),CbmlMatch::normalize(cbml_get($d,'name','')),
            (int)cbml_get($d,'year',0),self::isSeries($d)));
        return $this->data . '/metadata/' . sha1($key) . '.json';
    }
    public function cached($d) {
        $c = CbmlStore::read($this->path($d));
        return is_array($c) && cbml_get($c,'schema') === 1 && is_array(cbml_get($c,'value')) ? $c['value'] : array();
    }
    public function get($d) {
        $path = $this->path($d); $c = CbmlStore::read($path); $now = time();
        $old = $this->cached($d);
        if (is_array($c) && cbml_get($c,'schema') === 1 && cbml_get($c,'time',0) <= $now && cbml_get($c,'until',0) > $now) return $old;
        try {
            $names = array_values(array_unique(array_filter(array(self::cleanTitle(cbml_get($d,'name','')),self::cleanTitle(cbml_get($d,'original_name',''))))));
            if (!$names) return $old;
            $j = $this->request(array('type'=>self::isSeries($d) ? 'series' : 'single','names'=>$names,'count'=>20));
            if (!is_array($j) || cbml_get($j,'code') !== 100 || !is_array(cbml_get($j,'result'))) throw new Exception('METADATA_UNAVAILABLE');
            $r = self::choose($d,$j['result']);
            $value = $r ? self::sanitize($r) : array();
            if (!$value && $old) $value = $old;
            CbmlStore::write($path,array('schema'=>1,'time'=>$now,'until'=>$now+($value ? self::TTL : 21600),'value'=>$value));
            return $value;
        } catch (Exception $e) {
            /* An offline lookup never blocks the cbilling card or erases good data. */
            try { CbmlStore::write($path,array('schema'=>1,'time'=>$now,'until'=>$now+30,'value'=>$old)); } catch (Exception $ignored) { }
            return $old;
        }
    }
    private function request($payload) {
        if ($this->transport) return call_user_func($this->transport,$payload);
        $auth = @file_get_contents($this->base.'/tmp/dune_auth.txt');
        if (!$auth || !function_exists('curl_init')) throw new Exception('METADATA_UNAVAILABLE');
        $base = trim((string)@file_get_contents($this->base.'/tmp/dunemdb_api_url.txt'));
        if ($base === '') $base = 'http://dunemdb.dune-hd.com:5535/';
        $u = parse_url($base);
        if (!$u || !isset($u['host'],$u['scheme']) || !in_array($u['scheme'],array('http','https'),true)
            || isset($u['user']) || isset($u['query']) || isset($u['fragment'])) throw new Exception('METADATA_UNAVAILABLE');
        $curl = curl_init(rtrim($base,'/').'/movieByNames?movieAnswerType=full&lang=ru&'.trim($auth));
        curl_setopt($curl,CURLOPT_POST,true); curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($payload));
        curl_setopt($curl,CURLOPT_HTTPHEADER,array('Content-Type: application/json','Accept: application/json'));
        curl_setopt($curl,CURLOPT_CONNECTTIMEOUT,1);
        if (defined('CURLOPT_TIMEOUT_MS')) curl_setopt($curl,CURLOPT_TIMEOUT_MS,self::TIMEOUT_MS);
        else curl_setopt($curl,CURLOPT_TIMEOUT,2);
        curl_setopt($curl,CURLOPT_SSL_VERIFYPEER,true); curl_setopt($curl,CURLOPT_SSL_VERIFYHOST,2);
        $ca = $this->base.'/firmware/certs/ca-bundle.crt';
        if (is_file($ca)) curl_setopt($curl,CURLOPT_CAINFO,$ca);
        $body = ''; $tooBig = false;
        curl_setopt($curl,CURLOPT_WRITEFUNCTION,function($h,$chunk) use (&$body,&$tooBig) {
            if (strlen($body)+strlen($chunk) > 2097152) { $tooBig = true; return 0; }
            $body .= $chunk; return strlen($chunk);
        });
        $ok = curl_exec($curl); $status = curl_getinfo($curl,CURLINFO_HTTP_CODE); curl_close($curl);
        if ($ok === false || $status !== 200 || $tooBig) throw new Exception('METADATA_UNAVAILABLE');
        return json_decode($body,true);
    }
    private static function titles($r) {
        $out = array();
        foreach (array('title','alternativeTitles') as $key) {
            $v = cbml_get($r,$key,array());
            foreach (is_array($v) ? $v : array($v) as $name) {
                if (is_array($name)) foreach ($name as $s) { if (is_string($s)) $out[] = self::titleKey($s); }
                elseif (is_string($name)) $out[] = self::titleKey($name);
            }
        }
        return array_filter($out);
    }
    public static function choose($d,$records) {
        $wanted = array_filter(array(self::titleKey(cbml_get($d,'name','')),self::titleKey(cbml_get($d,'original_name',''))));
        $year = (int)cbml_get($d,'year',0); $matches = array(); $identities = array();
        foreach ($records as $r) {
            if (!is_array($r) || !preg_match('/^[a-f0-9]{24}$/D',(string)cbml_get($r,'id',''))) continue;
            if ((cbml_get($r,'type') === 'series') !== self::isSeries($d)) continue;
            if ($year && (int)cbml_get($r,'year',0) !== $year) continue;
            if (!array_intersect($wanted,self::titles($r))) continue;
            $imdb = cbml_get(cbml_get($r,'sources',array()),'IMDB',cbml_get(cbml_get($r,'auxSources',array()),'IMDB',''));
            $identity = preg_match('/^(tt)?[0-9]+$/D',(string)$imdb) ? 'imdb:'.preg_replace('/^tt/','',(string)$imdb) : $r['id'];
            $identities[$identity] = true; $matches[] = $r;
        }
        if (count($identities) !== 1) {
            /* Same-title, same-year films exist. Require provider credits/runtime
               to identify a unique candidate rather than prefer popularity. */
            $best = 0; $winners = array();
            foreach ($matches as $r) {
                $score = self::corroboration($d,$r);
                if ($score > $best) { $best = $score; $winners = array($r); }
                elseif ($score === $best) $winners[] = $r;
            }
            return $best > 0 && count($winners) === 1 ? $winners[0] : null;
        }
        usort($matches,function($a,$b) { return CbmlMetadata::quality($b)-CbmlMetadata::quality($a); });
        $best = $matches[0];
        /* Dune may keep separate source records for the same verified IMDb ID. */
        foreach ($matches as $r) {
            foreach (array('imdb','kp') as $source) {
                $node = cbml_get(cbml_get($best,'rating',array()),$source,array());
                $value = is_array($node) ? cbml_get($node,'rating') : $node;
                $other = cbml_get(cbml_get($r,'rating',array()),$source,array());
                $otherValue = is_array($other) ? cbml_get($other,'rating') : $other;
                if ((!is_numeric($value) || (float)$value <= 0) && is_numeric($otherValue) && (float)$otherValue > 0 && (float)$otherValue <= 10)
                    $best['rating'][$source] = $other;
            }
        }
        return $best;
    }
    public static function quality($r) {
        return (empty($r['imgBackdrops']) ? 0 : 1000)+(empty($r['people']) ? 0 : 100)
            +(empty($r['rating']['kp']) ? 0 : 10)+(empty($r['rating']['imdb']) ? 0 : 10);
    }
    private static function corroboration($d,$r) {
        $score = 0; $minutes = (int)cbml_get($d,'time',0); $other = (int)cbml_get($r,'duration',0);
        if (!self::isSeries($d) && $minutes > 0 && $other > 0 && abs($minutes-$other) <= max(3,$minutes*0.05)) $score++;
        $directors = preg_split('/[,;\/]+/u',(string)cbml_get($d,'director',''));
        foreach (cbml_get($r,'people',array()) as $p) {
            if ((int)cbml_get($p,'type',-1) !== 1) continue;
            foreach (self::localized(cbml_get($p,'name',array())) as $name)
                foreach ($directors as $director) {
                    $director = CbmlMatch::normalize($director);
                    if (strlen($director) >= 4 && $director === CbmlMatch::normalize($name)) return $score+4;
                }
        }
        return $score;
    }
    public static function url($v) {
        if (!is_string($v) || strlen($v) > 2048 || preg_match('/[\x00-\x20]/',$v)) return '';
        $p = parse_url($v);
        return $p && isset($p['scheme'],$p['host']) && in_array($p['scheme'],array('https','http'),true) && !isset($p['user']) && !isset($p['pass']) ? $v : '';
    }
    private static function localized($v,$image = false) {
        if (is_string($v)) $v = array('ru'=>$v);
        $out = array();
        foreach (is_array($v) ? $v : array() as $lang => $text) {
            if (!in_array($lang,array('ru','en','ww'),true) || !is_string($text)) continue;
            $text = $image ? self::url($text) : trim(preg_replace('/[\x00-\x1f]/u',' ',$text));
            if ($text !== '') $out[$lang] = $text;
        }
        return $out;
    }
    public static function sanitize($r) {
        $out = array('imgBackdrops'=>array(),'people'=>array());
        foreach (cbml_get($r,'imgBackdrops',array()) as $v) {
            $url = self::url($v); if ($url !== '' && count($out['imgBackdrops']) < 5) $out['imgBackdrops'][] = $url;
        }
        foreach (array('imdb','kp') as $source) {
            $node = cbml_get(cbml_get($r,'rating',array()),$source);
            $rating = is_array($node) ? cbml_get($node,'rating') : $node;
            if (is_numeric($rating) && (float)$rating > 0 && (float)$rating <= 10)
                $out['rating'][$source] = array('rating'=>(string)$rating);
        }
        $counts = array(); $seen = array();
        foreach (array_slice(cbml_get($r,'people',array()),0,1500) as $p) {
            if (!is_array($p) || !isset($p['id'],$p['type'])) continue;
            $id = (string)$p['id']; $type = (int)$p['type']; $key = $id.':'.$type;
            if (!preg_match('/^[a-f0-9]{24}$/D',$id) || $type < 0 || $type > 8 || isset($seen[$key])) continue;
            $count = cbml_get($counts,$type,0); if ($count >= ($type === 0 ? 40 : 8) || count($out['people']) >= 96) continue;
            $name = self::localized(cbml_get($p,'name',array())); if (!$name) continue;
            $person = array('id'=>$id,'type'=>$type,'name'=>$name);
            $photo = self::localized(cbml_get($p,'imgPhoto',array()),true); if ($photo) $person['imgPhoto'] = $photo;
            $role = self::localized(cbml_get($p,'role',array())); if ($role) $person['role'] = $role;
            $out['people'][] = $person; $counts[$type] = $count+1; $seen[$key] = true;
        }
        foreach (array('IMDB','Kinopoisk','TheMovieDB','TheMovieDBTV') as $key) {
            $id = cbml_get(cbml_get($r,'sources',array()),$key,cbml_get(cbml_get($r,'auxSources',array()),$key));
            if (is_scalar($id) && preg_match('/^(tt)?[0-9]{1,12}$/D',(string)$id)) $out['sources'][$key] = (string)$id;
        }
        return $out;
    }
}
