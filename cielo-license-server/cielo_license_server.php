<?php
/**
 * Plugin Name:       Cielo License Server
 * Plugin URI:        https://cielocloud.org/
 * Description:       License keys for your own WordPress plugins: free keys by email, paid keys from WooCommerce, one site at a time, a My licenses page for customers, and update downloads for licensed sites.
 * Version:           1.4.11
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Cielo Cloud Plugins
 * Author URI:        https://cielocloud.org/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cielo-license-server
 * Domain Path:       /languages
 * Update URI:        https://cielocloud.org/cielo-license-server
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CLS_VERSION', '1.4.11' );
define( 'CLS_FILE', __FILE__ );

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-same-site.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-frontend.php';
require_once __DIR__ . '/includes/class-theme.php';
require_once __DIR__ . '/includes/class-woo.php';
require_once __DIR__ . '/includes/class-privacy.php';
require_once __DIR__ . '/includes/class-signing.php';
require_once __DIR__ . '/includes/class-setup.php';
require_once __DIR__ . '/includes/class-claims.php';
require_once __DIR__ . '/includes/class-import.php';
require_once __DIR__ . '/includes/class-integrate.php';
require_once __DIR__ . '/includes/class-reminders.php';
require_once __DIR__ . '/includes/class-self-license.php';
require_once __DIR__ . '/includes/class-help.php';
require_once __DIR__ . '/includes/class-tabs.php';
require_once __DIR__ . '/includes/class-restore.php';
require_once __DIR__ . '/includes/class-audit.php';
require_once __DIR__ . '/includes/class-bulk.php';
require_once __DIR__ . '/includes/class-customer.php';
require_once __DIR__ . '/includes/class-csv.php';
require_once __DIR__ . '/includes/class-emails.php';
require_once __DIR__ . '/includes/class-health.php';
require_once __DIR__ . '/includes/class-admin-api.php';
require_once __DIR__ . '/includes/class-webhooks.php';
require_once __DIR__ . '/includes/class-trends.php';
require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-product-terms.php';
require_once __DIR__ . '/includes/class-closing.php';
require_once __DIR__ . '/includes/class-sites.php';
require_once __DIR__ . '/includes/class-signin.php';
require_once __DIR__ . '/includes/class-prices.php';
require_once __DIR__ . '/includes/class-switch.php';
require_once __DIR__ . '/includes/class-library.php';
require_once __DIR__ . '/includes/class-nodes.php';
require_once __DIR__ . '/includes/class-node.php';
require_once __DIR__ . '/includes/class-backup.php';
require_once __DIR__ . '/includes/class-offline.php';
require_once __DIR__ . '/includes/class-page-text.php';
require_once __DIR__ . '/includes/class-product-page.php';

CLS_Admin::init();
CLS_API::init();
CLS_Same_Site::init();
CLS_Frontend::init();
CLS_Theme::init();
CLS_Woo::init();
CLS_Privacy::init();
CLS_Setup::init();
CLS_Claims::init();
CLS_Import::init();
CLS_Integrate::init();
CLS_Reminders::init();
CLS_Self_License::init();
CLS_Help::init();
CLS_Tabs::init();
CLS_Restore::init();
CLS_Audit::init();
CLS_Bulk::init();
CLS_Customer::init();
CLS_Csv::init();
CLS_Emails::init();
CLS_Health::init();
CLS_Admin_API::init();
CLS_Webhooks::init();
CLS_Trends::init();
CLS_Store::init();
CLS_Product_Terms::init();
CLS_Closing::init();
CLS_Sites::init();
CLS_Signin::init();
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-cli.php';
	CLS_CLI::register();
}
CLS_Prices::init();
CLS_Switch::init();
CLS_Library::init();
CLS_Nodes::init();
CLS_Node::init();
CLS_Backup::init();
CLS_Offline::init();
CLS_Product_Page::init();

// Updates for this plugin itself: the release zip carries the SDK (sdk/), and
// cielo-license.json next to this file points it at cielocloud.org's store, which
// says where the update comes from (GitHub releases of qrussell/cielo-license-server).
// On Cielo Cloud's own store no license is needed and no License page is added;
// elsewhere the product's settings there decide (see class-self-license.php). A
// checkout of the repo has no sdk/ folder: no updates and never a license.
if ( is_readable( __DIR__ . '/sdk/cielo-license.php' ) ) {
	require_once __DIR__ . '/sdk/cielo-license.php';
	cielo_license_register( __FILE__, array( 'license_page' => ! CLS_Self_License::is_free_domain() ) );
}

// Translations: languages/cielo-license-server-<locale>.mo in this plugin, or in
// wp-content/languages/plugins/ (WordPress looks there first). The template is
// languages/cielo-license-server.pot, kept current by bin/make-pot.sh.
add_action(
	'init',
	function () {
		load_plugin_textdomain( 'cielo-license-server', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	},
	1
);

register_activation_hook(
	__FILE__,
	function () {
		CLS_Admin::register_post_type();
		cls_upgrade();
		flush_rewrite_rules();
	}
);

// Deactivated: stop the recurring background jobs. They are scheduled again on the
// first page load after the plugin is turned back on. One-off jobs (license end
// notices) are left to run if the plugin comes back in time. Licenses, settings
// and tables are kept; nothing is deleted.
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'cls_renewal_reminders' );
		wp_clear_scheduled_hook( 'cls_refresh_cloudflare_ranges' );
		wp_clear_scheduled_hook( 'cls_audit_purge' );
		wp_clear_scheduled_hook( 'cls_node_hourly' );
		wp_clear_scheduled_hook( 'cls_backup_copy' );
		wp_clear_scheduled_hook( 'cls_product_pages' );
	}
);
