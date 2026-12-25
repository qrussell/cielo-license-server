<?php
/**
 * Cielo License SDK: licenses and updates from a Cielo License Server, in one line.
 *
 * Put this folder (cielo-license/) in your plugin, put the cielo-license.json your
 * store's Licenses > Integrate page gives you next to your main plugin file, and add
 * to the main plugin file:
 *
 *     require_once __DIR__ . '/cielo-license/cielo-license.php';
 *     cielo_license_register( __FILE__ );
 *
 * That is all: a "License" link appears on the Plugins screen, updates come through
 * WordPress's own Dashboard > Updates, and the license is freed when the plugin is
 * deleted (see uninstall below). Nothing to rename: when several plugins ship this
 * folder, every copy registers here and only the newest copy's code is loaded.
 *
 * Premium features (listed in "premium_features" in cielo-license.json):
 *     if ( cielo_license_allowed( 'your-slug', 'export-pdf' ) ) { ... }
 *
 * A plugin with no free use ("closed_off" in cielo-license.json) also asks, after plugins_loaded:
 *     if ( cielo_license_stopped( 'your-slug' ) ) { return; }
 *
 * Optional:
 *     cielo_license( 'your-slug' )                 // The client, after plugins_loaded:
 *         ->includes( 'templates' )               //   what the license unlocks,
 *         ->is_active()                           //   whether a valid license is active here,
 *         ->render_box()                          //   the License box on your own page.
 *     cielo_license_register( __FILE__, array( 'license_page' => false ) )  // No License page of ours.
 *
 * In uninstall.php:
 *     require_once __DIR__ . '/cielo-license/cielo-license.php';
 *     cielo_license_uninstall( 'your-slug' );
 *
 * Keep this file small and its functions unchanged between versions: the first copy
 * WordPress loads defines them, whichever version it is. The work is done by the
 * newest copy's Cielo_License_SDK class.
 *
 * Needs WordPress 5.8+ and PHP 7.4+. License: GPLv2 or later.
 *
 * @package Cielo_License_SDK
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Register this copy. The newest version wins; a tie keeps the first one found.
if ( empty( $GLOBALS['cielo_license_sdk'] ) || ! is_array( $GLOBALS['cielo_license_sdk'] ) ) {
	$GLOBALS['cielo_license_sdk'] = array(
		'version' => '',
		'dir'     => '',
		'queue'   => array(),
		'booted'  => false,
	);
}
if ( version_compare( '1.2.7', $GLOBALS['cielo_license_sdk']['version'], '>' ) ) {
	$GLOBALS['cielo_license_sdk']['version'] = '1.2.7';
	$GLOBALS['cielo_license_sdk']['dir']     = __DIR__;
}

if ( ! function_exists( 'cielo_license_register' ) ) {
	/**
	 * Adds licensing to a plugin.
	 *
	 * @param string $file The plugin's main file (__FILE__ there).
	 * @param array  $args Optional settings; they override cielo-license.json next to $file.
	 *                     See Cielo_License_SDK::start() for the list.
	 */
	function cielo_license_register( $file, array $args = array() ) {
		$GLOBALS['cielo_license_sdk']['queue'][] = array( (string) $file, $args );
		if ( did_action( 'plugins_loaded' ) ) {
			// Registered late (the plugin is being activated, or in uninstall.php).
			cielo_license_sdk_boot();
		}
	}

	/**
	 * The license client for a product slug, or null before plugins_loaded or when
	 * the plugin did not register.
	 *
	 * @param string $product The product slug.
	 * @return Cielo_License_Client|null
	 */
	function cielo_license( $product ) {
		cielo_license_sdk_boot();
		return class_exists( 'Cielo_License_SDK', false ) ? Cielo_License_SDK::client( $product ) : null;
	}

	/**
	 * Frees this site's license for a product, for uninstall.php. Uses the settings
	 * the plugin registered with last time it ran.
	 *
	 * @param string $product The product slug.
	 */
	function cielo_license_uninstall( $product ) {
		cielo_license_sdk_boot();
		if ( class_exists( 'Cielo_License_SDK', false ) ) {
			Cielo_License_SDK::uninstall( $product );
		}
	}

	/** Loads the newest copy's code once, then starts every plugin registered so far. */
	function cielo_license_sdk_boot() {
		$sdk = &$GLOBALS['cielo_license_sdk'];
		if ( ! $sdk['booted'] ) {
			if ( ! did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) {
				return; // Too early: other plugins may still bring a newer copy.
			}
			$sdk['booted'] = true;
			if ( ! class_exists( 'Cielo_License_Client', false ) ) {
				require_once $sdk['dir'] . '/class-cielo-license-client.php';
			}
			if ( ! class_exists( 'Cielo_License_SDK', false ) ) {
				require_once $sdk['dir'] . '/class-cielo-license-sdk.php';
			}
		}
		while ( $sdk['queue'] ) {
			list( $file, $args ) = array_shift( $sdk['queue'] );
			Cielo_License_SDK::start( $file, $args );
		}
	}

	add_action( 'plugins_loaded', 'cielo_license_sdk_boot', 1 );
}

// On its own check: an older copy of this file (before 1.2.4) may have defined the functions above.
if ( ! function_exists( 'cielo_license_allowed' ) ) {
	/**
	 * Whether a premium feature may run on this site now. Ask at the point of use,
	 * every time, both where the feature is shown and where it runs: it reads the
	 * store's last signed answer, makes no request, and follows the store's settings
	 * without a release of the plugin.
	 *
	 * Yes while nothing says otherwise: before plugins_loaded, or for a plugin that
	 * did not register, there is no answer yet.
	 *
	 * @param string $product The product slug.
	 * @param string $feature A key from "premium_features" in cielo-license.json.
	 * @return bool
	 */
	function cielo_license_allowed( $product, $feature ) {
		$license = cielo_license( $product );
		if ( ! $license ) {
			return true;
		}
		// An older client class can be in use when another plugin loaded its own copy first.
		return method_exists( $license, 'allowed' ) ? $license->allowed( $feature ) : $license->features_unlocked();
	}
}

if ( ! function_exists( 'cielo_license_stopped' ) ) {
	/**
	 * Whether the whole plugin must stop on this site: its license or free trial
	 * has ended and the store's terms say the plugin then stops. Only for a plugin
	 * with no free use, which says what stopping means in "closed_off" in
	 * cielo-license.json; always false for any other. Ask on plugins_loaded
	 * (priority 2 or later) or after it, and keep a way to export or delete the
	 * site's data. No request.
	 *
	 * @param string $product The product slug.
	 * @return bool
	 */
	function cielo_license_stopped( $product ) {
		$license = cielo_license( $product );
		return $license && method_exists( $license, 'stopped' ) && $license->stopped();
	}
}
