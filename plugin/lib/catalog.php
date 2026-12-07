<?php
/* Daily, complete snapshots. No playback URLs or credentials are indexed. */
class CbmlCatalog {
    const TTL = 86400;
    public static function path($data, $scope) { return $data . '/catalog-' . $scope . '.json'; }
    public static function statePath($data, $scope) { return $data . '/catalog-' . $scope . '-state.json'; }
    public static function snapshot($data, $scope) {
        $s = CbmlStore::read(self::path($data, $scope));
        if (!$s) $s = CbmlStore::read($data . '/catalog-' . $scope . '-preview.json');
        return is_array($s) && cbml_get($s, 'schema') === 1 && cbml_get($s, 'scope') === $scope ? $s : null;
    }
    public static function due($state, $now) {
        return !is_array($state) || !isset($state['attempt']) || $now < $state['attempt'] || $now - $state['attempt'] >= self::TTL;
    }
    public static function claim($data, $scope, $now) {
        $file = self::statePath($data, $scope); CbmlMenu::assertMutable($file);
        $lock = @fopen($data . '/catalog-start.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new Exception('CATALOG_LOCK_FAILED');
        $start = self::due(CbmlStore::read($file), $now);
        if ($start) CbmlStore::write($file, array('attempt' => $now, 'status' => 'running', 'pages' => 0));
        flock($lock, LOCK_UN); fclose($lock); return $start;
    }
    public static function summary($d) {
        $r = array();
        foreach (array('id','name','original_name','poster','year','rating','added') as $k)
            if (isset($d[$k]) && is_scalar($d[$k])) $r[$k] = $d[$k];
        return $r;
    }
    public static function stamp($v) { return is_numeric($v) ? (float)$v : (float)strtotime((string)$v); }
    /* List responses already contain genres and ratings. Read each category once,
       round-robin, so both tabs get posters before the full snapshot is ready. */
    public static function buildLists($api, $progress = null, $deadline = 0) {
        $items = array(); $tabs = array(); $jobs = array(); $pages = 0;
        foreach (array('movies','series') as $tab) {
            $tabs[$tab] = array('0' => array('id'=>'0','name'=>'Новинки','items'=>array()));
            foreach ($api->categories($tab) as $cat) {
                $map = array(); $genres = $api->genres($cat['id']);
                foreach ($genres['data'] as $g) {
                    if (!isset($g['id'],$g['title'])) continue;
                    $name = trim($g['title']);
                    $gid = CbmlMatch::normalize($name) === CbmlMatch::normalize('Новинки') ? '0' : (string)hexdec(substr(sha1(CbmlMatch::normalize($name)),0,7));
                    $map[(string)$g['id']] = $gid;
                    if (!isset($tabs[$tab][$gid])) $tabs[$tab][$gid] = array('id'=>$gid,'name'=>$name,'items'=>array());
                }
                $jobs[] = array('tab'=>$tab,'id'=>$cat['id'],'page'=>1,'last'=>1,'map'=>$map);
            }
        }
        do {
            $pending = false;
            foreach ($jobs as &$job) {
                if ($job['page'] > $job['last']) continue;
                if ($deadline > 0 && microtime(true) >= $deadline) throw new Exception('CATALOG_TIMEOUT');
                $j = $api->category($job['id'],$job['page']);
                $last = (int)cbml_get(cbml_get($j,'meta',array()),'last_page',count($j['data']) >= 24 ? $job['page']+1 : $job['page']);
                if ($last > 10000 || ($job['page'] < $last && !$j['data'])) throw new Exception('CATALOG_INCOMPLETE');
                $job['last'] = max(1,$last); $tab = $job['tab'];
                foreach ($j['data'] as $d) {
                    if (!isset($d['id'],$d['name']) || !ctype_digit((string)$d['id'])) continue;
                    if (!isset($d['genres']) || !is_array($d['genres'])) throw new Exception('CATALOG_GENRES_MISSING');
                    $id = (string)$d['id']; $items[$id] = self::summary($d); $items[$id]['tab'] = $tab;
                    $tabs[$tab]['0']['items'][] = $id;
                    foreach ($d['genres'] as $g) {
                        $key = is_array($g) ? cbml_get($g,'id') : $g;
                        if (!is_scalar($key) || !isset($job['map'][(string)$key])) continue;
                        $gid = $job['map'][(string)$key]; $tabs[$tab][$gid]['items'][] = $id;
                    }
                }
                ++$job['page']; ++$pages;
                if ($job['page'] <= $job['last']) $pending = true;
            }
            unset($job);
            $snapshot = array('schema'=>1,'scope'=>$api->scope(),'built_at'=>time(),'revision'=>$pages,'complete'=>!$pending,'items'=>$items,'tabs'=>$tabs);
            foreach ($snapshot['tabs'] as &$groups) {
                foreach ($groups as $gid => &$group) $group['items'] = self::order($group['items'],$items,(string)$gid === '0');
                unset($group);
            }
            unset($groups);
            if ($progress) call_user_func($progress,$pages,$snapshot);
        } while ($pending);
        return $snapshot;
    }
    public static function order($ids, $items, $new = false) {
        $ids = array_values(array_unique($ids));
        usort($ids, function($a, $b) use ($items, $new) {
            $x = $items[$a]; $y = $items[$b];
            if ($new) {
                $ax = CbmlCatalog::stamp(cbml_get($x, 'added', 0)); $ay = CbmlCatalog::stamp(cbml_get($y, 'added', 0));
                if ($ax !== $ay) return $ax > $ay ? -1 : 1;
            }
            $rx = (float)cbml_get($x, 'rating', 0); $ry = (float)cbml_get($y, 'rating', 0);
            if ($rx !== $ry) return $rx > $ry ? -1 : 1;
            return (int)$a === (int)$b ? 0 : ((int)$a > (int)$b ? -1 : 1);
        });
        return $ids;
    }
    public static function build($api, $progress = null, $deadline = 0) {
        $scope = $api->scope(); $items = array(); $tabs = array(); $pages = 0; $rated = array();
        foreach (array('movies','series') as $tab) {
            $groups = array('0' => array('id' => '0', 'name' => 'Новинки', 'items' => array()));
            foreach ($api->categories($tab) as $category) {
                $jobs = array(array('kind' => 'cat', 'id' => (string)$category['id'], 'group' => '0', 'count' => cbml_get($category,'count')));
                $genres = $api->genres($category['id']);
                foreach ($genres['data'] as $genre) {
                    if (empty($genre['title']) || !isset($genre['id']) || !ctype_digit((string)$genre['id']) || (isset($genre['count']) && $genre['count'] <= 0)) continue;
                    $name = trim($genre['title']); $gid = (string)hexdec(substr(sha1(CbmlMatch::normalize($name)), 0, 7));
                    if (!isset($groups[$gid])) $groups[$gid] = array('id' => $gid, 'name' => $name, 'items' => array());
                    $jobs[] = array('kind' => 'genre', 'id' => (string)$genre['id'], 'group' => $gid, 'count' => cbml_get($genre,'count'));
                }
                foreach ($jobs as $job) {
                    $page = 1;
                    do {
                        if ($deadline > 0 && microtime(true) >= $deadline) throw new Exception('CATALOG_TIMEOUT');
                        $j = $job['kind'] === 'cat' ? $api->category($job['id'], $page) : $api->genrePage($job['id'], $page);
                        foreach ($j['data'] as $d) {
                            if ($deadline > 0 && microtime(true) >= $deadline) throw new Exception('CATALOG_TIMEOUT');
                            if (!isset($d['id'],$d['name']) || !ctype_digit((string)$d['id'])) continue;
                            $id = (string)$d['id']; $summary = self::summary($d);
                            if (!is_numeric(cbml_get($summary,'rating')) && isset($items[$id]) && is_numeric(cbml_get($items[$id],'rating'))) $summary['rating'] = $items[$id]['rating'];
                            if (!isset($rated[$id]) && !is_numeric(cbml_get($summary, 'rating'))) {
                                $summary = array_merge($summary, self::summary($api->movie($id))); $rated[$id] = true;
                            }
                            $old = cbml_get($items, $id, array());
                            if (self::stamp(cbml_get($old,'added',0)) > self::stamp(cbml_get($summary,'added',0))) $summary['added'] = $old['added'];
                            $items[$id] = array_merge($old, $summary);
                            $items[$id]['tab'] = $tab; $groups[$job['group']]['items'][] = $id;
                        }
                        ++$pages; if ($progress) call_user_func($progress, $pages);
                        $fallback = $job['count'] !== null ? ceil($job['count']/24) : (count($j['data']) >= 24 ? $page+1 : $page);
                        $last = max(1, (int)cbml_get(cbml_get($j, 'meta', array()), 'last_page', $fallback));
                        if ($last > 10000 || ($page < $last && !$j['data'])) throw new Exception('CATALOG_INCOMPLETE');
                    } while (++$page <= $last);
                }
            }
            foreach ($groups as $gid => &$group) $group['items'] = self::order($group['items'], $items, (string)$gid === '0');
            unset($group);
            uasort($groups, function($a,$b) { if ($a['id'] === $b['id']) return 0; if ($a['id'] === '0') return -1; if ($b['id'] === '0') return 1; return strcmp($a['name'],$b['name']); });
            $tabs[$tab] = $groups;
        }
        return array('schema' => 1, 'scope' => $scope, 'built_at' => time(), 'items' => $items, 'tabs' => $tabs);
    }
}
class CbmlMatch {
    public static function normalize($s) {
        $s = strtr((string)$s, array_combine(preg_split('//u','АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ',-1,PREG_SPLIT_NO_EMPTY), preg_split('//u','абвгдеежзийклмнопрстуфхцчшщъыьэюя',-1,PREG_SPLIT_NO_EMPTY)));
        $s = strtr(str_replace('ё','е',$s), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        if (function_exists('mb_strtolower')) $s = mb_strtolower($s,'UTF-8');
        return preg_replace('/[^\pL\pN]+/u', '', $s);
    }
    public static function names($m) {
        $names = array();
        foreach (array('title','title_original','original_title','name','original_name') as $k) {
            $v = cbml_get($m,$k,array()); foreach (is_array($v) ? $v : array($v) as $name)
                if (is_string($name) && trim($name) !== '') $names[] = $name;
        }
        return array_values(array_unique($names));
    }
    public static function compatible($m, $d) {
        $wanted = array_map('CbmlMatch::normalize', self::names($m));
        if (!array_intersect($wanted, array_map('CbmlMatch::normalize', self::names($d)))) return false;
        $year = (int)cbml_get($m,'year',0); $other = (int)cbml_get($d,'year',0);
        if ($year && $year !== $other && (int)cbml_get($m,'year2',0) !== $other) return false;
        $series = cbml_get($m,'series_type', cbml_get($m,'type') === 'series' ? 1 : 0);
        return (bool)$series === isset($d['seasons']);
    }
    public static function find($api, $movie) {
        $matches = array(); $seen = array(); $names = self::names($movie); $details = 0;
        foreach (array_slice($names,0,2) as $name) {
            $j = $api->search($name);
            $last = max(1,(int)cbml_get(cbml_get($j,'meta',array()),'last_page',1));
            if ($last > 10) throw new Exception('SEARCH_TOO_BROAD');
            for ($page = 1; $page <= $last; ++$page) {
                if ($page > 1) $j = $api->search($name,$page);
                foreach ($j['data'] as $short) {
                    if (!isset($short['id']) || !ctype_digit((string)$short['id']) || isset($seen[$short['id']])) continue;
                    $seen[$short['id']] = true;
                    $year = (int)cbml_get($movie,'year',0); $other = (int)cbml_get($short,'year',0);
                    if ($year && $other && $year !== $other && (int)cbml_get($movie,'year2',0) !== $other) continue;
                    if (!empty($short['original_name']) && !array_intersect(array_map('CbmlMatch::normalize',$names), array_map('CbmlMatch::normalize',self::names($short)))) continue;
                    if (++$details > 24) throw new Exception('SEARCH_TOO_BROAD');
                    $d = $api->movie($short['id']); if (self::compatible($movie,$d)) $matches[(string)$d['id']] = $d;
                }
            }
        }
        return array_values($matches);
    }
}
