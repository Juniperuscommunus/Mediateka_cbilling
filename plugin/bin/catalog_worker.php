<?php
require_once dirname(dirname(__FILE__)).'/safety.php';
if (!CbmlSafety::background(dirname(dirname(__FILE__)))) exit;
ini_set('display_errors','0'); ini_set('log_errors','0'); error_reporting(0); set_time_limit(0);
putenv('CBML_CATALOG_WORKER=1');
function cbml_get($a,$k,$d=null) { return is_array($a) && isset($a[$k]) ? $a[$k] : $d; }
$root = dirname(dirname(__FILE__));
require_once $root . '/lib/menu.php'; require_once $root . '/lib/api.php'; require_once $root . '/lib/catalog.php';
$base = rtrim((string)getenv('FS_PREFIX'), '/');
if ($base === '' && preg_match('~^(.*)/flashdata/plugins/~',$root,$m)) $base = $m[1];
$data = $base . '/flashdata/plugins_data/' . CbmlMenu::PLUGIN;
$lock = null; $scope = null; $attempt = time();
try {
    CbmlMenu::assertMutable($data);
    $conf = CbmlStore::read($data . '/access.json'); $api = new CbmlApi($data,cbml_get($conf,'key','')); $scope = $api->scope();
    $lock = @fopen($data . '/catalog-worker-' . $scope . '.lock','c');
    if (!$lock || !flock($lock,LOCK_EX | LOCK_NB)) exit;
    $state = CbmlStore::read(CbmlCatalog::statePath($data,$scope)); $attempt = cbml_get($state,'attempt',time());
    $snapshot = CbmlCatalog::buildLists($api, function($pages,$preview) use ($data,$scope,$attempt) {
        if (!is_file(CbmlCatalog::path($data,$scope)))
            CbmlStore::write($data . '/catalog-' . $scope . '-preview.json',$preview);
        CbmlStore::write(CbmlCatalog::statePath($data,$scope),array('attempt'=>$attempt,'status'=>'running','pages'=>$pages));
    }, microtime(true) + 3600);
    CbmlStore::write(CbmlCatalog::path($data,$scope),$snapshot);
    CbmlStore::write(CbmlCatalog::statePath($data,$scope),array('attempt'=>$attempt,'status'=>'done'));
} catch (Exception $e) {
    if ($scope && !is_file($data.'/safety.disabled')) {
        $code = preg_match('/^[A-Z_]+$/D',$e->getMessage()) ? $e->getMessage() : 'CATALOG_FAILED';
        CbmlStore::write(CbmlCatalog::statePath($data,$scope),array('attempt'=>$attempt,'status'=>'error','code'=>$code));
    }
}
if ($lock) { flock($lock,LOCK_UN); fclose($lock); }
