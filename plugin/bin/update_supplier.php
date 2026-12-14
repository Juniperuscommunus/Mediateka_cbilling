<?php
/* Firmware can invoke this entry directly, before the settings page is opened. */
ini_set('display_errors','0');ini_set('log_errors','0');error_reporting(0);
$root=dirname(dirname(__FILE__));
require_once $root.'/safety.php';
if(!CbmlSafety::background($root))exit;
$base=rtrim((string)getenv('FS_PREFIX'),'/');
$data=$base.'/flashdata/plugins_data/'.CbmlSafety::ID;
if(!is_dir($data)&&!@mkdir($data,0770,true))exit;
$lock=@fopen($data.'/safety.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
clearstatcache();
if(!is_file($data.'/safety.disabled')){
    require_once $root.'/lib/menu.php';require_once $root.'/lib/api.php';
    $doc=array('caption'=>'cbilling Media Library','plugin'=>CbmlSafety::ID,
        'bin'=>$root.'/bin/supplier.sh','supported_video_types'=>'video',
        'server_managed'=>false,'playback_type'=>'stream_special',
        'play_action'=>array('handler_string_id'=>'plugin_handle_user_input',
            'data'=>array('operation_timeout'=>30000),
            'params'=>array('handler_id'=>'cbml','control_id'=>'play_native'),
            'plugin_name'=>CbmlSafety::ID));
    try{CbmlStore::write($data.'/movie_suppliers/'.CbmlSafety::SERVICE,$doc);}
    catch(Exception $e){/* A failed write must not interrupt the firmware's worker. */}
}
flock($lock,LOCK_UN);fclose($lock);
