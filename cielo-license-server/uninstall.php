<?php
/**
 * Runs when the plugin is deleted (Plugins > Delete). Keeps everything unless
 * Licenses > Settings > "Remove all license data when the plugin is deleted" is
 * ticked; then removes licenses, their sites, reports, logs, settings, the
 * signing key kept in the database and scheduled tasks. WooCommerce orders and
 * products are left as they are.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! get_option( 'cls_remove_data', false ) ) {
	return;
}

global $wpdb;

foreach ( array( 'cls_renewal_reminders', 'cls_refresh_cloudflare_ranges', 'cls_audit_purge', 'cls_webhooks_send', 'cls_webhooks_purge', 'cls_license_ends', 'cls_trends_snapshot', 'cls_store_migrate', 'cls_node_hourly', 'cls_node_work', 'cls_backup_copy', 'cls_product_pages' ) as $cls_hook ) {
	wp_clear_scheduled_hook( $cls_hook );
}

// Licenses (posts and their meta), in batches.
do {
	$cls_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 200", 'cielo_license' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall.
	foreach ( $cls_ids as $cls_id ) {
		wp_delete_post( (int) $cls_id, true );
	}
} while ( $cls_ids );

// The library's files.
$cls_library = defined( 'CLS_LIBRARY_DIR' ) && CLS_LIBRARY_DIR ? untrailingslashit( CLS_LIBRARY_DIR ) : wp_upload_dir( null, false )['basedir'] . '/cls-library';
foreach ( is_dir( $cls_library ) ? array_merge( glob( $cls_library . '/*.bin' ), array( $cls_library . '/.htaccess', $cls_library . '/web.config', $cls_library . '/index.php', $cls_library . '/probe.txt' ) ) : array() as $cls_file ) {
	wp_delete_file( $cls_file );
}
if ( is_dir( $cls_library ) ) {
	@rmdir( $cls_library ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Stays when something else is in it.
}

// The product pages' copies of pictures. The pages stay, as other pages do.
$cls_pages = wp_upload_dir( null, false )['basedir'] . '/cls-product-pages';
foreach ( is_dir( $cls_pages ) ? glob( $cls_pages . '/*', GLOB_ONLYDIR ) : array() as $cls_dir ) {
	foreach ( glob( $cls_dir . '/*' ) as $cls_file ) {
		wp_delete_file( $cls_file );
	}
	@rmdir( $cls_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Stays when something else is in it.
}
if ( is_dir( $cls_pages ) ) {
	@rmdir( $cls_pages ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Stays when something else is in it.
}

// The plugin's own tables.
foreach ( array( 'cls_sites', 'cls_reports', 'cls_audit', 'cls_webhooks', 'cls_trends', 'cls_site_days', 'cls_installs', 'cls_licenses', 'cls_activations', 'cls_old_keys', 'cls_items', 'cls_item_downloads', 'cls_node_log', 'cls_node_queue' ) as $cls_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $wpdb->prefix . $cls_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Uninstall; a fixed table name.
}

// Settings, keys, logs and transients (cls_*), and the consent kept on accounts.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'cls_' ) . '%', $wpdb->esc_like( '_transient_cls_' ) . '%', $wpdb->esc_like( '_transient_timeout_cls_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key IN ( %s, %s, %s, %s )", 'cls_news_consent', 'cls_credit', 'cls_credit_log', 'cls_credit_order' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall.
wp_cache_flush();
