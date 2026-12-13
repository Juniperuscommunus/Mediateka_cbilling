<?php
/* Data-boundary tests. Device validation separately uses the full native host. */
error_reporting(E_ALL | E_STRICT);
set_error_handler(function($no,$message,$file,$line) {
    if (error_reporting() & $no) throw new Exception($message.' at '.$file.':'.$line);
    return false;
});
require getenv('CBML_TEST_HDUTILS');
require getenv('CBML_TEST_FIRMWARE_ROOT').'/lib/media_url.php';
require getenv('CBML_TEST_FIRMWARE_ROOT').'/movies/custom_dunemdb.php';
require dirname(__FILE__).'/../plugin/lib/menu.php';
require dirname(__FILE__).'/../plugin/lib/api.php';
require dirname(__FILE__).'/../plugin/lib/continue.php';
require getenv('CBML_TEST_FIRMWARE_ROOT').'/lib/text_utils.php';
$checks=0;
function check($ok,$caption) { global $checks; if(!$ok) throw new Exception('FAIL '.$caption); ++$checks; }
class GenreMoviesScreen { }
class MovieIdRange {
    public $from_ndx; public $total; public $ids; public $use_small_icon;
    public function __construct($from,$total,$ids,$small) {
        $this->from_ndx=$from;$this->total=$total;$this->ids=$ids;$this->use_small_icon=$small;
    }
}
class WatchHistory {
    public static $items=array();
    public static function get_instance(){return new self();}
    public function get_continue_watch_movie_objects(){return self::$items;}
}
class MovieHelper {
    public static function filter_mdb_movie_objects($items,$series,$max) {
        $out=array();foreach($items as $item) if($series===-1 || $item->series==$series) $out[]=$item;
        return array_slice($out,0,$max);
    }
}
class LocalMovieMap {
    public $loaded=false; public $movies=array();
    public function ensure_loaded(){$this->loaded=true;}
    public function get_user_movie_map(){return $this->loaded?$this->movies:array();}
}
class MainHelper {public static $custom_cache;}
class DunemdbCache {
    public static $instance;public $movie_by_id=array();
    public static function get_instance(){if(!self::$instance)self::$instance=new self();return self::$instance;}
    public function get_lang(){return 'ru';}
    public function parse_short_movie_list($items){foreach($items as $item)$this->movie_by_id[$item->id]=$item;}
}
class DunemdbApi {
    public static $calls=array();public static $fail=false;
    public static function get_instance(){return new self();}
    public function api_movies_by_ids($ids,$lang){
        foreach($ids as $id) if(CustomDunemdb::is_user_movie_id($id)) throw new Exception('LOCAL_ID_LEAK');
        self::$calls[]=$ids;if(self::$fail)return null;
        $out=array();foreach($ids as $id)$out[]=(object)array('id'=>$id);return $out;
    }
}
require dirname(__FILE__).'/../plugin/lib/continue_screen.php';
check(!CbmlContinue::nativeContract(),'missing or changed firmware interfaces cannot enable the Continue hook');
class ContinueProbe extends CbmlContinueScreen {
    public function range($series,$from=0){return $this->get_movie_id_range(MediaURL::decode(CbmlContinue::url($series)),$from);}
}
MainHelper::$custom_cache=new LocalMovieMap();
$local='m-cbml-012345abcdef-12';$other='m-manual-7';$remote='native-movie-id';
foreach(array($local,$other) as $id)MainHelper::$custom_cache->movies[$id]=(object)array('id'=>$id);
WatchHistory::$items=array((object)array('id'=>$local,'series'=>0),
    (object)array('id'=>$remote,'series'=>0),(object)array('id'=>$other,'series'=>1));
$probe=new ContinueProbe();$range=$probe->range(0);
check($range->ids===array($local,$remote),'mixed Continue keeps native ordering and both sources');
check(DunemdbApi::$calls===array(array($remote)),'only server ids enter native batch API');
check(MainHelper::$custom_cache->loaded && isset(DunemdbCache::get_instance()->movie_by_id[$local]),'native local movie map is loaded before ensure_movie_cached');
$range=$probe->range(1);
check($range->ids===array($other),'series filter uses native history metadata');
check(count(DunemdbApi::$calls)===1,'local-only list needs no network');
$before=serialize(WatchHistory::$items);$probe->range(0);
check(serialize(WatchHistory::$items)===$before,'history and progress inputs are never changed');
check(count(DunemdbApi::$calls)===1,'already loaded server record is reused');
WatchHistory::$items=array();
for($i=0;$i<80;$i++){
    $id='m-cbml-012345abcdef-'.$i;WatchHistory::$items[]=(object)array('id'=>$id,'series'=>0);
    MainHelper::$custom_cache->movies[$id]=(object)array('id'=>$id);
}
$first=$probe->range(0);$next=$probe->range(0,64);
check($first->total===80 && count($first->ids)===64,'Continue is not limited to the home preview of 16 cards');
check($next->total===80 && count($next->ids)===16 && $next->from_ndx===64,'all remaining items paginate through the native screen');
check(count(array_unique(array_merge($first->ids,$next->ids)))===80,'pagination has no loss or duplication');
check($probe->range(0,80)===null,'end of list terminates pagination');
WatchHistory::$items=array();check($probe->range(0)->total===0,'empty history renders empty range');
WatchHistory::$items=array((object)array('id'=>'uncached-native','series'=>0));DunemdbApi::$fail=true;$failed=false;
try{$probe->range(0);}catch(Exception $e){$failed=$e->getMessage()==='CONTINUE_UNAVAILABLE';}
check($failed,'server failure is bounded and does not fabricate or remove history');

$original=array('view_kind'=>'view_rows','type_mask'=>16,'data'=>array('pane'=>array('rows'=>array(
    array('type'=>'row_regular','header_id'=>'all_continue','data'=>array('items'=>array(array('id'=>'movie'))),
        'show_all_action'=>array('handler_string_id'=>'plugin_handle_user_input','params'=>array('handler_id'=>'rows_genre_rows','control_id'=>'show_all'))),
    array('type'=>'row_regular','header_id'=>'Popular','data'=>array('items'=>array(array('id'=>'other')))))),
    'actions'=>array('key_enter'=>array('handler_string_id'=>'plugin_handle_user_input','params'=>array('handler_id'=>'rows_genre_rows','control_id'=>'enter')),
        'key_popup_menu'=>array('untouched'=>true))));
$patched=CbmlContinue::patchView($original,0);
check($patched['data']['pane']['rows'][1]===$original['data']['pane']['rows'][1],'other native categories stay byte-equivalent');
check($patched['data']['actions']['key_popup_menu']===$original['data']['actions']['key_popup_menu'],'native context menu remains unchanged');
check($patched['data']['pane']['rows'][0]['data']===$original['data']['pane']['rows'][0]['data'],'native history preview and stickers remain unchanged');
check(CbmlContinue::patchView($patched,0)===$patched,'Continue hook is idempotent');
check(CbmlContinue::patchView($patched,0,true)===$original,'uninstall removes only own hooks');
$input=$patched['data']['actions']['key_enter']['params'];$input['selected_row_id']='movies:'.json_encode(array('filter'=>'all_continue'));
$input['selected_item_id']='more:0';$action=CbmlContinue::enter($input);
check($action['plugin_name']===CbmlMenu::PLUGIN && CbmlContinue::owns($action['data']['media_url']),'All movies tile inside Continue uses compatible full list');
$input['selected_item_id']='icon:0:0:movie';$action=CbmlContinue::enter($input);
check($action['plugin_name']===CbmlMenu::PLUGIN && $action['params']['control_id']==='continue_all_enter','Continue selection adapts native returned resume action');
check($action['params']['selected_item_id']===$input['selected_item_id'],'selection context survives native delegation');
$input['selected_header']=1;$input['selected_header_id']='all_continue';
$action=CbmlContinue::enter($input);
check($action['plugin_name']===CbmlMenu::PLUGIN && CbmlContinue::owns($action['data']['media_url']),
    'Continue header opens the adapted list even while a real card remains selected');
unset($input['selected_header'],$input['selected_header_id']);
$input['selected_item_id']='more:1';$input['selected_row_id']='movies:'.json_encode(array('filter'=>'mdb'));$action=CbmlContinue::enter($input);
check($action['plugin_name']==='shell_ext','other category pagination stays native');
$qualified=CbmlContinue::qualify(array('icon'=>'plugin_file://icons/a.png','external'=>'plugin_file://%other%/b.png',
    'callback'=>array('handler_string_id'=>'plugin_handle_user_input','params'=>array('handler_id'=>'cbml_continue','control_id'=>'popup'))));
check($qualified['icon']==='plugin_file://%shell_ext%/icons/a.png' && $qualified['external']==='plugin_file://%other%/b.png','native assets are qualified without changing another plugin namespace');
check($qualified['callback']['params']['native_control']==='popup' && $qualified['callback']['params']['control_id']==='continue_input','native list callbacks return to the isolated native host');
check(!CbmlContinue::owns('home') && !CbmlContinue::owns('{"screen_id":"cbml_continue","filter":"mdb"}'),'only dedicated Continue URLs are handled');
/* Native async refresh must not overwrite callbacks before the GUI loads.
   Mirror data in our own EPF namespace; originals stay firmware-owned. */
$base=sys_get_temp_dir().'/cbml-continue-'.getmypid();
$firmware=$base.'/firmware_ext/plugins/shell_ext';$stamp='';
foreach(array('main_plugin.php','movies/genre_movies_screen.php','movies/movie_list_screen.php',
    'movies/genre_rows_screen.php','recent/watch_history.php') as $file){
    @mkdir(dirname($firmware.'/'.$file),0777,true);file_put_contents($firmware.'/'.$file,'fixture');
    $stamp.=sha1_file($firmware.'/'.$file);
}
/* On Dune compatible() prefers its installed firmware over the path fixture.
   Seed the test-only cache with that same read-only fingerprint. */
if(is_file('/system/dunehd/firmware_ext/plugins/shell_ext/main_plugin.php')){
    $stamp='';foreach(array('main_plugin.php','movies/genre_movies_screen.php','movies/movie_list_screen.php',
        'movies/genre_rows_screen.php','recent/watch_history.php') as $file)
        $stamp.=sha1_file('/system/dunehd/firmware_ext/plugins/shell_ext/'.$file);
}
$stamp.=sha1_file(dirname(__FILE__).'/../plugin/bin/continue_native.php').sha1_file(dirname(__FILE__).'/../plugin/lib/continue.php');
$data=$base.'/flashdata/plugins_data/'.CbmlMenu::PLUGIN;@mkdir($data,0777,true);
CbmlStore::write($data.'/continue_compat.json',array('stamp'=>sha1($stamp),'compatible'=>true,'checked'=>time()));
$native=$base.'/flashdata/plugins_epfs/shell_ext';@mkdir($native,0777,true);
CbmlStore::write($native.'/movies_all.json',$original);
check(CbmlContinue::syncViews($base),'native All mirror is created');
$mirror=$base.'/flashdata/plugins_epfs/'.CbmlMenu::PLUGIN.'/movies_all.json';
$mirrored=CbmlStore::read($mirror);
check($mirrored['data']['actions']['timer']['params']['control_id']==='continue_all_tick' && $mirrored['data']['timer']['delay_ms']===3000,'All mirror checks for native data changes while visible');
$stamp0=CbmlContinue::sourceStamp($base);check($stamp0===CbmlContinue::sourceStamp($base),'native input fingerprint is stable');
@mkdir($base.'/config/watch_history',0777,true);file_put_contents($base.'/config/watch_history/timestamp','a');
$stamp1=CbmlContinue::sourceStamp($base);check($stamp1!==$stamp0,'history changes invalidate the native All snapshot');
file_put_contents($base.'/config/watch_history/timestamp','b');check(CbmlContinue::sourceStamp($base)!==$stamp1,'same-size history timestamp updates are detected');
$before=CbmlContinue::sourceStamp($base);file_put_contents($base.'/config/watch_history/000000.json','[]');
check(CbmlContinue::sourceStamp($base)!==$before,'history chunk invalidates snapshot independently of timestamp');
$before=CbmlContinue::sourceStamp($base);file_put_contents($base.'/config/watch_history/000000.json','{}');
check(CbmlContinue::sourceStamp($base)!==$before,'same-size history chunk replacement invalidates snapshot');
check(CbmlStore::read($native.'/movies_all.json')===$original,'original native EPF is never replaced by the proxy');
check($mirrored['data']['pane']['rows'][1]===$original['data']['pane']['rows'][1],'mirror preserves other categories');
check($mirrored['data']['actions']['key_enter']['plugin_name']===CbmlMenu::PLUGIN,'mirrored Enter is owned by plugin');
check(!CbmlContinue::syncViews($base),'unchanged native data does not trigger a refresh loop');
$updated=$original;$updated['data']['pane']['rows'][1]['title']='Native worker refreshed';
CbmlStore::write($native.'/movies_all.json',$updated);CbmlContinue::syncViews($base);
$mirrored=CbmlStore::read($mirror);check($mirrored['data']['pane']['rows'][1]['title']==='Native worker refreshed','native async refresh propagates into mirror');
CbmlContinue::syncViews($base,true);
check(!is_file($mirror) && CbmlStore::read($native.'/movies_all.json')===$updated,'uninstall removes only own mirror');
function removeContinueFixture($path){foreach(scandir($path) as $name){if($name==='.'||$name==='..')continue;$p=$path.'/'.$name;if(is_dir($p))removeContinueFixture($p);else unlink($p);}rmdir($path);}
$translatedView=$updated;
$translatedView['data']['pane']['rows'][0]['title']='%tr%item_continue';
$translatedView['data']['pane']['rows'][1]['title']='%tr%genre_comedy';
CbmlStore::write($native.'/movies_all.json',$translatedView);CbmlContinue::syncViews($base);
$fixed=CbmlStore::read($mirror);
check($fixed['data']['pane']['rows'][0]['title']===T::tr2global('%tr%item_continue','shell_ext'),'cached Continue category uses the native translation namespace');
check($fixed['data']['pane']['rows'][1]['title']===T::tr2global('%tr%genre_comedy','shell_ext'),'cached genre uses the native translation namespace');
check(CbmlStore::read($native.'/movies_all.json')===$translatedView,'native translation markers stay unchanged in the original EPF');
removeContinueFixture($base);

$raw=json_encode(array('rows_menu_items'=>array(array('type'=>'plugin','name'=>'shell_ext',
    'epf_id'=>'movies_all','caption'=>'All','icon_url'=>'native-icon'),
    array('type'=>'plugin','name'=>'shell_ext','epf_id'=>'movies_Netflix2','caption'=>'Netflix'))));
$proxy=CbmlMenu::merge($raw,'movies',false,null,true);$menu=json_decode($proxy,true);
check($menu['rows_menu_items'][0]['name']===CbmlMenu::PLUGIN && $menu['rows_menu_items'][0]['caption']==='All',
    'native All entry explicitly loads the own EPF without changing its identity or caption');
$originalMenu=json_decode($raw,true);check($menu['rows_menu_items'][1]===$originalMenu['rows_menu_items'][1],'All proxy preserves another service');
check(CbmlMenu::merge($proxy,'movies',false,null,true)===$proxy,'All proxy menu is idempotent');
check(json_decode(CbmlMenu::merge($proxy,'movies',false,null,false),true)===json_decode($raw,true),
    'All entry is restored exactly when the mirror is removed');
$foreign=json_decode($raw,true);$foreign['rows_menu_items'][0]['name']='other_plugin';$foreign=json_encode($foreign);
check(CbmlMenu::merge($foreign,'movies',false,null,true)===$foreign,'another plugin All owner is not overwritten');

$url=CbmlContinue::url(1);
$callback=CbmlContinue::qualify(array('handler_string_id'=>'plugin_handle_user_input',
    'params'=>array('handler_id'=>'cbml_continue','control_id'=>'plugin_rows_info_update')),$url);
check($callback['params']['cbml_continue_url']===$url,'info callback carries its URL even when GUI omits parent_media_url');
$update=CbmlContinue::qualify(array('handler_string_id'=>'plugin_update_rows_info',
    'data'=>array('info'=>array('mask_url'=>'plugin_file://icons/mask.png'))),$url);
check($update['plugin_name']===CbmlMenu::PLUGIN,'info update targets the visible own Continue screen');
check($update['data']['info']['mask_url']==='plugin_file://%shell_ext%/icons/mask.png','display updates retain native image resources');

$texts=array('%tr%genre_comedy','%tr%item_popular','%tr%item_continue_watching','%tr%new_firmware_key');
foreach($texts as $text)check(CbmlContinue::qualify($text)===T::tr2global($text,'shell_ext'),'source translation contract: '.$text);
$qualified=CbmlContinue::qualify(array('title'=>'%tr%genre_comedy','data'=>array('caption'=>'%tr%item_popular'),'id'=>'Comedy','year'=>'2025+','custom'=>'My category'));
check($qualified['data']['caption']===T::tr2global('%tr%item_popular','shell_ext'),'nested native captions are qualified');
check($qualified['id']==='Comedy' && $qualified['year']==='2025+' && $qualified['custom']==='My category','ids, year categories and user captions retain their original bytes');
check(CbmlContinue::qualify($qualified)===$qualified,'translation qualification is idempotent');

$legacy=array('handler_string_id'=>'plugin_handle_user_input','plugin_name'=>'shell_ext',
 'params'=>array('supplier_id'=>'cbml_library','wh_uid'=>'cbml_library:m-cbml-abc123-4722:-1:-1:abcdef','wh_pos'=>79));
$fixed=CbmlContinue::qualify($legacy,$url);
check($fixed['plugin_name']===CbmlMenu::PLUGIN && $fixed['params']['control_id']==='play_native','legacy cbilling history has executable callback');
check($fixed['params']['movie_id']==='m-cbml-abc123-4722' && $fixed['params']['wh_pos']===79,'legacy movie and resume offset preserved');
$legacy['params']['wh_uid']='cbml_library:m-cbml-abc123-6307:2:4:abcdef';
$fixed=CbmlContinue::qualify($legacy,$url);
check($fixed['params']['chosen_s']===2 && $fixed['params']['chosen_e']===4,'legacy series resumes exact episode');
$other=$legacy;$other['params']['supplier_id']='other_supplier';
check(CbmlContinue::qualify($other,$url)===$other,'other suppliers are not rewritten');
$update=CbmlContinue::qualify(array('handler_string_id'=>'plugin_update_rows_info'),'movies_all');
check($update['plugin_name']===CbmlMenu::PLUGIN,'All info update targets visible screen');

check(CbmlContinue::actionResult(null,$url)===null,'native no-action result remains null');
$checked=CbmlContinue::actionResult($legacy,$url);
check($checked['params']['control_id']==='play_native','native action is validated and legacy callback qualified');
foreach(array(array('type'=>'action','action'=>$legacy),(object)array('type'=>'action','action'=>$legacy),array('handler_string_id'=>'')) as $invalid) {
    $rejected=false;try { CbmlContinue::actionResult($invalid,$url); } catch(Exception $e) { $rejected=$e->getMessage()==='CONTINUE_CALLBACK_INVALID'; }
    check($rejected,'internal result envelope cannot be sent to GUI as an action');
}

echo 'PASS continue '.$checks." checks\n";
