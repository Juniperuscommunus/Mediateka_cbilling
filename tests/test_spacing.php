<?php
error_reporting(E_ALL|E_STRICT);
set_error_handler(function($n,$s){if(error_reporting()&$n)throw new Exception($s);return false;});
class DunePluginFw {public static $instance;}
class DuneSystem {public static $properties;}
function hd_print($s){}
require getenv('CBML_TEST_DUNE_API');require getenv('CBML_TEST_HDUTILS');
require dirname(__FILE__).'/../plugin/runtime.php';
$checks=0;function ck($v,$s){global $checks;if(!$v)throw new Exception('FAIL '.$s);++$checks;}
function putj($path,$doc){if(!is_dir(dirname($path)))mkdir(dirname($path),0770,true);file_put_contents($path,json_encode($doc));}
function doc($path){return json_decode(file_get_contents($path),true);}
$base=str_replace('\\','/',realpath(dirname(__FILE__).'/../test-work')).'/spacing';
$data=$base.'/flashdata/plugins_data/'.CbmlMenu::PLUGIN;mkdir($data,0770,true);
$paths=array();
foreach(array('movies','series') as $tab){
 $paths[$tab]=$base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json';
 putj($paths[$tab],array('untouched'=>'metadata','rows_menu_items'=>array(array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_all'),array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_Netflix','left'=>-16,'caption'=>'Netflix'))));
}
function margin($path,$tab){$d=doc($path);foreach($d['rows_menu_items'] as $x)if($x['epf_id']==='cbml_'.$tab)return $x['left'];return null;}
function consume($paths){foreach($paths as $p)if(is_file($p.'.update'))rename($p.'.update',$p);}
$spacing=new CbmlSpacing($base,$data);$menu=new CbmlMenu($base,$data);
ck(!$spacing->shared()&&$spacing->value()===0,'standalone starts with default');
foreach(array(0,2,4,6,8,10) as $n){
 $spacing->set($n);$menu->apply(true);
 foreach($paths as $tab=>$path)ck(margin($path,$tab)===-16+$n,'standalone interval in both tabs');
 ck($menu->apply(true)===0,'standalone guard becomes idle');
}
foreach(array(-2,1,12,'2',2.0) as $n){$rejected=false;try{$spacing->set($n);}catch(Exception $e){$rejected=$e->getMessage()==='SPACING_INVALID';}ck($rejected,'invalid spacing rejected');}
/* Install the unmodified public 1.0.1 icon engine into this fixture only. */
$peerRoot=$base.'/flashdata/plugins/online_service_tiles';mkdir($peerRoot,0770,true);
foreach(scandir(getenv('CBML_TEST_ICONS_ROOT')) as $name){$f=getenv('CBML_TEST_ICONS_ROOT').'/'.$name;if(is_file($f))copy($f,$peerRoot.'/'.$name);}
require_once $peerRoot.'/engine.php';
$peerData=$base.'/flashdata/plugins_data/online_service_tiles';$engine=new ServiceTiles($base,$peerData);$engine->sync();
ck($spacing->shared()&&$spacing->value()===0,'existing icon preference takes precedence over standalone fallback');
$menu->apply(true);
foreach(array(2,10,4,0,8) as $n){
 $spacing->set($n);
 ck($engine->spacing()===$n&&$spacing->value()===$n,'Mediateka control updates the existing icon-engine preference');
 $menu->apply(true);consume($paths);
 for($i=0;$i<4;$i++){
  $before=array();foreach($paths as $tab=>$path)$before[$tab]=file_get_contents($path);
  $engine->sync();$changed=$menu->apply(true);consume($paths);
  ck($changed===0,'alternating guards do not rewrite each other');
  foreach($paths as $tab=>$path){
   ck(margin($path,$tab)===-16+$n,'shared interval is applied once');
   ck(file_get_contents($path)===$before[$tab],'stable menu bytes after repeated guard passes');
  }
 }
}
$engine->sync(null,null,null,6);$menu->apply(true);consume($paths);
ck($spacing->value()===6&&margin($paths['movies'],'movies')===-10,'change from icon plugin is reflected by Mediateka');
/* Preference saved before its margin transaction: old applied record wins
   until the real icon engine publishes the next one. */
$statePath=$peerData.'/state.json';$state=doc($statePath);$state['spacing']=2;putj($statePath,$state);
$menu->apply(true);ck(margin($paths['movies'],'movies')===-10,'in-flight preference does not become an invented baseline');
$engine->sync();$menu->apply(true);consume($paths);
ck(margin($paths['movies'],'movies')===-14,'next real margin transaction converges without double addition');
$state=doc($statePath);$state['spacing']=0;putj($statePath,$state);
$menu->apply(true);$engine->sync();consume($paths);
ck(margin($paths['movies'],'movies')===-16,'in-flight default rollback converges');
/* Native reorder/rebuild replaces all rows; preserve order and new services. */
$spacing->set(10);consume($paths);
foreach($paths as $tab=>$path)putj($path,array('untouched'=>'new-metadata','rows_menu_items'=>array(array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_all'),array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_cbml_library','left'=>-16),array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_Netflix','left'=>-16),array('type'=>'plugin','name'=>'shell_ext','epf_id'=>$tab.'_new','left'=>-16))));
$order=array('all','cbml_library','Netflix','new');
$menu->apply(true,$order);$engine->sync();$menu->apply(true,$order);consume($paths);
foreach($paths as $tab=>$path){$d=doc($path);ck($d['untouched']==='new-metadata'&&count($d['rows_menu_items'])===4&&$d['rows_menu_items'][1]['epf_id']==='cbml_'.$tab,'rebuild preserves metadata and user service order');ck(margin($path,$tab)===-6,'rebuild retains shared gap');}
/* Missing record: give the peer its clean baseline before applying. */
$records=doc($peerData.'/service_spacing.json');
foreach(array('movies','series') as $tab)unset($records['tabs'][$tab][hash('sha256',CbmlMenu::PLUGIN."\n".'cbml_'.$tab)]);
putj($peerData.'/service_spacing.json',$records);$menu->apply(true,$order);
ck(margin($paths['movies'],'movies')===-16,'missing ownership record supplies native baseline');
$engine->sync();$menu->apply(true,$order);consume($paths);ck(margin($paths['movies'],'movies')===-6,'new ownership record applies spacing only once');
class SpacingTestFw extends CbmlFw {
 protected function firmwareRoot(){return getenv('CBML_TEST_FIRMWARE_ROOT');}
 protected function launchServiceGuard(){}
}
DuneSystem::$properties=array('install_dir_path'=>str_replace('\\','/',realpath(dirname(__FILE__).'/../plugin')),'data_dir_path'=>$data);
putenv('FS_PREFIX='.$base);$fw=new SpacingTestFw();$fw->initPaths();$v=$fw->view('home');$def=null;
foreach($v['data']['defs'] as $d)if(isset($d['name'])&&$d['name']==='service_spacing')$def=$d;
ck($def!==null&&$def['title']==='Межплиточный интервал','native combobox appears in plugin settings');
ck(array_keys($def['specific_def']['value_caption_pairs'])===array(0,2,4,6,8,10)&&$def['specific_def']['value_caption_pairs'][0]==='По умолчанию','same values and default caption as icon plugin');
ck($def['specific_def']['initial_value']==='10'&&$def['specific_def']['apply_action']['params']['control_id']==='service_spacing','effective value and callback use native control contract');
$fw->input(array('control_id'=>'service_spacing','service_spacing'=>'4'));ck($spacing->value()===4,'native settings callback updates shared preference');
echo 'PASS '.$checks." shared-spacing checks\n";
