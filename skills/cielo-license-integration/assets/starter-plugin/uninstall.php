<?php
/**
 * Runs when the plugin is deleted: frees this site's license on the store.
 * The widgets stay in the database; delete them here only if your readme says so.
 *
 * @package Acme_Widgets
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_uninstall( 'acme-widgets' );
