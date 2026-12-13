<?php
require_once dirname(__FILE__).'/spacing.php';
/* cbilling Media Library: reversible native-tab placement probe, PHP 5.3. */
class CbmlMenu
{
    const PLUGIN = 'cbilling_media_library_test';
    private $base;
    private $data;

    public function __construct($base, $data)
    {
        $this->base = rtrim($base, '/');
        $this->data = rtrim($data, '/');
        self::assertMutable($this->base === '' ? '/' : $this->base);
        self::assertMutable($this->data);
    }

    public static function assertMutable($path)
    {
        if (!is_string($path) || $path === '') throw new Exception('WRITE_PATH_INVALID');
        $check = str_replace('\\', '/', $path);
        if (strpos($check, "\0") !== false || strpos($check, '://') !== false
            || preg_match('~(?:^|/)\.\.(?:/|$)~', $check)) throw new Exception('WRITE_PATH_INVALID');
        if (preg_match('~(?:^|/)(system|firmware|firmware_ext)(?:/|$)~i', $check))
            throw new Exception('FIRMWARE_WRITE_BLOCKED');
        /* Also reject an existing directory or file resolving through a firmware symlink. */
        $parent = $path;
        while (!file_exists($parent) && dirname($parent) !== $parent) $parent = dirname($parent);
        $real = realpath($parent);
        if ($real !== false && preg_match('~(?:^|/)(system|firmware|firmware_ext)(?:/|$)~i',
            str_replace('\\', '/', $real))) throw new Exception('FIRMWARE_WRITE_BLOCKED');
    }

    public static function entry($tab, $left = -16)
    {
        if ($tab !== 'movies' && $tab !== 'series') throw new Exception('TAB_INVALID');
        return array('type' => 'plugin', 'name' => self::PLUGIN,
            'epf_id' => 'cbml_' . $tab, 'caption' => 'Медиатека cbilling',
            'icon_url' => 'plugin_file://%' . self::PLUGIN . '%/icons/service-icon-108.png',
            'small_icon_url' => 'plugin_file://%' . self::PLUGIN . '%/icons/service-icon-108.png',
            'small_icon_width' => 100, 'left' => $left);
    }

    private static function owned($item)
    {
        if (is_object($item) && isset($item->name,$item->epf_id) && $item->name === 'shell_ext'
            && in_array($item->epf_id,array('movies_cbml_library','series_cbml_library'),true)) return true;
        return is_object($item) && isset($item->name, $item->epf_id)
            && $item->name === self::PLUGIN
            && in_array($item->epf_id, array('cbml_movies', 'cbml_series'), true);
    }

    private static function validateItems($items)
    {
        if (!is_array($items)) throw new Exception('MENU_INVALID');
        foreach ($items as $item) {
            if (!is_object($item) || !isset($item->type)) throw new Exception('MENU_INVALID');
            /* r25 can crash in its native parser on a plugin item without epf_id. */
            if ($item->type === 'plugin' && (!isset($item->name, $item->epf_id)
                || !is_string($item->name) || !is_string($item->epf_id)
                || !preg_match('/^[A-Za-z0-9._-]+$/D', $item->name)
                || trim($item->epf_id) === '')) throw new Exception('MENU_INVALID_EPF');
            if (isset($item->sub_items)) self::validateItems($item->sub_items);
        }
    }

    public static function merge($raw, $tab, $enable, $order = null, $allProxy = false, $left = -16)
    {
        $doc = json_decode($raw);
        if (!is_object($doc) || !isset($doc->rows_menu_items)) throw new Exception('MENU_INVALID');
        self::validateItems($doc->rows_menu_items);
        $items = array();
        foreach ($doc->rows_menu_items as $item) if (!self::owned($item)) {
            if(isset($item->epf_id,$item->name) && $item->epf_id===$tab.'_all') {
                if($allProxy && ($item->name==='shell_ext' || isset($item->cbml_native_all_owner))) {
                    if(!isset($item->cbml_native_all_owner))$item->cbml_native_all_owner=$item->name;
                    $item->name=self::PLUGIN;
                } elseif(!$allProxy && isset($item->cbml_native_all_owner)) {
                    $item->name=$item->cbml_native_all_owner;unset($item->cbml_native_all_owner);
                }
            }
            $items[] = $item;
        }
        if ($enable) {
            $at = count($items);
            if (is_array($order)) {
                $position = array_search('cbml_library',$order,true);
                if ($position !== false) foreach (array_slice($order,$position+1) as $next) {
                    foreach ($items as $index=>$item) if (isset($item->epf_id) && $item->epf_id === $tab.'_'.$next) {
                        $at = $index; break 2;
                    }
                }
            }
            array_splice($items,$at,0,array((object)self::entry($tab,$left)));
        }
        $doc->rows_menu_items = $items;
        $out = json_encode($doc);
        if ($out === false) throw new Exception('MENU_ENCODE_FAILED');
        /* Preserve the original bytes when this operation makes no semantic change. */
        return json_encode(json_decode($raw)) === $out ? $raw : $out;
    }

    private function path($tab)
    {
        $path = $this->base . '/flashdata/plugins_epfs/rows_menu_config_' . $tab . '.json';
        self::assertMutable($path);
        return $path;
    }

    protected function commitFile($tmp, $target)
    {
        if (!@rename($tmp, $target)) throw new Exception('MENU_COMMIT_FAILED');
    }

    public function apply($enable, $order = null)
    {
        if (!is_dir($this->data) && !@mkdir($this->data, 0770, true)) throw new Exception('DATA_UNAVAILABLE');
        $lock = @fopen($this->data . '/menu.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new Exception('MENU_LOCK_FAILED');
        $plans = array();
        $committed = array();
        try {
            /* Validate BOTH files before changing either. Never manufacture a missing native menu. */
            foreach (array('movies', 'series') as $tab) {
                $path = $this->path($tab);
                $old = @file_get_contents($path);
                if ($old === false) throw new Exception('MENU_READ_FAILED_' . strtoupper($tab));
                $allProxy=is_file($this->base.'/flashdata/plugins_epfs/'.self::PLUGIN.'/'.$tab.'_all.json');
                $spacing = new CbmlSpacing($this->base,$this->data);
                $left = $enable ? $spacing->left($tab) : -16;
                $new = self::merge($old, $tab, $enable, $order, $allProxy, $left);
                $plans[$tab] = array('path' => $path, 'old' => $old, 'new' => $new,
                    'tmp' => $path . '.cbml.' . getmypid(), 'mode' => fileperms($path) & 0777);
                /* The native worker stages its replacement here before the GUI
                   consumes it. Reconcile this copy too, without dropping others. */
                if (is_file($path.'.update')) {
                    $pending = $path.'.update'; $raw = file_get_contents($pending);
                    $plans[$tab.'_pending'] = array('path'=>$pending,'old'=>$raw,
                        'new'=>self::merge($raw,$tab,$enable,$order,$allProxy,$left),
                        'tmp'=>$pending.'.cbml.'.getmypid(),'mode'=>fileperms($pending)&0777);
                }
            }
            foreach ($plans as $tab => $plan) {
                if ($plan['old'] === $plan['new']) continue;
                $backup = $this->data . '/original_' . $tab . '.json';
                if (!file_exists($backup)) {
                    if (@file_put_contents($backup, $plan['old'], LOCK_EX) !== strlen($plan['old']))
                        throw new Exception('BACKUP_FAILED');
                    @chmod($backup, 0600);
                }
                if (@file_put_contents($plan['tmp'], $plan['new']) !== strlen($plan['new']))
                    throw new Exception('MENU_STAGE_FAILED');
                @chmod($plan['tmp'], $plan['mode']);
            }
            foreach ($plans as $tab => $plan) {
                if ($plan['old'] === $plan['new']) continue;
                clearstatcache();
                if (@file_get_contents($plan['path']) !== $plan['old']) throw new Exception('MENU_CHANGED_RETRY');
                $this->commitFile($plan['tmp'], $plan['path']);
                $committed[] = $tab;
            }
            foreach ($plans as $plan) if (@file_get_contents($plan['path']) !== $plan['new'])
                throw new Exception('MENU_CHANGED_RETRY');
            flock($lock, LOCK_UN); fclose($lock);
            return count($committed);
        } catch (Exception $e) {
            $rollbackFailed = false;
            foreach (array_reverse($committed) as $tab) {
                $plan = $plans[$tab];
                /* Do not overwrite a concurrent change made by Dune's worker. */
                if (@file_get_contents($plan['path']) !== $plan['new']) { $rollbackFailed = true; continue; }
                if (@file_put_contents($plan['tmp'], $plan['old']) !== strlen($plan['old'])
                    || !@chmod($plan['tmp'], $plan['mode'])
                    || !@rename($plan['tmp'], $plan['path'])) $rollbackFailed = true;
            }
            foreach ($plans as $plan) if (is_file($plan['tmp'])) @unlink($plan['tmp']);
            flock($lock, LOCK_UN); fclose($lock);
            if ($rollbackFailed) throw new Exception('MENU_ROLLBACK_INCOMPLETE');
            throw $e;
        }
    }
}
