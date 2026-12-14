<?php
require_once dirname(dirname(__FILE__)).'/safety.php';
if (!CbmlSafety::background(dirname(dirname(__FILE__)))) exit;
/* Isolated host for the installed r25 screen. Never alter firmware classes. */
error_reporting(0); ini_set('display_errors','0'); ini_set('log_errors','0');
if (function_exists('posix_getuid') && posix_getuid()===0) {
    posix_setgid(1000); posix_setuid(1000);
}
function hd_print($text) { }
function hd_silence_warnings() { }
function hd_restore_warnings() { }
class DuneSystem { public static $properties; }
class DunePluginFw { public static $instance; }
$request = json_decode(file_get_contents('php://stdin'),true);
if (!is_array($request)) exit(1);
$base = rtrim((string)getenv('FS_PREFIX'),'/');
$root = isset($request['firmware']) ? $request['firmware'] : '';
if (!$base || !is_file($root.'/main_plugin.php')) exit(1);
DuneSystem::$properties = array('install_dir_path'=>$root,
    'data_dir_path'=>$base.'/flashdata/plugins_data/shell_ext',
    'tmp_dir_path'=>$base.'/tmp/plugins/shell_ext','plugin_name'=>'shell_ext');
chdir($root); set_include_path($root.PATH_SEPARATOR.$base.'/firmware_ext/php/include');
require $base.'/firmware_ext/php/dune_api.php';
require $base.'/firmware_ext/php/dune_plugin.php';
require 'main_plugin.php';
require dirname(__FILE__).'/../lib/continue.php';
$compatible=CbmlContinue::nativeContract();
if (isset($request['op']) && $request['op']==='probe') {
    echo json_encode(array('ok'=>true,'value'=>$compatible)); exit;
}
if (!$compatible) { echo '{"ok":false}'; exit(1); }
require dirname(__FILE__).'/../lib/continue_screen.php';
class CbmlContinueHost extends MainPlugin {
    public function add_continue_screen() { $this->add_screen(new CbmlContinueScreen()); }
}
try {
    $host=new CbmlContinueHost(); $host->add_continue_screen();
    $op=$request['op'];
    /* Info reads only the selected full record; avoid parsing the entire library on every hover. */
    if($op!=='all_info')MainHelper::$custom_cache->ensure_loaded();
    $cookies=isset($request['cookies']) ? (object)$request['cookies'] : (object)array();
    $host->set_plugin_cookies($cookies);
    HD::$DEFAULT_CURL_TIMEOUT=3;
    $input=$request['input'];
    $url=$request['url']; $value=null;
    if($op==='all_info' || ($op==='handle_user_input' && HD::get($input,'native_control')==='plugin_rows_info_update')) {
        $native=(object)$input;
        list($type,$mid)=RowsScreenCommon::parse_item_id(HD::get($native,'item_id'));
        if($type==='movie' && HD::get($native,'cbml_refresh_movie_id')===$mid
            && strpos($mid,'m-cbml-')===0) {
            $movie=CustomDunemdb::load_user_movie($mid,false);
            if($movie)DunemdbCache::get_instance()->movie_by_id[$mid]=$movie;
        }
    }
    if ($op==='all_views') {
        /* Our All entry is in a separate EPF namespace. Ask the installed
           factory directly, independently of the native worker's visible list. */
        MovieTops::ensure_loaded(); $value=array();
        foreach(array('movies'=>0,'series'=>1) as $tab=>$series)
            $value[$tab]=MainHelper::$genre_rows_screen->get_folder_view_for_epf(
                $series,'all',$cookies);
    }
    else if ($op==='all_enter') {
        $native=(object)$input;
        WatchHistory::get_instance()->ensure_loaded();
        $native->control_id='enter'; $native->parent_media_url=$url;
        $value=MainHelper::$genre_rows_screen->handle_user_input($native,$cookies);
    }
    else if ($op==='all_info') {
        $native=(object)$input;
        WatchHistory::get_instance()->ensure_loaded();
        $value=RowsScreenCommon::update_rows_info($native,true);
    }
    else if ($op==='get_folder_view') $value=$host->get_folder_view($url,$cookies);
    else if ($op==='get_next_folder_view') $value=$host->get_next_folder_view($url,$cookies);
    else if ($op==='get_regular_folder_items') {
        $host->get_folder_view($url,$cookies);
        $value=$host->get_regular_folder_items($url,(int)HD::get($input,'from_ndx',0),$cookies);
    } else if ($op==='get_folder_rows') {
        $host->get_folder_view($url,$cookies);
        $value=$host->get_folder_rows($url,$input['row_ids']);
    }
    else if ($op==='handle_user_input') {
        /* Native screen instances are normally persistent. Rebuild view state
           before invoking the same screen in this short-lived isolated host. */
        $host->get_folder_view($url,$cookies);
        $native=(object)$input;
        $native->handler_id='cbml_continue';
        $native->control_id=$input['native_control'];
        $native->parent_media_url=$url;
        $value=$host->handle_user_input($native,$cookies);
    } else throw new Exception('CONTINUE_OPERATION_INVALID');
    echo json_encode(array('ok'=>true,'value'=>$value,'cookies'=>$cookies));
} catch (Exception $e) { echo '{"ok":false}'; exit(1); }
