<?php
// Router for `php -S 127.0.0.1:8098 -t site router.php` (tests/server.sh starts it) (start it from the folder that holds site/).
$root='__ROOT__'; $path=parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && file_exists($root.$path) && !is_dir($root.$path)) return false;
if (is_dir($root.$path) && file_exists($root.rtrim($path,'/').'/index.php')) { require $root.rtrim($path,'/').'/index.php'; return; }
$_SERVER['SCRIPT_NAME']='/index.php'; require $root.'/index.php';
