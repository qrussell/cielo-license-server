<?php
/**
 * Plugin Name:       Cielo License Server
 * Plugin URI:        https://cielocloud.org/
 * Description:       License keys for your own WordPress plugins: free keys by email, paid keys from WooCommerce, one site at a time, a My licenses page for customers, and update downloads for licensed sites.
 * Version:           1.4.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Cielo Cloud Plugins
 * Author URI:        https://cielocloud.org/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cielo-license-server
 * Update URI:        false
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CLS_VERSION', '1.4.0' );
define( 'CLS_FILE', __FILE__ );

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-frontend.php';
require_once __DIR__ . '/includes/class-woo.php';
require_once __DIR__ . '/includes/class-privacy.php';
require_once __DIR__ . '/includes/class-signing.php';
require_once __DIR__ . '/includes/class-setup.php';
require_once __DIR__ . '/includes/class-claims.php';
require_once __DIR__ . '/includes/class-import.php';
require_once __DIR__ . '/includes/class-integrate.php';
require_once __DIR__ . '/includes/class-reminders.php';

CLS_Admin::init();
CLS_API::init();
CLS_Frontend::init();
CLS_Woo::init();
CLS_Privacy::init();
CLS_Setup::init();
CLS_Claims::init();
CLS_Import::init();
CLS_Integrate::init();
CLS_Reminders::init();

register_activation_hook(
	__FILE__,
	function () {
		CLS_Admin::register_post_type();
		cls_upgrade();
		flush_rewrite_rules();
	}
);
