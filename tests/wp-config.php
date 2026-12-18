<?php
define('DB_NAME','wp'); define('DB_USER',''); define('DB_PASSWORD',''); define('DB_HOST',''); define('DB_CHARSET','utf8'); define('DB_COLLATE','');
define('DB_PATH', __DIR__ . '/wp-content/database/wp.sqlite');
define('AUTH_KEY','t1');define('SECURE_AUTH_KEY','t2');define('LOGGED_IN_KEY','t3');define('NONCE_KEY','t4');define('AUTH_SALT','t5');define('SECURE_AUTH_SALT','t6');define('LOGGED_IN_SALT','t7');define('NONCE_SALT','t8');
$table_prefix='wp_'; define('WP_DEBUG',true); define('WP_DEBUG_LOG',true); define('WP_DEBUG_DISPLAY',false);
define('WP_HOME','http://localhost:8098'); define('WP_SITEURL','http://localhost:8098');
define('WP_ENVIRONMENT_TYPE','local'); define('DISABLE_WP_CRON', true); define('AUTOMATIC_UPDATER_DISABLED', true);
if(!defined('ABSPATH')) define('ABSPATH', __DIR__.'/');
require_once ABSPATH.'wp-settings.php';
