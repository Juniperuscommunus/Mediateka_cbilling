<?php
/* Native shell_ext movie cards. Only our namespaced custom_mdb records are written. */
class CbmlNative {
    const SUPPLIER = 'cbml_library';
    public static function shell($handler, $control, $params = array()) {
        $a = cbml_input($control, array_merge(array('handler_id' => $handler), $params));
        $a['plugin_name'] = 'shell_ext'; return $a;
    }
    public static function id($scope, $id) {
        if (!preg_match('/^[a-f0-9]{12}$/D', $scope) || !ctype_digit((string)$id)) throw new Exception('ITEM_UNKNOWN');
        return 'm-cbml-' . $scope . '-' . $id;
    }
    public static function parseId($scope, $id) {
        $prefix = 'm-cbml-' . $scope . '-';
        if (!is_string($id) || strpos($id, $prefix) !== 0 || !ctype_digit(substr($id, strlen($prefix)))) throw new Exception('ITEM_UNKNOWN');
        return substr($id, strlen($prefix));
    }
    public static function supplier($root) {
        return array('caption' => 'cbilling Media Library', 'plugin' => CbmlMenu::PLUGIN,
            'bin' => $root . '/bin/supplier.sh', 'supported_video_types' => 'video',
            'server_managed' => false, 'playback_type' => 'stream_special',
            'play_action' => cbml_input('play_native'));
    }
    public static function prepare($base, $data, $root) {
        $sup = self::supplier($root);
        CbmlStore::write($data . '/movie_suppliers/' . self::SUPPLIER, $sup, false);
        $changed = CbmlStore::write($base . '/tmp/movie_suppliers/' . self::SUPPLIER, $sup, false);
        if ($changed) {
            $flag = $base . '/tmp/movie_suppliers_changed.flag'; CbmlMenu::assertMutable($flag);
            @touch($flag);
        }
    }
    public static function document($scope, $d, $metadata = array()) {
        $id = self::id($scope, $d['id']); $isSeries = isset($d['seasons']);
        $desc = (string)cbml_get($d, 'description', '');
        /* r25's stock main page draws IMDb only. Keep both source ratings
           visible at the top of Description without changing firmware fields. */
        $ratingLines = array();
        foreach (array('imdb'=>'IMDb','kp'=>'Кинопоиск') as $source => $caption)
            if (isset($metadata['rating'][$source]['rating'])) $ratingLines[] = $caption.': '.sprintf('%.1f',(float)$metadata['rating'][$source]['rating']);
        if ($ratingLines) $desc = implode('  |  ',$ratingLines)."\n\n".$desc;
        $genres = array(); foreach (cbml_get($d, 'genres', array()) as $g) if (!empty($g['title'])) $genres[] = $g['title'];
        if ($genres) $desc .= "\n\nЖанры: " . implode(', ', $genres);
        $extra = empty($metadata['people']) ? array('director' => 'Режиссёр', 'actors' => 'В ролях') : array();
        if (empty($metadata['rating'])) $extra['rating'] = 'Рейтинг cbilling';
        foreach ($extra as $k => $caption)
            if (!empty($d[$k])) $desc .= "\n" . $caption . ': ' . $d[$k];
        $r = array('id' => $id, 'customType' => 'user', 'type' => $isSeries ? 'series' : 'single',
            'title' => array('ru' => $d['name'], 'en' => cbml_get($d, 'original_name', $d['name'])),
            'description' => array('ru' => trim($desc)), 'imgPoster' => array('ru' => cbml_get($d, 'poster', '')),
            'imgThumbnail' => array('ru' => cbml_get($d, 'poster', '')), 'imgBackdrops' => array(),
            'year' => (int)cbml_get($d, 'year', 0), 'duration' => (int)cbml_get($d, 'time', 0),
            'rate_content' => (string)cbml_get($d, 'age', ''),
            'countries' => empty($d['country']) ? array() : array($d['country']),
            'genres' => array(), 'sources' => (object)array(),
            'cdesc' => array('src' => 'plugin:' . CbmlMenu::PLUGIN),
            'suppliers' => array(self::SUPPLIER => array('publications' => array(array(
                'id' => (string)$d['id'], 'caption' => 'cbilling', 'lang' => 'ru', 'type' => 'video')))));
        foreach (array('imgBackdrops','people','rating','sources') as $key)
            if (!empty($metadata[$key])) $r[$key] = $metadata[$key];
        if ($isSeries) {
            $r['seasons'] = array();
            foreach ($d['seasons'] as $s) {
                if (!isset($s['number']) || (int)$s['number'] < 0) continue;
                $eps = array();
                foreach (cbml_get($s, 'series', array()) as $e) {
                    if (!isset($e['number'])) continue;
                    $title = cbml_get($e, 'name', cbml_get($e, 'original_name', ''));
                    if ($title === '') $title = 'Серия ' . $e['number'];
                    $eps[] = array('number' => (int)$e['number'], 'title' => array('ru' => $title),
                        'description' => array('ru' => cbml_get($e, 'description', '')), 'imgBackdrops' => array());
                }
                $r['seasons'][] = array('number' => (int)$s['number'], 'episodes' => $eps);
            }
        }
        return array('code' => 100, 'result' => $r);
    }
    private static function metadataDirtyPath($base,$id) {
        return $base.'/flashdata/plugins_data/'.CbmlMenu::PLUGIN.'/metadata_dirty/'.$id.'.json';
    }
    public static function enrich($base,$scope,$id,$metadata) {
        $mid=self::id($scope,$id);$path=$base.'/flashdata/custom_mdb/user_movie/'.$mid.'.json';
        $old=CbmlStore::read($path);
        if(!is_array($old) || cbml_get(cbml_get($old,'result',array()),'id')!==$mid
            || cbml_get(cbml_get(cbml_get($old,'result',array()),'cdesc',array()),'src')!=='plugin:'.CbmlMenu::PLUGIN)return null;
        $doc=$old;
        foreach(array('imgBackdrops','people','rating','sources') as $field)
            if(!empty($metadata[$field]))$doc['result'][$field]=$metadata[$field];
        if($doc!==$old)CbmlStore::write(self::metadataDirtyPath($base,$mid),1);
        return array('id'=>$mid,'changed'=>CbmlStore::write($path,$doc,false));
    }
    public static function open($base, $scope, $d, $metadata = array()) {
        $doc = self::document($scope, $d, $metadata); $id = $doc['result']['id'];
        $path = $base . '/flashdata/custom_mdb/user_movie/' . $id . '.json';
        $old = CbmlStore::read($path);
        if ($old !== null && cbml_get(cbml_get(cbml_get($old, 'result', array()), 'cdesc', array()), 'src') !== 'plugin:' . CbmlMenu::PLUGIN) throw new Exception('CUSTOM_CARD_CONFLICT');
        foreach(array('imgBackdrops','people','rating','sources') as $field)
            if(empty($metadata[$field]) && !empty($old['result'][$field]))$doc['result'][$field]=$old['result'][$field];
        $changed = CbmlStore::write($path, $doc, false);
        $dirty=self::metadataDirtyPath($base,$id);
        $open = self::shell('entry', 'file_movie', array('movie_id' => $id));
        if (!$changed && !is_file($dirty)) return $open;
        if(is_file($dirty))@unlink($dirty);
        return ActionFactory::composite(array(
            self::shell('gui_common', 'update_on_movie_change', array('movie_id' => $id, 'movie_data_changed' => '1')),
            $open));
    }
    public static function selectFile($d, $s, $e) {
        if (!isset($d['seasons'])) {
            $files = cbml_get($d, 'files', array());
        } else {
            $files = array();
            foreach ($d['seasons'] as $season) if ((string)$season['number'] === (string)$s)
                foreach (cbml_get($season, 'series', array()) as $ep) if ((string)$ep['number'] === (string)$e) $files = cbml_get($ep, 'files', array());
        }
        if (empty($files[0]['url'])) throw new Exception('VIDEO_NOT_AVAILABLE');
        return $files[0]['url'];
    }
}
