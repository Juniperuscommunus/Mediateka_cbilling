<?php
/* Compatibility for r25's All/Continue batch loader. UI and watch-state logic
   are the installed Dune classes; history and firmware are never rewritten. */
class CbmlContinue {
    public static function nativeContract() {
        $methods=array('MainPlugin'=>array('__construct'=>0),
            'GenreMoviesScreen'=>array('get_id'=>0,'get_open_action'=>2,'get_movie_id_range'=>2),
            'MovieListScreen'=>array('get_rows'=>2,'get_folder_view'=>2),
            'GenreRowsScreen'=>array('get_folder_view_for_epf'=>3,'handle_user_input'=>2),
            'MovieHelper'=>array('filter_mdb_movie_objects'=>3),
            'RowsScreenCommon'=>array('enter_row_item'=>3,'update_rows_info'=>3,'parse_item_id'=>1),
            'WatchHistory'=>array('get_continue_watch_movie_objects'=>0,'ensure_loaded'=>0),
            'CustomDunemdb'=>array('is_user_movie_id'=>1,'ensure_movie_cached'=>1,'load_user_movie'=>2));
        foreach($methods as $class=>$spec) foreach($spec as $name=>$count) {
            if (!class_exists($class,false) || !method_exists($class,$name)) return false;
            $method=new ReflectionMethod($class,$name);
            if ($method->isFinal() || $method->getNumberOfParameters()!==$count) return false;
        }
        return true;
    }
    public static function compatible($base) {
        $data=$base.'/flashdata/plugins_data/'.CbmlMenu::PLUGIN; $root=dirname(dirname(__FILE__));
        $firmware=null;
        foreach(array('/system/dunehd/firmware_ext/plugins/shell_ext',
            $base.'/firmware_ext/plugins/shell_ext') as $path)
            if(is_file($path.'/main_plugin.php')) {$firmware=$path;break;}
        if(!$firmware) return false;
        $stamp='';foreach(array('main_plugin.php','movies/genre_movies_screen.php',
            'movies/movie_list_screen.php','movies/genre_rows_screen.php','recent/watch_history.php') as $file) {
            if(!is_file($firmware.'/'.$file)) return false;
            $stamp.=sha1_file($firmware.'/'.$file);
        }
        $stamp.=sha1_file($root.'/bin/continue_native.php').sha1_file(__FILE__);$stamp=sha1($stamp);
        $cached=CbmlStore::read($data.'/continue_compat.json',array());
        if(isset($cached['stamp'],$cached['compatible'],$cached['checked']) && $cached['stamp']===$stamp
            && ($cached['compatible'] || time()-$cached['checked']<60)) return (bool)$cached['compatible'];
        $ok=false;
        try {$ok=self::run($base,$data,$root,$firmware,'probe',array(),self::url(0))===true;}
        catch(Exception $e) { }
        CbmlStore::write($data.'/continue_compat.json',array('stamp'=>$stamp,'compatible'=>$ok,'checked'=>time()));
        return $ok;
    }
    public static function url($series) {
        return json_encode(array('screen_id'=>'cbml_continue','filter'=>'all_continue',
            'genre_id'=>'__all_genres__','series'=>$series?1:0));
    }
    public static function owns($url) {
        if (!is_string($url)) return false;
        $doc=json_decode($url,true);
        return is_array($doc) && isset($doc['screen_id'],$doc['filter'])
            && $doc['screen_id']==='cbml_continue' && $doc['filter']==='all_continue';
    }
    private static function action($control,$params=array()) {
        return array('handler_string_id'=>'plugin_handle_user_input',
            'plugin_name'=>CbmlMenu::PLUGIN,'data'=>array('operation_timeout'=>30000),
            'params'=>array_merge(array('handler_id'=>'cbml','control_id'=>$control),$params));
    }
    public static function patchView($view,$series,$remove=false) {
        if (!isset($view['data']['pane']['rows'])) return $view;
        $found=false;
        foreach ($view['data']['pane']['rows'] as &$row) {
            if (!isset($row['header_id']) || $row['header_id']!=='all_continue') continue;
            $found=true;
            if ($remove) {
                if (isset($row['cbml_original_show_all'])) {
                    $row['show_all_action']=$row['cbml_original_show_all'];
                    unset($row['cbml_original_show_all']);
                }
            } else {
                if (!isset($row['show_all_action'])) continue;
                if (!isset($row['cbml_original_show_all']))
                    $row['cbml_original_show_all']=$row['show_all_action'];
                $row['show_all_action']=self::action('continue_open',array('series'=>$series));
            }
        }
        unset($row);
        if ($found && isset($view['data']['actions']['key_enter'])) {
            $action=&$view['data']['actions']['key_enter'];
            if ($remove) {
                if (isset($action['params']['cbml_fallback']))
                    $action=json_decode($action['params']['cbml_fallback'],true);
            } else {
                $fallback=isset($action['params']['cbml_fallback']) ?
                    $action['params']['cbml_fallback'] : json_encode($action);
                $action=self::action('continue_enter',array('series'=>$series,'cbml_fallback'=>$fallback));
            }
            unset($action);
        }
        return $view;
    }
    public static function enter($input) {
        $item=isset($input['selected_item_id']) ? $input['selected_item_id'] : '';
        $row=isset($input['selected_row_id']) ? $input['selected_row_id'] : '';
        $url=strpos($row,'movies:')===0 ? json_decode(substr($row,7),true) : null;
        if(!empty($input['selected_header']) && isset($input['selected_header_id'])
            && $input['selected_header_id']==='all_continue')
            return self::open(isset($input['series']) && $input['series']);
        if (strpos($item,'more:')===0 && is_array($url)
            && isset($url['filter']) && $url['filter']==='all_continue')
            return self::open(isset($input['series']) && $input['series']);
        $fallback=isset($input['cbml_fallback']) ? json_decode($input['cbml_fallback'],true) : null;
        if (!is_array($fallback) || !isset($fallback['params'])) throw new Exception('CONTINUE_CALLBACK_INVALID');
        unset($input['cbml_fallback'],$input['native_control']);
        $fallback['params']=array_merge($input,$fallback['params']);
        if(is_array($url) && isset($url['filter']) && $url['filter']==='all_continue') {
            unset($input['handler_id'],$input['control_id']);
            return self::action('continue_all_enter',$input);
        }
        $fallback['plugin_name']='shell_ext'; return $fallback;
    }
    public static function open($series) {
        return array('handler_string_id'=>'plugin_open_folder','plugin_name'=>CbmlMenu::PLUGIN,
            'data'=>array('media_url'=>self::url($series),'caption'=>'Продолжить'));
    }
    public static function qualify($node,$continueUrl=null) {
        if (is_string($node)) {
            /* Native T::tr2global uses this explicit source-plugin namespace.
               A mirrored EPF must not resolve shell_ext keys in our dictionary. */
            if (strpos($node,'%tr%')===0)
                return '%ext%<key_global>shell_ext_plugin_'.substr($node,4).'</key_global>';
            if (strpos($node,'plugin_file://')===0 && strpos($node,'plugin_file://%')!==0)
                return 'plugin_file://%shell_ext%/'.substr($node,14);
            return $node;
        }
        if (!is_array($node)) return $node;
        foreach ($node as $key=>$value) $node[$key]=self::qualify($value,$continueUrl);
        if (isset($node['handler_string_id'])) {
            if(isset($node['params']['supplier_id'],$node['params']['wh_uid'])
                && $node['params']['supplier_id']==='cbml_library'
                && empty($node['params']['control_id'])
                && preg_match('/^cbml_library:([a-zA-Z0-9-]+):(-?[0-9]+):(-?[0-9]+):[a-f0-9]+$/D',$node['params']['wh_uid'],$m)) {
                $node['params']['handler_id']='cbml';$node['params']['control_id']='play_native';
                $node['params']['movie_id']=$m[1];$node['params']['chosen_s']=(int)$m[2];
                $node['params']['chosen_e']=(int)$m[3];$node['plugin_name']=CbmlMenu::PLUGIN;
            }

            if (isset($node['params']['handler_id']) && $node['params']['handler_id']==='cbml_continue') {
                $node['params']['native_control']=$node['params']['control_id'];
                $node['params']['handler_id']='cbml'; $node['params']['control_id']='continue_input';
                if($continueUrl!==null)$node['params']['cbml_continue_url']=$continueUrl;
                $node['plugin_name']=CbmlMenu::PLUGIN;
            } else if (isset($node['data']['media_url']) && self::owns($node['data']['media_url']))
                $node['plugin_name']=CbmlMenu::PLUGIN;
            else if (!isset($node['plugin_name'])) {
                $navigation=in_array($node['handler_string_id'],array('plugin_handle_user_input',
                    'plugin_open_folder','plugin_vod_play','plugin_tv_play'),true);
                $node['plugin_name']=$continueUrl!==null && !$navigation ? CbmlMenu::PLUGIN : 'shell_ext';
            }
        }
        return $node;
    }
    public static function sourceStamp($base) {
        $parts=array(sha1_file(dirname(__FILE__).'/../bin/continue_native.php'));
        $files=array($base.'/config/watch_history/timestamp',
            $base.'/config/services_effective_config.json');
        foreach((array)glob($base.'/config/lcfg_*categories*.txt') as $path)$files[]=$path;
        foreach((array)glob($base.'/config/watch_history/*') as $path)if(is_file($path))$files[]=$path;
        foreach($files as $path)$parts[]=is_file($path)?sha1_file($path):'-';
        foreach(array('movie_tops.json','movie_tops_params.json') as $name) {
            $path=$base.'/flashdata/dunemdb_cache/'.$name;
            clearstatcache();$parts[]=is_file($path)?filemtime($path).':'.filesize($path):'-';
        }
        return sha1(implode(':',$parts));
    }
    public static function nativeAllViews($base) {
        if(!is_file($base.'/firmware_ext/php/php-cgi'))return null;
        $data=$base.'/flashdata/plugins_data/'.CbmlMenu::PLUGIN;
        $path=$data.'/continue_all_native.json';$cached=CbmlStore::read($path);
        $stamp=self::sourceStamp($base);$now=time();
        if(isset($cached['views']) && isset($cached['stamp']) && $cached['stamp']===$stamp)
            return $cached['views'];
        if(!empty($cached['failed']) && isset($cached['attempt']) && $now-$cached['attempt']<10)
            return isset($cached['views'])?$cached['views']:null;
        if(!is_array($cached))$cached=array();$cached['attempt']=$now;
        $firmware=null;
        foreach(array('/system/dunehd/firmware_ext/plugins/shell_ext',
            $base.'/firmware_ext/plugins/shell_ext') as $dir)
            if(is_file($dir.'/main_plugin.php')){$firmware=$dir;break;}
        try {
            $views=self::run($base,$data,dirname(dirname(__FILE__)),$firmware,
                'all_views',array(),self::url(0));
            if(!is_array($views) || !isset($views['movies']['data']['pane'],$views['series']['data']['pane']))
                throw new Exception('CONTINUE_UNAVAILABLE');
            $cached['stamp']=$stamp;$cached['views']=$views;$cached['failed']=false;
        } catch(Exception $e) { $cached['failed']=true; /* Keep the last complete native snapshot. */ }
        CbmlStore::write($path,$cached);
        return isset($cached['views'])?$cached['views']:null;
    }
    public static function syncViews($base,$remove=false) {
        if(!$remove && !self::compatible($base)) $remove=true;
        $nativeViews=$remove?null:self::nativeAllViews($base);
        $changed=false;
        foreach (array('movies'=>0,'series'=>1) as $tab=>$series) {
            $mirror=$base.'/flashdata/plugins_epfs/'.CbmlMenu::PLUGIN.'/'.$tab.'_all.json';
            CbmlMenu::assertMutable($mirror);
            $view=null;
            /* Native code owns both originals. Restore any earlier test hook,
               then mirror the current native result into our own EPF namespace.
               A stock update must never erase the callback while the GUI loads. */
            foreach(array('/flashdata/plugins_epfs/shell_ext/',
                '/tmp/plugins/shell_ext/epfs/') as $dir) {
                $path=$base.$dir.$tab.'_all.json';
                if(!is_file($path))continue;
                $raw=@file_get_contents($path);$candidate=json_decode($raw,true);
                if(!is_array($candidate))continue;
                $view=self::patchView($candidate,$series,true);
                if($view!==$candidate && @file_get_contents($path)===$raw)
                    CbmlStore::write($path,$view,false);
            }
            if(isset($nativeViews[$tab]))$view=$nativeViews[$tab];
            if($remove) {
                if(is_file($mirror)){$changed=@unlink($mirror)||$changed;}
            } elseif(is_array($view)) {
                if(!is_dir(dirname($mirror)))@mkdir(dirname($mirror),0775,true);
                $patched=self::qualify(self::patchView($view,$series));
                if(isset($patched['data']['actions']['plugin_rows_info_update']))
                    $patched['data']['actions']['plugin_rows_info_update']=self::action('continue_all_info',array('tab'=>$tab));
                $revision=sha1(json_encode($patched));
                $patched['data']['actions']['timer']=self::action('continue_all_tick',
                    array('tab'=>$tab,'revision'=>$revision));
                $patched['data']['timer']=array('delay_ms'=>3000);
                if(CbmlStore::read($mirror)!==$patched)
                    $changed=CbmlStore::write($mirror,$patched,false)||$changed;
            }
        }
        return $changed;
    }
    public static function actionResult($value,$url) {
        if($value!==null && (!is_array($value) || empty($value['handler_string_id'])
            || !is_string($value['handler_string_id'])))throw new Exception('CONTINUE_CALLBACK_INVALID');
        return self::qualify($value,$url);
    }
    public static function run($base,$data,$root,$firmware,$op,$input,$url) {
        if (!self::owns($url) && !in_array($url,array('movies_all','series_all'),true)) throw new Exception('CONTINUE_URL_INVALID');
        $request=array('firmware'=>$firmware,'op'=>$op,'input'=>$input,'url'=>$url,
            'cookies'=>CbmlStore::read($data.'/continue_cookies.json',array()));
        $php=$base.'/firmware_ext/php/php-cgi';
        $lib=$base.'/firmware_ext/php:'.$base.'/firmware/lib:'.$base.'/firmware_ext/lib';
        $cmd='FS_PREFIX='.escapeshellarg($base).' LD_LIBRARY_PATH='.escapeshellarg($lib).' '.
            escapeshellarg($php).' -q -f '.escapeshellarg($root.'/bin/continue_native.php');
        $pipes=array(); $process=proc_open($cmd,array(0=>array('pipe','r'),
            1=>array('pipe','w'),2=>array('pipe','w')),$pipes);
        if (!is_resource($process)) throw new Exception('CONTINUE_UNAVAILABLE');
        fwrite($pipes[0],json_encode($request)); fclose($pipes[0]);
        stream_set_blocking($pipes[1],false); stream_set_blocking($pipes[2],false);
        $raw=''; $deadline=microtime(true)+12; $timedOut=false;
        do {
            $raw.=stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
            $status=proc_get_status($process);
            if (!$status['running']) break;
            if (microtime(true)>$deadline || strlen($raw)>2097152) {
                proc_terminate($process); $timedOut=true; break;
            }
            usleep(20000);
        } while (true);
        $raw.=stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        $reply=json_decode($raw,true);
        if ($timedOut || !is_array($reply) || empty($reply['ok'])) throw new Exception('CONTINUE_UNAVAILABLE');
        if (isset($reply['cookies'])) CbmlStore::write($data.'/continue_cookies.json',$reply['cookies']);
        $value=isset($reply['value']) ? $reply['value'] : null;
        if(in_array($op,array('all_enter','all_info','handle_user_input'),true))
            return self::actionResult($value,$url);
        return self::qualify($value,$url);
    }
}
