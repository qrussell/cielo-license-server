<?php
/**
 * The license server's own license (Quentin, 2026-12-19): on Cielo Cloud's own
 * store (licenses.cielocloud.org, or cielocloud.org, whose WordPress serves that
 * address too) it never needs one. On any other domain the product settings of
 * "cielo-license-server" on cielocloud.org decide, through the plugin's own SDK
 * copy: with "Features without a license: Work fully" (the default) nothing
 * changes; with "Need a license" a store without a valid license makes no new
 * licenses (no sign-ups, Get license, WooCommerce orders or Add license) until
 * one is added on its License page. Licenses it already made keep verifying and
 * updating, so its customers' sites never notice.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Self_License {

	/** This plugin's product slug on cielocloud.org. */
	const PRODUCT = 'cielo-license-server';

	/** Domains that never need a license: Cielo Cloud's own store. */
	const FREE_DOMAINS = array( 'licenses.cielocloud.org', 'cielocloud.org' );

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/** Whether this site is Cielo Cloud's own store. */
	public static function is_free_domain() {
		return in_array( cls_normalize_domain( home_url( '/' ) ), self::FREE_DOMAINS, true );
	}

	/**
	 * Whether making new licenses is switched off here: not Cielo Cloud's store,
	 * the store on cielocloud.org has said a license is needed, and there is none.
	 * A site that has never heard from cielocloud.org works fully.
	 */
	public static function locked() {
		if ( self::is_free_domain() || ! function_exists( 'cielo_license' ) ) {
			return false;
		}
		$client = cielo_license( self::PRODUCT );
		return $client && ! $client->features_unlocked();
	}

	/** Address of the plugin's License page (from its SDK). */
	public static function license_url() {
		return admin_url( 'options.php?page=' . self::PRODUCT . '-license' );
	}

	/** Tells the store's administrators, on every admin screen, why no new licenses are made. */
	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) || ! self::locked() ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Cielo License Server needs a license on this site to make new licenses (sign-ups, Get license, WooCommerce orders, Add license). Licenses it already made keep working.', 'cielo-license-server' ),
			esc_url( self::license_url() ),
			esc_html__( 'Add a license', 'cielo-license-server' )
		);
	}
}
