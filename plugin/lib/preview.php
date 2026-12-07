<?php
/* Use the r25 MovieHelper renderer itself, including its adaptive title layout. */
class CbmlPreview {
    public static function actors($d,$metadata) {
        $names = array();
        foreach (cbml_get($metadata,'people',array()) as $p) {
            if ((int)cbml_get($p,'type',-1) !== 0) continue;
            $name = cbml_get($p,'name','');
            if (is_array($name)) $name = cbml_get($name,'ru',cbml_get($name,'en',cbml_get($name,'ww','')));
            if (is_string($name) && trim($name) !== '') $names[] = trim($name);
            $names = array_values(array_unique($names));
            if (count($names) === 3) break;
        }
        if (!$names) {
            $actors = cbml_get($d,'actors',array());
            if (is_string($actors)) $actors = preg_split('/\s*[,;]\s*/u',$actors);
            foreach ((array)$actors as $p) {
                $name = is_array($p) ? cbml_get($p,'name',cbml_get($p,'title','')) : $p;
                if (is_string($name) && trim($name) !== '') $names[] = trim($name);
                $names = array_values(array_unique($names));
                if (count($names) === 3) break;
            }
        }
        return implode(', ',$names);
    }
    public static function facts($d,$metadata) {
        $parts = array();
        if (!empty($d['year'])) $parts[] = (string)$d['year'];
        $country = cbml_get($d,'country','');
        $countries = array('Russia'=>'Россия','USA'=>'США','United States'=>'США','UK'=>'Великобритания');
        if (is_string($country) && $country !== '') $parts[] = cbml_get($countries,$country,$country);
        $genres = array();
        foreach ((array)cbml_get($d,'genres',array()) as $g) {
            $name = is_array($g) ? cbml_get($g,'title',cbml_get($g,'name','')) : $g;
            if (is_string($name) && $name !== '') $genres[] = $name;
            if (count($genres) === 2) break;
        }
        if ($genres) $parts[] = implode(', ',$genres);
        $duration = (int)cbml_get($d,'time',0);
        if ($duration > 0) $parts[] = (int)floor($duration/60).'ч '.($duration%60).'м';
        $ratings = cbml_get($metadata,'rating',array());
        if (isset($ratings['imdb']['rating'])) $parts[] = 'IMDb: '.sprintf('%.1f',(float)$ratings['imdb']['rating']);
        elseif (isset($ratings['kp']['rating'])) $parts[] = 'Кинопоиск: '.sprintf('%.1f',(float)$ratings['kp']['rating']);
        return implode(' | ',$parts);
    }
    public static function render($root,$d,$metadata) {
        $old = get_include_path();
        set_include_path($root.PATH_SEPARATOR.$root.'/movies'.PATH_SEPARATOR.$root.'/lib'.PATH_SEPARATOR.
            dirname(dirname($root)).'/php/include'.PATH_SEPARATOR.$old);
        try {
            require_once $root.'/movies/movie_helper.php';
            require_once $root.'/movies/l.php';
        } catch (Exception $e) { set_include_path($old); throw $e; }
        set_include_path($old);
        $title = CbmlMetadata::cleanTitle(cbml_get($d,'name',''));
        $original = CbmlMetadata::cleanTitle(cbml_get($d,'original_name',''));
        if (CbmlMatch::normalize($title) === CbmlMatch::normalize($original)) $original = '';
        $info = new MovieHelperInfo($title,$original,cbml_get($d,'description',''));
        $facts = self::facts($d,$metadata);
        if ($facts !== '') $info->add_item('%ext%'.$facts);
        $actors = self::actors($d,$metadata);
        if ($actors !== '') $info->add_item($actors,'#FFFFFF40');
        /* r25 exposes its common renderer privately. Reflection calls the installed
           implementation without copying code, changing firmware or emulating it. */
        $renderer = new ReflectionMethod('MovieHelper','do_get_info_children');
        $renderer->setAccessible(true);
        return $renderer->invoke(null,$info,RowsDefs::INFO_WIDTH,
            RowsDefs::INFO_HEIGHT-RowsDefs::INFO_TOP,0,RowsDefs::INFO_RIGHT,0,2);
    }
}
