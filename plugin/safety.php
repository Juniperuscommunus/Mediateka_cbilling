<?php
/* Standalone PHP 5.3 safety layer. No firmware classes, network, or constructor writes. */
class CbmlSafety {
    const ID = 'cbilling_media_library_test';
    const SERVICE = 'cbml_library';
    public $root; public $base; public $data;
    function __construct($root,$base,$data) {
        $this->root=rtrim(str_replace('\\','/',$root),'/');
        $this->base=rtrim(str_replace('\\','/',$base),'/');
        $this->data=rtrim(str_replace('\\','/',$data),'/');
    }
    public static function context($props) {
        $root=str_replace('\\','/',isset($props['install_dir_path'])?$props['install_dir_path']:dirname(__FILE__));
        $base=rtrim((string)getenv('FS_PREFIX'),'/');
        if($base===''&&preg_match('~^(.*)/flashdata/plugins/~',$root,$m))$base=$m[1];
        $data=isset($props['data_dir_path'])?str_replace('\\','/',$props['data_dir_path']):'';
        if($base!==''&&strpos($data,'/flashdata/')===0)$data=$base.$data;
        return new CbmlSafety($root,$base,$data);
    }
    public function disabled() {return is_file($this->data.'/safety.disabled');}
    protected function isLink($p) {return is_link($p);}
    public function firmware() {
        foreach(array('/system/dunehd/firmware_ext/plugins/shell_ext',$this->base.'/firmware_ext/plugins/shell_ext','/firmware_ext/plugins/shell_ext') as $p)
            if(is_file($p.'/lib/rows_factory.php'))return $p;
        throw new Exception('FIRMWARE_MISSING');
    }
    private function safe($p) {
        if($this->data!==$this->base.'/flashdata/plugins_data/'.self::ID)throw new Exception('DATA_PATH');
        if(strpos($p,"\0")!==false||strpos($p,'://')!==false||preg_match('~(?:^|/)\.\.(?:/|$)|(?:^|/)(system|firmware|firmware_ext)(?:/|$)~i',$p))throw new Exception('UNSAFE_PATH');
        $ok=false;foreach(array('/flashdata/','/config/','/tmp/','/persistfs/movie_services/') as $dir)if(strpos($p,$this->base.$dir)===0)$ok=true;
        if(!$ok)throw new Exception('UNSAFE_PATH');
        for($d=$p;strlen($d)>strlen($this->base);$d=dirname($d)) {
            $stockTmp=$this->isLink($d)&&$d===$this->base.'/tmp'&&readlink($d)==='/tmp'&&realpath($d)==='/tmp';
            $stockConfig=false;
            if($this->isLink($d)&&$d===$this->base.'/config'){
                $real=str_replace('\\','/',(string)realpath($d));
                $stockConfig=in_array($real,array($this->base.'/persistfs/config',$this->base.'/flashdata/config'),true);
            }
            if($this->isLink($d)&&!$stockTmp&&!$stockConfig)throw new Exception('SYMLINK_PATH');
            if(dirname($d)===$d)break;
        }
    }
    private function json($p) {
        $this->safe($p);$raw=@file_get_contents($p);
        if($raw===false||strlen($raw)>16777216)throw new Exception('CONFIG_READ');
        $doc=json_decode($raw);
        if(!is_object($doc))throw new Exception('CONFIG_INVALID');
        return array($raw,$doc);
    }
    public function check($network=true) {
        try {
            $this->safe($this->data.'/access.json');
            if(version_compare(PHP_VERSION,'5.3.0','<'))throw new Exception('PHP_VERSION');
            foreach(array('json_decode','hash_file','exec','flock') as $f)if(!function_exists($f))throw new Exception('PHP_CAPABILITY');
            if($network&&!function_exists('curl_init'))throw new Exception('PHP_CAPABILITY');
            $profile=@file_get_contents($this->root.'/compatibility.json');$profile=json_decode((string)$profile,true);
            if(!is_array($profile)||!isset($profile['schema'],$profile['plugin'],$profile['firmware'])||$profile['schema']!==1)throw new Exception('PROFILE_INVALID');
            foreach($profile['plugin'] as $name=>$hash) {
                if(!preg_match('~^[A-Za-z0-9_./-]+$~D',$name)||strpos($name,'..')!==false||!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new Exception('PROFILE_INVALID');
                if(@hash_file('sha256',$this->root.'/'.$name)!==$hash)throw new Exception('PLUGIN_DAMAGED');
            }
            $fw=$this->firmware();
            foreach($profile['firmware'] as $name=>$hash) {
                if(!preg_match('~^[A-Za-z0-9_./-]+$~D',$name)||strpos($name,'..')!==false)throw new Exception('PROFILE_INVALID');
                if(@hash_file('sha256',$fw.'/'.$name)!==$hash)throw new Exception('FIRMWARE_UNVERIFIED');
            }
            $worker=$this->base.'/firmware_ext/php/php-cgi';
            $handle=is_file($worker)?@fopen($worker,'rb'):false;
            if(!$handle)throw new Exception('PHP_WORKER_MISSING');
            fclose($handle);
            foreach(array('movies','series') as $tab) {
                list($raw,$doc)=$this->json($this->base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json');
                if(!isset($doc->rows_menu_items)||!is_array($doc->rows_menu_items))throw new Exception('CONFIG_INVALID');
                $this->menu($doc->rows_menu_items,$tab);
                $pending=$this->base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json.update';
                if(is_file($pending)){list($raw,$doc)=$this->json($pending);if(!isset($doc->rows_menu_items)||!is_array($doc->rows_menu_items))throw new Exception('CONFIG_INVALID');$this->menu($doc->rows_menu_items,$tab);}
            }
            $storage=is_file($this->base.'/persistfs/movie_services/config.json')?'/persistfs':'/flashdata';
            foreach(array($storage.'/movie_services/config.json','/config/services_default_config.json','/config/services_effective_config.json') as $file)$this->json($this->base.$file);
            foreach(array($this->data,$this->base.'/flashdata/plugins_epfs/'.self::ID,$this->base.$storage.'/movie_services/icons/small/cbml_library.png') as $dir)$this->inspect($dir);
            foreach(array('access.json','tile_spacing.json','services-registered.json') as $file)if(is_file($this->data.'/'.$file))$this->json($this->data.'/'.$file);
            if(is_file($this->data.'/safety-recovery.json'))throw new Exception('RECOVERY_PENDING');
            $this->plan();
            return array('ok'=>true,'code'=>'READY');
        }catch(Exception $e){return array('ok'=>false,'code'=>$e->getMessage());}
    }
    private function inspect($p) {
        $this->safe($p);
        if(is_dir($p))foreach(scandir($p) as $name)if($name!=='.'&&$name!=='..')$this->inspect($p.'/'.$name);
    }
    public static function background($root,$network=true) {
        $base=rtrim((string)getenv('FS_PREFIX'),'/');
        if($base===''&&preg_match('~^(.*)/flashdata/plugins/~',str_replace('\\','/',$root),$m))$base=$m[1];
        $s=new CbmlSafety($root,$base,$base.'/flashdata/plugins_data/'.self::ID);
        $r=$s->check($network);return !$s->disabled()&&$r['ok'];
    }
    /* A narrow allowlist, independent of the current firmware implementation. */
    private function allowed($p) {
        $this->safe($p);$rel=substr($p,strlen($this->base));
        $fixed=array('/flashdata/movie_services/config.json','/config/services_default_config.json','/config/services_effective_config.json','/config/lcfg_movie_services.txt','/config/lcfg_cbml_movies_categories.txt','/config/lcfg_cbml_series_categories.txt','/flashdata/movie_services/icons/small/cbml_library.png','/tmp/movie_suppliers/cbml_library','/tmp/plugins/shell_ext/update_epfs_if_needed_flag','/tmp/movie_suppliers_changed.flag');
        if(in_array($rel,$fixed,true))return;
        if(in_array($rel,array('/persistfs/movie_services/config.json','/persistfs/movie_services/icons/small/cbml_library.png'),true))return;
        if(preg_match('~^/flashdata/plugins_epfs/rows_menu_config_(movies|series)\.json(?:\.update)?$~D',$rel))return;
        if(preg_match('~^/(?:flashdata/plugins_epfs/shell_ext|tmp/plugins/shell_ext/epfs)/(movies|series)_all\.json$~D',$rel))return;
        if(preg_match('~^/flashdata/plugins_epfs/cbilling_media_library_test/(?:cbml_movies|cbml_series|movies_all|series_all)\.json$~D',$rel))return;
        foreach(array('/attached.flag','/services-registered.json','/service_guard.enabled','/movie_suppliers/cbml_library') as $f)if($p===$this->data.$f)return;
        throw new Exception('RECOVERY_PATH');
    }
    protected function replace($p,$expected,$new) {
        $this->safe($p);$old=is_file($p)?@file_get_contents($p):null;
        if($old!==$expected)throw new Exception('CHANGED_RETRY');
        if($old===$new)return;
        if($new===null){if($old!==null&&!@unlink($p))throw new Exception('WRITE_FAILED');return;}
        if(!is_dir(dirname($p))&&!@mkdir(dirname($p),0770,true))throw new Exception('WRITE_FAILED');
        $tmp=$p.'.cbml-safe.'.getmypid();
        if(@file_put_contents($tmp,$new,LOCK_EX)!==strlen($new)){@unlink($tmp);throw new Exception('WRITE_FAILED');}
        @chmod($tmp,is_file($p)?fileperms($p)&0777:(strpos($p,$this->data.'/')===0?0600:0644));
        if((is_file($p)?@file_get_contents($p):null)!==$expected||!@rename($tmp,$p)){@unlink($tmp);throw new Exception('WRITE_FAILED');}
    }
    private function edit(&$plan,$p,$new) {
        $this->allowed($p);$old=is_file($p)?file_get_contents($p):null;
        if($old!==$new)$plan[]=array('path'=>$p,'before'=>$old===null?null:base64_encode($old),'after'=>$new===null?null:base64_encode($new));
    }
    private function menu($items,$tab) {
        $out=array();
        foreach($items as $item) {
            if(!is_object($item)||!isset($item->type))throw new Exception('CONFIG_INVALID');
            if($item->type==='plugin'&&(!isset($item->name,$item->epf_id)||!is_string($item->name)||!is_string($item->epf_id)||!preg_match('/^[A-Za-z0-9._-]+$/D',$item->name)||trim($item->epf_id)===''))throw new Exception('CONFIG_INVALID');
            if(isset($item->name,$item->epf_id)&&(($item->name===self::ID&&in_array($item->epf_id,array('cbml_movies','cbml_series'),true))||($item->name==='shell_ext'&&in_array($item->epf_id,array('movies_cbml_library','series_cbml_library'),true))))continue;
            if(isset($item->name,$item->epf_id)&&$item->name===self::ID&&$item->epf_id===$tab.'_all'){
                $owner=isset($item->cbml_native_all_owner)?$item->cbml_native_all_owner:'shell_ext';
                if(!is_string($owner)||!preg_match('/^[A-Za-z0-9_.-]+$/D',$owner)||$owner===self::ID)throw new Exception('RECOVERY_OWNER');
                $item->name=$owner;unset($item->cbml_native_all_owner);
            }
            if(isset($item->sub_items)){if(!is_array($item->sub_items))throw new Exception('CONFIG_INVALID');$item->sub_items=$this->menu($item->sub_items,$tab);}
            $out[]=$item;
        }
        return $out;
    }
    private function unhook($doc) {
        if(isset($doc->data->pane->rows))foreach($doc->data->pane->rows as $row)if(isset($row->header_id)&&$row->header_id==='all_continue'&&isset($row->cbml_original_show_all)){
            if(isset($row->show_all_action->plugin_name)&&$row->show_all_action->plugin_name===self::ID)$row->show_all_action=$row->cbml_original_show_all;
            unset($row->cbml_original_show_all);
        }
        if(isset($doc->data->actions->key_enter->plugin_name)&&$doc->data->actions->key_enter->plugin_name===self::ID){
            $a=$doc->data->actions->key_enter;
            if(!isset($a->params->cbml_fallback))throw new Exception('RECOVERY_BACKUP_MISSING');
            $original=json_decode($a->params->cbml_fallback);if(!is_object($original)||!isset($original->handler_string_id))throw new Exception('RECOVERY_BACKUP_MISSING');
            $doc->data->actions->key_enter=$original;
        }
        return $doc;
    }
    private function plan() {
        $plan=array();$ownsService=false;
        foreach(array('movies','series') as $tab){
            foreach(array('','.update') as $suffix){$p=$this->base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json'.$suffix;if(!is_file($p))continue;
                list($raw,$doc)=$this->json($p);if(!isset($doc->rows_menu_items)||!is_array($doc->rows_menu_items))throw new Exception('CONFIG_INVALID');
                $before=json_encode($doc);$doc->rows_menu_items=$this->menu($doc->rows_menu_items,$tab);
                if(json_encode($doc)!==$before)$this->edit($plan,$p,json_encode($doc));
            }
            foreach(array('/flashdata/plugins_epfs/shell_ext/','/tmp/plugins/shell_ext/epfs/') as $dir){$p=$this->base.$dir.$tab.'_all.json';if(!is_file($p))continue;list($raw,$doc)=$this->json($p);$before=json_encode($doc);$doc=$this->unhook($doc);if(json_encode($doc)!==$before)$this->edit($plan,$p,json_encode($doc));}
            foreach(array('cbml_'.$tab,$tab.'_all') as $name)$this->edit($plan,$this->base.'/flashdata/plugins_epfs/'.self::ID.'/'.$name.'.json',null);
        }
        foreach(array('/flashdata/movie_services/config.json','/persistfs/movie_services/config.json','/config/services_default_config.json','/config/services_effective_config.json') as $rel){
            $p=$this->base.$rel;if(!is_file($p))continue;list($raw,$doc)=$this->json($p);$before=json_encode($doc);
            if(substr($rel,-strlen('/movie_services/config.json'))==='/movie_services/config.json'){
                if(!isset($doc->movie_services_config->services))throw new Exception('CONFIG_INVALID');
                $list=$doc->movie_services_config->services;$isMap=is_object($list);if(!$isMap&&!is_array($list))throw new Exception('CONFIG_INVALID');$out=$isMap?new stdClass():array();
                foreach($list as $key=>$v){if(isset($v->id)&&$v->id===self::SERVICE){if(!isset($v->plugin_name)||$v->plugin_name!==self::ID)throw new Exception('RECOVERY_OWNER');$ownsService=true;continue;}if($isMap)$out->$key=$v;else $out[]=$v;}
                $doc->movie_services_config->services=$out;
            }else foreach(array('services','ordered_services') as $field)if(isset($doc->$field)){
                if(!is_array($doc->$field))throw new Exception('CONFIG_INVALID');$out=array();foreach($doc->$field as $v)if($v!==self::SERVICE)$out[]=$v;$doc->$field=$out;
            }
            if(json_encode($doc)!==$before)$this->edit($plan,$p,json_encode($doc));
        }
        $p=$this->base.'/config/lcfg_movie_services.txt';if(is_file($p)){$raw=file_get_contents($p);$lines=preg_split('/\r?\n/',$raw);$out=array();$changed=false;foreach($lines as $line){if(in_array(trim($line),array(self::SERVICE,'+'.self::SERVICE,'-'.self::SERVICE),true)){$changed=true;continue;}$out[]=$line;}if($changed)$this->edit($plan,$p,implode("\n",$out));}
        foreach(array('movies','series') as $tab)$this->edit($plan,$this->base.'/config/lcfg_cbml_'.$tab.'_categories.txt',null);
        foreach(array($this->base.'/tmp/movie_suppliers/'.self::SERVICE,$this->data.'/movie_suppliers/'.self::SERVICE) as $p)if(is_file($p)){
            list($raw,$doc)=$this->json($p);if(!isset($doc->plugin)||$doc->plugin!==self::ID)throw new Exception('RECOVERY_OWNER');$this->edit($plan,$p,null);
        }
        foreach(array('flashdata','persistfs') as $storage){
            $icon=$this->base.'/'.$storage.'/movie_services/icons/small/cbml_library.png';
            if($ownsService||(is_file($icon)&&@hash_file('sha256',$icon)===@hash_file('sha256',$this->root.'/icons/service-icon-108.png')))$this->edit($plan,$icon,null);
        }
        foreach(array('attached.flag','services-registered.json') as $f)$this->edit($plan,$this->data.'/'.$f,null);
        if($plan){
            $this->edit($plan,$this->base.'/tmp/plugins/shell_ext/update_epfs_if_needed_flag','1');
            $this->edit($plan,$this->base.'/tmp/movie_suppliers_changed.flag','1');
        }
        return $plan;
    }
    private function decode($v) {if($v===null)return null;$raw=base64_decode($v,true);if($raw===false)throw new Exception('JOURNAL_INVALID');return $raw;}
    private function rollback($plan) {
        foreach(array_reverse($plan) as $r){
            if(!is_array($r)||!isset($r['path'])||!array_key_exists('before',$r)||!array_key_exists('after',$r))throw new Exception('JOURNAL_INVALID');
            $this->allowed($r['path']);$before=$this->decode($r['before']);$after=$this->decode($r['after']);$now=is_file($r['path'])?file_get_contents($r['path']):null;
            if($now===$before)continue;if($now!==$after)throw new Exception('RECOVERY_CONFLICT');$this->replace($r['path'],$after,$before);
        }
    }
    public function recover($waitMs=0) {
        $locks=array();$journal=$this->data.'/safety-recovery.json';
        $deadline=microtime(true)+max(0,min(25000,(int)$waitMs))/1000;
        try {
            $this->safe($journal);
            $flag=$this->data.'/safety.disabled';$this->replace($flag,is_file($flag)?file_get_contents($flag):null,'1');
            $mutex=@fopen($this->data.'/safety.lock','c');
            if(!$mutex)throw new Exception('RECOVERY_BUSY');
            while(!flock($mutex,LOCK_EX|LOCK_NB)){if(microtime(true)>=$deadline){fclose($mutex);throw new Exception('RECOVERY_BUSY');}usleep(50000);}$locks[]=$mutex;
            $enabled=$this->data.'/service_guard.enabled';$this->safe($enabled);if(is_file($enabled)&&!@unlink($enabled))throw new Exception('WRITE_FAILED');
            $names=array_merge(array($this->data.'/service_guard.lock'),(array)glob($this->data.'/catalog-worker-*.lock'));
            foreach($names as $p)if(is_file($p)){
                $this->safe($p);$h=@fopen($p,'r+');if(!$h)throw new Exception('WORKER_BUSY');
                while(!flock($h,LOCK_EX|LOCK_NB)){if(microtime(true)>=$deadline){fclose($h);throw new Exception('WORKER_BUSY');}usleep(50000);}$locks[]=$h;
            }
            if(is_file($journal)){list($raw,$doc)=$this->json($journal);if(!isset($doc->owner,$doc->records)||$doc->owner!==self::ID||!is_array($doc->records))throw new Exception('JOURNAL_INVALID');$records=json_decode($raw,true);$this->rollback($records['records']);if(!@unlink($journal))throw new Exception('WRITE_FAILED');}
            $plan=$this->plan();
            if($plan){$this->replace($journal,null,json_encode(array('owner'=>self::ID,'records'=>$plan)));
                try {foreach($plan as $r)$this->replace($r['path'],$this->decode($r['before']),$this->decode($r['after']));}
                catch(Exception $e){$this->rollback($plan);throw $e;}
                if(!@unlink($journal))throw new Exception('WRITE_FAILED');
            }
            foreach($locks as $h){flock($h,LOCK_UN);fclose($h);}
            return array('ok'=>true,'code'=>'DISABLED','changed'=>count($plan));
        }catch(Exception $e){foreach($locks as $h){flock($h,LOCK_UN);fclose($h);}return array('ok'=>false,'code'=>$e->getMessage());}
    }
    public function enable() {
        $r=$this->check();if(!$r['ok'])return $r;$p=$this->data.'/safety.disabled';$this->safe($p);if(is_file($p)&&!@unlink($p))return array('ok'=>false,'code'=>'WRITE_FAILED');return $r;
    }
    private function erase($p) {
        $this->safe($p);
        if(is_dir($p)){foreach(scandir($p) as $n)if($n!=='.'&&$n!=='..')$this->erase($p.'/'.$n);if(!@rmdir($p))throw new Exception('PURGE_FAILED');}
        elseif(file_exists($p)&&!@unlink($p))throw new Exception('PURGE_FAILED');
    }
    public function purgePrivate() {
        try {if(is_dir($this->data))$this->erase($this->data);return true;}catch(Exception $e){return false;}
    }
}
