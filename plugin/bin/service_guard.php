<?php
require_once dirname(dirname(__FILE__)).'/safety.php';
if (!CbmlSafety::background(dirname(dirname(__FILE__)),false)) exit;
/* Reconcile our native services DATA after the shell replaces its caches. No network. */
ini_set('display_errors','0'); error_reporting(0);
$root = dirname(dirname(__FILE__));
require_once $root.'/lib/menu.php'; require_once $root.'/lib/api.php';
require_once $root.'/lib/catalog.php'; require_once $root.'/lib/services.php';
require_once $root.'/lib/continue.php';
function cbml_get($a,$k,$d=null) { return is_array($a)&&isset($a[$k])?$a[$k]:$d; }
$base = rtrim((string)getenv('FS_PREFIX'),'/');
$data = $base.'/flashdata/plugins_data/'.CbmlMenu::PLUGIN;
$enabled = $data.'/service_guard.enabled';
if (!is_dir($data)) exit;
$lock = @fopen($data.'/service_guard.lock','c'); if (!$lock) exit;
$generation = @file_get_contents($enabled); if (!$generation) exit;
$statePath=$data.'/service_guard.state.json';
for ($n=0;!flock($lock,LOCK_EX|LOCK_NB);++$n) {
    if($n>=150 || @file_get_contents($enabled)!==$generation
        || CbmlServices::guardActive(CbmlStore::read($statePath),$generation))exit;
    usleep(200000);clearstatcache();
}
if(@file_get_contents($enabled)!==$generation)exit;
$services = new CbmlServices($base,$data,$root);
while (is_file($root.'/dune_plugin.xml') && !is_file($data.'/safety.disabled') && @file_get_contents($enabled) === $generation) {
    try {
        CbmlStore::write($statePath,array('generation'=>$generation,'pid'=>getmypid(),'heartbeat'=>time()));
        $services->sync();
    } catch (Exception $e) { /* Another shell write or disable request: retry/exit. */ }
    sleep(2); clearstatcache();
}
flock($lock,LOCK_UN); fclose($lock);
