<?php
/* Read the factory classes shipped with r25; do not copy or modify firmware. */
class CbmlFirmware {
    public static function load($root) {
        $files = array('rows_factory.php', 'gcomp_geom.php', 'gcomp_margins.php', 'gcomps_factory.php', 'control_factory.php', 'action_factory.php', 'user_input_handler_registry.php', 'user_input_handler.php');
        foreach ($files as $file) if (!is_file($root . '/lib/' . $file)) throw new Exception('FIRMWARE_UI_UNAVAILABLE');
        if (!class_exists('HD', false)) {
            $utils = function_exists('stream_resolve_include_path') ? stream_resolve_include_path('dunelib/utils.php') : false;
            if (!$utils) {
                foreach (array(dirname(dirname($root)) . '/php/include/dunelib/utils.php', '/firmware_ext/php/include/dunelib/utils.php') as $path)
                    if (is_file($path)) { $utils = $path; break; }
            }
            if (!$utils) throw new Exception('FIRMWARE_UI_UNAVAILABLE');
            require_once $utils;
        }
        $old = get_include_path(); set_include_path($root . PATH_SEPARATOR . $old);
        try {
            require_once $root . '/lib/rows_factory.php';
            require_once $root . '/lib/gcomps_factory.php';
            require_once $root . '/lib/control_factory.php';
            require_once $root . '/lib/user_input_handler_registry.php';
            require_once dirname(__FILE__) . '/control_adapter.php';
        } catch (Exception $e) { set_include_path($old); throw $e; }
        set_include_path($old);
    }
}
