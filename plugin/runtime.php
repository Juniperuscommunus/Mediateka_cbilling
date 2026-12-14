<?php
require_once dirname(__FILE__) . '/lib/menu.php';
require_once dirname(__FILE__) . '/lib/api.php';
require_once dirname(__FILE__) . '/lib/native.php';
require_once dirname(__FILE__) . '/lib/firmware_ui.php';
require_once dirname(__FILE__) . '/lib/catalog.php';
require_once dirname(__FILE__) . '/lib/metadata.php';
require_once dirname(__FILE__) . '/lib/preview.php';
require_once dirname(__FILE__) . '/lib/services.php';
require_once dirname(__FILE__) . '/lib/continue.php';

function cbml_get($a, $k, $d = null) { return is_array($a) && isset($a[$k]) ? $a[$k] : $d; }
function cbml_action($id, $data = null, $params = null) {
    return array('handler_string_id' => $id, 'data' => $data, 'params' => $params,
        'plugin_name' => CbmlMenu::PLUGIN);
}
function cbml_input($id, $params = array()) {
    return cbml_action(PLUGIN_HANDLE_USER_INPUT_ACTION_ID, array('operation_timeout' => 30000),
        array_merge(array('handler_id' => 'cbml', 'control_id' => $id), $params));
}
function cbml_open($url, $caption) {
    return cbml_action(PLUGIN_OPEN_FOLDER_ACTION_ID, array('media_url' => $url, 'caption' => $caption));
}
function cbml_label($text) {
    return array('name' => '', 'title' => null, 'kind' => 'label',
        'specific_def' => array('caption' => $text), 'params' => null);
}
function cbml_button($id, $text, $action) {
    return array('name' => $id, 'title' => null, 'kind' => 'button',
        'specific_def' => array('caption' => $text, 'width' => 850, 'push_action' => $action),
        'params' => array('button_caption_centered' => true));
}
function cbml_message($text) {
    return cbml_action(SHOW_DIALOG_ACTION_ID, array('title' => 'Медиатека',
        'defs' => array(cbml_label($text), cbml_button('close', 'OK',
            cbml_action(CLOSE_DIALOG_AND_RUN_ACTION_ID, array('post_action' => null)))),
        'close_by_return' => true, 'initial_sel_ndx' => 1, 'preferred_width' => 1100));
}

class CbmlFw extends DunePluginFw
{
    public $safetyFailure = null;
    private $root; private $data; private $base; private $www; private $prepareDeadline = 0;
    public function initPaths()
    {
        $props = DuneSystem::$properties;
        $this->root = rtrim(str_replace('\\', '/', cbml_get($props, 'install_dir_path', dirname(__FILE__))), '/');
        $this->data = cbml_get($props, 'data_dir_path');
        if (!$this->data) throw new Exception('DATA_UNAVAILABLE');
        $this->base = rtrim((string)getenv('FS_PREFIX'), '/');
        if ($this->base === '' && preg_match('~^(.*)/flashdata/plugins/~', $this->root, $m)) $this->base = $m[1];
        CbmlMenu::assertMutable($this->root);
        CbmlMenu::assertMutable($this->data);
        CbmlMenu::assertMutable($this->base === '' ? '/' : $this->base);
        if (!is_dir($this->data) && !@mkdir($this->data, 0770, true)) throw new Exception('DATA_UNAVAILABLE');
        $this->www = rtrim(cbml_get($props, 'plugin_www_url',
            'http://127.0.0.1/plugins/' . CbmlMenu::PLUGIN), '/');
        CbmlFirmware::load($this->firmwareRoot());
    }

    protected function firmwareRoot() {
        foreach (array('/system/dunehd/firmware_ext/plugins/shell_ext',
            $this->base . '/firmware_ext/plugins/shell_ext', '/firmware_ext/plugins/shell_ext') as $path)
            if (is_file($path . '/lib/rows_factory.php')) return $path;
        throw new Exception('FIRMWARE_UI_UNAVAILABLE');
    }

    private function wrapView($kind, $data)
    {
        return array('view_kind' => $kind, 'data' => $data, 'multiple_views_supported' => false,
            'archive' => null, 'folder_type' => null);
    }

    private function controls($defs)
    {
        return $this->wrapView('view_controls', array('defs' => $defs, 'initial_sel_ndx' => -1,
            'actions' => null, 'timer' => null, 'params' => null));
    }

    private function poster($id)
    {
        return 'plugin_file://%' . CbmlMenu::PLUGIN . '%/icons/' . $id . '.png';
    }


    private function key() {
        $c = CbmlStore::read($this->data . '/access.json'); return cbml_get($c, 'key', '');
    }
    protected function api($key = null) { return new CbmlApi($this->data, $key === null ? $this->key() : $key); }
    protected function metadata() { return new CbmlMetadata($this->base,$this->data); }
    protected function services() { return new CbmlServices($this->base,$this->data,$this->root); }
    protected function launchServiceGuard() {
        $php = $this->base.'/firmware_ext/php/php-cgi';
        if (!is_file($php)) return;
        $generation = sha1_file($this->root.'/bin/service_guard.php').':'.sha1_file($this->root.'/lib/services.php').':'.sha1_file($this->root.'/lib/continue.php').':'.sha1_file($this->root.'/lib/menu.php').':'.sha1_file($this->root.'/lib/spacing.php');
        $path = $this->data.'/service_guard.enabled'; CbmlMenu::assertMutable($path);
        if (@file_get_contents($path) !== $generation) @file_put_contents($path,$generation);
        if(CbmlServices::guardActive(CbmlStore::read($this->data.'/service_guard.state.json'),$generation))return;
        $env = 'FS_PREFIX='.escapeshellarg($this->base).' LD_LIBRARY_PATH='.escapeshellarg(
            $this->base.'/firmware_ext/php:'.$this->base.'/firmware/lib:'.$this->base.'/firmware_ext/lib');
        exec($env.' '.escapeshellarg($php).' -q -f '.escapeshellarg($this->root.'/bin/service_guard.php').' < /dev/null > /dev/null 2>&1 &');
    }
    private function regularRow($id, $title, $items, $loading = false) {
        $row = RowsFactory::regular_row($id, $items, 'cbml_common', null,
            'header:' . $id, $title, 0, 'row:' . $id, 1920, 302, 300,
            90, 120, 120, true, false, true, null, null,
            0, 200, 128, '#FF808080');
        if ($loading) RowsFactory::row_set_options($row, PLUGIN_ROW_OPT_LOADING);
        return $row;
    }
    private function tile($id, $caption, $poster = '') {
        return array('id' => $id, 'caption' => $caption, 'icon_url' => $poster === '' ? $this->poster('missing') : $poster);
    }
    private function pane($contentRows) {
        $rows = array(RowsFactory::vgap_row(10, 10)); $first = null;
        foreach ($contentRows as $row) {
            if ($first === null) $first = $row['id'];
            $rows[] = RowsFactory::title_row('title:' . $row['id'], $row['title'],
                $row['group_id'], 1920, 55, '#FFFFFFE0', 30, 100, 9, 0, true,
                '#FF606060', '#FF808080');
            $rows[] = $row;
        }
        $rows[] = RowsFactory::vgap_row(80, 80);
        $focus = RowsFactory::focus(GCOMP_FOCUS_DEFAULT_CUT_IMAGE, GCOMP_FOCUS_DEFAULT_RECT);
        $initialItem = $contentRows ? cbml_get($contentRows[0]['data']['items'][0], 'id') : null;
        $pane = RowsFactory::pane($rows, null, $focus, null, true, false, -1, null, null,
            0.89, 130, 0.0, -0.5, 50);
        RowsFactory::pane_set_geometry($pane, 1920, 1080, 0, 0, 600, 0, 950, 560, 100, 40, 1280, 720);
        $def = RowsFactory::variable_params(200, 302, 0, 190, 285, 7, 10, '#FFAFAFA0', 28, 60, 60);
        $sel = RowsFactory::variable_params(200, 302, 0, 200, 300, 0, 10, '#FFFFFFE0', 28, 67, 67);
        $inactive = RowsFactory::variable_params(200, 300, 5, 190, 285, 0, 0, '#00000000', 28, 45, 45);
        $params = RowsFactory::item_params($def, $sel, $inactive,
            $this->poster('loading'), $this->poster('missing'), null, 3, 3, 25,
            null, null, RowsFactory::margins(3, 3, 3, 4));
        RowsFactory::set_item_params_template($pane, 'cbml_common', $params);
        return $this->wrapView('view_rows', array('pane' => $pane, 'sel_state' => null,
            'actions' => array('key_enter' => cbml_input('selected'),
                'key_play' => cbml_input('selected'), 'plugin_rows_info_update' => cbml_input('rows_info'),
                'key_popup_menu' => cbml_input('service_popup'), 'key_setup' => cbml_input('settings')), 'timer' => null));
    }
    private function catalog() {
        if ($this->key() === '') return null;
        return CbmlCatalog::snapshot($this->data, $this->api()->scope());
    }
    protected function launchCatalogWorker() {
        $php = $this->base . '/firmware_ext/php/php-cgi';
        if (!is_file($php)) throw new Exception('CATALOG_WORKER_UNAVAILABLE');
        $libraries = $this->base . '/firmware_ext/php:' . $this->base . '/firmware/lib:' . $this->base . '/firmware_ext/lib';
        $inherited = getenv('LD_LIBRARY_PATH'); if ($inherited) $libraries .= ':' . $inherited;
        $env = 'FS_PREFIX=' . escapeshellarg($this->base) . ' LD_LIBRARY_PATH=' . escapeshellarg($libraries);
        exec($env . ' ' . escapeshellarg($php) . ' -q -f ' . escapeshellarg($this->root . '/bin/catalog_worker.php') . ' < /dev/null > /dev/null 2>&1 &');
    }
    private function startCatalog() {
        if ($this->key() === '') return false;
        $scope = $this->api()->scope();
        if (!CbmlCatalog::claim($this->data,$scope,time())) return false;
        try { $this->launchCatalogWorker(); }
        catch (Exception $e) {
            CbmlStore::write(CbmlCatalog::statePath($this->data,$scope),array('attempt'=>time(),'status'=>'error','code'=>'CATALOG_WORKER_UNAVAILABLE'));
            throw $e;
        }
        return true;
    }
    private function group($snapshot,$tab,$id) {
        if (!$snapshot || !isset($snapshot['tabs'][$tab][$id])) throw new Exception('CATEGORY_INVALID');
        $group = $snapshot['tabs'][$tab][$id];
        $name = CbmlServices::categoryName($tab,$group['name']);
        if ($name === null) throw new Exception('CATEGORY_INVALID');
        $group['name'] = $name; return $group;
    }
    public function rows($tab) {
        $snapshot = $this->catalog(); $rows = array();
        if ($snapshot) foreach ($this->services()->groups($snapshot,$tab) as $group) {
            if (empty($group['items'])) continue;
            $rid = 'cat:' . $tab . ':' . $group['id'] . ':1';
            $loaded = $this->loadRows('',array($rid),$snapshot); $row = $loaded[0];
            $row['show_all_action'] = cbml_open($rid,$group['name']); $rows[] = $row;
        }
        if (!$rows) {
            $message = $this->key() === '' ? 'Укажите ключ доступа' : 'Происходит соединение. Каталог обновляется…';
            if ($this->key() !== '') {
                $state = CbmlStore::read(CbmlCatalog::statePath($this->data,$this->api()->scope()));
                if (cbml_get($state,'pages',0) > 0) $message .= ' Страниц: ' . (int)$state['pages'];
                if (cbml_get($state,'status') === 'error') $message = 'Не удалось обновить каталог. Проверьте подключение и ключ доступа.';
            }
            $rows[] = $this->regularRow('access',$message,array($this->tile('settings','Настройки доступа')));
        }
        $view = $this->pane($rows); $view['type_mask'] = $tab === 'series' ? 128 : 64;
        $view['data']['actions']['timer'] = cbml_input('catalog_tick');
        $view['data']['timer'] = ActionFactory::timer(3000);
        return $view;
    }
    public function loadRows($url,$ids,$snapshot = null) {
        if (!is_array($ids)) throw new Exception('ROWS_INVALID');
        if ($snapshot === null) $snapshot = $this->catalog();
        $rows = array();
        foreach ($ids as $rid) {
            try {
                if (!is_string($rid) || !preg_match('/^cat:(movies|series):([0-9]+):([0-9]+)$/D',$rid,$m)) throw new Exception('CATEGORY_INVALID');
                $group = $this->group($snapshot,$m[1],$m[2]);
                $name = CbmlServices::categoryName($m[1],$group['name']);
                if ($name === null) throw new Exception('CATEGORY_INVALID');
                $group['name'] = $name; $page = max(1,(int)$m[3]); $items = array();
                $last = max(1,(int)ceil(count($group['items'])/24)); $page = min($page,$last);
                foreach (array_slice($group['items'],($page-1)*24,24) as $index => $id) {
                    $d = $snapshot['items'][$id];
                    /* Like Dune's icon:row:column:movie IDs, identify this placement. */
                    $itemId = 'movie:'.$id.':'.substr(sha1($rid),0,12).':'.$index;
                    $items[] = $this->tile($itemId,$d['name'],cbml_get($d,'poster',''));
                }
                if (strpos($url,'cat:') !== 0) {
                    if ($last > 1) $items[] = $this->tile('browse:cat:'.$m[1].':'.$m[2].':1','Показать все','plugin_file://%shell_ext%/icons/more.png');
                } else {
                    if ($page > 1) $items[] = $this->tile('page:cat:'.$m[1].':'.$m[2].':'.($page-1),'Предыдущая страница',$this->poster('previous'));
                    if ($page < $last) $items[] = $this->tile('page:cat:'.$m[1].':'.$m[2].':'.($page+1),'Следующая страница',$this->poster('next'));
                }
                if (!$items) $items[] = $this->tile('none','В этой категории пока нет материалов');
                $row = $this->regularRow($rid,$group['name'],$items); $row['show_all_action'] = cbml_open($rid,$group['name']); $rows[] = $row;
            } catch (Exception $e) {
                $rows[] = $this->regularRow(is_string($rid)?$rid:'invalid','Каталог',array($this->tile('settings','Настройки доступа')));
            }
        }
        return $rows;
    }
    private function information() {
        $text = 'Плагин интегрирует сервис «Медиатека cbilling» в новый интерфейс Дуни с вкладками «Фильмы» и «Сериалы». Для доступа к содержимому необходима действующая подписка на сервис.'."\n".'Введите в настройках плагина ключ доступа, полученный от cbilling, затем добавьте Медиатеку в список онлайн-сервисов. После этого её каталог станет доступен во вкладках «Фильмы» и «Сериалы».'."\n".'В настройках можно увеличить расстояние между плиткой Медиатеки и плитками других онлайн-сервисов. Если вы используете плагин «Иконки приложений», задайте одинаковое значение межплиточного интервала в обоих плагинах.'."\n".'Перед перепрошивкой Дуни удалите Медиатеку из вкладок с помощью соответствующей кнопки в настройках плагина.';
        $label = cbml_label($text);
        $label['name'] = 'information_text';
        $label['params'] = array('max_lines'=>18,'lines_vgap'=>4,'pars_vgap'=>16);
        return cbml_action(SHOW_DIALOG_ACTION_ID, array('title'=>'Информация',
            'defs'=>array($label, array('kind'=>'vgap','specific_def'=>array('vgap'=>16)),
                cbml_button('close','OK',cbml_action(CLOSE_DIALOG_AND_RUN_ACTION_ID,array('post_action'=>null)))),
            'initial_sel_ndx'=>2,'close_by_return'=>true,'preferred_width'=>1500,'max_height'=>850));
    }
    private function spacingDef() {
        $spacing = new CbmlSpacing($this->base,$this->data);
        return array('name'=>'service_spacing','title'=>'Межплиточный интервал','kind'=>'combobox',
            'specific_def'=>array('initial_value'=>(string)$spacing->value(),
                'value_caption_pairs'=>array('0'=>'По умолчанию','2'=>'2','4'=>'4','6'=>'6','8'=>'8','10'=>'10'),
                'width'=>500,'apply_action'=>cbml_input('service_spacing'),'confirm_action'=>null),'params'=>null);
    }
    public function settings() { return cbml_open('access', 'Доступ к cbilling'); }
    public function accessView() {
        $defs = array(); $handler = new CbmlControlHandler();
        ControlFactory::add_label($defs, null, $this->key() === '' ? 'Введите ключ доступа cbilling.' : 'Ключ сохранён. Пустое поле оставляет его без изменений.');
        ControlFactory::add_text_field($defs, $handler, null, 'access_key', 'Ключ доступа', '',
            false, true, true, true, 1100, true, true);
        ControlFactory::add_vgap($defs, 500);
        ControlFactory::add_custom_button($defs, cbml_input('save_access'), 'save', null, 'Проверить и сохранить', 850);
        return $this->controls($defs);
    }
    private function categoryView($url) {
        $rows = $this->loadRows($url, array($url)); $items = array();
        foreach ($rows[0]['data']['items'] as $item) {
            $items[] = array('media_url' => $item['id'], 'caption' => $item['caption'],
                'view_item_params' => array('icon_path' => $item['icon_url']));
        }
        /* MovieListScreen's 7 x 2 poster view, using the same native fields. */
        $vp = array('num_cols' => 7, 'num_rows' => 2, 'paint_details' => false,
            'scroll_animation_enabled' => true, 'icon_selection_box_width' => 245,
            'icon_selection_box_height' => 365, 'icon_selection_box_dy' => -181.5,
            'content_box_x' => 90, 'content_box_width' => 1780,
            'content_box_padding_left' => 0, 'content_box_padding_right' => 20,
            'paint_path_box' => true, 'paint_widget' => true, 'paint_widget_background' => true,
            'paint_content_box_background' => false, 'paint_path_box_background' => false,
            'paint_details_box_background' => false, 'paint_help_line' => true,
            'optimize_full_screen_background' => true);
        $ip = array('item_padding_top' => 0, 'item_padding_bottom' => 0,
            'icon_valign' => VALIGN_CENTER, 'item_paint_caption' => false,
            'icon_width' => 217, 'icon_height' => 325, 'icon_scale_factor' => 1.0, 'icon_sel_scale_factor' => 1.1);
        return $this->wrapView('view_regular', array('view_params' => $vp,
            'base_view_item_params' => $ip, 'async_icon_loading' => true,
            'async_icon_loading_interrupt_enabled' => true,
            'not_loaded_view_item_params' => array('icon_path' => $this->poster('loading')),
            'load_failed_view_item_params' => array('icon_path' => $this->poster('missing')),
            'initial_range' => HD::create_regular_folder_range($items),
            'actions' => array('key_enter' => cbml_input('selected'), 'key_play' => cbml_input('selected')),
            'timer' => null));
    }
    public function view($url) {
        if ($url === 'access') return $this->accessView();
        if ($url === 'cbml_movies') { $this->startCatalog(); return $this->rows('movies'); }
        if ($url === 'cbml_series') { $this->startCatalog(); return $this->rows('series'); }
        if (preg_match('/^cat:(movies|series):[0-9]+:[0-9]+$/D', $url)) return $this->categoryView($url);
        if ($url !== '' && $url !== 'home') throw new Exception('FOLDER_UNKNOWN');
        $spacing = new CbmlSpacing($this->base,$this->data);
        return $this->controls(array(
            cbml_label($this->key() === '' ? 'Сначала укажите ключ доступа.' : 'Ключ доступа сохранён.'),
            cbml_button('information', 'Информация', cbml_input('information')),
            array('kind'=>'vgap','specific_def'=>array('vgap'=>16)),
            cbml_button('settings', 'Настройка доступа к cbilling', cbml_input('settings')),
            cbml_button('attach', 'Добавить Медиатеку', cbml_input('attach')),
            cbml_button('detach', 'Удалить Медиатеку', cbml_input('detach')),
            array('kind'=>'vgap','specific_def'=>array('vgap'=>48)),
            $this->spacingDef(),
            cbml_label($spacing->shared() ? 'Интервал общий с плагином «Иконки приложений».' : 'Интервал перед плиткой Медиатеки.'),
            array('kind'=>'vgap','specific_def'=>array('vgap'=>16)),
            cbml_button('safety_confirm', 'Безопасное отключение', cbml_input('safety_confirm'))));
    }
    public function prepare() {
        CbmlNative::prepare($this->base, $this->data, $this->root);
        $this->prepareDeadline = microtime(true) + 20;
        $this->saveEpf('movies'); $this->saveEpf('series');
        $this->prepareDeadline = 0;
        $servicesChanged = $this->services()->sync();
        $this->launchServiceGuard();
        return $servicesChanged;
    }

    private function saveEpf($tab)
    {
        $view = $this->rows($tab);
        $raw = json_encode($view);
        if ($raw === false) throw new Exception('EPF_ENCODE_FAILED');
        $id = 'cbml_' . $tab;
        $dirs = array($this->base . '/flashdata/plugins_epfs/' . CbmlMenu::PLUGIN,
            $this->base . '/tmp/plugins/' . CbmlMenu::PLUGIN . '/epfs');
        foreach ($dirs as $dir) {
            CbmlMenu::assertMutable($dir);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) throw new Exception('EPF_WRITE_FAILED');
            $path = $dir . '/' . $id . '.json';
            if (is_file($path) && @file_get_contents($path) === $raw) continue;
            if (@file_put_contents($path . '.tmp', $raw) !== strlen($raw)
                || !@rename($path . '.tmp', $path)) throw new Exception('EPF_WRITE_FAILED');
        }
    }

    private function refresh($text, $enable = true, $reloadTopmenu = true)
    {
        $post = cbml_action(PLUGIN_UPDATE_ROWS_MENU_ACTION_ID, array('reload_topmenu' => $reloadTopmenu,
            'post_action' => $text === null ? null : cbml_message($text)));
        foreach(array('movies_all','series_all') as $id) {
            $active=is_file($this->base.'/flashdata/plugins_epfs/'.CbmlMenu::PLUGIN.'/'.$id.'.json');
            $post=cbml_action(PLUGIN_UPDATE_EPF_MAPPING_ACTION_ID,
                array('epf_id'=>$id,'mapped_plugin_name'=>$active?CbmlMenu::PLUGIN:'',
                    'sync_epfs'=>true,'post_action'=>$post));
        }
        foreach (array('cbml_series', 'cbml_movies') as $id) $post = cbml_action(PLUGIN_UPDATE_EPF_MAPPING_ACTION_ID,
            array('epf_id' => $id, 'mapped_plugin_name' => $enable ? CbmlMenu::PLUGIN : '',
                'sync_epfs' => true, 'post_action' => $post));
        return $post;
    }

    private function popupTab($input) {
        foreach (array('selected_topmenu_item_id','parent_media_url','media_url','selected_row_id') as $key) {
            $value = cbml_get($input,$key,'');
            if (!is_string($value)) continue;
            if (preg_match('/(?:cbml_(movies|series)|cat:(movies|series):)/',(string)$value,$m))
                return !empty($m[1]) ? $m[1] : $m[2];
        }
        return 'movies';
    }
    private function servicePopup($input,$append) {
        if ($append) {
            $item = cbml_get($input,'selected_topmenu_item_id','');
            if(preg_match('/^plugin:'.CbmlMenu::PLUGIN.':(movies|series)_all$/D',$item,$match)) {
                unset($input['handler_id'],$input['control_id']);
                $input['selected_topmenu_item_id']='plugin:shell_ext:'.$match[1].'_all';
                $input['parent_media_url']=$match[1].'_all';
                return CbmlNative::shell('entry','topmenu_popup',$input);
            }
            if (!in_array($item,array('plugin:'.CbmlMenu::PLUGIN.':cbml_movies',
                'plugin:'.CbmlMenu::PLUGIN.':cbml_series'),true)) return null;
        }
        $this->services()->sync();
        $items = array(
            ActionFactory::get_menu_item('Настроить онлайн-сервисы…',
                CbmlNative::shell('controls_setup_extensions','configure_online_services',array('sel_srv_id'=>CbmlServices::ID)),
                'plugin_file://%shell_ext%/icons/setup_small.png'),
            ActionFactory::get_menu_item('Настроить список категорий…',
                cbml_input('edit_categories',array('tab'=>$this->popupTab($input)))));
        if (!$append) $items[] = ActionFactory::get_menu_item('Обновить',cbml_input('refresh_catalog'));
        $a = $append ? ActionFactory::add_menu_items($items) : ActionFactory::show_popup_menu($items);
        $a['plugin_name'] = CbmlMenu::PLUGIN; return $a;
    }
    private function editCategories($tab) {
        if (!in_array($tab,array('movies','series'),true)) throw new Exception('TAB_INVALID');
        $items = array(); $ids = array();
        foreach ($this->services()->groups($this->catalog(),$tab,false) as $id=>$group) {
            $ids[] = (string)$id;
            ActionFactory::add_gui_item($items,(string)$id,$group['name'],null,null);
        }
        if (!$items) return cbml_message('Каталог ещё загружается. Повторите после загрузки.');
        $a = ActionFactory::edit_list_config('cbml_'.$tab.'_categories','Настроить список категорий',
            $items,$ids,null,0,null,cbml_input('apply_categories'));
        $a['plugin_name'] = CbmlMenu::PLUGIN; return $a;
    }


    private function rowsInfo($input) {
        $item = cbml_get($input, 'item_id', '');
        if (!preg_match('/^movie:([0-9]{1,12})(?::[a-f0-9]{12}:[0-9]+)?$/D', $item, $m)) return null;
        $catalog = $this->catalog();
        $api = $this->api();
        $d = $api->cachedMovie($m[1]);
        if (!$d) { try { $d = $api->previewMovie($m[1]); } catch (Exception $ignored) { } }
        $full = (bool)$d;
        if (!$d) $d = cbml_get(cbml_get($catalog,'items',array()),$m[1],array());
        if (!$d) return null;
        $metadata = $full ? $this->metadata()->get($d) : $this->metadata()->cached($d);
        $defs = CbmlPreview::render($this->firmwareRoot(),$d,$metadata);
        $defaultBg = 'plugin_file://%shell_ext%/icons/bg0.jpg';
        $backgrounds = cbml_get($metadata,'imgBackdrops',array());
        $info = array('info_defs' => $defs, 'bg_url' => $backgrounds ? $backgrounds[0] : $defaultBg,
            'nl_bg_url' => $defaultBg, 'mask_url' => 'plugin_file://%shell_ext%/icons/mask.png',
            'bg_poster_mode' => false, 'playback_urls' => array());
        return cbml_action(PLUGIN_UPDATE_ROWS_INFO_ACTION_ID, array('info' => $info, 'post_action' => null));
    }
    private function clearCache() {
        $dir = $this->data . '/cache'; CbmlMenu::assertMutable($dir);
        $files = glob($dir . '/*.json'); if ($files === false) return;
        foreach ($files as $f) if (preg_match('/^[a-f0-9]{12}-[a-f0-9]{40}\.json$/D', basename($f))) { CbmlMenu::assertMutable($f); @unlink($f); }
    }
    private function enrichContinueInfo($input) {
        unset($input['cbml_refresh_movie_id']);
        $item=cbml_get($input,'item_id','');
        if(preg_match('/^icon:[0-9]+:[0-9]+:(m-cbml-[a-f0-9]{12}-[0-9]+)$/D',$item,$match)) {
            try {
                $api=$this->api();$id=CbmlNative::parseId($api->scope(),$match[1]);
                $movie=$api->cachedMovie($id);
                if($movie) {
                    $enriched=CbmlNative::enrich($this->base,$api->scope(),$id,$this->metadata()->get($movie));
                    if($enriched)$input['cbml_refresh_movie_id']=$enriched['id'];
                }
            } catch(Exception $ignored) { /* Retain native cached card while offline. */ }
        }
        return $input;
    }
    private function continueAction($input) {
        $id=cbml_get($input,'control_id');
        if ($id === 'continue_open') return CbmlContinue::open(cbml_get($input,'series',0));
        if ($id === 'continue_enter') return CbmlContinue::enter($input);
        if ($id === 'continue_all_tick') {
            $tab=cbml_get($input,'tab');
            if(!in_array($tab,array('movies','series'),true))return null;
            try{$this->services()->sync();}catch(Exception $e){return null;}
            $view=CbmlStore::read($this->base.'/flashdata/plugins_epfs/'.CbmlMenu::PLUGIN.'/'.$tab.'_all.json');
            $action=isset($view['data']['actions']['timer'])?$view['data']['actions']['timer']:array();
            $revision=isset($action['params']['revision'])?$action['params']['revision']:null;
            if($revision===cbml_get($input,'revision'))return null;
            return $this->refresh(null,$this->services()->enabled(),false);
        }
        $op='handle_user_input';
        $url=cbml_get($input,'cbml_continue_url',cbml_get($input,'parent_media_url'));
        $info=cbml_get($input,'native_control')==='plugin_rows_info_update';
        if ($id === 'continue_all_enter') {
            $op='all_enter';
            $url=(cbml_get($input,'series',0)?'series':'movies').'_all';
            $info=false;
        } else if ($id === 'continue_all_info') {
            $tab=cbml_get($input,'tab');
            if(!in_array($tab,array('movies','series'),true))return null;
            $op='all_info';$url=$tab.'_all';$info=true;
        }
        if($info)$input=$this->enrichContinueInfo($input);
        return CbmlContinue::run($this->base,$this->data,$this->root,$this->firmwareRoot(),$op,$input,$url);
    }
    public function playNative($input) {
        $api = $this->api(); $movie = json_decode(cbml_get($input, 'movie_str', ''), true);
        $mid = cbml_get($input, 'movie_id', cbml_get($movie, 'id', ''));
        $id = cbml_get($input,'resolved_id');
        if ($id === null) {
            try { $id = CbmlNative::parseId($api->scope(), $mid); }
            catch (Exception $e) {
                $matches = CbmlMatch::find($api,$movie);
                if (!$matches) return cbml_message('В Медиатеке cbilling не найдено точного совпадения по названию, году и типу материала.');
                if (count($matches) > 1) {
                    $menu = array();
                    foreach ($matches as $candidate) $menu[] = ActionFactory::get_menu_item(
                        $candidate['name'] . ' (' . cbml_get($candidate,'year','') . ')',
                        cbml_input('play_native',array('movie_id'=>$mid,'resolved_id'=>(string)$candidate['id'],
                            'chosen_s'=>cbml_get($input,'chosen_s',-1),'chosen_e'=>cbml_get($input,'chosen_e',-1))));
                    return ActionFactory::show_popup_menu($menu);
                }
                $id = (string)$matches[0]['id'];
            }
        }
        $d = $api->movie($id);
        $s = (int)cbml_get($input, 'chosen_s', cbml_get($input, 'wh_s', cbml_get($input, 'season', -1)));
        $e = (int)cbml_get($input, 'chosen_e', cbml_get($input, 'wh_e', cbml_get($input, 'episode', -1)));
        if(isset($input['wh_uid']) && preg_match('/^cbml_library:[a-zA-Z0-9-]+:(-?[0-9]+):(-?[0-9]+):[a-f0-9]+$/D',$input['wh_uid'],$resume)) {
            if(!isset($input['chosen_s']))$s=(int)$resume[1];
            if(!isset($input['chosen_e']))$e=(int)$resume[2];
        }
        if (isset($d['seasons']) && ($s < 0 || $e < 0)) {
            return CbmlNative::shell('entry', 'choose_season_episode', array(
                'movie_id' => $mid, 'result_action' => json_encode(cbml_input('play_native', array('movie_id' => $mid, 'resolved_id' => $id)))));
        }
        CbmlNative::selectFile($d, $s, $e); /* Validate the requested episode before returning a URL. */
        $cgi = cbml_get(DuneSystem::$properties, 'plugin_cgi_url', '');
        $port = parse_url($cgi, PHP_URL_PORT); if (!$port) $port = (int)getenv('HD_HTTP_LOCAL_PORT');
        $url = 'http://127.0.0.1' . ($port && $port !== 80 ? ':' . $port : '') . '/cgi-bin/plugins/' . CbmlMenu::PLUGIN . '/stream';
        $baseUrl = $url; $episodes = array(array('s' => $s, 'e' => $e));
        if (isset($d['seasons'])) {
            $episodes = array();
            foreach ($d['seasons'] as $season) if ((int)$season['number'] === $s)
                foreach (cbml_get($season, 'series', array()) as $ep) if (!empty($ep['files'][0]['url']))
                    $episodes[(int)$ep['number']] = array('s' => $s, 'e' => (int)$ep['number']);
            ksort($episodes, SORT_NUMERIC); $episodes = array_values($episodes);
        }
        $series = array(); $initial = 0;
        foreach ($episodes as $ep) {
            $sn = $ep['s']; $en = $ep['e'];
            if ($sn === $s && $en === $e) $initial = count($series);
            $url = $baseUrl . '?id=' . $id . '&scope=' . $api->scope() . '&s=' . $sn . '&e=' . $en;
            $uid = CbmlNative::SUPPLIER . ':' . $mid . ':' . $sn . ':' . $en . ':' . substr(sha1($id . ':' . $sn . ':' . $en), 0, 12);
            $series[] = array('name' => isset($d['seasons']) ? 'Сезон ' . $sn . ', серия ' . $en : $d['name'],
                'playback_url' => $url, 'playback_url_is_stream_url' => true, 'content_id' => $uid, 'recent_uid' => $uid,
                'mdb_info' => array('movie_id' => $mid, 'title' => $d['name'], 'icon_url' => cbml_get($d, 'poster', ''),
                    'series_type' => isset($d['seasons']) ? 1 : 0, 's' => $sn, 'e' => $en));
        }
        return cbml_action(PLUGIN_VOD_PLAY_ACTION_ID, array('vod_info' => array('id' => $mid, 'name' => $d['name'],
            'poster_url' => cbml_get($d, 'poster', ''), 'description' => cbml_get($d, 'description', ''),
            'series' => $series, 'initial_series_ndx' => $initial, 'initial_position_ms' => max(0,(int)cbml_get($input,'wh_pos',0))*1000,
            'recent_plugin' => CbmlMenu::PLUGIN, 'recent_action_params' => array('handler_id'=>'cbml',
                'control_id'=>'play_native','supplier_id'=>CbmlNative::SUPPLIER,
                'movie_id'=>$mid,'resolved_id'=>$id))));
    }
    public function input($input) {
        $id = cbml_get($input, 'control_id', 'open');
        if (in_array($id,array('continue_open','continue_enter','continue_all_tick',
            'continue_all_enter','continue_all_info','continue_input'),true)) return $this->continueAction($input);
        if ($id === 'access_key') $id = cbml_get($input, 'action_type') === 'confirm' ? 'validate_access' : 'save_access';
        if ($id === 'open') return cbml_open('home', 'cbilling Media Library');
        if ($id === 'settings') return $this->settings();
        if ($id === 'information') return $this->information();
        if ($id === 'service_spacing') {
            $value=cbml_get($input,'service_spacing');
            if(!is_string($value)||!in_array($value,array('0','2','4','6','8','10'),true))throw new Exception('SPACING_INVALID');
            $spacing=new CbmlSpacing($this->base,$this->data);$spacing->set((int)$value);
            $this->services()->sync();
            return $this->refresh('Межплиточный интервал сохранён.',$this->services()->enabled(),false);
        }
        if ($id === 'topmenu_popup') return $this->servicePopup($input,true);
        if ($id === 'service_popup') return $this->servicePopup($input,false);
        if ($id === 'edit_categories') return $this->editCategories(cbml_get($input,'tab','movies'));
        if ($id === 'apply_categories' || $id === 'refresh_catalog') {
            if ($id === 'refresh_catalog') $this->startCatalog();
            $this->prepare(); return $this->refresh(null,$this->services()->enabled());
        }
        if ($id === 'validate_access') {
            $key = trim((string)cbml_get($input, 'access_key', ''));
            if ($key === '') $key = $this->key();
            if (!preg_match('/^[A-Za-z0-9_-]{6,128}$/D', $key)) throw new Exception('KEY_REQUIRED');
            return cbml_action(STATUS_ACTION_ID, array('status' => 0));
        }
        if ($id === 'save_access') {
            $key = trim((string)cbml_get($input, 'access_key', '')); if ($key === '') $key = $this->key();
            $api = $this->api($key); $api->account(true);
            CbmlStore::write($this->data . '/access.json', array('key' => $key));
            $this->clearCache(); $this->prepare();
            return cbml_action(CLOSE_AND_RUN_ACTION_ID, array('post_action' => $this->refresh('Доступ подтверждён. Каталог cbilling подключён.')));
        }
        if ($id === 'clear_access') {
            CbmlStore::write($this->data . '/access.json', array('key' => '')); $this->clearCache(); $this->prepare();
            return $this->refresh('Сохранённый ключ удалён.');
        }
        if ($id === 'selected') {
            $item = '';
            foreach (array('selected_item_id', 'selected_media_url', 'item_id') as $field) {
                $value = cbml_get($input, $field); if (is_string($value) && $value !== '') { $item = $value; break; }
            }
            if ($item === '') {
                $header = cbml_get($input, 'selected_row_id', '');
                if (preg_match('/^cat:(movies|series):([0-9]+):[0-9]+$/D', $header,$hm)) { $g = $this->group($this->catalog(),$hm[1],$hm[2]); return cbml_open($header,$g['name']); }
                return null;
            }
            if ($item === 'settings') return $this->settings();
            if ($item === 'none') return null;
            if (preg_match('/^(page|browse):(cat:(movies|series):([0-9]+):[0-9]+)$/D', $item, $m)) {
                if ($m[1] === 'page') { $v = $this->categoryView($m[2]); $a = ActionFactory::update_regular_folder($v['data']['initial_range'],false,0); $a['plugin_name'] = CbmlMenu::PLUGIN; return $a; }
                $g = $this->group($this->catalog(),$m[3],$m[4]); return cbml_open($m[2],$g['name']);
            }
            if (!preg_match('/^movie:([0-9]{1,12})(?::[a-f0-9]{12}:[0-9]+)?$/D', $item, $m)) throw new Exception('ITEM_UNKNOWN');
            $api = $this->api(); $movie = $api->movie($m[1]);
            return CbmlNative::open($this->base,$api->scope(),$movie,$this->metadata()->get($movie));
        }
        if ($id === 'rows_info') { $this->startCatalog(); return $this->rowsInfo($input); }
        if ($id === 'catalog_tick') {
            $this->startCatalog(); $snapshot = $this->catalog();
            if ($this->key() === '') return null;
            $scope = $this->api()->scope();
            $state = CbmlStore::read(CbmlCatalog::statePath($this->data,$scope));
            $revision = $snapshot ? (string)$snapshot['built_at'] . ':' . cbml_get($snapshot,'revision',0) : cbml_get($state,'status','') . ':' . cbml_get($state,'pages',0);
            $marker = $this->data . '/published.json'; $published = CbmlStore::read($marker);
            if (cbml_get($published,'revision') === $revision && cbml_get($published,'scope') === $scope) return null;
            $this->prepare(); CbmlStore::write($marker,array('revision'=>$revision,'scope'=>$scope));
            return $this->refresh(null,true,false);
        }
        if ($id === 'play_native') return $this->playNative($input);
        if ($id === 'reload') { $this->clearCache(); $this->prepare(); return $this->refresh('Каталог обновлён.'); }
        if ($id === 'attach' || $id === 'detach' || $id === 'uninstall') {
            if ($id === 'uninstall') {
                $guard = $this->data.'/service_guard.enabled'; CbmlMenu::assertMutable($guard); @unlink($guard);
                $guardLock = @fopen($this->data.'/service_guard.lock','c');
                if ($guardLock && flock($guardLock,LOCK_EX)) { flock($guardLock,LOCK_UN); fclose($guardLock); }
            }
            $this->services()->choose($id === 'attach');
            $enable = $id === 'attach'; if ($enable) $this->prepare();
            $menu = new CbmlMenu($this->base, $this->data); $menu->apply($enable);
            $flag = $this->data . '/attached.flag';
            if ($enable) { if (@file_put_contents($flag, '1') === false) throw new Exception('STATE_WRITE_FAILED'); }
            elseif (is_file($flag)) @unlink($flag);
            $this->services()->sync($id === 'uninstall');
            if ($id === 'uninstall') {
                foreach (array($this->base . '/tmp/movie_suppliers/', $this->data . '/movie_suppliers/') as $dir) {
                    $f = $dir . CbmlNative::SUPPLIER; CbmlMenu::assertMutable($f); $sup = CbmlStore::read($f);
                    if (cbml_get($sup, 'plugin') === CbmlMenu::PLUGIN) @unlink($f);
                }
                $flag = $this->base . '/tmp/movie_suppliers_changed.flag'; CbmlMenu::assertMutable($flag); @touch($flag);
                return $this->refresh(null, false);
            }
            return cbml_action(PLUGIN_REFRESH_ENTRY_POINTS_ACTION_ID, array('post_action' =>
                $this->refresh($enable ? 'Сервис cbilling добавлен в «Фильмы» и «Сериалы».' : 'Сервис убран из вкладок.', $enable)));
        }
        if ($id === 'prepare' || $id === 'boot') {
            $changed = $this->prepare(); $enabled = $this->services()->enabled();
            $menu = new CbmlMenu($this->base, $this->data);
            if ($menu->apply($enabled) || $changed) return $this->refresh(null,$enabled);
            return cbml_action(STATUS_ACTION_ID, array('status' => 0));
        }
        return null;
    }

    public function call_plugin($json)
    {
        $ctx = json_decode($json, true);
        $out = array('op_id' => cbml_get($ctx, 'op_id'), 'has_data' => false,
            'is_error' => false, 'plugin_cookies' => cbml_get($ctx, 'plugin_cookies', (object)array()));
        try {
            $this->initPaths(); $this->launchServiceGuard();
            $op = cbml_get($ctx, 'op_type_code'); $in = cbml_get($ctx, 'input_data', array());
            $value = null; $type = null;
            $continueUrl=cbml_get($in,'media_url','');
            if(in_array($continueUrl,array('movies_all','series_all'),true) &&
                in_array($op,array('get_folder_view','get_next_folder_view'),true)) {
                $value=CbmlStore::read($this->base.'/flashdata/plugins_epfs/'.CbmlMenu::PLUGIN.'/'.$continueUrl.'.json');
                if(!$value)throw new Exception('CONTINUE_UNAVAILABLE');
                $type='plugin_folder_view';
            } elseif (CbmlContinue::owns($continueUrl) && in_array($op,array('get_folder_view',
                'get_next_folder_view','get_folder_rows','get_regular_folder_items'),true)) {
                $value=CbmlContinue::run($this->base,$this->data,$this->root,$this->firmwareRoot(),
                    $op,$in,$continueUrl);
                $type=$op==='get_folder_rows' ? 'plugin_folder_rows' :
                    ($op==='get_regular_folder_items' ? 'plugin_regular_folder_range' : 'plugin_folder_view');
            } elseif ($op === 'get_folder_view' || $op === 'get_next_folder_view') {
                $value = $this->view(cbml_get($in, 'media_url', 'home')); $type = 'plugin_folder_view';
            } elseif ($op === 'get_folder_rows') {
                $value = array('rows' => $this->loadRows(cbml_get($in, 'media_url', ''), cbml_get($in, 'row_ids', array()))); $type = 'plugin_folder_rows';
            } elseif ($op === 'handle_user_input') {
                $value = $this->input($in); $type = 'gui_action';
            } elseif ($op === 'get_vod_stream_url') {
                /* Playback URLs point to our loopback CGI and are already final. */
                throw new Exception('STREAM_CALLBACK_UNEXPECTED');
            }
            if ($value !== null) { $out['has_data'] = true; $out['data_type'] = $type; $out['data'] = $value; }
        } catch (Exception $e) {
            $code = $e->getMessage(); $this->safetyFailure = $code;
            if (!preg_match('/^[A-Z0-9_]+$/D', $code)) $code = 'INTERNAL_ERROR';
            if (function_exists('hd_print')) hd_print('CBML ' . $code);
            $out['is_error'] = true; $out['has_data'] = false;
            $messages = array('SPACING_INVALID'=>'Выберите интервал от 0 до 10 с шагом 2.', 'SPACING_PEER_UPDATE'=>'Обновите плагин «Иконки приложений» до версии 1.0.1 или новее.', 'SPACING_PEER_STATE'=>'Не удалось прочитать настройку плагина «Иконки приложений».', 'KEY_REQUIRED' => 'Укажите ключ доступа в настройках плагина.',
                'ACCESS_DENIED' => 'Ключ доступа не принят. Проверьте ключ и состояние пакета cbilling.',
                'VOD_NOT_ENABLED' => 'Медиатека недоступна для этого пакета cbilling.',
                'API_UNAVAILABLE' => 'Не удалось связаться с cbilling. Проверьте подключение и повторите попытку.',
                'API_BAD_RESPONSE' => 'Не удалось прочитать ответ cbilling. Повторите попытку позже.',
                'VIDEO_NOT_AVAILABLE' => 'Для выбранного фильма или серии нет доступного видео.',
                'CUSTOM_CARD_CONFLICT' => 'Эта карточка была изменена вне плагина. Автоматическое обновление остановлено.');
            $out['error_action'] = cbml_message(cbml_get($messages, $code, 'Не удалось выполнить действие. Повторите попытку.'));
        }
        return json_encode($out);
    }
}
DunePluginFw::$instance = new CbmlFw();
