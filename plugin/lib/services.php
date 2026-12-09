<?php
/* Extend mutable movie-services DATA, never shell_ext or firmware. The shell's
   worker replaces these caches; the small guard reconciles only our entry. */
class CbmlServices {
    const ID = 'cbml_library';
    private $base; private $data; private $root;
    public static function guardActive($state,$generation) {
        if(!is_array($state) || !isset($state['generation'],$state['pid'],$state['heartbeat'])
            || $state['generation']!==$generation || (int)$state['pid']<1
            || time()-(int)$state['heartbeat']>30 || (int)$state['heartbeat']>time()+30)return false;
        if(function_exists('posix_kill'))return @posix_kill((int)$state['pid'],0);
        return is_dir('/proc/'.(int)$state['pid']);
    }
    public function __construct($base,$data,$root) {
        $this->base = rtrim($base,'/'); $this->data = $data; $this->root = $root;
    }
    public static function listConfig($raw) {
        $changes = array(); $order = array(); $ordering = false;
        foreach (explode("\n",(string)$raw) as $line) {
            $line = trim($line); if ($line === '') continue;
            if ($ordering) $order[] = $line;
            elseif (strpos($line,'---') === 0) $ordering = true;
            elseif ($line[0] === '+' || $line[0] === '-') $changes[substr($line,1)] = $line[0];
        }
        return array('changes'=>$changes,'order'=>$order);
    }
    public function configPath($id) {
        if (!preg_match('/^[a-z0-9_]+$/D',$id)) throw new Exception('LIST_ID_INVALID');
        return $this->base.'/config/lcfg_'.$id.'.txt';
    }
    public function config($id) { return self::listConfig(@file_get_contents($this->configPath($id))); }
    public function enabled() {
        $cfg = $this->config('movie_services');
        if (isset($cfg['changes'][self::ID])) return $cfg['changes'][self::ID] === '+';
        if (is_file($this->data.'/services-registered.json')) return true;
        return is_file($this->data.'/attached.flag');
    }
    public function choose($enabled) {
        $path = $this->configPath('movie_services'); CbmlMenu::assertMutable($path);
        $raw = is_file($path) ? file_get_contents($path) : '';
        $lines = explode("\n",$raw); $out = array(); $ordering = false; $inserted = false;
        foreach ($lines as $line) {
            $trim = trim($line);
            if (!$ordering && strpos($trim,'---') === 0) {
                $out[] = ($enabled ? '+' : '-').self::ID; $inserted = true; $ordering = true;
            }
            if (!$ordering && ($trim === '+'.self::ID || $trim === '-'.self::ID)) continue;
            $out[] = $line;
        }
        if (!$inserted) $out[] = ($enabled ? '+' : '-').self::ID;
        $new = rtrim(implode("\n",$out),"\n")."\n";
        self::writeText($path,$raw,$new);
    }
    private static function writeText($path,$old,$new) {
        CbmlMenu::assertMutable($path);
        if ($old === $new) return false;
        if ((is_file($path) ? @file_get_contents($path) : '') !== $old) throw new Exception('SERVICES_CHANGED_RETRY');
        $tmp = $path.'.cbml.'.getmypid();
        $mode = is_file($path) ? fileperms($path)&0777 : 0644;
        if (@file_put_contents($tmp,$new) !== strlen($new)) throw new Exception('SERVICES_WRITE_FAILED');
        @chmod($tmp,$mode);
        if ((is_file($path) ? @file_get_contents($path) : '') !== $old || !@rename($tmp,$path)) {
            @unlink($tmp); throw new Exception('SERVICES_CHANGED_RETRY');
        }
        return true;
    }
    private static function writeJson($path,$old,$doc) {
        $new = json_encode($doc); if ($new === false) throw new Exception('SERVICES_INVALID');
        if (json_encode(json_decode($old)) === $new) return false;
        return self::writeText($path,$old,$new);
    }
    public static function definition() {
        return (object)array('id'=>self::ID,'caption'=>'Медиатека cbilling',
            'plugin_name'=>CbmlMenu::PLUGIN,
            'suppliers'=>array((object)array('id'=>self::ID,'caption'=>'Медиатека cbilling')));
    }
    private function storage() {
        foreach (array('persistfs','flashdata') as $dir) {
            $path = $this->base.'/'.$dir.'/movie_services/config.json';
            if (is_file($path)) return dirname($path);
        }
        return null;
    }
    public function sync($remove = false) {
        $lockPath = $this->data.'/services-sync.lock'; CbmlMenu::assertMutable($lockPath);
        $lock = @fopen($lockPath,'c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new Exception('SERVICES_LOCK_FAILED');
        try {
            $changed = $this->syncUnlocked($remove);
            flock($lock,LOCK_UN); fclose($lock); return $changed;
        } catch (Exception $e) { flock($lock,LOCK_UN); fclose($lock); throw $e; }
    }
    private function syncUnlocked($remove) {
        $store = $this->storage(); if (!$store) return false;
        $origPath = $store.'/config.json'; $defPath = $this->base.'/config/services_default_config.json';
        $effPath = $this->base.'/config/services_effective_config.json';
        if (!is_file($defPath) || !is_file($effPath)) return false;
        $origRaw = file_get_contents($origPath); $orig = json_decode($origRaw);
        $defRaw = file_get_contents($defPath); $def = json_decode($defRaw);
        $effRaw = file_get_contents($effPath); $eff = json_decode($effRaw);
        if (!isset($orig->movie_services_config->services)
            || (!is_array($orig->movie_services_config->services) && !is_object($orig->movie_services_config->services))
            || !isset($def->services,$eff->services,$eff->ordered_services)
            || !is_array($def->services) || !is_array($eff->services) || !is_array($eff->ordered_services))
            throw new Exception('SERVICES_INVALID');
        $isMap = is_object($orig->movie_services_config->services);
        $services = $isMap ? (object)array() : array();
        foreach ($orig->movie_services_config->services as $key=>$s) {
            if (!isset($s->id) || $s->id !== self::ID) {
                if ($isMap) $services->$key = $s; else $services[] = $s;
                continue;
            }
            if (!isset($s->plugin_name) || $s->plugin_name !== CbmlMenu::PLUGIN) throw new Exception('SERVICES_CONFLICT');
        }
        if (!$remove) {
            if ($isMap) $services->{self::ID} = self::definition(); else $services[] = self::definition();
        }
        $orig->movie_services_config->services = $services;
        $cfg = $this->config('movie_services');
        if (!$remove && !is_file($this->data.'/services-registered.json')) {
            if (!isset($cfg['changes'][self::ID])) $this->choose(is_file($this->data.'/attached.flag'));
            CbmlStore::write($this->data.'/services-registered.json',array('schema'=>1));
            $cfg = $this->config('movie_services');
        }
        $enabled = !$remove && $this->enabled();
        $def->services = self::withId($def->services,!$remove);
        $eff->services = self::effectiveIds($eff->services,$enabled);
        $eff->ordered_services = self::withId($eff->ordered_services,$enabled,$cfg['order']);
        $changed = self::writeJson($origPath,$origRaw,$orig);
        $changed = self::writeJson($defPath,$defRaw,$def) || $changed;
        $effChanged = self::writeJson($effPath,$effRaw,$eff);
        /* MovieServicesConfig watches only effective-config mtime. */
        if ($changed && !$effChanged) @touch($effPath,max(time(),filemtime($effPath)+1));
        if (!$remove) {
            $icon = $store.'/icons/small/'.self::ID.'.png'; CbmlMenu::assertMutable($icon);
            $bytes = file_get_contents($this->root.'/icons/service-icon-108.png');
            if (!is_dir(dirname($icon))) @mkdir(dirname($icon),0775,true);
            self::writeText($icon,is_file($icon)?file_get_contents($icon):'',$bytes);
        } else {
            $icon = $store.'/icons/small/'.self::ID.'.png'; CbmlMenu::assertMutable($icon);
            if (is_file($icon) && file_get_contents($icon) === file_get_contents($this->root.'/icons/service-icon-108.png')) @unlink($icon);
        }
        $continueChanged = class_exists('CbmlContinue',false) ? CbmlContinue::syncViews($this->base,$remove) : false;
        $menu = new CbmlMenu($this->base,$this->data);
        $menuChanged = $menu->apply($enabled,$eff->ordered_services);
        if ($menuChanged || $continueChanged) {
            /* The shell consumes .update files and this flag; a direct cache edit
               alone does not invalidate its already loaded rows menu. */
            foreach (array('movies','series') as $tab) {
                $path = $this->base.'/flashdata/plugins_epfs/rows_menu_config_'.$tab.'.json';
                if (!is_file($path.'.update')) self::writeText($path.'.update','',file_get_contents($path));
            }
            $flag = $this->base.'/tmp/plugins/shell_ext/update_epfs_if_needed_flag';
            CbmlMenu::assertMutable($flag);
            if (is_dir(dirname($flag))) @file_put_contents($flag,'1');
        }
        return $changed || $effChanged || $menuChanged || $continueChanged;
    }
    /* The final effective id is the firmware-computed All aggregate.
       Preserve it verbatim: movie_tops cache keys include this exact supplier
       set, even when the native worker included our supplier in the compound.
       Only relocate/remove the individual local service entry. */
    public static function effectiveIds($ids,$enabled) {
        $native=array_values(array_filter($ids,function($id) {
            return $id !== CbmlServices::ID;
        }));
        if (!$enabled) return $native;
        if (!$native) return $ids ? array(self::ID,self::ID) : array(self::ID,'all');
        array_splice($native,count($native)-1,0,array(self::ID));
        return $native;
    }
    public static function withId($ids,$enabled,$order = array()) {
        $ids = array_values(array_filter($ids,function($id) { return $id !== CbmlServices::ID; }));
        if (!$enabled) return $ids;
        $position = array_search(self::ID,$order,true);
        if ($position !== false) foreach (array_slice($order,$position+1) as $next) {
            $at = array_search($next,$ids,true);
            if ($at !== false) { array_splice($ids,$at,0,array(self::ID)); return $ids; }
        }
        $ids[] = self::ID; return $ids;
    }
    public static function categoryName($tab,$name) {
        $key = CbmlMatch::normalize($name);
        if ($tab === 'movies' && $key === CbmlMatch::normalize('Сериал')) return null;
        if ($tab === 'series' && $key === CbmlMatch::normalize('Взрослые')) return 'Взрослые м.ф.';
        return $name;
    }
    public function groups($snapshot,$tab,$configured = true) {
        $groups = array();
        foreach (cbml_get(cbml_get($snapshot,'tabs',array()),$tab,array()) as $id=>$g) {
            $name = self::categoryName($tab,$g['name']);
            if ($name === null || empty($g['items'])) continue;
            $g['name'] = $name; $groups[(string)$id] = $g;
        }
        if (!$configured) return $groups;
        $cfg = $this->config('cbml_'.$tab.'_categories'); $out = array();
        foreach ($cfg['order'] as $id) if (isset($groups[$id])) { $out[$id] = $groups[$id]; unset($groups[$id]); }
        foreach ($groups as $id=>$g) $out[$id] = $g;
        foreach ($out as $id=>$g) if (cbml_get($cfg['changes'],(string)$id) === '-') unset($out[$id]);
        return $out;
    }
}
