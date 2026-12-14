<?php
require_once dirname(dirname(dirname(__FILE__))).'/safety.php';
if (!CbmlSafety::background(dirname(dirname(dirname(__FILE__))))) exit;
ini_set('display_errors', '0'); ini_set('log_errors', '0'); error_reporting(0); set_time_limit(0);
function cbml_get($a, $k, $d = null) { return is_array($a) && isset($a[$k]) ? $a[$k] : $d; }
$root = dirname(dirname(dirname(__FILE__)));
require_once $root . '/lib/menu.php'; require_once $root . '/lib/api.php';
require_once $root . '/lib/native.php'; require_once $root . '/lib/relay.php';
$base = rtrim((string)getenv('FS_PREFIX'), '/');
if ($base === '' && preg_match('~^(.*)/flashdata/plugins/~', $root, $m)) $base = $m[1];
CbmlRelay::serve($base . '/flashdata/plugins_data/' . CbmlMenu::PLUGIN, $_SERVER, $_GET);
