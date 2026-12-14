<?php
/* Local tests only. Never packaged in the install ZIP. */
error_reporting(E_ALL | E_STRICT);
set_error_handler(function($no, $message, $file, $line) {
    if (error_reporting() & $no) throw new Exception('PHP warning: ' . $message . ' at ' . $line);
    return false;
});
class DunePluginFw { public static $instance; }
class DuneSystem { public static $properties; }
/* Small pinned API constant fixture: copied from the r25 API reference, not a UI emulator. */
require getenv('CBML_TEST_DUNE_API');
require getenv('CBML_TEST_HDUTILS');
require dirname(__FILE__) . '/../plugin/runtime.php';

$checks = 0;
function check($value, $name) {
    global $checks;
    if (!$value) throw new Exception('FAIL: ' . $name);
    ++$checks;
}
function validate_actions($node) {
    if (!is_array($node)) return;
    if (isset($node['handler_string_id'])) {
        $known = array(PLUGIN_HANDLE_USER_INPUT_ACTION_ID, PLUGIN_OPEN_FOLDER_ACTION_ID,
            ADD_MENU_ITEMS_ACTION_ID, EDIT_LIST_CONFIG_ACTION_ID, SHOW_DIALOG_ACTION_ID, CLOSE_DIALOG_AND_RUN_ACTION_ID, CLOSE_AND_RUN_ACTION_ID, COMPOSITE_ACTION_ID, PLUGIN_UPDATE_FOLDER_ACTION_ID, SHOW_POPUP_MENU_ACTION_ID, PLUGIN_UPDATE_ROWS_INFO_ACTION_ID, PLUGIN_VOD_PLAY_ACTION_ID,
            PLUGIN_UPDATE_EPF_MAPPING_ACTION_ID, PLUGIN_UPDATE_ROWS_MENU_ACTION_ID, PLUGIN_REFRESH_ENTRY_POINTS_ACTION_ID, STATUS_ACTION_ID);
        if (!in_array($node['handler_string_id'], $known, true))
            throw new Exception('UNKNOWN_NATIVE_ACTION');
        if ($node['handler_string_id'] === CLOSE_DIALOG_AND_RUN_ACTION_ID
            && (!isset($node['data']) || !array_key_exists('post_action', $node['data'])))
            throw new Exception('INVALID_CLOSE_DIALOG_DATA');
    }
    foreach ($node as $value) if (is_array($value)) validate_actions($value);
}
function read_doc($path) { return json_decode(file_get_contents($path), true); }
$tmp = str_replace('\\', '/', realpath(dirname(__FILE__) . '/../test-work'));
if (!$tmp) throw new Exception('Create test-work before running tests');
$base = $tmp . '/device'; $data = $tmp . '/data';
@mkdir($base . '/config', 0777, true);
@mkdir($base . '/flashdata/plugins_epfs', 0777, true); @mkdir($data, 0777, true);
$paths = array(); $originals = array();
foreach (array('movies', 'series') as $tab) {
    $paths[$tab] = $base . '/flashdata/plugins_epfs/rows_menu_config_' . $tab . '.json';
    $originals[$tab] = file_get_contents(dirname(__FILE__) . '/fixtures/rows_menu_config_' . $tab . '.json');
    file_put_contents($paths[$tab], $originals[$tab]);
}
$menu = new CbmlMenu($base, $data);
foreach (array($tmp . '/firmware', '/system/dunehd/firmware_ext',
    $tmp . '/data/../firmware_ext') as $forbidden) {
    $failed = false;
    try { new CbmlMenu($forbidden, $data); } catch (Exception $e) { $failed = true; }
    check($failed, 'reject firmware/system/traversal base before writes');
    $failed = false;
    try { new CbmlMenu($base, $forbidden); } catch (Exception $e) { $failed = true; }
    check($failed, 'reject firmware/system/traversal data path before writes');
}
check($menu->apply(true) === 2, 'attach both native tabs');
foreach ($paths as $tab => $file) {
    $old = json_decode($originals[$tab], true); $new = read_doc($file);
    check(array_slice($new['rows_menu_items'], 0, count($old['rows_menu_items'])) === $old['rows_menu_items'],
        'preserve ALL original items including Netflix: ' . $tab);
    $added = end($new['rows_menu_items']);
    check($added['epf_id'] === 'cbml_' . $tab && $added['name'] === CbmlMenu::PLUGIN,
        'entry points to separate plugin EPF: ' . $tab);
    check(!isset($added['plugin_action_id']), 'no action-only native item: ' . $tab);
}
$bytes = file_get_contents($paths['movies']);
check($menu->apply(true) === 0 && file_get_contents($paths['movies']) === $bytes, 'byte-idempotent attach');
$doc = read_doc($paths['movies']);
$foreign = array('type' => 'plugin', 'name' => 'another_plugin', 'epf_id' => 'another_catalog', 'caption' => 'new');
$doc['rows_menu_items'][] = $foreign; file_put_contents($paths['movies'], json_encode($doc));
check($menu->apply(false) === 2, 'detach both tabs');
$doc = read_doc($paths['movies']);
check(end($doc['rows_menu_items']) === $foreign, 'detach preserves later changes by other plugins');
check(file_get_contents($data . '/original_movies.json') === $originals['movies'], 'one-time original backup retained');
check($menu->apply(false) === 0, 'idempotent detach');

foreach (array('broken JSON', '{"rows_menu_items":{}}',
    '{"rows_menu_items":[{"type":"plugin","name":"bad","plugin_action_id":"open"}]}') as $bad) {
    file_put_contents($paths['movies'], $originals['movies']);
    file_put_contents($paths['series'], $bad); $failed = false;
    try { $menu->apply(true); } catch (Exception $e) { $failed = true; }
    check($failed && file_get_contents($paths['movies']) === $originals['movies']
        && file_get_contents($paths['series']) === $bad, 'invalid second menu causes zero changes');
}
foreach ($paths as $tab => $file) file_put_contents($file, $originals[$tab]);
class CbmlFailSecondCommit extends CbmlMenu {
    private $calls = 0;
    protected function commitFile($tmp, $target) {
        if (++$this->calls === 2) throw new Exception('INJECTED_COMMIT_FAILURE');
        parent::commitFile($tmp, $target);
    }
}
$fault = new CbmlFailSecondCommit($base, $data); $failed = false;
try { $fault->apply(true); } catch (Exception $e) { $failed = true; }
check($failed, 'second commit failure injected');
foreach ($paths as $tab => $file) check(file_get_contents($file) === $originals[$tab], 'rollback original bytes: ' . $tab);

DuneSystem::$properties = array('install_dir_path' => str_replace('\\', '/', realpath(dirname(__FILE__) . '/../plugin')),
    'data_dir_path' => $data, 'tmp_dir_path' => $tmp . '/tmp',
    'plugin_www_url' => 'http://127.0.0.1/plugins/' . CbmlMenu::PLUGIN . '/');
putenv('FS_PREFIX=' . $base);

require dirname(__FILE__) . '/../plugin/lib/relay.php';
class CbmlTestFw extends CbmlFw {
    protected function firmwareRoot() { return str_replace('\\', '/', getenv('CBML_TEST_FIRMWARE_ROOT')); }
    public static $fail = false;
    public static $launches = 0;
    protected function launchCatalogWorker() { ++self::$launches; }
    public function testApi() { return $this->api(); }
    public static $requests = array();
    protected function api($key = null) {
        $data = DuneSystem::$properties['data_dir_path'];
        if ($key === null) { $cfg = CbmlStore::read($data . '/access.json'); $key = cbml_get($cfg, 'key', ''); }
        return new CbmlApi($data, $key, function($path, $publicKey) {
            CbmlTestFw::$requests[] = $path;
            if (CbmlTestFw::$fail) throw new Exception('API_UNAVAILABLE');
            if ($publicKey !== null && $publicKey !== 'fixture-public') throw new Exception('ACCESS_DENIED');
            $fixtures = read_doc(dirname(__FILE__) . '/fixtures/api_responses.json');
            if (!isset($fixtures[$path])) throw new Exception('API_UNAVAILABLE');
            return $fixtures[$path];
        });
    }
}
$fw = new CbmlTestFw(); $opid = 0;
function call_fw($op, $input) {
    global $fw, $opid;
    $ret = json_decode($fw->call_plugin(json_encode(array('op_id' => (string)++$opid,
        'op_type_code' => $op, 'input_data' => $input, 'plugin_cookies' => (object)array()))), true);
    check($ret['op_id'] === (string)$opid && !$ret['is_error'], 'valid firmware response ' . $op);
    validate_actions($ret);
    check(true, 'nested actions use actual r25 API: ' . $op);
    check(strpos(json_encode($ret), 'fixture-public') === false && strpos(json_encode($ret), 'fixture-private-token') === false, 'no credentials in GUI: ' . $op);
    return $ret;
}
function must_fail($callback, $code) {
    $got = false; try { call_user_func($callback); } catch (Exception $e) { $got = $e->getMessage() === $code; }
    check($got, 'reject ' . $code);
}
call_fw('handle_user_input', array('control_id' => 'prepare'));
$regression = array('handler_string_id' => 'show_dialog', 'data' => array('defs' => array(
    array('specific_def' => array('push_action' => array('handler_string_id' => 'close_dialog'))))));
must_fail(function() use ($regression) { validate_actions($regression); }, 'UNKNOWN_NATIVE_ACTION');
$settings = call_fw('handle_user_input', array('control_id' => 'settings'));
check($settings['data']['handler_string_id'] === PLUGIN_OPEN_FOLDER_ACTION_ID && $settings['data']['data']['media_url'] === 'access', 'key editor opens a full native page');
$editor = call_fw('get_folder_view', array('media_url' => 'access'));
$defs = $editor['data']['data']['defs']; $field = $defs[1];
check($editor['data']['view_kind'] === 'view_controls' && $field['specific_def']['password'] && $field['specific_def']['initial_value'] === '', 'standard controls editor masks an empty key');
check($field['specific_def']['has_osk'] && $defs[2]['specific_def']['vgap'] >= 500, 'full native keyboard has reserved space');
check($field['specific_def']['confirm_action']['params']['action_type'] === 'confirm' && $field['specific_def']['apply_action']['params']['action_type'] === 'apply', 'stock ControlFactory confirm/apply contract');
$factoryReflection = new ReflectionClass('ControlFactory');
check(sha1_file($factoryReflection->getFileName()) === sha1_file(getenv('CBML_TEST_FIRMWARE_ROOT') . '/lib/control_factory.php'), 'tests execute actual firmware control factory');
$epf = read_doc($base . '/flashdata/plugins_epfs/' . CbmlMenu::PLUGIN . '/cbml_movies.json');
check($epf['data']['pane']['rows'][2]['data']['items'][0]['id'] === 'settings', 'first run prompts for access');
$save = call_fw('handle_user_input', array('control_id' => 'save_access', 'access_key' => 'fixture-public'));
check(cbml_get(read_doc($data . '/access.json'), 'key') === 'fixture-public', 'save access only after authentication');
check($save['data']['handler_string_id'] === CLOSE_AND_RUN_ACTION_ID, 'settings closes with supported action');
$editor = call_fw('get_folder_view', array('media_url' => 'access'));
check($editor['data']['data']['defs'][1]['specific_def']['initial_value'] === '', 'stored key is not returned on reopening');
$badSave = json_decode($fw->call_plugin(json_encode(array('op_type_code' => 'handle_user_input', 'input_data' => array('control_id' => 'save_access', 'access_key' => 'wrong-key')))), true);
check($badSave['is_error'] && cbml_get(read_doc($data . '/access.json'), 'key') === 'fixture-public', 'rejected key keeps working access');
check(strpos(json_encode($badSave), 'wrong-key') === false, 'rejected key not echoed');
check(CbmlMatch::normalize('Драма') !== CbmlMatch::normalize('Детектив'), 'distinct Cyrillic genre names remain distinct');
$snapshot = CbmlCatalog::build($fw->testApi());
$gid = (string)hexdec(substr(sha1(CbmlMatch::normalize('Драма')),0,7));
check($snapshot['tabs']['movies'][$gid]['items'] === array('101','102','100'), 'genre merges countries deduplicates and ranks ALL pages');
check(count($snapshot['tabs']['movies']) === 3, 'origin categories replaced by merged genres and new arrivals');
check($snapshot['tabs']['movies'][0]['items'][0] === '100', 'new arrivals ordered by added date');
check(!CbmlCatalog::due(array('attempt'=>100),86499) && CbmlCatalog::due(array('attempt'=>100),86500), 'catalog refresh boundary is exactly 24 hours');
check(strpos(json_encode($snapshot),'fixture-private-token') === false, 'snapshot excludes playback credentials');
for ($i=300; $i<330; ++$i) { $snapshot['items'][(string)$i] = array('id'=>$i,'name'=>'Постер '.$i,'poster'=>'https://images.invalid/poster.jpg'); $snapshot['tabs']['movies'][$gid]['items'][] = (string)$i; }
CbmlStore::write(CbmlCatalog::path($data,$fw->testApi()->scope()),$snapshot);
call_fw('handle_user_input',array('control_id'=>'prepare'));
call_fw('get_folder_view',array('media_url'=>'cbml_movies'));
call_fw('get_folder_view',array('media_url'=>'cbml_movies'));
check(CbmlTestFw::$launches === 1,'first access launches one worker per day');
$requestsBeforeTick = count(CbmlTestFw::$requests);
$tick = call_fw('handle_user_input',array('control_id'=>'catalog_tick'));
$action = $tick['data']; while (isset($action['data']['post_action'])) $action = $action['data']['post_action'];
check($action['data']['reload_topmenu'] === false, 'catalog publication preserves top-menu focus');
$tick = call_fw('handle_user_input',array('control_id'=>'catalog_tick'));
check(!$tick['has_data'] && count(CbmlTestFw::$requests) === $requestsBeforeTick && CbmlTestFw::$launches === 1, 'same-day access uses snapshot without another scan');
$beforeFailedBuild = file_get_contents(CbmlCatalog::path($data,$fw->testApi()->scope()));
$failingApi = new CbmlApi($data.'/failed-refresh','fixture-public',function($path,$key) { throw new Exception('API_UNAVAILABLE'); });
$refreshFailed = false; try { CbmlCatalog::build($failingApi); } catch (Exception $expected) { $refreshFailed = true; }
check($refreshFailed,'failed refresh is exercised without cached API answers');
check(file_get_contents(CbmlCatalog::path($data,$fw->testApi()->scope())) === $beforeFailedBuild, 'failed refresh never replaces complete snapshot');

$home = call_fw('get_folder_view',array('media_url'=>'home'));
$buttons = array(); foreach ($home['data']['data']['defs'] as $def) if ($def['kind'] === 'button') $buttons[] = $def['name'];
check($buttons === array('information','settings','attach','detach','safety_confirm'), 'information precedes unchanged access attach and detach actions');
$defs = $home['data']['data']['defs'];
check($defs[0]['specific_def']['caption']==='Ключ доступа сохранён.' && $defs[1]['name']==='information', 'key status then information button');
check($defs[2]['kind']==='vgap' && $defs[2]['specific_def']['vgap']===16, 'small gap before action group');
check($defs[3]['specific_def']['caption']==='Настройка доступа к cbilling' && $defs[4]['specific_def']['caption']==='Добавить Медиатеку' && $defs[5]['specific_def']['caption']==='Удалить Медиатеку', 'short action labels');
check($defs[6]['kind']==='vgap' && $defs[6]['specific_def']['vgap']===48 && $defs[7]['name']==='service_spacing', 'larger gap before spacing setting');
check(strpos(json_encode($home), '1.0.')===false, 'settings has no visible version');
$requestsBeforeInformation = count(CbmlTestFw::$requests); $launchesBeforeInformation = CbmlTestFw::$launches;
$keyBeforeInformation = file_get_contents($data.'/access.json');
$information = call_fw('handle_user_input',array('control_id'=>'information'));
$dialog = $information['data']['data'];
check($information['data']['handler_string_id']===SHOW_DIALOG_ACTION_ID && $dialog['title']==='Информация', 'information uses native dialog');
check($dialog['preferred_width']===1500 && $dialog['max_height']===850 && $dialog['defs'][0]['params']['max_lines']===18, 'information wraps within bounded screen');
$text = $dialog['defs'][0]['specific_def']['caption'];
check(count(explode("\n",$text))===4 && strpos($text,'действующая подписка')!==false && strpos($text,'Перед перепрошивкой Дуни')!==false, 'all four paragraphs present');
check($dialog['close_by_return'] && $dialog['initial_sel_ndx']===2 && $dialog['defs'][2]['specific_def']['caption']==='OK', 'OK focused and Back closes information');
check(count(CbmlTestFw::$requests)===$requestsBeforeInformation && CbmlTestFw::$launches===$launchesBeforeInformation && file_get_contents($data.'/access.json')===$keyBeforeInformation, 'information does not access API change credentials or start catalog');
foreach (array('movies' => 3, 'series' => 2) as $tab => $count) {
    $epf = read_doc($base . '/flashdata/plugins_epfs/' . CbmlMenu::PLUGIN . '/cbml_' . $tab . '.json');
    check($epf['view_kind'] === PLUGIN_FOLDER_VIEW_ROWS && $epf['data']['pane']['header_enabled'], 'native rows with left categories: ' . $tab);
    $rows = array(); foreach ($epf['data']['pane']['rows'] as $r) if ($r['type'] === 'row_regular') $rows[] = $r;
    $template = $epf['data']['pane']['regular_item_params_templates']['cbml_common'];
    foreach ($rows as $r) {
        check($r['inactive_height'] >= $template['inactive']['icon_height'] && $r['height'] >= $template['sel']['icon_height'], 'posters fit both inactive and selected rows');
        check($r['data']['item_params_template_id'] === 'cbml_common', 'rows reference native template in every state');
    }
    check($epf['data']['pane']['focus']['type'] === GCOMP_FOCUS_DEFAULT_CUT_IMAGE && $epf['data']['pane']['initial_focus_header'] === -1, 'same focus strategy as firmware catalog');
    check(count($rows) === $count, 'API categories split between tabs and adult restriction obeyed: ' . $tab);
    foreach ($rows as $row) check($row['title'] !== '' && $row['header_id'] !== '' && !isset($row['options']) && count($row['data']['items']) > 0, 'EPF contains actual items without a lazy-load dependency');
    $uniqueIds = array(); foreach ($rows as $r) foreach ($r['data']['items'] as $i) $uniqueIds[] = $i['id'];
    check(count($uniqueIds) === count(array_unique($uniqueIds)), 'each placement has a unique ID across all genres');
    check($epf['data']['pane']['screen_y2'] === 600, 'same selected-row geometry as device Netflix EPF');
}
$loaded = call_fw('get_folder_rows', array('media_url' => 'cbml_movies', 'row_ids' => array('cat:movies:' . $gid . ':1')));
check($loaded['data_type'] === 'plugin_folder_rows' && !isset($loaded['data']['rows'][0]['options']), 'r25 loading flag cleared by reply');
$items = $loaded['data']['rows'][0]['data']['items'];
check(strpos($items[0]['id'], 'movie:101:') === 0 && $items[count($items)-1]['id'] === 'browse:cat:movies:' . $gid . ':1', 'root row ends in open-category action rather than another API page');
$view = call_fw('get_folder_view', array('media_url' => 'cat:movies:' . $gid . ':2'));
check(count($view['data']['data']['initial_range']['items']) > 1, 'later page contains posts and a navigation control');
$pageAction = call_fw('handle_user_input', array('control_id'=>'selected','selected_media_url'=>'page:cat:movies:'.$gid.':2'));
check($pageAction['data']['handler_string_id'] === PLUGIN_UPDATE_FOLDER_ACTION_ID, 'pagination replaces contents without pushing breadcrumbs');
$categoryEnter = call_fw('handle_user_input', array('control_id' => 'selected', 'selected_row_id' => 'cat:movies:' . $gid . ':1'));
check($categoryEnter['data']['data']['media_url'] === 'cat:movies:' . $gid . ':1', 'Enter on category opens it instead of treating it as a film');
check($view['data']['view_kind'] === 'view_regular' && $view['data']['data']['view_params']['num_cols'] === 7, 'category opens stock-style poster grid');
$selectedFilmId = null;
foreach ($items as $item) if (strpos($item['id'],'movie:100:') === 0) $selectedFilmId = $item['id'];
check($selectedFilmId !== null,'fixture film has a placement ID');
$card = call_fw('handle_user_input', array('control_id' => 'selected', 'selected_item_id' => '', 'selected_media_url' => $selectedFilmId));

check($card['data']['handler_string_id'] === COMPOSITE_ACTION_ID && $card['data']['data']['actions'][0]['params']['control_id'] === 'update_on_movie_change', 'new native card clears custom_mdb cache');
$next = $card['data']['data']['actions'][1]; validate_actions($next);
check($next['plugin_name'] === 'shell_ext' && $next['params']['control_id'] === 'file_movie', 'open actual shell_ext MovieScreen');
$mid = $next['params']['movie_id'];
$doc = read_doc($base . '/flashdata/custom_mdb/user_movie/' . $mid . '.json');
check($doc['result']['duration'] === 110 && $doc['result']['type'] === 'single', 'native metadata duration remains in minutes');
check(!isset($doc['result']['files']) && strpos(json_encode($doc), 'fixture-private') === false, 'custom card never contains stream paths or tokens');
check(!isset($doc['result']['rating']) && strpos($doc['result']['description']['ru'], 'cbilling') !== false, 'provider rating is not falsely labelled IMDb');
$repeat = call_fw('handle_user_input', array('control_id' => 'selected', 'selected_item_id' => 'movie:100'));
check($repeat['data']['params']['control_id'] === 'file_movie', 'unchanged card avoids redundant cache reload');
$show = call_fw('handle_user_input', array('control_id' => 'selected', 'selected_item_id' => 'movie:200'));
$showmid = $show['data']['data']['actions'][1]; $showmid = $showmid['params']['movie_id'];
$doc = read_doc($base . '/flashdata/custom_mdb/user_movie/' . $showmid . '.json');
check(count($doc['result']['seasons']) === 2 && $doc['result']['seasons'][1]['episodes'][0]['number'] === 3, 'native seasons retain real episode numbering');
$epath=$base.'/flashdata/custom_mdb/user_movie/'.$showmid.'.json';$before=read_doc($epath);$escope=substr($showmid,7,12);
$meta=array('imgBackdrops'=>array('https://images.invalid/new-backdrop.jpg'));
$enriched=CbmlNative::enrich($base,$escope,'200',$meta);$after=read_doc($epath);
check($enriched['changed'] && $after['result']['imgBackdrops']===$meta['imgBackdrops'],'old owned history card receives available fanart');
check($after['result']['seasons']===$before['result']['seasons'] && $after['result']['suppliers']===$before['result']['suppliers'],'enrichment preserves episodes and playback publications');
$repeatEnrich=CbmlNative::enrich($base,$escope,'200',array());check(!$repeatEnrich['changed'] && read_doc($epath)===$after,'offline empty metadata never erases good fanart');
$dirty=$base.'/flashdata/plugins_data/'.CbmlMenu::PLUGIN.'/metadata_dirty/'.$showmid.'.json';
check(is_file($dirty),'enrichment marks native card cache for its next explicit open');
$reload=call_fw('handle_user_input',array('control_id'=>'selected','selected_item_id'=>'movie:200'));
check(isset($reload['data']['data']['actions'][0]['params']['control_id']) && $reload['data']['data']['actions'][0]['params']['control_id']==='update_on_movie_change' && !is_file($dirty),'next explicit card open performs native cache refresh once');
$again=call_fw('handle_user_input',array('control_id'=>'selected','selected_item_id'=>'movie:200'));
check(isset($again['data']['params']['control_id']) && $again['data']['params']['control_id']==='file_movie' && cbml_get(cbml_get(read_doc($epath),'result',array()),'imgBackdrops')===$meta['imgBackdrops'],'repeat open avoids reload and preserves cached fanart');
$foreign=$after;$foreign['result']['cdesc']['src']='plugin:other';CbmlStore::write($epath,$foreign,false);
check(CbmlNative::enrich($base,$escope,'200',$meta)===null && read_doc($epath)===$foreign,'foreign card is never modified');
$wrong=$after;$wrong['result']['id']='m-other';CbmlStore::write($epath,$wrong,false);
check(CbmlNative::enrich($base,$escope,'200',$meta)===null && read_doc($epath)===$wrong,'mismatched card identity is never modified');
CbmlStore::write($epath,$before,false);
$choose = call_fw('handle_user_input', array('control_id' => 'play_native', 'movie_str' => json_encode(array('id' => $showmid))));
check($choose['data']['plugin_name'] === 'shell_ext' && $choose['data']['params']['control_id'] === 'choose_season_episode', 'series uses native seasons chooser');
$play = call_fw('handle_user_input', array('control_id' => 'play_native', 'movie_id' => $showmid, 'chosen_s' => 2, 'chosen_e' => 3));
$vod = $play['data']['data']['vod_info']; $url = $vod['series'][0]['playback_url'];
check(count($vod['series']) === 2, 'season playlist supports automatic next episode');
$ep4 = call_fw('handle_user_input', array('control_id' => 'play_native', 'movie_id' => $showmid, 'chosen_s' => 2, 'chosen_e' => 4));
check($ep4['data']['data']['vod_info']['initial_series_ndx'] === 1, 'chosen episode sets correct playlist index');
check(strpos($url, 'http://127.0.0.1/') === 0 && strpos($url, '/cgi-bin/plugins/') !== false && strpos($url, '&s=2&e=3') !== false, 'loopback CGI selects season and episode');
check(strpos(json_encode($vod), 'media.invalid') === false && $vod['recent_plugin'] === CbmlMenu::PLUGIN && $vod['series'][0]['mdb_info']['movie_id'] === $showmid, 'native history identity without remote credentials');
check($vod['recent_action_params']['handler_id']==='cbml' && $vod['recent_action_params']['control_id']==='play_native','history saves an executable resume command');
$resumeInput=$vod['recent_action_params'];$resumeInput['wh_pos']=79;$resumeInput['wh_uid']='cbml_library:'.$showmid.':2:4:abcdef';$resumeInput['wh_e']=4;
$resumed=call_fw('handle_user_input',$resumeInput);
check($resumed['data']['data']['vod_info']['initial_series_ndx']===1,'history resumes current episode rather than original episode');
check($resumed['data']['data']['vod_info']['initial_position_ms']===79000,'history resume offset uses milliseconds');
$hover = call_fw('handle_user_input', array('control_id' => 'rows_info', 'item_id' => 'movie:100'));
check($hover['data']['data']['info']['playback_urls'] === array(), 'hover returns no automatic playback');
$moviePlay = call_fw('handle_user_input', array('control_id' => 'play_native', 'movie_id' => $mid));
check($moviePlay['data']['handler_string_id'] === PLUGIN_VOD_PLAY_ACTION_ID, 'movie uses built-in player');
$api = new CbmlApi($data, 'fixture-public', function($p, $key) { $f = read_doc(dirname(__FILE__) . '/fixtures/api_responses.json'); return $f[$p]; });
$d = $api->movie('200');
check(CbmlNative::selectFile($d, 2, 3) === '/vod/s2e3.mp4', 'episode resolves to its matching provider file');
must_fail(function() use ($d) { CbmlNative::selectFile($d, 2, 1); }, 'VIDEO_NOT_AVAILABLE');
must_fail(function() use ($api) { $api->streamUrl('//external.invalid/file'); }, 'STREAM_PATH_INVALID');
must_fail(function() use ($api) { $api->movie('../secret'); }, 'ITEM_UNKNOWN');
must_fail(function() use ($api) { CbmlNative::parseId($api->scope(), 'm-other-100'); }, 'ITEM_UNKNOWN');
$generic = call_fw('handle_user_input',array('control_id'=>'play_native','movie_str'=>json_encode(array('id'=>'native-mdb-film','title'=>'Проверочный фильм','year'=>2026,'series_type'=>0))));
check($generic['data']['data']['vod_info']['id'] === 'native-mdb-film', 'global-search playback keeps original Dune movie id');
check(strpos($generic['data']['data']['vod_info']['series'][0]['playback_url'],'id=100&') !== false, 'ordinary Dune card resolves to cbilling id');
$genericSeries = call_fw('handle_user_input',array('control_id'=>'play_native','movie_str'=>json_encode(array('id'=>'native-mdb-show','title'=>'Проверочный сериал','year'=>2026,'series_type'=>1)),'chosen_s'=>2,'chosen_e'=>3));
check(strpos($genericSeries['data']['data']['vod_info']['series'][0]['playback_url'],'s=2&e=3') !== false, 'global-search series keeps selected season and episode');
$fMovie = read_doc(dirname(__FILE__).'/fixtures/api_responses.json'); $fMovie = $fMovie['/video/100']['data'];
check(!CbmlMatch::compatible(array('title'=>'Проверочный фильм','year'=>2025,'series_type'=>0),$fMovie), 'different release year never plays a remake');
$aliasPlay = call_fw('handle_user_input',array('control_id'=>'play_native','movie_str'=>json_encode(array('id'=>'native-alias','title'=>'Нестандартный перевод','title_original'=>'Fixture movie','year'=>2026,'series_type'=>0))));
check(strpos($aliasPlay['data']['data']['vod_info']['series'][0]['playback_url'],'id=100&') !== false,'original title resolves even when absent from short search result');
$ambiguous = call_fw('handle_user_input',array('control_id'=>'play_native','movie_str'=>json_encode(array('id'=>'native-ambiguous','title'=>'Двойник','year'=>2026,'series_type'=>0))));
check($ambiguous['data']['handler_string_id'] === SHOW_POPUP_MENU_ACTION_ID && count($ambiguous['data']['data']['menu_items']) === 2,'two exact matches require user choice');
$wrongYear = call_fw('handle_user_input',array('control_id'=>'play_native','movie_str'=>json_encode(array('id'=>'native-remake','title'=>'Проверочный фильм','year'=>2025,'series_type'=>0))));
check($wrongYear['data']['handler_string_id'] === SHOW_DIALOG_ACTION_ID,'another release year never auto-plays');
$owned = read_doc($base . '/tmp/movie_suppliers/' . CbmlNative::SUPPLIER);
$bootstrap = file_get_contents(dirname(__FILE__).'/../plugin/bin/movie_suppliers_update.sh');
$supplierCode = file_get_contents(dirname(__FILE__).'/../plugin/bin/update_supplier.php');
check(strpos($bootstrap,'update_supplier.php') !== false && strpos($supplierCode,"'server_managed'=>false") !== false, 'guarded boot registration keeps generic-card support');
check(!$owned['server_managed'] && $owned['play_action']['plugin_name'] === CbmlMenu::PLUGIN, 'generic supplier visible on ordinary Dune search cards');
call_fw('handle_user_input', array('control_id' => 'reload'));
CbmlTestFw::$fail = true;
$failed = call_fw('get_folder_rows', array('media_url' => 'cbml_movies', 'row_ids' => array('cat:movies:1:3', 'unknown-row')));
check(count($failed['data']['rows']) === 2, 'all requested rows returned even on errors');
foreach ($failed['data']['rows'] as $r) check($r['type'] === 'row_regular' && !isset($r['options']), 'error terminates native loading loop');
CbmlTestFw::$fail = false;
$server = array('REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => 'GET', 'HTTP_RANGE' => 'bytes=100-199');
$q = array('id' => '200', 'scope' => $api->scope(), 's' => '2', 'e' => '3');
$r = CbmlRelay::requestParams($server, $q); check($r['range'] === 'bytes=100-199' && $r['s'] === 2, 'relay preserves seek range');
$external = $server; $external['REMOTE_ADDR'] = '192.168.1.20';
must_fail(function() use ($external, $q) { CbmlRelay::requestParams($external, $q); }, 'RELAY_FORBIDDEN');
$malformed = $server; $malformed['HTTP_RANGE'] = "bytes=0-1\r\nX-Leak: yes";
must_fail(function() use ($malformed, $q) { CbmlRelay::requestParams($malformed, $q); }, 'RELAY_RANGE_INVALID');
check(CbmlRelay::safeHeader("Content-Range: bytes 100-199/1000\r\n") === 'Content-Range: bytes 100-199/1000', 'forward content range');
check(CbmlRelay::safeHeader("Location: https://media.invalid/?token=fixture-private-token\r\n") === null, 'never expose upstream Location');
must_fail(function() { CbmlRelay::safeHeader("Content-Type: application/dash+xml\r\n"); }, 'STREAM_FORMAT_UNSUPPORTED');
foreach(array('movies','series') as $tab) {
    $forward=call_fw('handle_user_input',array('handler_id'=>'cbml','control_id'=>'topmenu_popup',
        'selected_topmenu_item_id'=>'plugin:'.CbmlMenu::PLUGIN.':'.$tab.'_all'));
    check($forward['data']['plugin_name']==='shell_ext' &&
        $forward['data']['params']['handler_id']==='entry' && $forward['data']['params']['control_id']==='topmenu_popup' &&
        $forward['data']['params']['selected_topmenu_item_id']==='plugin:shell_ext:'.$tab.'_all',
        'All tile uses the actual native popup handler: '.$tab);
}
$attach = call_fw('handle_user_input', array('control_id' => 'attach'));
check($attach['data']['handler_string_id'] === PLUGIN_REFRESH_ENTRY_POINTS_ACTION_ID, 'attach refreshes cached launcher artwork');
$chain = $attach['data']['data']['post_action'];
foreach (array('cbml_movies', 'cbml_series') as $id) {
    check($chain['data']['epf_id'] === $id && $chain['data']['mapped_plugin_name'] === CbmlMenu::PLUGIN, 'own EPF mapping: ' . $id); $chain = $chain['data']['post_action'];
}
foreach(array('series_all','movies_all') as $id) {
    check($chain['plugin_name']===CbmlMenu::PLUGIN && $chain['data']['epf_id']===$id && $chain['data']['mapped_plugin_name']==='',
        'unsupported fixture restores native All mapping: '.$id);
    $chain=$chain['data']['post_action'];
}
check($chain['handler_string_id'] === PLUGIN_UPDATE_ROWS_MENU_ACTION_ID, 'native tabs reload after attach');
call_fw('handle_user_input', array('control_id' => 'detach'));
foreach ($paths as $tab => $file) check(read_doc($file) === json_decode($originals[$tab], true), 'detach restores native entries: ' . $tab);
$validProps = DuneSystem::$properties; DuneSystem::$properties['data_dir_path'] = $base . '/firmware_ext/forbidden';
$blocked = json_decode($fw->call_plugin(json_encode(array('op_type_code' => 'handle_user_input', 'input_data' => array('control_id' => 'prepare')))), true);
check($blocked['is_error'] && !is_dir($base . '/firmware_ext'), 'firmware writes blocked before mkdir'); DuneSystem::$properties = $validProps;
call_fw('handle_user_input', array('control_id' => 'clear_access'));
check(cbml_get(read_doc($data . '/access.json'), 'key') === '' && count(glob($data . '/cache/*.json')) === 0, 'clear key also removes cached private session');
call_fw('handle_user_input', array('control_id' => 'uninstall'));
check(!is_file($base . '/tmp/movie_suppliers/' . CbmlNative::SUPPLIER), 'uninstall removes only own supplier');

class CbmlListFixture {
 public $calls = array(); public $fail = false;
 public function scope() { return 'list-fixture'; }
 public function categories($tab) { return array(array('id'=>$tab === 'movies' ? 1 : 2)); }
 public function genres($id) { return array('data'=>array(array('id'=>$id,'title'=>'Комедия'))); }
 public function category($id,$page) {
  $this->calls[] = $id . ':' . $page;
  if ($this->fail && $page === 2) throw new Exception('API_UNAVAILABLE');
  return array('meta'=>array('last_page'=>$id === 1 ? 2 : 1),'data'=>array(array('id'=>$id*100+$page,'name'=>'Fixture','rating'=>$page,'genres'=>array(array('id'=>$id)))));
 }
}
$listApi = new CbmlListFixture(); $previews = array();
$listSnapshot = CbmlCatalog::buildLists($listApi,function($p,$s) use (&$previews) { $previews[] = $s; });
check($listApi->calls === array('1:1','2:1','1:2'),'catalog reads lists round-robin without duplicate genre/video requests');
check(count($previews[0]['tabs']['series']['0']['items']) === 1 && !$previews[0]['complete'],'first preview contains both tabs before completion');
$comedy = (string)hexdec(substr(sha1(CbmlMatch::normalize('Комедия')),0,7));
check($listSnapshot['tabs']['movies'][$comedy]['items'] === array('102','101'),'embedded genres populate sorted merged categories');
check($listSnapshot['complete'] && count($listSnapshot['items']) === 3,'completed snapshot contains later pages');
$listApi->fail = true; $partial = null;
must_fail(function() use ($listApi,&$partial) { CbmlCatalog::buildLists($listApi,function($p,$s) use (&$partial) { $partial = $s; }); },'API_UNAVAILABLE');
check($partial && count($partial['items']) === 2,'first preview survives a later network error');


/* Native metadata integration: identity, cache, failure and playback isolation. */
$metaFilm = array('id'=>901,'name'=>'Метаданные','original_name'=>'Metadata fixture','year'=>2026,'rating'=>'9.9','files'=>array());
$record = array('id'=>str_repeat('a',24),'title'=>array('ru'=>'Метаданные','en'=>'Metadata fixture'),'year'=>2026,'type'=>'single',
 'sources'=>array('IMDB'=>'tt123456','Kinopoisk'=>'123456'),'rating'=>array('imdb'=>array('rating'=>'8.1'),'kp'=>array('rating'=>'7.7')),
 'imgBackdrops'=>array('https://images.invalid/fanart.jpg','javascript:bad'),
 'people'=>array(array('id'=>str_repeat('b',24),'type'=>0,'name'=>array('ru'=>'Актёр'),'role'=>array('ru'=>'Роль'),'imgPhoto'=>array('ru'=>'https://images.invalid/person.jpg'))),
 'suppliers'=>array('unwanted'=>array('private_token'=>'DO_NOT_CACHE_PROVIDER')));
$matched=CbmlMetadata::choose($metaFilm,array($record)); check($matched['id'] === $record['id'],'metadata matches title, year and type');
$remake=$record; $remake['year']=2025; check(CbmlMetadata::choose($metaFilm,array($remake)) === null,'metadata rejects another release year');
$showRecord=$record; $showRecord['type']='series'; check(CbmlMetadata::choose($metaFilm,array($showRecord)) === null,'metadata rejects movie/series collision');
$other=$record; $other['id']=str_repeat('c',24); $other['sources']['IMDB']='tt654321';
check(CbmlMetadata::choose($metaFilm,array($record,$other)) === null,'ambiguous same-name same-year metadata is rejected');
$timed=$metaFilm;$timed['time']=100;
$one=$record;$one['duration']=100;$two=$other;$two['duration']=30;
$chosen=CbmlMetadata::choose($timed,array($one,$two));check($chosen && $chosen['id']===$one['id'],'provider runtime disambiguates same-name same-year films');
$aux=$record;unset($aux['sources']['IMDB']);$aux['auxSources']=array('IMDB'=>'tt123456');
$chosen=CbmlMetadata::choose($metaFilm,array($record,$aux));check($chosen!==null,'auxiliary IMDb sign is part of metadata identity');
$duplicate=$record; $duplicate['id']=str_repeat('d',24); unset($duplicate['people'],$duplicate['imgBackdrops']);
$chosen=CbmlMetadata::choose($metaFilm,array($duplicate,$record)); check($chosen['id']===$record['id'],'same external identity prefers richer metadata');
$clean=CbmlMetadata::sanitize($record);
check(count($clean['imgBackdrops'])===1 && $clean['rating']['imdb']['rating']==='8.1' && $clean['rating']['kp']['rating']==='7.7','fanart and independent rating sources survive normalization');
check($clean['people'][0]['imgPhoto']['ru']==='https://images.invalid/person.jpg' && $clean['people'][0]['role']['ru']==='Роль','native people retain photos and roles');
check(strpos(json_encode($clean),'DO_NOT_CACHE_PROVIDER')===false,'provider credentials and publications never enter metadata cache');
check(CbmlMetadata::url('https://user:pass@images.invalid/a.jpg')==='' && CbmlMetadata::url('javascript:alert(1)')==='','unsafe image URLs rejected');
$many=$record; $many['people']=array();
for($i=0;$i<80;$i++) $many['people'][]=array('id'=>str_pad(dechex($i+10),24,'0',STR_PAD_LEFT),'type'=>0,'name'=>array('ru'=>'Actor '.$i));
$many['people'][]=array('id'=>str_repeat('e',24),'type'=>1,'name'=>array('ru'=>'Director'));
$bounded=CbmlMetadata::sanitize($many); check(count($bounded['people'])===41 && $bounded['people'][40]['type']===1,'actor limit does not discard directors at the end of response');
$world=$record;$world['people'][0]['imgPhoto']=array('ww'=>'https://images.invalid/world.jpg');$localized=CbmlMetadata::sanitize($world);check(isset($localized['people'][0]['imgPhoto']['ww']),'worldwide photo language is preserved');
$kpRecord=$record;$imdbRecord=$record;unset($kpRecord['rating']['imdb'],$imdbRecord['rating']['kp']);$kpRecord['id']=str_repeat('f',24);$combined=CbmlMetadata::choose($metaFilm,array($imdbRecord,$kpRecord));check(isset($combined['rating']['imdb'],$combined['rating']['kp']),'complementary ratings merge only for the same verified external identity');
check(CbmlMetadata::cleanTitle('Метаданные (4K HDR)')==='Метаданные','technical edition suffix is removed for metadata search');
$edition=$metaFilm;$edition['name']='Метаданные (4K HDR)';$edition['original_name']='Metadata fixture (4K HDR)';check(CbmlMetadata::choose($edition,array($record))!==null,'UHD edition matches metadata of the original film');
check(CbmlMetadata::cleanTitle('Название (Другая история)')==='Название (Другая история)','creative title parentheses are not discarded');
$metaDir=$tmp.'/metadata-fixtures'; $metaCalls=0; $offline=false;
$metaClient=new CbmlMetadata($base,$metaDir,function($payload) use (&$metaCalls,&$offline,$record){++$metaCalls;if($offline)throw new Exception('OFFLINE');return array('code'=>100,'result'=>array($record));});
$first=$metaClient->get($metaFilm); $again=$metaClient->get($metaFilm);
check($first===$again && $metaCalls===1,'reopening a card reuses disk metadata without a network request');
$expired=CbmlStore::read($metaClient->path($metaFilm));$expired['until']=time()-1;CbmlStore::write($metaClient->path($metaFilm),$expired);$offline=true;
check($metaClient->get($metaFilm)===$first && $metaCalls===2,'network outage preserves stale complete metadata');
check($metaClient->get($metaFilm)===$first && $metaCalls===2,'temporary failure has short retry backoff');
$missing=$metaFilm;$missing['name']='Другой фильм';$missing['original_name']='Other fixture';$offline=false;$none=$metaClient->get($missing);$before=$metaCalls;
check($none===array() && $metaClient->get($missing)===array() && $metaCalls===$before,'verified no-match is cached');
$enriched=CbmlNative::document('abcdef123456',$metaFilm,$clean);
check($enriched['result']['imgBackdrops']===$clean['imgBackdrops'] && $enriched['result']['people']===$clean['people'],'native movie card receives fanart and people');
check($enriched['result']['rating']['imdb']['rating']==='8.1' && $enriched['result']['rating']['kp']['rating']==='7.7','native card shows correctly attributed IMDb and Kinopoisk');
check(strpos($enriched['result']['description']['ru'],'Кинопоиск: 7.7')!==false && strpos($enriched['result']['description']['ru'],'IMDb: 8.1')!==false,'both ratings are visible in stock Description even when main page draws IMDb only');
check($enriched['result']['suppliers'][CbmlNative::SUPPLIER]['publications'][0]['id']==='901','metadata never replaces cbilling playback binding');
check(strpos(json_encode($enriched),'DO_NOT_CACHE_PROVIDER')===false && strpos($enriched['result']['description']['ru'],'Рейтинг cbilling')===false,'enriched card excludes unrelated suppliers and duplicate rating text');
$metaSeries=$metaFilm;$metaSeries['seasons']=array(array('number'=>3,'series'=>array(array('number'=>7))));
$enrichedSeries=CbmlNative::document('abcdef123456',$metaSeries,$clean);
check($enrichedSeries['result']['seasons'][0]['number']===3 && $enrichedSeries['result']['seasons'][0]['episodes'][0]['number']===7,'metadata preserves provider season and episode numbering');

$previewFilm=array('id'=>'901','name'=>'Командир','original_name'=>'Командир','year'=>2024,'country'=>'Russia',
 'time'=>144,'description'=>'Описание фильма','genres'=>array(array('title'=>'Боевик'),array('title'=>'Драма'),array('title'=>'История')));
$previewMeta=array('rating'=>array('imdb'=>array('rating'=>'6.2')),'people'=>array(
 array('type'=>1,'name'=>'Режиссёр'),array('type'=>0,'name'=>'Первый'),array('type'=>0,'name'=>'Второй'),
 array('type'=>0,'name'=>'Первый'),array('type'=>0,'name'=>'Третий'),array('type'=>0,'name'=>'Четвёртый')));
check(CbmlPreview::actors($previewFilm,$previewMeta)==='Первый, Второй, Третий','preview shows three unique actors in source billing order, excluding crew');
check(CbmlPreview::actors(array('actors'=>'Один, Два, Три, Четыре'),array())==='Один, Два, Три','provider actors are used when external metadata is unavailable');
check(CbmlPreview::facts($previewFilm,$previewMeta)==='2024 | Россия | Боевик, Драма | 2ч 24м | IMDb: 6.2','preview facts include country, first two genres, duration and correctly attributed IMDb');
$previewDefs=CbmlPreview::render(getenv('CBML_TEST_FIRMWARE_ROOT'),$previewFilm,$previewMeta);
$previewJson=json_encode($previewDefs); $previewChildren=$previewDefs[0]['specific_def']['children'];
$nativeTitle=$previewChildren[0]['specific_def']['children'][0]['specific_def'];
check($nativeTitle['font_size']===120 && $nativeTitle['min_font_size']===45 && $nativeTitle['max_num_lines']===2,'native renderer provides adaptive large title');
check($previewChildren[2]['specific_def']['text']==='Первый, Второй, Третий' && $previewChildren[2]['specific_def']['text_color']==='#FFFFFF40','native cast line is yellow immediately after facts');
check(strpos($previewJson,'info_ntitle')===false,'identical original title is not displayed twice');
$previewReflection=new ReflectionMethod('MovieHelper','do_get_info_children');
check(sha1_file($previewReflection->getFileName())===sha1_file(getenv('CBML_TEST_FIRMWARE_ROOT').'/movies/movie_helper.php'),'preview executes unmodified firmware MovieHelper renderer');
$manifest=simplexml_load_file(dirname(__FILE__).'/../plugin/dune_plugin.xml');
check((string)$manifest->version==='1.0.12' && (int)$manifest->version_index===1012,'release manifest is 1.0.12 with monotonic update index');
check((string)$manifest->check_update->schema==='2' && (string)$manifest->check_update->auto==='yes' && (string)$manifest->check_update->dont_ask_confirmations==='no','native automatic update check retains installation confirmation');
check(strpos((string)$manifest->check_update->url,'Juniperuscommunus/Mediateka_cbilling/main/update_info.xml')!==false,'update feed points only to the project repository');

echo 'PASS ' . $checks . " checks\n";
