<?php
/* One effective preference; the icon plugin owns its applied margin records.
   Never add the same spacing twice or fight its background reconciler. */
class CbmlSpacing
{
    private $base; private $data;
    public function __construct($base,$data) { $this->base=rtrim($base,'/');$this->data=rtrim($data,'/'); }
    public static function valid($n) { return is_int($n)&&in_array($n,array(0,2,4,6,8,10),true); }
    private static function read($path) {
        $raw=@file_get_contents($path);
        return $raw!==false&&strlen($raw)<=1048576?json_decode($raw,true):null;
    }
    private function peer() {
        $root=$this->base.'/flashdata/plugins/online_service_tiles';
        if(!is_file($root.'/engine.php')||!is_file($root.'/dune_plugin.xml'))return null;
        $xml=@simplexml_load_file($root.'/dune_plugin.xml');
        if(!$xml||(string)$xml->name!=='online_service_tiles'||(int)$xml->version_index<1000)return null;
        $data=$this->base.'/flashdata/plugins_data/online_service_tiles';
        $state=self::read($data.'/state.json');
        if($state===null)$state=array('schema'=>5,'spacing'=>0);
        if(!isset($state['schema'],$state['spacing'])||$state['schema']!==5||!self::valid($state['spacing']))throw new Exception('SPACING_PEER_STATE');
        return array('root'=>$root,'data'=>$data,'spacing'=>$state['spacing'],'version'=>(int)$xml->version_index);
    }
    public function shared() { return $this->peer()!==null; }
    public function value() {
        $peer=$this->peer();if($peer!==null)return $peer['spacing'];
        $s=self::read($this->data.'/tile_spacing.json');
        return isset($s['schema'],$s['spacing'])&&$s['schema']===1&&self::valid($s['spacing'])?$s['spacing']:0;
    }
    public function set($n) {
        if(!self::valid($n))throw new Exception('SPACING_INVALID');
        $peer=$this->peer();
        if($peer!==null){
            if($peer['version']<1001)throw new Exception('SPACING_PEER_UPDATE');
            require_once $peer['root'].'/engine.php';
            if(!class_exists('ServiceTiles',false)||!method_exists('ServiceTiles','sync'))throw new Exception('SPACING_PEER_STATE');
            $method=new ReflectionMethod('ServiceTiles','sync');
            if($method->getNumberOfParameters()<4)throw new Exception('SPACING_PEER_STATE');
            $engine=new ServiceTiles($this->base,$peer['data']);
            $engine->sync(null,null,null,$n);
            /* sync() is the engine API, while its ordinary settings handler
               also starts the watcher. Do the same for an initially disabled
               peer, using its own script and singleton lock unchanged. */
            $php=$this->base.'/firmware_ext/php/php-cgi';
            if($engine->active()&&is_file($php)&&is_file($peer['root'].'/worker.php')){
                $env='FS_PREFIX='.escapeshellarg($this->base).' LD_LIBRARY_PATH='.escapeshellarg($this->base.'/firmware_ext/php:'.$this->base.'/firmware/lib:'.$this->base.'/firmware_ext/lib');
                exec($env.' '.escapeshellarg($php).' -q -f '.escapeshellarg($peer['root'].'/worker.php').' < /dev/null > /dev/null 2>&1 &');
            }
        }
        CbmlStore::write($this->data.'/tile_spacing.json',array('schema'=>1,'spacing'=>$n));
    }
    public function left($tab) {
        if(!in_array($tab,array('movies','series'),true))throw new Exception('TAB_INVALID');
        $peer=$this->peer();
        if($peer===null)return -16+$this->value();
        if($peer['spacing']===0)return -16;
        $s=self::read($peer['data'].'/service_spacing.json');
        $key=hash('sha256','cbilling_media_library_test'."\n".'cbml_'.$tab);
        $r=isset($s['schema'],$s['tabs'][$tab][$key])&&$s['schema']===1?$s['tabs'][$tab][$key]:null;
        if(is_array($r)&&isset($r['had'],$r['original'],$r['applied'])&&$r['had']===true&&$r['original']===-16&&is_int($r['applied'])&&self::valid($r['applied']+16)){
            /* During a setting change the preference is saved before the
               margin transaction. Honor the recorded applied value until the
               icon worker publishes the next one; never invent a new base. */
            return $r['applied'];
        }
        /* Missing ownership record: leave a clean native baseline for the
           icon worker to apply once, rather than pre-adding its delta. */
        return -16;
    }
}
