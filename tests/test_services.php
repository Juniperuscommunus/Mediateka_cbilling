<?php
/* Data integration and native menu contracts; PHP 5.3, no account or device needed. */
error_reporting(E_ALL | E_STRICT);
set_error_handler(function($no,$message,$file,$line) {
    if (error_reporting() & $no) throw new Exception($message.' at '.$file.':'.$line);
    return false;
});
class DunePluginFw { public static $instance; }
class DuneSystem { public static $properties; }
function hd_print($s) { }
require getenv('CBML_TEST_DUNE_API'); require getenv('CBML_TEST_HDUTILS');
require dirname(__FILE__).'/../plugin/runtime.php';
$checks = 0;
function check($value,$name) { global $checks; if (!$value) throw new Exception('FAIL '.$name); ++$checks; }
function read_doc($path) { return json_decode(file_get_contents($path),true); }
function field($path,$key,$key2=null) { $doc=read_doc($path); return $key2===null?$doc[$key]:$doc[$key][$key2]; }
$tmp = str_replace('\\','/',realpath(dirname(__FILE__).'/../test-work'));
$base = $tmp.'/services-device'; $data = $base.'/flashdata/plugins_data/'.CbmlMenu::PLUGIN;
$root = str_replace('\\','/',realpath(dirname(__FILE__).'/../plugin'));
foreach (array($data,$base.'/config',$base.'/flashdata/movie_services/icons/small',$base.'/flashdata/plugins_epfs',
    $base.'/tmp/plugins/shell_ext') as $dir) @mkdir($dir,0777,true);
$orig = array('movie_services_config'=>array('service_common'=>array('unchanged'=>'common'),
    'services'=>array(array('id'=>'Netflix','caption'=>'Netflix','plugin_name'=>'netflix_plugin'))));
$def = array('services'=>array('Netflix'));
$eff = array('services'=>array('Netflix'),'ordered_services'=>array('all','Netflix','my_collection'));
$origPath = $base.'/flashdata/movie_services/config.json';
$defPath = $base.'/config/services_default_config.json'; $effPath = $base.'/config/services_effective_config.json';
CbmlStore::write($origPath,$orig,false); CbmlStore::write($defPath,$def,false); CbmlStore::write($effPath,$eff,false);
foreach (array('movies','series') as $tab) {
    copy(dirname(__FILE__).'/fixtures/rows_menu_config_'.$tab.'.json',$base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json');
}
file_put_contents($data.'/attached.flag','1');
$services = new CbmlServices($base,$data,$root);
check($services->sync(),'legacy installed service is registered');
check(is_file($base.'/tmp/plugins/shell_ext/update_epfs_if_needed_flag'),'menu change signals native EPF consumer');
$registered = read_doc($origPath);
check($registered['movie_services_config']['services'][0]===$orig['movie_services_config']['services'][0], 'other service definition unchanged');
check($registered['movie_services_config']['service_common']===$orig['movie_services_config']['service_common'],'common config unchanged');
$own = $registered['movie_services_config']['services'][1];
check($own['id']===CbmlServices::ID && $own['plugin_name']===CbmlMenu::PLUGIN,'registered id points to installed plugin');
check(in_array(CbmlServices::ID,field($defPath,'services'),true),'service appears in native default ids');
check(in_array(CbmlServices::ID,field($effPath,'services'),true),'service appears in native enabled ids');
$before = file_get_contents($origPath); check(!$services->sync() && file_get_contents($origPath)===$before,'guard is idle when nothing changed');
check(file_get_contents($base.'/flashdata/movie_services/icons/small/'.CbmlServices::ID.'.png')===file_get_contents($root.'/icons/service-icon-108.png'),'native settings uses exact service icon');

/* Execute the firmware's actual MovieServicesConfig and ListHelper editor.
   Only absolute device path providers are substituted for this isolated fixture. */
class StorageHelper {
    public static function get_movie_services_file() { global $origPath; return $origPath; }
    public static function get_movie_services_icons_dir() { global $base; return $base.'/flashdata/movie_services/icons'; }
}
class MainHelper { public static $srvcfg_def_path; public static $srvcfg_eff_path;
    public static $list_helper; public static $with_newgui=true; public static $movie_services_config; }
class CommonConfigHolder {
    public static function movie_services_lcfg_reload() { return (object)array('id'=>'movie_services'); }
}
class ServicesTestFw extends CbmlFw {
    protected function firmwareRoot() { return getenv('CBML_TEST_FIRMWARE_ROOT'); }
    protected function launchServiceGuard() { }
}
DuneSystem::$properties=array('install_dir_path'=>$root,'data_dir_path'=>$data);
putenv('FS_PREFIX='.$base);
$fw = new ServicesTestFw(); $fw->initPaths();
MainHelper::$srvcfg_def_path=$defPath; MainHelper::$srvcfg_eff_path=$effPath;
require getenv('CBML_TEST_FIRMWARE_ROOT').'/movies/movie_services_config.php';
require getenv('CBML_TEST_FIRMWARE_ROOT').'/lib/text_utils.php';
/* This copied test-only dependency supplies paths through the StorageHelper fixture above. */
file_put_contents(getenv('CBML_TEST_FIRMWARE_ROOT').'/movies/storage_helper.php', '<?php /* isolated path provider declared in test */ ?>');
set_include_path(getenv('CBML_TEST_FIRMWARE_ROOT').PATH_SEPARATOR.get_include_path());
require getenv('CBML_TEST_FIRMWARE_ROOT').'/movies/list_helper.php';
MainHelper::$movie_services_config=MovieServicesConfig::get_instance();
require_once getenv('CBML_TEST_FIRMWARE_ROOT').'/lib/rows_menu_config.php';
$nativeList = new ListHelper(); $nativeMenu = $nativeList->edit_sections(CbmlServices::ID);
/* Resolve the emitted callback through the real r25 registry and screen.
   Checking only a hand-written handler string missed this regression in 1.0.1. */
set_include_path(getenv('CBML_TEST_FIRMWARE_ROOT').PATH_SEPARATOR.get_include_path());
require_once 'lib/abstract_controls_screen.php';
require_once 'movies/setup_extensions_screen.php';
require_once 'movies/services_common.php';
/* GenreRowsScreen::collect_all_suppliers uses the LAST effective id for All.
   Exercise its actual ServicesCommon resolver, not merely a set of ids. */
$nativeIds=array('Netflix','AppleTV','Netflix-AppleTV');
$localId=CbmlServices::ID;
$enabledIds=CbmlServices::effectiveIds($nativeIds,true);
check($enabledIds===array('Netflix','AppleTV',$localId,'Netflix-AppleTV'),'local service precedes native aggregate');
check(CbmlServices::effectiveIds($enabledIds,true)===$enabledIds,'aggregate repair is idempotent');
check(CbmlServices::effectiveIds($enabledIds,false)===$nativeIds,'disable preserves exact native effective sequence');
check(CbmlServices::effectiveIds(array_merge($nativeIds,array($localId)),true)===$enabledIds,'repair 1.0.2 trailing local id');
check(CbmlServices::effectiveIds(array('Netflix','AppleTV',$localId,'Netflix-AppleTV-'.$localId),true)===array('Netflix','AppleTV',$localId,'Netflix-AppleTV-'.$localId),'keep worker aggregate verbatim so movie_tops keys still match');
$nativeServices=array('Netflix'=>(object)array('id'=>'Netflix'),
    'AppleTV'=>(object)array('id'=>'AppleTV'),$localId=>CbmlServices::definition());
$workerIds=array('Netflix','AppleTV',$localId,'Netflix-AppleTV-'.$localId);
$workerSuppliers=array();$afterSuppliers=array();$afterIds=CbmlServices::effectiveIds($workerIds,true);
ServicesCommon::append_sup_ids($workerSuppliers,end($workerIds),$nativeServices,$workerIds);
ServicesCommon::append_sup_ids($afterSuppliers,end($afterIds),$nativeServices,$afterIds);
check($workerSuppliers===$afterSuppliers,'All lookup retains exact native movie_tops supplier key after worker restart');
foreach(array(true,false) as $on) {
    $effective=CbmlServices::effectiveIds($enabledIds,$on);$suppliers=array();
    ServicesCommon::append_sup_ids($suppliers,end($effective),$nativeServices,$effective);
    check($suppliers===array('Netflix','AppleTV'),'All retains native suppliers when local service toggles');
}
check(CbmlServices::effectiveIds(array('Netflix','Netflix'),true)===array('Netflix',$localId,'Netflix'),'single-service duplicate aggregate remains last');
check(CbmlServices::effectiveIds(array($localId,$localId),true)===array($localId,$localId),'local-only native duplicate aggregate remains unchanged');
check(CbmlServices::effectiveIds(array('Netflix','AppleTV','Netflix-AppleTV-'.$localId),false)===array('Netflix','AppleTV','Netflix-AppleTV-'.$localId),'native worker owns the compound aggregate during disable/uninstall');
$nativeSettings = new SetupExtensionsScreen();
MainHelper::$list_helper = $nativeList;
check($nativeSettings->get_handler_id()==='controls_setup_extensions','native controls handler uses its real prefix');
$nativeItems = $nativeMenu['data']['all_items']; $found=false;
foreach ($nativeItems as $item) if($item['id']===CbmlServices::ID) $found=$item['caption']==='Медиатека cbilling';
check($found,'real native online-services editor lists Mediateka');

/* Native list-save removes the old row and rewrites enabled ids: reconcile both
   the visible JSON and the worker's pending .update before shell consumption. */
file_put_contents($services->configPath('movie_services'),"-other_disabled\n+other_enabled\n---\nall\ncbml_library\nNetflix\nmy_collection\n");
CbmlStore::write($effPath,$eff,false);
foreach (array('movies','series') as $tab) {
    $path=$base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json';
    $doc=array('rows_menu_items'=>array(array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_all'),
        array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_cbml_library'),
        array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_Netflix')));
    CbmlStore::write($path,$doc,false); CbmlStore::write($path.'.update',$doc,false);
}
$services->sync();
foreach (array('movies','series') as $tab) foreach(array('','.update') as $suffix) {
    $doc=read_doc($base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json'.$suffix);
    $items=$doc['rows_menu_items'];
    check(count($items)===3 && $items[1]['name']===CbmlMenu::PLUGIN && $items[1]['epf_id']==='cbml_'.$tab,'own EPF replaces native placeholder in user order');
    check($items[0]['epf_id']===$tab.'_all' && $items[2]['epf_id']===$tab.'_Netflix','native rebuild preserves other tiles');
}
$onoff=file_get_contents($services->configPath('movie_services'));
check(strpos($onoff,'-other_disabled')!==false && strpos($onoff,'+other_enabled')!==false,'other service choices preserved');
file_put_contents($services->configPath('movie_services'),"-cbml_library\n-other_disabled\n---\nNetflix\ncbml_library\n");
$services->sync();
check(!$services->enabled() && !in_array(CbmlServices::ID,field($effPath,'ordered_services'),true),'native checkbox off is respected');
check(count(field($base.'/flashdata/plugins_epfs/rows_menu_config_movies.json','rows_menu_items'))===2,'disabled service stays removed');
check(in_array(CbmlServices::ID,field($defPath,'services'),true),'disabled service remains available in settings');
$services->choose(true);$services->sync();
check($services->enabled() && strpos(file_get_contents($services->configPath('movie_services')),'-other_disabled')!==false,'explicit attach preserves other native choices');
CbmlStore::write($origPath,$orig,false);CbmlStore::write($defPath,$def,false);$services->sync();
check(count(field($origPath,'movie_services_config','services'))===2,'server cache refresh restores only our registration');

function input_action($fw,$input) {
    $r=json_decode($fw->call_plugin(json_encode(array('op_type_code'=>'handle_user_input','input_data'=>$input))),true);
    check(!$r['is_error'],'input succeeds');return isset($r['data'])?$r['data']:null;
}
$other=input_action($fw,array('control_id'=>'topmenu_popup','selected_topmenu_item_id'=>'plugin:shell_ext:series_Netflix'));
check($other===null,'foreign top-menu popup is untouched');
foreach(array('movies','series') as $tab) {
    $popup=input_action($fw,array('control_id'=>'topmenu_popup','selected_topmenu_item_id'=>'plugin:'.CbmlMenu::PLUGIN.':cbml_'.$tab));
    check($popup['handler_string_id']===ADD_MENU_ITEMS_ACTION_ID && count($popup['data']['menu_items'])===2,'native popup receives two settings items without duplicate Refresh');
    $items=$popup['data']['menu_items'];
    check($items[0]['action']['plugin_name']==='shell_ext' && $items[0]['action']['params']['handler_id']==='controls_setup_extensions'
        && $items[0]['action']['params']['control_id']==='configure_online_services','service settings calls native Dune screen');
    $nativeAction=$nativeSettings->custom_action('configure_online_services',array('sel_srv_id'=>CbmlServices::ID));
    check($items[0]['action']['params']===$nativeAction['params'],'menu callback matches native SetupExtensionsScreen action');
    $nativeInput=(object)$items[0]['action']['params'];$cookies=(object)array();
    $registry=UserInputHandlerRegistry::get_instance();
    check($registry->get_user_input_handler($nativeInput)===$nativeSettings,'menu callback resolves to registered native screen');
    $opened=$registry->handle_user_input($nativeInput,$cookies);
    check($opened['handler_string_id']===EDIT_LIST_CONFIG_ACTION_ID && $opened['data']['all_items']===$nativeItems,'menu callback actually opens native online-services editor');
    check($items[1]['action']['params']['tab']===$tab,'category editor uses selected tab');
}
$popup=input_action($fw,array('control_id'=>'service_popup','media_url'=>'cbml_movies'));
check($popup['handler_string_id']===SHOW_POPUP_MENU_ACTION_ID && count($popup['data']['menu_items'])===3,'rows popup includes Refresh');

$snapshot=array('schema'=>1,'scope'=>substr(sha1('fixture-public'),0,12),'items'=>array(),
    'tabs'=>array('movies'=>array('1'=>array('id'=>'1','name'=>'Сериал','items'=>array('1')),
        '2'=>array('id'=>'2','name'=>'Драма','items'=>array('2'))),
        'series'=>array('3'=>array('id'=>'3','name'=>'Взрослые','items'=>array('3')),
        '4'=>array('id'=>'4','name'=>'Драма','items'=>array('4')))));
foreach(range(1,4) as $id) $snapshot['items'][$id]=array('id'=>$id,'name'=>'Movie '.$id,'poster'=>'https://images.invalid/'.$id.'.jpg');
$movies=$services->groups($snapshot,'movies');$series=$services->groups($snapshot,'series');
check(!isset($movies[1]) && isset($movies[2]),'Serial category removed only from movies without rebuilding cache');
check($series[3]['name']==='Взрослые м.ф.' && $series[3]['id']==='3','adult cartoons renamed without changing ids');
check(CbmlServices::categoryName('movies','Взрослые')==='Взрослые','movies adult category unaffected');
file_put_contents($services->configPath('cbml_series_categories'),"-3\n---\n4\n3\n");
check(array_keys($services->groups($snapshot,'series'))===array(4),'native category exclusion is applied');
check(count($services->groups($snapshot,'series',false))===2,'hidden categories remain in configuration editor');
file_put_contents($services->configPath('cbml_series_categories'),"---\n4\n3\n");
check(array_keys($services->groups($snapshot,'series'))===array(4,3),'native category order is applied');
CbmlStore::write($data.'/access.json',array('key'=>'fixture-public'));
CbmlStore::write(CbmlCatalog::path($data,$snapshot['scope']),$snapshot);
$editor=input_action($fw,array('control_id'=>'edit_categories','tab'=>'series'));
check($editor['handler_string_id']===EDIT_LIST_CONFIG_ACTION_ID && $editor['data']['config_id']==='cbml_series_categories','actual native list editor used for own categories');
check($editor['data']['all_items'][0]['caption']==='Взрослые м.ф.','renamed category visible in editor');
check($editor['data']['post_action']['params']['control_id']==='apply_categories','category confirmation refreshes own EPFs');
$movieRows=$fw->rows('movies');$seriesRows=$fw->rows('series');
$movieTitles=array();foreach($movieRows['data']['pane']['rows'] as $row) if($row['type']==='row_regular') $movieTitles[]=$row['title'];
$seriesTitles=array();foreach($seriesRows['data']['pane']['rows'] as $row) if($row['type']==='row_regular') $seriesTitles[]=$row['title'];
check($movieTitles===array('Драма'),'rendered movie EPF omits Serial category from old snapshot');
check(in_array('Взрослые м.ф.',$seriesTitles,true),'rendered series EPF uses corrected caption');

/* A malformed/foreign cache must never be replaced with a manufactured list. */
$valid=file_get_contents($origPath);file_put_contents($origPath,'{}');$failed=false;
try{$services->sync();}catch(Exception $e){$failed=$e->getMessage()==='SERVICES_INVALID';}
check($failed && file_get_contents($origPath)==='{}','invalid native config is left untouched');file_put_contents($origPath,$valid);
$foreign=read_doc($origPath);$foreign['movie_services_config']['services'][1]['plugin_name']='someone_else';
CbmlStore::write($origPath,$foreign,false);$before=file_get_contents($origPath);$failed=false;
try{$services->sync();}catch(Exception $e){$failed=$e->getMessage()==='SERVICES_CONFLICT';}
check($failed && file_get_contents($origPath)===$before,'conflicting service id is not taken over');file_put_contents($origPath,$valid);

/* Verify the actual resident guard and uninstall coordination, not just sync(). */
/* The guard independently verifies the same firmware and paths as the UI. */
$profile=json_decode(file_get_contents($root.'/compatibility.json'),true);
foreach($profile['firmware'] as $name=>$hash){
    $target=$base.'/firmware_ext/plugins/shell_ext/'.$name;
    @mkdir(dirname($target),0770,true);
    copy(getenv('CBML_TEST_FIRMWARE_ROOT').'/'.$name,$target);
}
@mkdir($base.'/firmware_ext/php',0770,true);
file_put_contents($base.'/firmware_ext/php/php-cgi','readable fixture');
file_put_contents($data.'/service_guard.enabled','test-generation');
$pipes=array();$process=proc_open(escapeshellarg(getenv('CBML_TEST_PHP')).' -n -f '.escapeshellarg($root.'/bin/service_guard.php'),
    array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,array_merge($_ENV,array('FS_PREFIX'=>$base)),array('bypass_shell'=>true));
check(is_resource($process),'guard starts as a separate PHP process');fclose($pipes[0]);
$locked=false;
for($i=0;$i<30;++$i) {
    usleep(100000);$probe=fopen($data.'/service_guard.lock','c');
    if(!flock($probe,LOCK_EX|LOCK_NB)){$locked=true;fclose($probe);break;}
    flock($probe,LOCK_UN);fclose($probe);
}
if (!$locked) { $status=proc_get_status($process); if(!$status['running']) echo 'Guard launch diagnostic: '.stream_get_contents($pipes[2])."\n"; }
check($locked,'running guard holds its singleton lock');
$uninstall=input_action($fw,array('control_id'=>'uninstall'));
check(!is_file($data.'/service_guard.enabled'),'uninstall stops registration guard');
$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
check(proc_close($process)===0 && $stdout==='' && $stderr==='','guard terminates cleanly before unregister completes');

$services->sync(true);
check(read_doc($origPath)===$orig,'unregister restores original service definitions');
check(!in_array(CbmlServices::ID,field($defPath,'services'),true),'unregister removes only own native id');
check(!is_file($base.'/flashdata/movie_services/icons/small/'.CbmlServices::ID.'.png'),'unregister removes own cache icon');
check(strpos(file_get_contents($services->configPath('movie_services')),'-other_disabled')!==false,'unregister preserves unrelated preferences');
check(!CbmlServices::guardActive(null,'g'),'missing worker state permits recovery');
check(!CbmlServices::guardActive(array('generation'=>'old','pid'=>getmypid(),'heartbeat'=>time()),'new'),'old generation does not block replacement');
check(!CbmlServices::guardActive(array('generation'=>'g','pid'=>0,'heartbeat'=>time()),'g'),'invalid worker pid does not block recovery');
check(!CbmlServices::guardActive(array('generation'=>'g','pid'=>getmypid(),'heartbeat'=>time()-31),'g'),'stale heartbeat permits recovery');
echo 'PASS services '.$checks." checks\n";
