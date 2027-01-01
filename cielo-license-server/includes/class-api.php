<?php
/**
 * REST API for client plugins: /wp-json/cielo-licenses/v1/...
 *
 * POST JSON { license_key, email, domain, plugin, version }. Every answer is
 * HTTP 200 with a `status` (429 when rate limited):
 *
 *   activate    valid | invalid | email_mismatch | wrong_plugin | revoked | expired | domain_limit (+ domain)
 *   deactivate  deactivated | not_active | (the same refusals)
 *   verify      valid | site_inactive | (the same refusals). Without `email` it keeps
 *               1.0.x behaviour for older clients: the domain is added if the
 *               license has room.
 *   update      verify's answer + new_version, package (the GitHub asset, the other
 *               host's zip, or for products set to "server" a signed link, 1 hour;
 *               none after the product's announced updates_end). Without a key:
 *               status no_license, and new_version / package as the product's
 *               "Sites without a license" setting allows.
 *   update answers that name no version, or one that may be old, say why in the
 *               unsigned update_note (see update_note())
 *   valid answers carry updates_end + notice once an end has been announced
 *   every answer for a known product carries its offers (see cls_product_offers():
 *               offers, unlicensed, buy_url), covered by the second signature
 *   download    GET ?l=&d=&e=&s= : redirects to the release zip ("server" products)
 *
 * See docs/API.md.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_API {

	const NS = 'cielo-licenses/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		foreach ( array( 'activate', 'deactivate', 'verify', 'update', 'event', 'catalog', 'fetch' ) as $action ) {
			register_rest_route(
				self::NS,
				'/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, $action ),
					'permission_callback' => '__return_true', // Public: client sites call it; the key and email are the proof.
				)
			);
		}
		register_rest_route(
			self::NS,
			'/update-many',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'update_many' ),
				'permission_callback' => '__return_true', // Public: each item's key and email are its proof.
			)
		);
		register_rest_route(
			self::NS,
			'/public-key',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'public_key' ),
				'permission_callback' => '__return_true', // Public: it is the public key.
			)
		);
		register_rest_route(
			self::NS,
			'/download',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'download' ),
				'permission_callback' => '__return_true', // Public: the signed link is the proof.
			)
		);
		register_rest_route(
			self::NS,
			'/item',
			array(
				'methods'             => 'GET',
				'callback'            => array( 'CLS_Library', 'send' ),
				'permission_callback' => '__return_true', // Public: the signed link is the proof.
			)
		);
	}

	/** The call being answered: action, site and plugin, for the signature. */
	/**
	 * The site's admin asked to check for updates now (client "fresh", SDK 1.2.3):
	 * the release is looked up again instead of from the hour's saved copy, at
	 * most once per release source every 5 minutes, so the flag can't be used to
	 * hammer GitHub or the release host.
	 */
	private static $fresh = false;

	/** Why the last release lookup found nothing: no_source, no_release or host_down, or ''. */
	private static $lookup = '';

	/** Whether to look a release up again now (see $fresh). */
	private static function refetch( $cache_key ) {
		if ( ! self::$fresh || get_transient( $cache_key . '_f' ) ) {
			return false;
		}
		set_transient( $cache_key . '_f', 1, 5 * MINUTE_IN_SECONDS );
		return true;
	}

	private static $call = array(
		'action' => '',
		'site'   => '',
		'plugin' => '',
	);

	/** When the license of this call was made (its site keeps the terms of that day), or 0. */
	private static $license_made = 0;

	/** An answer, signed (see CLS_Signing) when it answers a client call. */
	private static function answer( $data, $code = 200 ) {
		if ( '' !== self::$call['action'] && is_array( $data ) ) {
			$offers = cls_product_offers( self::$call['plugin'], self::$call['site'], self::$license_made, isset( $data['status'] ) ? (string) $data['status'] : '', isset( $data['expires'] ) ? (string) $data['expires'] : '' );
			if ( $offers ) {
				$data = array_merge( $data, $offers );
			}
			/**
			 * Filters a License API answer just before it is signed, so what is
			 * added is covered by the signature (only the fields CLS_Signing
			 * signs are; others travel unsigned). The status can't be changed here.
			 *
			 * @param array  $data   The answer.
			 * @param string $action The call: activate, deactivate, verify, update, ...
			 * @param string $site   The calling site's domain.
			 * @param string $plugin The product.
			 */
			$status = isset( $data['status'] ) ? $data['status'] : null;
			$data   = (array) apply_filters( 'cls_answer', $data, self::$call['action'], self::$call['site'], self::$call['plugin'] );
			if ( null !== $status ) {
				$data['status'] = $status;
			}
			$data = CLS_Signing::sign( $data, self::$call['action'], self::$call['site'], self::$call['plugin'] );
		}
		return new WP_REST_Response( $data, $code );
	}

	/** The answer when a limit is reached (HTTP 429). */
	private static function rate_limited() {
		return self::answer( array( 'status' => 'rate_limited', 'error' => __( 'Too many requests. Try again in a few minutes.', 'cielo-license-server' ) ), 429 );
	}

	/** Request fields, cleaned. Accepts JSON or form bodies. */
	private static function params( WP_REST_Request $request ) {
		$p = $request->get_json_params();
		if ( ! is_array( $p ) ) {
			$p = $request->get_body_params();
		}
		self::$fresh        = ! empty( $p['fresh'] );
		self::$license_made = 0;
		cls_request_context(
			array(
				'plugin'  => isset( $p['plugin'] ) ? sanitize_key( (string) $p['plugin'] ) : '',
				'version' => isset( $p['version'] ) ? sanitize_text_field( (string) $p['version'] ) : '',
			)
		);
		$out = array(
			'key'     => isset( $p['license_key'] ) ? preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $p['license_key'] ) : '',
			'email'   => isset( $p['email'] ) ? strtolower( sanitize_email( (string) $p['email'] ) ) : null,
			'domain'  => isset( $p['domain'] ) ? cls_normalize_domain( (string) $p['domain'] ) : '',
			// Calls without "plugin" (1.0.x clients) are for the product set as
			// "Product for older clients", so other products' keys are refused.
			'plugin'  => isset( $p['plugin'] ) && '' !== $p['plugin'] ? sanitize_key( (string) $p['plugin'] ) : (string) get_option( 'cls_legacy_product', '' ),
			'version' => isset( $p['version'] ) ? sanitize_text_field( (string) $p['version'] ) : '',
			// activate only: "move" frees the license's other sites first; "staging" marks a test copy.
			'mode'    => isset( $p['mode'] ) && in_array( $p['mode'], array( 'move', 'staging' ), true ) ? $p['mode'] : '',
			// The main site of the multisite network the plugin is network-activated on (SDK 1.2.2).
			'network' => isset( $p['network'] ) ? cls_normalize_domain( (string) $p['network'] ) : '',
			// update only: the site's system report (SDK 1.1.2 and later), kept per site.
			'report'  => isset( $p['report'] ) ? cls_clean_report( $p['report'] ) : null,
		);
		$route      = explode( '/', untrailingslashit( $request->get_route() ) );
		self::$call = array(
			'action' => sanitize_key( (string) end( $route ) ),
			'site'   => $out['domain'],
			'plugin' => $out['plugin'],
		);
		if ( $out['report'] && 'full' === $out['report']['level'] ) {
			// The SDK version the plugin ships (1.2.4 and later): part of the full report.
			$out['report']['sdk'] = isset( $p['sdk'] ) && is_string( $p['sdk'] ) && preg_match( '/^[0-9]{1,4}(\.[0-9]{1,4}){1,3}$/', $p['sdk'] ) ? $p['sdk'] : '';
		}
		return $out;
	}

	/**
	 * Finds and checks a license. Returns [license, null] or [null, refusal].
	 *
	 * @param array $p      Cleaned params.
	 * @param bool  $strict Email required (all new clients).
	 */
	private static function check( $p, $strict = true ) {
		$limits = cls_rate_limits();
		$ip     = cls_client_ip();
		// Unknown keys are counted apart: 30 an hour from one address, then wait.
		if ( cls_rate_limited( 'miss-' . $ip, $limits['miss'] ) ) {
			return array( null, self::rate_limited() );
		}
		// Limits per site and per key as well as per address, so one busy or
		// misbehaving site or key never holds off anyone else.
		if ( '' !== $p['domain'] && ! cls_rate_limit( 'site-' . $p['domain'], $limits['site'], $limits['window'] ) ) {
			return array( null, self::rate_limited() );
		}
		if ( CLS_Sites::blocked( $p['domain'] ) && 'deactivate' !== self::$call['action'] ) {
			return array( null, self::answer( array( 'status' => 'site_blocked', 'error' => __( 'This store does not serve this site. Please contact the store.', 'cielo-license-server' ) ) ) );
		}
		$id = cls_find_license( $p['key'] );
		if ( ! $id ) {
			$replaced = cls_find_replaced_key( $p['key'] );
			if ( $replaced ) {
				// A key that was replaced (Issue a new key): say so, without the new key.
				if ( ! cls_rate_limit( 'api-known-' . $ip, $limits['ip_known'], $limits['window'] ) || ! cls_rate_limit( 'key-' . $replaced['id'], $limits['key'], $limits['window'] ) ) {
					return array( null, self::rate_limited() );
				}
				return array(
					null,
					self::answer(
						array(
							'status' => 'replaced',
							'until'  => gmdate( 'Y-m-d', $replaced['until'] ),
							'error'  => __( 'This license key was replaced by a new one. Enter the new key from your license email or My licenses.', 'cielo-license-server' ),
						)
					),
				);
			}
			if ( ! cls_rate_limit( 'api-' . $ip, $limits['ip'], $limits['window'] ) ) {
				return array( null, self::rate_limited() );
			}
			cls_rate_limit( 'miss-' . $ip, $limits['miss'], HOUR_IN_SECONDS );
			return array( null, self::answer( array( 'status' => 'invalid', 'error' => __( 'License key not found.', 'cielo-license-server' ) ) ) );
		}
		// A known key: managed hosts send many sites from one address, so the
		// per-address limit is higher here and the per-key limit does the work.
		if ( ! cls_rate_limit( 'api-known-' . $ip, $limits['ip_known'], $limits['window'] ) || ! cls_rate_limit( 'key-' . $id, $limits['key'], $limits['window'] ) ) {
			return array( null, self::rate_limited() );
		}
		$license = cls_license( $id );
		if ( ( $strict || null !== $p['email'] ) && ( null === $p['email'] || '' === $license['email'] || $license['email'] !== $p['email'] ) ) {
			return array( null, self::answer( array( 'status' => 'email_mismatch', 'error' => __( 'This key belongs to a different email address.', 'cielo-license-server' ) ) ) );
		}
		self::$license_made = (int) get_post_time( 'U', true, $id );
		if ( ! cls_license_covers( $license, $p['plugin'] ) ) {
			self::$license_made = 0;
			return array( null, self::answer( array( 'status' => 'wrong_plugin', 'error' => __( 'This key is for a different plugin.', 'cielo-license-server' ) ) ) );
		}
		if ( 'revoked' === $license['status'] ) {
			return array( null, self::answer( array( 'status' => 'revoked', 'error' => __( 'License has been revoked.', 'cielo-license-server' ) ) ) );
		}
		if ( cls_is_past( $license['expires'] ) || ( 'expired' === $license['status'] && '' === $license['expires'] ) ) {
			if ( 'expired' !== $license['status'] ) {
				update_post_meta( $id, '_license_status', 'expired' );
			}
			return array( null, self::answer( array( 'status' => 'expired', 'expires' => $license['expires'], 'error' => __( 'License has expired.', 'cielo-license-server' ) ) ) );
		}
		return array( $license, null );
	}

	private static function valid( $license, $plugin = '' ) {
		$out     = array(
			'status'   => 'valid',
			'expires'  => '' === $license['expires'] ? 'lifetime' : $license['expires'],
			'plugin'   => $license['plugin'],
			'plan'     => $license['plan'],
			// What this license unlocks: updates, templates, addons (comma-separated).
			'includes' => implode( ',', cls_license_includes( $license ) ),
		);
		$product = cls_product( $plugin ? $plugin : $license['plugin'] );
		if ( $product && '' !== $product['updates_end'] ) {
			// Announced end of support and updates (at least a year ahead).
			$out['updates_end'] = $product['updates_end'];
			$out['notice']      = cls_updates_end_text( $product );
		}
		return $out;
	}

	/**
	 * Adds a domain if the license has room. Returns null or a domain_limit answer.
	 *
	 * @param string $network The network's main site when the plugin is network-activated, or ''.
	 * @param bool   $seen    Whether the site itself is asking, so this is its check-in (not for an offline key).
	 */
	public static function add_domain( $license, $domain, $network = '', $seen = true ) {
		if ( in_array( $domain, $license['domains'], true ) ) {
			if ( $seen ) {
				cls_mark_seen( $license['id'], $domain );
			}
			return null;
		}
		// Subsites of a network count once when the product says so (the default).
		$product  = cls_product( $license['plugin'] );
		$networks = cls_license_networks( $license['id'] );
		if ( '' !== $network && $network !== $domain && ( ! $product || 'network' === $product['multisite'] ) && cls_network_has_room( $networks, $domain, $network ) ) {
			$networks[ $domain ] = $network;
		} else {
			$network = '';
		}
		// Local and test sites (localhost, .local, .test, private IPs) never use up the limit.
		$counted = cls_counted_domains( $license['domains'], $networks );
		$key     = '' !== $network ? $network : $domain;
		if ( ! cls_is_dev_domain( $domain ) && ! in_array( $key, $counted, true ) && $license['max_domains'] > 0 && count( $counted ) >= $license['max_domains'] ) {
			return self::answer(
				array(
					'status' => 'domain_limit',
					'domain' => implode( ', ', $counted ),
					'error'  => __( 'This license is active on another site. Deactivate it there first, or free it under My licenses.', 'cielo-license-server' ),
				)
			);
		}
		if ( CLS_Store::live() ) {
			// One row insert, checked again against every row then present: two
			// requests can't both take the last free site.
			$max  = $license['max_domains'];
			$done = CLS_Store::add_site(
				$license['id'],
				$domain,
				$network,
				function ( $sites, $networks ) use ( $domain, $max ) {
					if ( cls_is_dev_domain( $domain ) || $max <= 0 ) {
						return true;
					}
					$counted = cls_counted_domains( $sites, $networks );
					return count( $counted ) <= $max;
				}
			);
			if ( 'exists' === $done ) {
				if ( $seen ) {
					cls_mark_seen( $license['id'], $domain );
				}
				return null;
			}
			if ( 'full' === $done ) {
				return self::answer(
					array(
						'status' => 'domain_limit',
						'domain' => implode( ', ', array_diff( $counted, array( $key ) ) ),
						'error'  => __( 'This license is active on another site. Deactivate it there first, or free it under My licenses.', 'cielo-license-server' ),
					)
				);
			}
		} else {
			$license['domains'][] = $domain;
			update_post_meta( $license['id'], '_license_domains', $license['domains'] );
			if ( '' !== $network ) {
				update_post_meta( $license['id'], '_license_networks', $networks );
			}
		}
		cls_log( $license['id'], 'activated', $domain );
		if ( $seen ) {
			cls_mark_seen( $license['id'], $domain );
		}
		/**
		 * Fires when a license is activated on a domain.
		 *
		 * @param array  $license The license before the change.
		 * @param string $domain  The domain.
		 */
		do_action( 'cls_license_activated', $license, $domain );
		return null;
	}

	public static function activate( WP_REST_Request $request ) {
		$p = self::params( $request );
		list( $license, $refusal ) = self::check( $p );
		if ( $refusal ) {
			return $refusal;
		}
		if ( '' === $p['domain'] ) {
			return self::answer( array( 'status' => 'invalid', 'error' => __( 'No domain given.', 'cielo-license-server' ) ) );
		}
		if ( 'staging' === $p['mode'] && ! in_array( $p['domain'], $license['domains'], true ) ) {
			// A copy of a licensed site for testing: updates for CLS_STAGING_DAYS, no site used.
			$until = cls_add_staging( $license, $p['domain'] );
			if ( is_wp_error( $until ) ) {
				return self::answer( array( 'status' => $until->get_error_code(), 'error' => $until->get_error_message() ) );
			}
			cls_mark_seen( $license['id'], $p['domain'] );
			return self::answer( self::for_site( self::valid( $license, $p['plugin'] ), cls_license( $license['id'] ), $p['domain'] ) );
		}
		if ( 'move' === $p['mode'] && ! in_array( $p['domain'], $license['domains'], true ) && ! cls_is_dev_domain( $p['domain'] ) ) {
			// The site moved (or the owner chose this one): free the sites that count, then add this one.
			if ( ! cls_rate_limit( 'move-' . $license['id'], 5, DAY_IN_SECONDS ) ) {
				return self::answer( array( 'status' => 'rate_limited', 'error' => __( 'This license has moved too often today. Try again tomorrow, or free a site under My licenses.', 'cielo-license-server' ) ), 429 );
			}
			$counted = cls_counted_domains( $license['domains'], cls_license_networks( $license['id'] ) );
			if ( $license['max_domains'] > 0 && count( $counted ) >= $license['max_domains'] ) {
				foreach ( $license['domains'] as $old ) { // Every site that counts, a network's subsites too.
					if ( ! cls_is_dev_domain( $old ) ) {
						cls_remove_domain( $license['id'], $old, 'moved' );
					}
				}
				$license = cls_license( $license['id'] );
			}
		}
		$limit = self::add_domain( $license, $p['domain'], $p['network'] );
		return $limit ? $limit : self::answer( self::valid( $license, $p['plugin'] ) );
	}

	/**
	 * Adjusts a valid answer for a staging copy: its "expires" (signed) becomes the
	 * day its staging ends, when that is sooner than the license's end, and
	 * "staging_until" says so.
	 */
	private static function for_site( $out, $license, $domain ) {
		if ( in_array( $domain, $license['domains'], true ) || empty( $license['staging'][ $domain ] ) ) {
			return $out;
		}
		$day = gmdate( 'Y-m-d', $license['staging'][ $domain ] - 1 );
		if ( 'lifetime' === $out['expires'] || strcmp( $day, $out['expires'] ) < 0 ) {
			$out['expires'] = $day;
		}
		$out['staging_until'] = $day;
		return $out;
	}

	public static function deactivate( WP_REST_Request $request ) {
		$p = self::params( $request );
		list( $license, $refusal ) = self::check( $p );
		if ( $refusal && ! in_array( $refusal->get_data()['status'], array( 'expired', 'revoked' ), true ) ) {
			return $refusal;
		}
		if ( ! $license ) {
			$license = cls_license( cls_find_license( $p['key'] ) );
		}
		if ( ! in_array( $p['domain'], $license['domains'], true ) && ! isset( $license['staging'][ $p['domain'] ] ) ) {
			return self::answer( array( 'status' => 'not_active' ) );
		}
		cls_remove_domain( $license['id'], $p['domain'], 'deactivated' );
		return self::answer( array( 'status' => 'deactivated' ) );
	}

	public static function verify( WP_REST_Request $request ) {
		$p      = self::params( $request );
		$legacy = null === $p['email'];
		list( $license, $refusal ) = self::check( $p, false );
		if ( $refusal ) {
			return $refusal;
		}
		if ( $legacy ) {
			// 1.0.x clients (key + domain only) activate by verifying.
			if ( '' !== $p['domain'] ) {
				$limit = self::add_domain( $license, $p['domain'], $p['network'] );
				if ( $limit ) {
					return $limit;
				}
			}
			return self::answer( self::valid( $license, $p['plugin'] ) );
		}
		if ( ! cls_license_has_site( $license, $p['domain'] ) ) {
			return self::answer( array( 'status' => 'site_inactive', 'expires' => '' === $license['expires'] ? 'lifetime' : $license['expires'] ) );
		}
		cls_mark_seen( $license['id'], $p['domain'] );
		return self::answer( self::for_site( self::valid( $license, $p['plugin'] ), $license, $p['domain'] ) );
	}

	public static function update( WP_REST_Request $request ) {
		$p            = self::params( $request );
		self::$lookup = '';
		if ( '' === $p['key'] ) {
			return self::unlicensed( $p );
		}
		list( $license, $refusal ) = self::check( $p );
		if ( ! $refusal || 'rate_limited' !== $refusal->get_data()['status'] ) {
			cls_save_report( $p['domain'], $p['plugin'], $p['version'], $p['report'] );
		}
		$product = cls_product_for_site( $p['plugin'], $p['domain'], self::$license_made );
		$release = $product && ! CLS_Sites::blocked( $p['domain'] ) ? self::release_for( $product, self::wants_betas( $product, $p['version'] ) ) : null;
		$version = $release ? $release['version'] : '';
		if ( $refusal ) {
			$data                = $refusal->get_data();
			$data['new_version'] = $version;
			$data                = self::update_note( $data, $product, $release, $p['domain'] );
			$data['package']     = '';
			if ( 'rate_limited' !== $data['status'] ) {
				// Known on Licenses > Sites with its ended, revoked or blocked license; a wrong key counts as none.
				CLS_Product_Terms::saw( $p['plugin'], $p['domain'], in_array( $data['status'], array( 'expired', 'revoked', 'site_blocked' ), true ) ? cls_find_license( $p['key'] ) : 0 );
				$data = self::as_unlicensed( $data, $release, $p, $product );
			}
			return self::answer( $data, $refusal->get_status() );
		}
		if ( ! cls_license_has_site( $license, $p['domain'] ) ) {
			CLS_Product_Terms::saw( $p['plugin'], $p['domain'], $license['id'] );
			return self::answer( self::as_unlicensed( self::update_note( array( 'status' => 'site_inactive', 'new_version' => $version, 'package' => '' ), $product, $release, $p['domain'] ), $release, $p, $product ) );
		}
		cls_mark_seen( $license['id'], $p['domain'] );
		$out                = self::for_site( self::valid( $license, $p['plugin'] ), $license, $p['domain'] );
		$out['new_version'] = $version;
		$out['package']     = '';
		$out                = self::update_note( $out, $product, $release, $p['domain'] );
		if ( in_array( 'updates', cls_license_includes( $license ), true ) ) {
			$out = self::add_package( $out, $release, $license['id'], $p, $product );
		} else {
			$out = self::as_unlicensed( $out, $release, $p, $product );
		}
		if ( '' !== $version ) {
			$out['info'] = self::release_info( $release );
		}
		return self::answer( $out );
	}

	/**
	 * Who asks for the library: [ license id (0 on the allow list), what it may have,
	 * the answer to add to ], or a refusal.
	 */
	private static function library_call( $p ) {
		if ( '' === $p['key'] ) {
			$limits = cls_rate_limits();
			if ( ! cls_rate_limit( 'api-known-' . cls_client_ip(), $limits['ip_known'], $limits['window'] ) || ( '' !== $p['domain'] && ! cls_rate_limit( 'site-' . $p['domain'], $limits['site'], $limits['window'] ) ) ) {
				return self::rate_limited();
			}
			$full = cls_has_full_access( $p['domain'], $p['plugin'] ) && ! CLS_Sites::blocked( $p['domain'] );
			return $full ? array( 0, array_keys( cls_include_types() ), array( 'status' => 'no_license' ) ) : self::answer( array( 'status' => 'no_license' ) );
		}
		list( $license, $refusal ) = self::check( $p );
		if ( $refusal ) {
			return $refusal;
		}
		if ( ! cls_license_has_site( $license, $p['domain'] ) ) {
			return self::answer( array( 'status' => 'site_inactive' ) );
		}
		return array( $license['id'], cls_license_includes( $license ), self::for_site( self::valid( $license, $p['plugin'] ), $license, $p['domain'] ) );
	}

	/** The library's items this site may have (Licenses > Library), newest versions: "items", a JSON text whose SHA-256 is signed as package_sha256. */
	public static function catalog( WP_REST_Request $request ) {
		$p   = self::params( $request );
		$who = self::library_call( $p );
		return is_array( $who ) ? self::answer( array_merge( $who[2], CLS_Library::catalog( $p['plugin'], $who[1] ) ) ) : $who;
	}

	/** One item ("item", its ID): a signed one-hour link in "package" with its SHA-256, or no_item. */
	public static function fetch( WP_REST_Request $request ) {
		$p    = self::params( $request );
		$body = $request->get_json_params();
		$item = is_array( $body ) ? ( isset( $body['item'] ) ? $body['item'] : '' ) : $request->get_param( 'item' );
		$who  = self::library_call( $p );
		if ( ! is_array( $who ) ) {
			return $who;
		}
		$link = CLS_Library::fetch( $p['plugin'], $who[1], is_string( $item ) ? sanitize_key( $item ) : '', $who[0], $p['domain'] );
		return self::answer( $link ? array_merge( $who[2], $link ) : array( 'status' => 'no_item', 'error' => __( 'This item is not in the store\'s library for this license.', 'cielo-license-server' ) ) );
	}

	/**
	 * A plugin was turned off or removed on a site (SDK 1.2.5): { domain, plugin,
	 * event: deactivated | removed }. Without a key it is only a note on Licenses >
	 * Sites and in the counts; the site's next check clears it. Not signed: the
	 * client does not wait for the answer.
	 */
	public static function event( WP_REST_Request $request ) {
		$p           = self::params( $request );
		$body        = $request->get_json_params();
		$event       = is_array( $body ) && isset( $body['event'] ) ? $body['event'] : '';
		$limits      = cls_rate_limits();
		self::$call  = array(
			'action' => '',
			'site'   => '',
			'plugin' => '',
		);
		if ( ! cls_rate_limit( 'event-' . cls_client_ip(), $limits['ip'], $limits['window'] ) || ! cls_rate_limit( 'event-' . $p['domain'], 20, $limits['window'] ) ) {
			return self::rate_limited();
		}
		if ( '' === $p['domain'] || '' === $p['plugin'] || ! in_array( $event, array( 'deactivated', 'removed' ), true ) ) {
			return self::answer( array( 'status' => 'invalid' ) );
		}
		CLS_Product_Terms::turned( $p['plugin'], $p['domain'], $event );
		return self::answer( array( 'status' => 'ok' ) );
	}

	/** Most items in one update-many call. */
	const MANY_MAX = 20;

	/**
	 * Several plugins on one site ask for updates in one call: {domain, items: [
	 * {plugin, version, license_key, email}, …]}. Each item is answered exactly as
	 * its own update call would be (signed for its plugin, with its own refusals and
	 * rate limits), in "items" keyed by plugin slug.
	 */
	public static function update_many( WP_REST_Request $request ) {
		$body   = $request->get_json_params();
		$domain = is_array( $body ) && isset( $body['domain'] ) ? (string) $body['domain'] : '';
		$items  = is_array( $body ) && isset( $body['items'] ) && is_array( $body['items'] ) ? array_slice( $body['items'], 0, self::MANY_MAX ) : array();
		$report = is_array( $body ) && isset( $body['report'] ) && is_array( $body['report'] ) ? $body['report'] : null; // One for the site.
		$out    = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['plugin'] ) || ! is_string( $item['plugin'] ) ) {
				continue;
			}
			$slug = sanitize_key( $item['plugin'] );
			if ( '' === $slug || isset( $out[ $slug ] ) ) {
				continue;
			}
			$one = new WP_REST_Request( 'POST', '/' . self::NS . '/update' );
			$one->set_header( 'Content-Type', 'application/json' );
			$one->set_body(
				wp_json_encode(
					array(
						'license_key' => isset( $item['license_key'] ) && is_string( $item['license_key'] ) ? $item['license_key'] : '',
						'email'       => isset( $item['email'] ) && is_string( $item['email'] ) ? $item['email'] : '',
						'domain'      => $domain,
						'plugin'      => $slug,
						'version'     => isset( $item['version'] ) && is_string( $item['version'] ) ? $item['version'] : '',
						'report'      => null === $report ? null : array_merge( $report, array( 'licensed' => ! empty( $item['licensed'] ) ) ),
						'sdk'         => isset( $item['sdk'] ) && is_string( $item['sdk'] ) ? $item['sdk'] : '',
						'fresh'       => ! empty( $body['fresh'] ),
					)
				)
			);
			$answer       = self::update( $one );
			$out[ $slug ] = $answer->get_data();
		}
		self::$call = array(
			'action' => '',
			'site'   => '',
			'plugin' => '',
		);
		return new WP_REST_Response(
			array(
				'status' => 'ok',
				'items'  => (object) $out,
			)
		);
	}

	/**
	 * An update call without a key, from a site with no license saved. The
	 * product's "Sites without a license" setting decides the answer: nothing,
	 * the new version number, or the download as well. Signed like any answer.
	 */
	private static function unlicensed( $p ) {
		$limits = cls_rate_limits();
		if ( ! cls_rate_limit( 'api-known-' . cls_client_ip(), $limits['ip_known'], $limits['window'] ) || ( '' !== $p['domain'] && ! cls_rate_limit( 'site-' . $p['domain'], $limits['site'], $limits['window'] ) ) ) {
			return self::rate_limited();
		}
		cls_mark_unlicensed_seen( $p['plugin'], $p['domain'] ); // Counted under Licenses > Installations.
		cls_save_report( $p['domain'], $p['plugin'], $p['version'], $p['report'] );
		$product = cls_product_for_site( $p['plugin'], $p['domain'] ); // Allow-listed sites can update.
		$out     = array(
			'status'      => 'no_license',
			'new_version' => '',
			'package'     => '',
		);
		if ( ! $product || '' === $p['domain'] || CLS_Sites::blocked( $p['domain'] ) ) {
			return self::answer( self::update_note( $out, $product, null, $p['domain'] ) );
		}
		if ( 'nothing' === $product['unlicensed'] ) {
			$out['update_note'] = 'not_offered';
			return self::answer( $out );
		}
		$release            = self::release_for( $product, self::wants_betas( $product, $p['version'] ) );
		$out['new_version'] = $release ? $release['version'] : '';
		$out                = self::update_note( $out, $product, $release, $p['domain'] );
		if ( 'update' === $product['unlicensed'] ) {
			$out = self::add_package( $out, $release, 0, $p, $product );
		}
		if ( '' !== $out['new_version'] ) {
			$out['info'] = self::release_info( $release );
		}
		return self::answer( $out );
	}

	/**
	 * A site whose license gives it no updates (ended, revoked, not active on this
	 * site, a wrong key, or a plan without updates) is never worse off than a site
	 * with no license at all: when the product lets sites without a license update
	 * ("Can update"), it gets the same package they would.
	 */
	private static function as_unlicensed( $out, $release, $p, $product ) {
		if ( ! $product || 'update' !== $product['unlicensed'] || '' === $p['domain'] ) {
			return $out;
		}
		return self::add_package( $out, $release, 0, $p, $product );
	}

	/**
	 * Tells a site that may update where to get the update, in the signed
	 * answer's "package" (none once the product's announced updates_end has
	 * passed). The product's "Updates from" setting decides:
	 * - github (default): "github:owner/name". The plugin finds the newest
	 *   release there itself and downloads its first asset from GitHub,
	 *   checked against GitHub's SHA-256 digest.
	 * - url: "url:https://…/latest.json". The same from another host.
	 * - server: a one-hour signed link on this server, with package_sha256 (to
	 *   the newest beta or release candidate, for a site that may take those).
	 * For github and url, "#betas" is added when this site may take betas and
	 * release candidates too (product setting "Betas": a site already running a
	 * beta, or every site). "#signed" is added when the product's Release
	 * signatures setting is Required. This server never hands out or passes on the zip
	 * except for "server" products.
	 */
	private static function add_package( $out, $release, $license_id, $p, $product ) {
		if ( ! $product || cls_updates_ended( $product ) || CLS_Closing::closed( $p['plugin'] ) || CLS_Sites::blocked( $p['domain'] ) ) {
			return $out;
		}
		$betas = self::wants_betas( $product, $p['version'] );
		if ( $release && ! empty( $release['swapped'] ) ) {
			$out['held'] = 'zip_changed'; // The zip changed after this server pinned it: no site downloads it, and the plugin says why.
			return $out;
		}
		$pinned = $release && ! empty( $release['pinned'] ) ? $release['pinned'] : ( $release && ! empty( $release['sha256'] ) ? $release['sha256'] : '' );
		if ( '' !== $pinned ) {
			$out['package_sha256'] = $pinned; // Clients install only a zip with this hash.
		}
		if ( 'server' === $product['updates_from'] ) {
			if ( $release && '' !== $release['zip'] ) {
				$out['package'] = self::signed_link( $license_id, $p['domain'], $p['plugin'], $betas );
			} else {
				unset( $out['package_sha256'] );
			}
		} else {
			$flags = ( $betas ? '#betas' : '' ) . ( 'require' === $product['signed'] ? '#signed' : '' );
			if ( 'url' === $product['updates_from'] ) {
				$out['package'] = '' !== $product['updates_url'] ? 'url:' . $product['updates_url'] . $flags : '';
			} else {
				$out['package'] = '' !== $product['repo'] ? 'github:' . $product['repo'] . $flags : '';
			}
		}
		return $out;
	}

	/**
	 * Pins a release's zip: the first time this server sees a version, it
	 * downloads the zip once and keeps its SHA-256 ("pinned"). Signed answers
	 * carry that hash as package_sha256, so client plugins install only those
	 * exact bytes, even if the zip on GitHub or the other host is replaced later.
	 * When the host's own checksum ("sha256") no longer matches the pinned one,
	 * the zip was replaced after this server saw it: the release is marked
	 * "swapped", no site is told to download it, and an admin notice says so.
	 *
	 * @param array      $release From latest_release() or host_release().
	 * @param array|null $last    The last release seen from the same place.
	 * @param string     $where   The repo or latest.json address, for the notice.
	 * @return array The release with "pinned" (hex or '') and "swapped" (bool).
	 */
	public static function pin( array $release, $last, $where ) {
		$pinned = '';
		if ( $last && $last['version'] === $release['version'] && ! empty( $last['pinned'] ) ) {
			$pinned = (string) $last['pinned'];
		} elseif ( '' !== $release['zip'] ) {
			$private = self::private_zip( $release );
			$pinned  = self::hash_zip( '' !== $private ? $private : $release['zip'] );
		}
		$release['pinned']  = $pinned;
		$release['swapped'] = '' !== $pinned && '' !== $release['sha256'] && ! hash_equals( $pinned, $release['sha256'] );
		$swapped            = get_option( 'cls_swapped_releases', array() );
		$swapped            = is_array( $swapped ) ? $swapped : array();
		if ( $release['swapped'] ) {
			$swapped[ $where ] = array(
				'version' => $release['version'],
				'pinned'  => $pinned,
				'now'     => $release['sha256'],
				'at'      => time(),
			);
			update_option( 'cls_swapped_releases', $swapped, false );
		} elseif ( isset( $swapped[ $where ] ) ) {
			unset( $swapped[ $where ] );
			update_option( 'cls_swapped_releases', $swapped, false );
		}
		return $release;
	}

	/** Largest release file the server downloads to pin its hash. */
	const HASH_MAX = 64 * MB_IN_BYTES;

	/** The SHA-256 of a zip at an https address, or '' when it can't be downloaded or is HASH_MAX or larger (an app's installer): it is then not pinned. */
	public static function hash_zip( $url ) {
		if ( 0 !== strpos( (string) $url, 'https://' ) ) {
			return '';
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 30,
				'limit_response_size' => self::HASH_MAX,
				'headers'             => array( 'User-Agent' => 'Cielo-License-Server' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		$body = (string) wp_remote_retrieve_body( $response );
		return '' === $body || strlen( $body ) >= self::HASH_MAX ? '' : hash( 'sha256', $body ); // Cut off at the limit: not the file's hash.
	}

	/**
	 * Why an update answer names no version, or one that may be old, so the plugin
	 * doesn't tell its administrator that it is up to date. Not signed: only for
	 * the message.
	 * - unknown_product: this store has no product with that ID
	 * - site_blocked:    this store does not serve that site
	 * - not_offered:     only sites with a license hear about new versions
	 * - no_source:       the product has no GitHub repo or latest.json address
	 * - no_release:      nothing is published there, or it can't be seen (a private
	 *                    repo without a GitHub token, a wrong name); new_version is
	 *                    then the last release seen, if any
	 * - host_down:       GitHub or the other host gave no answer, and no release has
	 *                    been seen before
	 * - stale:           the same, but new_version is the last release seen
	 *
	 * @param array      $out     The answer so far.
	 * @param array|null $product The product for this site.
	 * @param array|null $release From release_for(), called just before.
	 * @param string     $domain  The site.
	 */
	private static function update_note( $out, $product, $release, $domain ) {
		$note = '';
		if ( ! $product ) {
			$note = 'unknown_product';
		} elseif ( CLS_Sites::blocked( $domain ) ) {
			$note = 'site_blocked';
		} elseif ( $release ) {
			$note = empty( $release['stale'] ) ? '' : ( 'no_release' === $release['stale'] ? 'no_release' : 'stale' );
		} else {
			$note = self::$lookup;
		}
		if ( '' !== $note ) {
			$out['update_note'] = $note;
		}
		return $out;
	}

	/** May this site have betas and release candidates (product setting "Betas")? */
	private static function wants_betas( $product, $version ) {
		return 'everyone' === $product['betas'] || ( 'beta_sites' === $product['betas'] && false !== strpos( (string) $version, '-' ) );
	}

	/**
	 * A product's latest release, from where its updates come from. $betas counts
	 * only for "This server": with GitHub or another host the plugin finds betas
	 * there itself.
	 */
	public static function release_for( $product, $betas = false ) {
		self::$lookup = '';
		if ( 'url' === $product['updates_from'] ) {
			return self::host_release( $product['updates_url'] );
		}
		return self::latest_release( $product['repo'], $betas && 'server' === $product['updates_from'] );
	}

	/** A download link that works for one hour, for one license, domain and product. */
	public static function signed_link( $license_id, $domain, $plugin, $betas = false ) {
		$expires = time() + HOUR_IN_SECONDS;
		$args    = array(
			'l' => (int) $license_id,
			'd' => $domain,
			'p' => $plugin,
			'e' => $expires,
		);
		if ( $betas ) {
			$args['b'] = 1;
		}
		$args['s'] = self::sign( $args );
		return add_query_arg( array_map( 'rawurlencode', $args ), cls_api_url() . 'download' );
	}

	private static function sign( $args ) {
		return hash_hmac( 'sha256', $args['l'] . '|' . $args['d'] . '|' . $args['p'] . '|' . $args['e'] . ( empty( $args['b'] ) ? '' : '|b' ), wp_salt( 'auth' ) . 'cls-download' );
	}

	/** The public key that client plugins build in, to check signatures. */
	public static function public_key() {
		return new WP_REST_Response(
			array(
				'alg'        => 'ed25519',
				'kid'        => CLS_Signing::key_id(),
				'public_key' => CLS_Signing::public_key(),
				// Every key to build into client plugins: the current one, and the next
				// one while a key change is prepared.
				'keys'       => (object) CLS_Signing::keys(),
			)
		);
	}

	public static function download( WP_REST_Request $request ) {
		$args = array(
			'l' => (int) $request->get_param( 'l' ),
			'd' => cls_normalize_domain( (string) $request->get_param( 'd' ) ),
			'p' => sanitize_key( (string) $request->get_param( 'p' ) ),
			'e' => (int) $request->get_param( 'e' ),
			'b' => (int) $request->get_param( 'b' ),
		);
		$sig = (string) $request->get_param( 's' );
		if ( $args['e'] < time() || ! hash_equals( self::sign( $args ), $sig ) ) {
			return self::answer( array( 'status' => 'link_expired', 'error' => __( 'This download link has expired. Check for updates again in WordPress.', 'cielo-license-server' ) ), 403 );
		}
		$product = cls_product_for_site( $args['p'], $args['d'] );
		$license = $args['l'] ? cls_license( $args['l'] ) : array();
		if ( 0 === $args['l'] ) {
			// A link for a site without a license: only while the product lets them update.
			if ( ! $product || 'update' !== $product['unlicensed'] ) {
				return self::answer( array( 'status' => 'invalid' ), 403 );
			}
		} elseif ( 'cielo_license' !== get_post_type( $args['l'] ) || 'revoked' === $license['status'] || cls_is_past( $license['expires'] ) || ! in_array( 'updates', cls_license_includes( $license ), true ) || ! cls_license_has_site( $license, $args['d'] ) || ! cls_license_covers( $license, $args['p'] ) ) {
			return self::answer( array( 'status' => 'invalid' ), 403 );
		}
		if ( $product && 'server' !== $product['updates_from'] ) {
			// Updates for this product come straight from GitHub or another host: this server serves no downloads.
			return self::answer( array( 'status' => 'not_served', 'error' => __( 'Updates for this plugin are not downloaded from this server. Check for updates again in WordPress.', 'cielo-license-server' ) ), 404 );
		}
		$release = ( $product && ! cls_updates_ended( $product ) ) ? self::release_for( $product, (bool) $args['b'] ) : null;
		if ( ! $release || '' === $release['zip'] ) {
			return self::answer( array( 'status' => 'unavailable' ), 503 );
		}
		/**
		 * Filters where a licensed download is sent. Return a URL, or serve the file
		 * yourself and exit (for zips that must not be public).
		 *
		 * @param string $zip     Release asset URL.
		 * @param array  $license The license (empty for a site without one).
		 * @param array  $product The product.
		 */
		$zip = apply_filters( 'cls_download_url', $release['zip'], $license, $product );
		if ( $zip === $release['zip'] ) {
			$private = self::private_zip( $release );
			$zip     = '' !== $private ? $private : $zip;
		}
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', esc_url_raw( $zip ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * A zip in a private GitHub repo: asks GitHub, with the GitHub token from
	 * Settings, for the short-lived address it hands out for this one file. The
	 * site downloads from there, so neither the token nor the zip passes through
	 * it or this server.
	 *
	 * @param array $release From latest_release().
	 * @return string The address, or '' without a token, or when GitHub gives none.
	 */
	private static function private_zip( $release ) {
		$token = (string) get_option( 'cls_github_token', '' );
		if ( '' === $token || empty( $release['asset'] ) || ! preg_match( '#^https://api\.github\.com/repos/[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+/releases/assets/\d+$#', (string) $release['asset'] ) ) {
			return '';
		}
		$response = wp_remote_get(
			$release['asset'],
			array(
				'timeout'             => 10,
				'redirection'         => 0, // The token goes to GitHub's API only, never on to the file's address.
				'limit_response_size' => 1024,
				'headers'             => array(
					'Accept'        => 'application/octet-stream',
					'User-Agent'    => 'Cielo-License-Server',
					'Authorization' => 'Bearer ' . $token,
				),
			)
		);
		$to = is_wp_error( $response ) || 302 !== (int) wp_remote_retrieve_response_code( $response ) ? '' : wp_remote_retrieve_header( $response, 'location' );
		return is_string( $to ) && 0 === strpos( $to, 'https://' ) ? $to : '';
	}

	/** The newest release in GitHub's list, betas and release candidates too, drafts not; null without one. */
	private static function newest( $list ) {
		$newest = null;
		foreach ( is_array( $list ) ? $list : array() as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['draft'] ) || empty( $item['tag_name'] ) || empty( $item['assets'][0]['browser_download_url'] ) ) {
				continue;
			}
			if ( ! $newest || version_compare( ltrim( (string) $item['tag_name'], 'v' ), ltrim( (string) $newest['tag_name'], 'v' ), '>' ) ) {
				$newest = $item;
			}
		}
		return $newest;
	}

	/**
	 * Latest GitHub release of owner/name: version and first asset's URL. Cached for an hour.
	 * When GitHub cannot be reached or refuses (60 calls an hour without a token),
	 * the last release seen is used and GitHub is asked again after 5 minutes.
	 *
	 * @param string $repo  owner/name.
	 * @param bool   $betas Betas and release candidates too (GitHub's "latest" skips them).
	 * @return array|null { version, zip, asset }
	 */
	public static function latest_release( $repo, $betas = false ) {
		if ( ! preg_match( '#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', (string) $repo ) ) {
			self::$lookup = 'no_source';
			return null;
		}
		$which     = $repo . ( $betas ? '#betas' : '' );
		$cache_key = 'cls_release_' . md5( $which );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && ! self::refetch( $cache_key ) ) {
			return $cached;
		}
		$last    = get_option( 'cls_last_release_' . md5( $which ) );
		$last    = is_array( $last ) && ! empty( $last['version'] ) ? $last : null;
		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'Cielo-License-Server',
		);
		$token   = (string) get_option( 'cls_github_token', '' );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$response = wp_remote_get(
			'https://api.github.com/repos/' . $repo . ( $betas ? '/releases?per_page=30' : '/releases/latest' ),
			array(
				'timeout' => 10,
				'headers' => $headers,
			)
		);
		$data = ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
		if ( $betas ) {
			$listed = is_array( $data );
			$data   = self::newest( $data );
		}
		if ( empty( $data['tag_name'] ) ) {
			self::$lookup = ( $betas && $listed ) || 404 === (int) wp_remote_retrieve_response_code( $response ) ? 'no_release' : 'host_down';
			if ( $last ) {
				$last['stale'] = self::$lookup; // Not looked up now: a newer one may be out (see update_note()).
				set_transient( $cache_key, $last, 5 * MINUTE_IN_SECONDS );
			}
			return $last;
		}
		$release = array(
			'version' => ltrim( (string) $data['tag_name'], 'v' ),
			'zip'     => isset( $data['assets'][0]['browser_download_url'] ) ? (string) $data['assets'][0]['browser_download_url'] : '',
			'asset'   => isset( $data['assets'][0]['url'] ) ? (string) $data['assets'][0]['url'] : '', // Its address in GitHub's API, for private_zip().
			// GitHub gives each asset's checksum as "sha256:<hex>".
			'sha256'  => isset( $data['assets'][0]['digest'] ) && preg_match( '/^sha256:([0-9a-f]{64})$/', (string) $data['assets'][0]['digest'], $m ) ? $m[1] : '',
			'notes'   => isset( $data['body'] ) && is_string( $data['body'] ) ? substr( $data['body'], 0, 20000 ) : '',
			'date'    => isset( $data['published_at'] ) && is_string( $data['published_at'] ) ? substr( $data['published_at'], 0, 10 ) : '',
		);
		// Requires at least / Requires PHP / Tested up to, from the release's readme.txt:
		// read once per release (kept with the last release seen).
		if ( $last && $last['version'] === $release['version'] && isset( $last['requires'] ) ) {
			$release += array_intersect_key( $last, array_flip( array( 'requires', 'requires_php', 'tested' ) ) );
		} else {
			$release += self::readme_requirements( $repo, (string) $data['tag_name'], $headers );
		}
		// The final and the beta lookups see the same releases: a zip that one of them
		// pinned stays pinned for the other, so a replaced zip is held for every site.
		$seen = $last;
		if ( ! $last || $last['version'] !== $release['version'] || empty( $last['pinned'] ) ) {
			$other = get_option( 'cls_last_release_' . md5( $repo . ( $betas ? '' : '#betas' ) ) );
			$seen  = is_array( $other ) && isset( $other['version'] ) && $other['version'] === $release['version'] && ! empty( $other['pinned'] ) ? $other : $last;
		}
		$release = self::pin( $release, $seen, $which );
		set_transient( $cache_key, $release, HOUR_IN_SECONDS );
		update_option( 'cls_last_release_' . md5( $which ), $release, false );
		return $release;
	}

	/**
	 * Requires at least, Requires PHP and Tested up to from a GitHub repo's
	 * readme.txt at a tag. Empty values when there is none.
	 *
	 * @return array { requires, requires_php, tested }
	 */
	public static function readme_requirements( $repo, $tag, $headers ) {
		$out      = array(
			'requires'     => '',
			'requires_php' => '',
			'tested'       => '',
		);
		$response = wp_remote_get(
			'https://api.github.com/repos/' . $repo . '/contents/readme.txt?ref=' . rawurlencode( $tag ),
			array(
				'timeout' => 10,
				'headers' => array_merge( $headers, array( 'Accept' => 'application/vnd.github.raw+json' ) ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $out;
		}
		return self::requirements_from_text( substr( (string) wp_remote_retrieve_body( $response ), 0, 8192 ) );
	}

	/** Reads "Requires at least:", "Requires PHP:" and "Tested up to:" lines (readme.txt or a plugin header). */
	public static function requirements_from_text( $text ) {
		$out = array();
		foreach ( array( 'requires' => 'Requires at least', 'requires_php' => 'Requires PHP', 'tested' => 'Tested up to' ) as $key => $label ) {
			$out[ $key ] = preg_match( '/^[\s*#=]*' . $label . ':\s*([0-9][0-9.]*)/mi', $text, $m ) ? $m[1] : '';
		}
		return $out;
	}

	/**
	 * What a site shows about the latest release, sent unsigned next to the signed
	 * fields: requires (WordPress), requires_php, tested, changelog (the release
	 * notes, Markdown) and date. The plugin only uses it to show "View details" and
	 * to let WordPress hold back an update the site can't run; it never decides
	 * whether or where to download.
	 */
	public static function release_info( $release ) {
		if ( ! $release ) {
			return array();
		}
		$info = array();
		foreach ( array( 'requires', 'requires_php', 'tested', 'date' ) as $key ) {
			if ( ! empty( $release[ $key ] ) ) {
				$info[ $key ] = (string) $release[ $key ];
			}
		}
		if ( ! empty( $release['notes'] ) ) {
			$info['changelog'] = (string) $release['notes'];
		}
		return $info;
	}

	/**
	 * Latest release from another host's latest.json: {"version", "package" (an
	 * https zip address; "download_url" is read too), "sha256" (optional)}.
	 * Cached for an hour; when the host fails, the last release seen is used and
	 * it is asked again after 5 minutes.
	 *
	 * @return array|null { version, zip, sha256 }
	 */
	public static function host_release( $url ) {
		if ( 0 !== strpos( (string) $url, 'https://' ) ) {
			self::$lookup = 'no_source';
			return null;
		}
		$cache_key = 'cls_release_' . md5( 'url:' . $url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && ! self::refetch( $cache_key ) ) {
			return $cached;
		}
		$last     = get_option( 'cls_last_release_' . md5( 'url:' . $url ) );
		$last     = is_array( $last ) && ! empty( $last['version'] ) ? $last : null;
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'Cielo-License-Server',
				),
			)
		);
		$data    = ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
		$version = is_array( $data ) && isset( $data['version'] ) && is_scalar( $data['version'] ) ? ltrim( sanitize_text_field( (string) $data['version'] ), 'v' ) : '';
		$zip     = is_array( $data ) ? ( isset( $data['package'] ) ? $data['package'] : ( isset( $data['download_url'] ) ? $data['download_url'] : '' ) ) : '';
		$zip     = is_string( $zip ) && 0 === strpos( $zip, 'https://' ) ? esc_url_raw( $zip, array( 'https' ) ) : '';
		if ( '' === $version ) {
			self::$lookup = 404 === (int) wp_remote_retrieve_response_code( $response ) ? 'no_release' : 'host_down';
			if ( $last ) {
				$last['stale'] = self::$lookup; // Not looked up now: a newer one may be out (see update_note()).
				set_transient( $cache_key, $last, 5 * MINUTE_IN_SECONDS );
			}
			return $last;
		}
		$sha     = isset( $data['sha256'] ) && is_string( $data['sha256'] ) ? strtolower( $data['sha256'] ) : '';
		$text    = function ( $key, $max = 32 ) use ( $data ) {
			return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? substr( (string) $data[ $key ], 0, $max ) : '';
		};
		$release = array(
			'version'      => $version,
			'zip'          => $zip,
			'sha256'       => preg_match( '/^[0-9a-f]{64}$/', $sha ) ? $sha : '',
			// Optional: "requires", "requires_php", "tested", "changelog" (Markdown), "date".
			'requires'     => preg_match( '/^[0-9.]+$/', $text( 'requires' ) ) ? $text( 'requires' ) : '',
			'requires_php' => preg_match( '/^[0-9.]+$/', $text( 'requires_php' ) ) ? $text( 'requires_php' ) : '',
			'tested'       => preg_match( '/^[0-9.]+$/', $text( 'tested' ) ) ? $text( 'tested' ) : '',
			'notes'        => $text( 'changelog', 20000 ),
			'date'         => preg_match( '/^\d{4}-\d{2}-\d{2}/', $text( 'date' ) ) ? substr( $text( 'date' ), 0, 10 ) : '',
		);
		$release = self::pin( $release, $last, $url );
		set_transient( $cache_key, $release, HOUR_IN_SECONDS );
		update_option( 'cls_last_release_' . md5( 'url:' . $url ), $release, false );
		return $release;
	}
}

/**
 * Frees a domain from a license.
 *
 * @param int    $license_id License post id.
 * @param string $domain     Domain.
 * @param string $how        For the log: deactivated (by the plugin), freed_account, freed_admin, refunded, erased.
 */
function cls_remove_domain( $license_id, $domain, $how = 'deactivated' ) {
	$license = cls_license( $license_id );
	if ( isset( $license['staging'][ $domain ] ) ) {
		$staging = $license['staging'];
		unset( $staging[ $domain ] );
		update_post_meta( $license_id, '_license_staging', $staging );
		if ( ! in_array( $domain, $license['domains'], true ) ) {
			cls_log( $license_id, $how, $domain );
			return;
		}
	}
	if ( ! in_array( $domain, $license['domains'], true ) ) {
		return;
	}
	if ( CLS_Store::live() ) {
		CLS_Store::remove_site( $license_id, $domain );
	} else {
		$domains = array_values( array_diff( $license['domains'], array( $domain ) ) );
		update_post_meta( $license_id, '_license_domains', $domains );
		$networks = cls_license_networks( $license_id );
		if ( isset( $networks[ $domain ] ) ) {
			unset( $networks[ $domain ] );
			update_post_meta( $license_id, '_license_networks', $networks );
		}
	}
	$seen = cls_license_seen( $license_id );
	if ( isset( $seen[ $domain ] ) ) {
		unset( $seen[ $domain ] );
		update_post_meta( $license_id, '_license_seen', $seen );
	}
	cls_log( $license_id, $how, $domain );
	/**
	 * Fires when a domain is freed from a license.
	 *
	 * @param array  $license The license before the change.
	 * @param string $domain  The domain.
	 */
	do_action( 'cls_license_deactivated', $license, $domain );
}
