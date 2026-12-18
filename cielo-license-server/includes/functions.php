<?php
/**
 * Licenses, products and shared helpers.
 *
 * A license is a `cielo_license` post:
 *   _license_key          CIELO-XXXXXXXXXXXXXXXXXXXX (unique)
 *   _license_plugin       product slug, or "all-access"
 *   _license_status       active | revoked | expired
 *   _license_expires      Y-m-d (updates through that day, UTC) or empty = lifetime
 *   _license_domains      array of domains (host, lower case, no "www.")
 *   _license_max_domains  int; missing = no limit (licenses made before 1.1.0)
 *   _license_email        owner's email
 *   _license_kind         free | paid | manual
 *   post_author           owner's user id (0 when unknown)
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---------- Products ---------- */

/**
 * Products this server licenses, keyed by slug. Set on Licenses > Settings.
 *
 * Each: name, repo (GitHub owner/name for update downloads), woo_product_id,
 * free_from / free_until (Y-m-d, empty = no free licenses), free_expires and
 * paid_expires (Y-m-d, a relative time such as "+1 year", or empty = lifetime),
 * max_domains (default 1), updates_end (Y-m-d: last day of support and updates,
 * announced at least a year ahead; empty = no end announced).
 *
 * @return array<string, array>
 */
function cls_products() {
	$saved    = get_option( 'cls_products', array() );
	$products = array();
	foreach ( is_array( $saved ) ? $saved : array() as $slug => $product ) {
		$products[ $slug ] = wp_parse_args(
			(array) $product,
			array(
				'name'           => $slug,
				'repo'           => '',
				'woo_product_id' => 0,
				'free_from'      => '',
				'free_until'     => '',
				'free_expires'   => '',
				'paid_expires'   => '',
				'max_domains'    => 1,
				'updates_end'    => '',
			)
		);
	}
	/**
	 * Filters the licensed products.
	 *
	 * @param array $products Products keyed by slug.
	 */
	return apply_filters( 'cls_products', $products );
}

function cls_product( $slug ) {
	$products = cls_products();
	return isset( $products[ $slug ] ) ? $products[ $slug ] : null;
}

/**
 * Turns a product's expiry rule into a date: '' (lifetime), a Y-m-d date, or a
 * relative time ("+1 year") counted from now.
 */
function cls_expiry_from_rule( $rule ) {
	$rule = trim( (string) $rule );
	if ( '' === $rule || 'lifetime' === $rule ) {
		return '';
	}
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $rule ) ) {
		return $rule;
	}
	$time = strtotime( $rule );
	return $time ? gmdate( 'Y-m-d', $time ) : '';
}

/** Days of notice required before support and updates for a product end. */
define( 'CLS_END_NOTICE_DAYS', 365 );

/** Whether support and updates for a product have ended (after its updates_end day, UTC). */
function cls_updates_ended( $product ) {
	return $product && '' !== $product['updates_end'] && cls_is_past( $product['updates_end'] );
}

/** The announced end of support and updates, as words, or ''. */
function cls_updates_end_text( $product ) {
	if ( ! $product || '' === $product['updates_end'] ) {
		return '';
	}
	/* translators: 1: store name, 2: product name, 3: date */
	return sprintf( __( '%1$s will stop support and updates for %2$s after %3$s. The plugin keeps working on your site.', 'cielo-license-server' ), cls_store_name(), $product['name'], date_i18n( get_option( 'date_format' ), strtotime( $product['updates_end'] . ' 12:00:00 UTC' ) ) );
}

/**
 * Emails every holder of a license for a product about the announced end date,
 * 50 at a time through WP-Cron, once per license.
 */
function cls_send_end_notices( $slug ) {
	$product = cls_product( $slug );
	if ( ! $product || '' === $product['updates_end'] ) {
		return;
	}
	$ids = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs in the background, 50 at a time.
				'relation' => 'AND',
				array(
					'key'     => '_license_plugin',
					'value'   => array( $slug, 'all-access' ),
					'compare' => 'IN',
				),
				array(
					'key'     => '_cls_end_notice',
					'value'   => $product['updates_end'],
					'compare' => '!=',
				),
			),
		)
	);
	$more = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'fields'         => 'ids',
			'post__not_in'   => $ids ? $ids : array( 0 ),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Licenses never notified (no _cls_end_notice yet).
				'relation' => 'AND',
				array(
					'key'     => '_license_plugin',
					'value'   => array( $slug, 'all-access' ),
					'compare' => 'IN',
				),
				array(
					'key'     => '_cls_end_notice',
					'compare' => 'NOT EXISTS',
				),
			),
		)
	);
	$batch = array_slice( array_merge( $ids, $more ), 0, 50 );
	foreach ( $batch as $id ) {
		$license = cls_license( $id );
		update_post_meta( $id, '_cls_end_notice', $product['updates_end'] );
		if ( '' === $license['email'] || 'revoked' === $license['status'] ) {
			continue;
		}
		/* translators: 1: product name, 2: store name */
		$subject = sprintf( __( 'Notice: %2$s will stop updates for %1$s', 'cielo-license-server' ), $product['name'], cls_store_name() );
		$body    = cls_updates_end_text( $product ) . "\n\n" . sprintf( /* translators: %s: license key */ __( 'Your license key: %s', 'cielo-license-server' ), $license['key'] ) . "\n" . cls_account_url() . "\n\n" . cls_terms_text();
		wp_mail( $license['email'], $subject, $body );
	}
	if ( count( $batch ) >= 50 ) {
		wp_schedule_single_event( time() + 60, 'cls_send_end_notices', array( $slug ) );
	}
}
add_action( 'cls_send_end_notices', 'cls_send_end_notices' );

/** Whether free licenses for a product can be claimed today (UTC). */
function cls_free_window_open( $product ) {
	if ( ! $product || '' === $product['free_from'] ) {
		return false;
	}
	$today = gmdate( 'Y-m-d' );
	return $today >= $product['free_from'] && ( '' === $product['free_until'] || $today <= $product['free_until'] );
}

/* ---------- Licenses ---------- */

/** A new key that no license has yet. */
function cls_new_key() {
	do {
		$key = 'CIELO-' . strtoupper( wp_generate_password( 20, false ) );
	} while ( cls_find_license( $key ) );
	return $key;
}

/** License post id for a key, or 0. Exact, case-sensitive match. */
function cls_find_license( $key ) {
	$key = (string) $key;
	if ( '' === $key || strlen( $key ) > 64 ) {
		return 0;
	}
	$ids = get_posts(
		array(
			'post_type'        => 'cielo_license',
			'post_status'      => 'any',
			'posts_per_page'   => 2,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true,
			'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Keys are looked up one at a time.
				array(
					'key'   => '_license_key',
					'value' => $key,
				),
			),
		)
	);
	foreach ( $ids as $id ) {
		if ( get_post_meta( $id, '_license_key', true ) === $key ) { // Meta compare may ignore case.
			return (int) $id;
		}
	}
	return 0;
}

/** A license as an array. */
function cls_license( $id ) {
	$domains = get_post_meta( $id, '_license_domains', true );
	$max     = get_post_meta( $id, '_license_max_domains', true );
	return array(
		'id'          => (int) $id,
		'key'         => (string) get_post_meta( $id, '_license_key', true ),
		'plugin'      => (string) get_post_meta( $id, '_license_plugin', true ),
		'status'      => (string) get_post_meta( $id, '_license_status', true ) ?: 'active',
		'expires'     => (string) get_post_meta( $id, '_license_expires', true ),
		'domains'     => is_array( $domains ) ? array_values( $domains ) : array(),
		'max_domains' => '' === $max ? 0 : max( 0, (int) $max ),
		'email'       => (string) get_post_meta( $id, '_license_email', true ),
		'kind'        => (string) get_post_meta( $id, '_license_kind', true ) ?: 'manual',
		'owner'       => (int) get_post_field( 'post_author', $id ),
	);
}

/**
 * Creates a license.
 *
 * @param array $args plugin, email, kind, expires, max_domains, owner, title.
 * @return int License post id, or 0.
 */
function cls_create_license( $args ) {
	$args = wp_parse_args(
		$args,
		array(
			'plugin'      => '',
			'email'       => '',
			'kind'        => 'manual',
			'expires'     => '',
			'max_domains' => 1,
			'owner'       => 0,
			'title'       => '',
		)
	);
	$id = wp_insert_post(
		array(
			'post_type'   => 'cielo_license',
			'post_status' => 'publish',
			'post_title'  => $args['title'] ? $args['title'] : $args['email'],
			'post_author' => (int) $args['owner'],
		)
	);
	if ( ! $id || is_wp_error( $id ) ) {
		return 0;
	}
	update_post_meta( $id, '_license_key', cls_new_key() );
	update_post_meta( $id, '_license_plugin', sanitize_key( $args['plugin'] ) );
	update_post_meta( $id, '_license_status', 'active' );
	update_post_meta( $id, '_license_email', strtolower( sanitize_email( $args['email'] ) ) );
	update_post_meta( $id, '_license_kind', $args['kind'] );
	update_post_meta( $id, '_license_max_domains', (int) $args['max_domains'] );
	update_post_meta( $id, '_license_domains', array() );
	if ( '' !== $args['expires'] ) {
		update_post_meta( $id, '_license_expires', $args['expires'] );
	}
	return (int) $id;
}

/** Licenses owned by a user (by owner id or by email), newest first. */
function cls_user_licenses( $user ) {
	$by_owner = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'author'         => (int) $user->ID,
			'posts_per_page' => 100,
			'fields'         => 'ids',
		)
	);
	$by_email = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'fields'         => 'ids',
			'meta_key'       => '_license_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => strtolower( $user->user_email ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	$ids = array_unique( array_merge( $by_owner, $by_email ) );
	rsort( $ids );
	return array_map( 'cls_license', $ids );
}

/** Whether a user may manage a license (its owner, or the account with its email). */
function cls_user_owns( $user, $license ) {
	return $user && $user->ID && ( (int) $license['owner'] === (int) $user->ID || ( '' !== $license['email'] && strtolower( $user->user_email ) === $license['email'] ) );
}

/** True when a Y-m-d end date is past (it counts through that day, UTC). */
function cls_is_past( $expires ) {
	if ( '' === (string) $expires || 'lifetime' === $expires ) {
		return false;
	}
	$time = strtotime( $expires . ' 23:59:59 UTC' );
	return false !== $time && $time < time();
}

/**
 * Domain as stored: host only, lower case, no "www.", port kept.
 * Accepts "https://www.Example.com/shop" or "example.com".
 */
function cls_normalize_domain( $domain ) {
	$domain = strtolower( trim( (string) $domain ) );
	if ( '' === $domain ) {
		return '';
	}
	if ( false === strpos( $domain, '://' ) ) {
		$domain = 'http://' . $domain;
	}
	$parts = wp_parse_url( $domain );
	$host  = isset( $parts['host'] ) ? $parts['host'] : '';
	if ( 0 === strpos( $host, 'www.' ) ) {
		$host = substr( $host, 4 );
	}
	if ( ! preg_match( '/^[a-z0-9.\-]{1,253}$/', $host ) ) {
		return '';
	}
	return $host . ( ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
}

/** Whether a license covers a product slug. */
function cls_license_covers( $license, $plugin ) {
	return '' === $plugin || $license['plugin'] === $plugin || 'all-access' === $license['plugin'];
}

/**
 * Counts a hit against a limit. True while under it.
 *
 * @param string $bucket Name, such as "api-<ip>".
 * @param int    $max    Hits allowed in the window.
 * @param int    $window Seconds.
 */
function cls_rate_limit( $bucket, $max, $window ) {
	$key   = 'cls_rl_' . md5( $bucket );
	$count = (int) get_transient( $key );
	if ( $count >= $max ) {
		return false;
	}
	set_transient( $key, $count + 1, $window );
	return true;
}

/** The visitor's IP address (REMOTE_ADDR only: forwarded headers can be forged). */
function cls_client_ip() {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/* ---------- Pages and emails ---------- */

/** Address of the page with [cielo_my_licenses]. */
function cls_account_url() {
	$url = (string) get_option( 'cls_account_url', '' );
	return $url ? $url : home_url( '/' );
}

/** Store name used in emails. */
function cls_store_name() {
	$name = (string) get_option( 'cls_store_name', '' );
	return $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
}

/**
 * License terms shown on the sign-up form, in license emails, on receipts and
 * on My licenses. Licenses > Settings can replace the text.
 */
function cls_terms_text() {
	$text = (string) get_option( 'cls_terms_text', '' );
	return $text ? $text : sprintf(
		/* translators: %s: store name */
		__( '"Lifetime updates" means updates for as long as %1$s offers them for that plugin. %1$s may stop support or updates for a plugin at its sole discretion, after giving license holders at least one year\'s notice by email and on their My licenses page. The plugin keeps working on your site either way.', 'cielo-license-server' ),
		cls_store_name()
	);
}

/** Words for an end date. */
function cls_expiry_text( $expires ) {
	if ( '' === (string) $expires ) {
		return __( 'Updates for life', 'cielo-license-server' );
	}
	/* translators: %s: date */
	return sprintf( __( 'Updates through %s', 'cielo-license-server' ), date_i18n( get_option( 'date_format' ), strtotime( $expires . ' 12:00:00 UTC' ) ) );
}

/** Emails a license's key to its owner. */
function cls_send_license_email( $license_id ) {
	$license = cls_license( $license_id );
	$product = cls_product( $license['plugin'] );
	$name    = $product ? $product['name'] : $license['plugin'];
	$store   = cls_store_name();
	/* translators: 1: product name, 2: store name */
	$subject = sprintf( __( 'Your %1$s license key from %2$s', 'cielo-license-server' ), $name, $store );
	$lines   = array(
		/* translators: %s: product name */
		sprintf( __( 'Here is your license for %s.', 'cielo-license-server' ), $name ),
		'',
		/* translators: %s: license key */
		sprintf( __( 'License key: %s', 'cielo-license-server' ), $license['key'] ),
		/* translators: %s: email address */
		sprintf( __( 'License email: %s', 'cielo-license-server' ), $license['email'] ),
		cls_expiry_text( $license['expires'] ),
		cls_updates_end_text( $product ),
		'',
		/* translators: %s: product name */
		sprintf( __( 'To activate it, open %s\'s settings page in WordPress, enter this email and key, and click Activate. A license works on one site at a time.', 'cielo-license-server' ), $name ),
		'',
		/* translators: %s: address of the My licenses page */
		sprintf( __( 'See your licenses, or free one from a site you no longer use: %s', 'cielo-license-server' ), cls_account_url() ),
		'',
		cls_terms_text(),
	);
	return wp_mail( $license['email'], $subject, implode( "\n", $lines ) );
}
