<?php
/* Host-only fault tests. Every path is inside a fresh test fixture. No ADB or network. */
error_reporting(E_ALL|E_STRICT);
set_error_handler(function($n,$s){if(error_reporting()&$n)throw new Exception($s);return false;});
class DunePluginFw {public static $instance;}
class DuneSystem {public static $properties;}
if(!function_exists('curl_init')){function curl_init(){return null;}}
if(isset($argv[1])&&$argv[1]==='supplier'){require $argv[2].'/bin/update_supplier.php';exit;}
require dirname(__FILE__).'/../plugin/main.php';
$n=0;function ok($r){return $r['ok'];}
function ck($v,$name){global $n,$r;if(!$v)throw new Exception('FAIL '.$name.' '.json_encode($r));++$n;}
function put($p,$s){if(!is_dir(dirname($p)))mkdir(dirname($p),0770,true);file_put_contents($p,$s);}
function tree($p){$out=array();if(!is_dir($p))return $out;foreach(scandir($p) as $f)if($f!=='.'&&$f!=='..'){$x=$p.'/'.$f;if(is_link($x))$out[$f]='link:'.readlink($x);elseif(is_dir($x))$out[$f]=tree($x);else $out[$f]=hash_file('sha256',$x);}return $out;}
function copydir($a,$b){if(!is_dir($b))mkdir($b,0770,true);foreach(scandir($a) as $n)if($n!=='.'&&$n!=='..'){if(is_dir($a.'/'.$n))copydir($a.'/'.$n,$b.'/'.$n);else copy($a.'/'.$n,$b.'/'.$n);}}
function fixture(){static $id=0;$base=str_replace('\\','/',dirname(__FILE__)).'/safety-'.getmypid().'-'.(++$id);$root=$base.'/flashdata/plugins/'.CbmlSafety::ID;$data=$base.'/flashdata/plugins_data/'.CbmlSafety::ID;copydir(dirname(__FILE__).'/../plugin',$root);
    $profile=json_decode(file_get_contents($root.'/compatibility.json'),true);$fw=$base.'/firmware_ext/plugins/shell_ext';
    foreach($profile['firmware'] as $name=>$hash)put($fw.'/'.$name,file_get_contents(getenv('CBML_TEST_FIRMWARE_ROOT').'/'.$name));
    put($base.'/firmware_ext/php/php-cgi','fixture executable presence only');
    foreach(array('movies','series') as $tab)put($base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json',json_encode(array('rows_menu_items'=>array(array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_all'),array('type'=>'plugin','name'=>'foreign','epf_id'=>'keep')))));
    put($base.'/flashdata/movie_services/config.json','{"movie_services_config":{"services":[{"id":"netflix","caption":"KEEP"}]}}');
    put($base.'/config/services_default_config.json','{"services":["netflix"]}');put($base.'/config/services_effective_config.json','{"services":["netflix","native_all"],"ordered_services":["netflix"]}');
    put($base.'/flashdata/plugins/android_apps/model.php','OLD FOREIGN ANDROID OVERRIDE MUST SURVIVE');
    put($base.'/flashdata/plugins/android_apps/.online_service_tiles.json','ICON PLUGIN OWNER');
    return array($root,$base,$data,$fw);
}
function safety($f){return new CbmlSafety($f[0],$f[1],$f[2]);}
function installed($f){list($root,$base,$data)=$f;
    foreach(array('movies','series') as $tab){$path=$base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json';$d=json_decode(file_get_contents($path),true);$d['rows_menu_items'][0]['name']=CbmlSafety::ID;$d['rows_menu_items'][0]['cbml_native_all_owner']='shell_ext';$d['rows_menu_items'][]=array('type'=>'plugin','name'=>CbmlSafety::ID,'epf_id'=>'cbml_'.$tab);put($path,json_encode($d));put($path.'.update',json_encode($d));put($base.'/flashdata/plugins_epfs/'.CbmlSafety::ID.'/cbml_'.$tab.'.json','{}');put($base.'/flashdata/plugins_epfs/'.CbmlSafety::ID.'/'.$tab.'_all.json','{}');}
    put($base.'/flashdata/movie_services/config.json','{"movie_services_config":{"services":[{"id":"netflix","caption":"KEEP"},{"id":"cbml_library","plugin_name":"cbilling_media_library_test"}]}}');
    put($base.'/config/services_default_config.json','{"services":["netflix","cbml_library"]}');put($base.'/config/services_effective_config.json','{"services":["cbml_library","netflix","native_all"],"ordered_services":["netflix","cbml_library"]}');
    put($base.'/config/lcfg_movie_services.txt',"+netflix\n+cbml_library\n---\nnetflix\ncbml_library\n");
    put($base.'/flashdata/movie_services/icons/small/cbml_library.png','owned icon');put($data.'/attached.flag','1');put($data.'/services-registered.json','{"schema":1}');put($data.'/service_guard.enabled','generation');put($data.'/access.json','{"key":"fixture-public"}');put($data.'/cache/keep.json','{"keep":true}');
    put($base.'/tmp/movie_suppliers/cbml_library','{"plugin":"cbilling_media_library_test"}');
    $fallback=array('handler_string_id'=>'native_enter','plugin_name'=>'shell_ext','params'=>array('keep'=>'foreign'));
    $show=array('handler_string_id'=>'native_show_all','plugin_name'=>'shell_ext');
    $hook=array('data'=>array('pane'=>array('rows'=>array(array('header_id'=>'all_continue',
        'cbml_original_show_all'=>$show,'show_all_action'=>array('plugin_name'=>CbmlSafety::ID)))),
        'actions'=>array('key_enter'=>array('plugin_name'=>CbmlSafety::ID,'params'=>array('cbml_fallback'=>json_encode($fallback))))));
    foreach(array('movies','series') as $tab)put($base.'/flashdata/plugins_epfs/shell_ext/'.$tab.'_all.json',json_encode($hook));
}
function clean($f){list($root,$base,$data)=$f;foreach(array('movies','series') as $tab){foreach(array('','.update') as $suffix){$d=json_decode(file_get_contents($base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json'.$suffix),true);foreach($d['rows_menu_items'] as $i)ck($i['name']!==CbmlSafety::ID,'removed owned menu item');ck($d['rows_menu_items'][0]['name']==='shell_ext','restored All owner');}ck(!is_file($base.'/flashdata/plugins_epfs/'.CbmlSafety::ID.'/'.$tab.'_all.json'),'removed owned All mirror');}
    $d=json_decode(file_get_contents($base.'/flashdata/movie_services/config.json'),true);ck(count($d['movie_services_config']['services'])===1&&$d['movie_services_config']['services'][0]['caption']==='KEEP','foreign service preserved');
    ck(file_get_contents($base.'/flashdata/plugins/android_apps/model.php')==='OLD FOREIGN ANDROID OVERRIDE MUST SURVIVE','android_apps never touched');ck(file_get_contents($base.'/flashdata/plugins/android_apps/.online_service_tiles.json')==='ICON PLUGIN OWNER','icon plugin ownership untouched');
    ck(!is_file($base.'/tmp/movie_suppliers/cbml_library'),'supplier removed');ck(is_file($data.'/safety.disabled'),'disabled state persists');ck(!is_file($data.'/service_guard.enabled'),'guard deactivated');
    foreach(array('movies','series') as $tab){$d=json_decode(file_get_contents($base.'/flashdata/plugins_epfs/shell_ext/'.$tab.'_all.json'),true);
        ck($d['data']['actions']['key_enter']['handler_string_id']==='native_enter'&&$d['data']['actions']['key_enter']['params']['keep']==='foreign','native Enter restored without losing parameters');
        ck($d['data']['pane']['rows'][0]['show_all_action']['handler_string_id']==='native_show_all'&&!isset($d['data']['pane']['rows'][0]['cbml_original_show_all']),'Continue All action restored');}
}
class StubCore {public function call_plugin($json){return json_encode(array('op_id'=>'t','is_error'=>false,'has_data'=>false));}}
class WrapperFixture extends CbmlSafeFw {public $calls=0;protected function core(){++$this->calls;return new StubCore();}}
function callw($w,$f,$op,$id=''){DuneSystem::$properties=array('install_dir_path'=>$f[0],'data_dir_path'=>$f[2]);putenv('FS_PREFIX='.$f[1]);return json_decode($w->call_plugin(json_encode(array('op_id'=>'t','op_type_code'=>$op,'input_data'=>array('media_url'=>'home','control_id'=>$id),'plugin_cookies'=>(object)array()))),true);}
class OnceFail extends CbmlSafety {public $at=1;private $writes=0;private $failed=false;protected function replace($p,$old,$new){parent::replace($p,$old,$new);if(strpos($p,$this->data.'/')!==0&&++$this->writes===$this->at&&!$this->failed){$this->failed=true;throw new Exception('INJECTED_WRITE');}}}
class CrashFail extends CbmlSafety {protected function replace($p,$old,$new){parent::replace($p,$old,$new);if(strpos($p,$this->data.'/')!==0)exit(73);}}
class ConflictFail extends CbmlSafety {private $done=false;protected function replace($p,$old,$new){parent::replace($p,$old,$new);if(!$this->done&&strpos($p,$this->data.'/')!==0){$this->done=true;file_put_contents($p,'concurrent foreign edit');throw new Exception('INJECTED_CONFLICT');}}}
class DeniedFail extends CbmlSafety {protected function replace($p,$old,$new){throw new Exception('WRITE_FAILED');}}
class LinkFixture extends CbmlSafety {public $fakeLink;protected function isLink($p){return $p===$this->fakeLink||parent::isLink($p);}}
if(isset($argv[1])&&$argv[1]==='crash'){$s=new CrashFail($argv[2],$argv[3],$argv[4]);$s->recover();exit(74);}
if(isset($argv[1])&&$argv[1]==='hold'){$h=fopen($argv[2],'c');flock($h,LOCK_EX);file_put_contents($argv[2].'.ready','1');usleep(300000);flock($h,LOCK_UN);fclose($h);exit;}

$f=fixture();$s=safety($f);$before=tree($f[1]);$r=$s->check();ck($r['ok'],'known profile accepted: ');ck(tree($f[1])===$before,'successful preflight is entirely read only');ck(!is_dir($f[2]),'preflight creates no private directory');
$w=new WrapperFixture();$r=callw($w,$f,'handle_user_input','boot');ck(!$r['is_error']&&$w->calls===1,'compatible operation reaches core');
foreach(array('worker','firmware','runtime','profile','menu','pending','state','owner') as $case){
    $f=fixture();if($case==='worker')unlink($f[1].'/firmware_ext/php/php-cgi');
    if($case==='firmware')put($f[3].'/movies/movie_helper.php','<?php /* unknown new firmware */');
    if($case==='runtime')put($f[0].'/runtime.php','<?php invalid broken syntax');
    if($case==='profile')put($f[0].'/compatibility.json','broken');
    if($case==='menu')put($f[1].'/flashdata/plugins_epfs/rows_menu_config_movies.json','broken');
    if($case==='pending')put($f[1].'/flashdata/plugins_epfs/rows_menu_config_movies.json.update','broken');
    if($case==='state')put($f[2].'/access.json','broken');
    if($case==='owner')put($f[1].'/flashdata/movie_services/config.json','{"movie_services_config":{"services":[{"id":"cbml_library","plugin_name":"foreign"}]}}');
    $before=tree($f[1]);$s=safety($f);ck(!ok($s->check()),'reject '.$case);ck(tree($f[1])===$before,'no writes on incompatible '.$case);
    $w=new WrapperFixture();foreach(array('boot','prepare') as $event){$r=callw($w,$f,'handle_user_input',$event);ck(!$r['is_error']&&!$r['has_data']&&$w->calls===0,'silent blocked '.$event.' '.$case);}
    $r=callw($w,$f,'get_folder_view');ck(!$r['is_error']&&$r['data']['view_kind']==='view_controls'&&$w->calls===0,'emergency page remains available '.$case);ck(tree($f[1])===$before,'all rejected callbacks read only '.$case);
}
$f=fixture();installed($f);$s=safety($f);$r=$s->recover();ck($r['ok'],'standalone cleanup succeeds');clean($f);ck(file_get_contents($f[2].'/access.json')==='{"key":"fixture-public"}'&&is_file($f[2].'/cache/keep.json'),'manual disable preserves key and cache');$before=tree($f[1]);ck(ok($s->recover()),'repeat cleanup succeeds');ck(tree($f[1])===$before,'cleanup is idempotent');ck(ok($s->enable())&&!$s->disabled(),'explicit enable requires compatibility');
foreach(array('missing_runtime','missing_firmware','bad_private_state') as $case){$f=fixture();installed($f);if($case==='missing_runtime')unlink($f[0].'/runtime.php');if($case==='missing_firmware')unlink($f[3].'/lib/rows_factory.php');if($case==='bad_private_state')put($f[2].'/access.json','broken');$w=new WrapperFixture();$r=callw($w,$f,'handle_user_input','safety_disable');ck($r['safety_cleanup']['ok']&&$w->calls===0,'independent cleanup '.$case);clean($f);}
for($i=1;$i<=4;$i++){$f=fixture();installed($f);$before=array(file_get_contents($f[1].'/flashdata/plugins_epfs/rows_menu_config_movies.json'),file_get_contents($f[1].'/flashdata/plugins_epfs/rows_menu_config_series.json'));$s=new OnceFail($f[0],$f[1],$f[2]);$s->at=$i;$r=$s->recover();ck(!$r['ok'],'injected failure reported '.$i);ck(file_get_contents($f[1].'/flashdata/plugins_epfs/rows_menu_config_movies.json')===$before[0]&&file_get_contents($f[1].'/flashdata/plugins_epfs/rows_menu_config_series.json')===$before[1],'transaction rollback '.$i);$r=safety($f)->recover();ck($r['ok'],'retry after rollback '.$i);clean($f);}
$f=fixture();installed($f);$cmd=escapeshellarg(getenv('CBML_TEST_PHP')).' '.escapeshellarg(__FILE__).' crash '.escapeshellarg($f[0]).' '.escapeshellarg($f[1]).' '.escapeshellarg($f[2]);$output=array();$exit=0;exec($cmd,$output,$exit);ck($exit===73&&is_file($f[2].'/safety-recovery.json'),'simulated abrupt process death leaves journal');ck(ok(safety($f)->recover()),'next cleanup repairs interrupted transaction');clean($f);
$f=fixture();installed($f);$h=fopen($f[2].'/service_guard.lock','c');flock($h,LOCK_EX);$r=safety($f)->recover();ck(!$r['ok']&&$r['code']==='WORKER_BUSY','busy worker refuses shared changes without hanging');flock($h,LOCK_UN);fclose($h);ck(ok(safety($f)->recover()),'retry after worker exits');clean($f);
$f=fixture();installed($f);$before=file_get_contents($f[1].'/flashdata/plugins/android_apps/model.php');put($f[2].'/safety-recovery.json',json_encode(array('owner'=>CbmlSafety::ID,'records'=>array(array('path'=>$f[1].'/flashdata/plugins/android_apps/model.php','before'=>base64_encode('attack'),'after'=>base64_encode($before))))));$r=safety($f)->recover();ck(!$r['ok'],'foreign journal target rejected');ck(file_get_contents($f[1].'/flashdata/plugins/android_apps/model.php')===$before,'malformed journal cannot erase Android override');
$f=fixture();installed($f);put($f[1].'/flashdata/plugins_epfs/rows_menu_config_movies.json','broken shared configuration');$before=tree($f[1].'/flashdata/plugins/android_apps');$r=safety($f)->recover();ck(!$r['ok']&&$r['code']==='CONFIG_INVALID','cannot claim success on invalid shared JSON');ck(tree($f[1].'/flashdata/plugins/android_apps')===$before,'invalid shared configuration does not touch android_apps');
$f=fixture();installed($f);unlink($f[3].'/movies/movie_helper.php');put($f[2].'/access.json','broken');$w=new WrapperFixture();$r=callw($w,$f,'handle_user_input','uninstall');ck(!$r['is_error']&&!$r['has_data']&&$w->calls===0,'uninstall does not enter broken core or block system removal');ck($r['safety_cleanup']['ok']&&!is_dir($f[2]),'uninstall clears private key and cache');ck(is_file($f[1].'/flashdata/plugins/android_apps/model.php'),'uninstall keeps unrelated Android override');
/* A third party edit must survive a rollback and remain visibly unresolved. */
$f=fixture();installed($f);$s=new ConflictFail($f[0],$f[1],$f[2]);$r=$s->recover();
ck(!$r['ok']&&$r['code']==='RECOVERY_CONFLICT','concurrent edit stops rollback');
ck(file_get_contents($f[1].'/flashdata/plugins_epfs/rows_menu_config_movies.json')==='concurrent foreign edit','rollback never overwrites third party bytes');
ck(is_file($f[2].'/safety-recovery.json'),'conflicted journal retained');
ck(!ok(safety($f)->check()),'pending recovery blocks working module');
$f=fixture();installed($f);$before=tree($f[1]);$s=new DeniedFail($f[0],$f[1],$f[2]);$r=$s->recover();
ck(!$r['ok']&&$r['code']==='WRITE_FAILED','read-only disk reports failure');ck(tree($f[1])===$before,'denied write changes no files');
$f=fixture();installed($f);put($f[2].'/safety-recovery.json','truncated');$r=safety($f)->recover();
ck(!$r['ok'],'truncated recovery journal reports failure');
ck(is_file($f[1].'/flashdata/plugins_epfs/'.CbmlSafety::ID.'/cbml_movies.json'),'bad journal never starts a fresh cleanup');
$f=fixture();installed($f);$target=$f[1].'/flashdata/plugins/../android_apps/model.php';
put($f[2].'/safety-recovery.json',json_encode(array('owner'=>CbmlSafety::ID,'records'=>array(array('path'=>$target,'before'=>base64_encode('attack'),'after'=>base64_encode('OLD FOREIGN ANDROID OVERRIDE MUST SURVIVE'))))));
$r=safety($f)->recover();ck(!$r['ok'],'traversal path in journal rejected');
ck(file_get_contents($f[1].'/flashdata/plugins/android_apps/model.php')==='OLD FOREIGN ANDROID OVERRIDE MUST SURVIVE','traversal cannot alter foreign override');
$f=fixture();installed($f);$h=fopen($f[2].'/safety.lock','c');flock($h,LOCK_EX);$r=safety($f)->recover();
ck(!$r['ok']&&$r['code']==='RECOVERY_BUSY','parallel cleanup is refused without hanging');flock($h,LOCK_UN);fclose($h);
/* Alternative native storage layout, with both old and current caches present. */
$f=fixture();installed($f);put($f[1].'/persistfs/movie_services/config.json',file_get_contents($f[1].'/flashdata/movie_services/config.json'));
put($f[1].'/persistfs/movie_services/icons/small/cbml_library.png','owned icon');$s=safety($f);
ck(ok($s->check()),'persistfs service cache layout accepted');ck(ok($s->recover()),'cleanup handles persistfs and flashdata caches');
$d=json_decode(file_get_contents($f[1].'/persistfs/movie_services/config.json'),true);
ck(count($d['movie_services_config']['services'])===1&&$d['movie_services_config']['services'][0]['caption']==='KEEP','persistfs foreign service preserved');
ck(!is_file($f[1].'/persistfs/movie_services/icons/small/cbml_library.png'),'persistfs owned icon removed');
/* A real link check is reported separately on hosts that permit creating links. */
$f=fixture();installed($f);$outside=$f[1].'/outside';put($outside.'/sentinel','keep');
$link=$f[2].'/cache-link';$made=function_exists('symlink')?@symlink($outside,$link):false;
if($made){$before=tree($f[1]);$r=safety($f)->check();ck(!$r['ok']&&$r['code']==='SYMLINK_PATH','symlink in private state rejected before core');ck(tree($f[1])===$before,'symlink refusal does not write');unlink($link);}
else echo "SKIP real symlink: Windows host does not grant link creation\n";
/* Firmware invokes supplier updates without first opening the settings page. */
$f=fixture();putenv('FS_PREFIX='.$f[1]);
$cmd=escapeshellarg(getenv('CBML_TEST_PHP')).' '.escapeshellarg(__FILE__).' supplier '.escapeshellarg($f[0]);
$output=array();$exit=0;exec($cmd,$output,$exit);
ck($exit===0&&is_file($f[2].'/movie_suppliers/cbml_library'),'supplier entry works after compatible check exit='.$exit.' output='.implode(' ',$output));
$d=json_decode(file_get_contents($f[2].'/movie_suppliers/cbml_library'),true);
ck($d['plugin']===CbmlSafety::ID&&$d['play_action']['params']['control_id']==='play_native','supplier playback callback preserved');
foreach(array('firmware','disabled','pending') as $case){
    $f=fixture();if($case==='firmware')put($f[3].'/lib/rows_factory.php','unknown firmware');
    if($case==='disabled')put($f[2].'/safety.disabled','1');
    if($case==='pending')put($f[2].'/safety-recovery.json','truncated');
    putenv('FS_PREFIX='.$f[1]);$before=tree($f[1]);
    foreach(array('service_guard.php','catalog_worker.php','update_supplier.php') as $name){
        $cmd=escapeshellarg(getenv('CBML_TEST_PHP')).' '.escapeshellarg($f[0].'/bin/'.$name);
        $output=array();$exit=0;exec($cmd,$output,$exit);
        ck($exit===0&&tree($f[1])===$before,'direct background entry is read only when blocked '.$case.' '.$name);
    }
}
$f=fixture();installed($f);$s=new LinkFixture($f[0],$f[1],$f[2]);$s->fakeLink=$f[2].'/cache/keep.json';$before=tree($f[1]);$r=$s->check();
ck(!$r['ok']&&$r['code']==='SYMLINK_PATH','link detection adapter refuses a linked cache file');ck(tree($f[1])===$before,'simulated link refusal is read only');
/* A real child holds a worker lock: cleanup waits only when explicitly asked. */
$f=fixture();installed($f);$lock=$f[2].'/service_guard.lock';$pipes=array();
$cmd=escapeshellarg(getenv('CBML_TEST_PHP')).' '.escapeshellarg(__FILE__).' hold '.escapeshellarg($lock);
$process=proc_open($cmd,array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,null,array('bypass_shell'=>true));
ck(is_resource($process),'worker-lock child starts');fclose($pipes[0]);
for($i=0;$i<200&&!is_file($lock.'.ready');++$i){usleep(20000);clearstatcache();}
if(!is_file($lock.'.ready'))echo 'Lock child diagnostic: '.stream_get_contents($pipes[1]).' '.stream_get_contents($pipes[2])."\n";
ck(is_file($lock.'.ready'),'worker lock is confirmed held');$r=safety($f)->recover(1500);
ck($r['ok'],'bounded wait permits cleanup after worker releases lock');
fclose($pipes[1]);fclose($pipes[2]);proc_close($process);clean($f);
$f=fixture();installed($f);$h=fopen($f[2].'/service_guard.lock','c');flock($h,LOCK_EX);$start=microtime(true);$r=safety($f)->recover(150);
ck(!$r['ok']&&$r['code']==='WORKER_BUSY'&&microtime(true)-$start<2,'bounded wait cannot hang uninstall indefinitely');flock($h,LOCK_UN);fclose($h);
require_once dirname(__FILE__).'/../plugin/lib/menu.php';require_once dirname(__FILE__).'/../plugin/lib/api.php';
$f=fixture();installed($f);put($f[2].'/safety.disabled','1');$before=tree($f[1]);putenv('FS_PREFIX=');$blocked=false;
try{CbmlStore::write($f[2].'/cache/new.json',array('test'=>true));}catch(Exception $e){$blocked=$e->getMessage()==='SAFETY_DISABLED';}
ck($blocked,'private writes honour disable even without FS_PREFIX');ck(tree($f[1])===$before,'disabled private write leaves tree unchanged');
echo 'PASS '.$n." safety checks\n";
