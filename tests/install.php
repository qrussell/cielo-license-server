<?php
define('WP_INSTALLING', true);
$_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/';
require getenv('SITE').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
$r = wp_install('License Server Test', 'admin', 'admin@example.test', false, '', 'admin-pass-123');
echo "installed user ", $r['user_id'], "\n";
