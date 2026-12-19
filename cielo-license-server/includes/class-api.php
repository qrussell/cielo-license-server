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
		foreach ( array( 'activate', 'deactivate', 'verify', 'update' ) as $action ) {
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
	}

	/** The call being answered: action, site and plugin, for the signature. */
	private static $call = array(
		'action' => '',
		'site'   => '',
		'plugin' => '',
	);

	/** An answer, signed (see CLS_Signing) when it answers a client call. */
	private static function answer( $data, $code = 200 ) {
		if ( '' !== self::$call['action'] && is_array( $data ) ) {
			$offers = cls_product_offers( self::$call['plugin'] );
			if ( $offers ) {
				$data = array_merge( $data, $offers );
			}
			$data = CLS_Signing::sign( $data, self::$call['action'], self::$call['site'], self::$call['plugin'] );
		}
		return new WP_REST_Response( $data, $code );
	}

	/** Request fields, cleaned. Accepts JSON or form bodies. */
	private static function params( WP_REST_Request $request ) {
		$p = $request->get_json_params();
		if ( ! is_array( $p ) ) {
			$p = $request->get_body_params();
		}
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
		);
		$route      = explode( '/', untrailingslashit( $request->get_route() ) );
		self::$call = array(
			'action' => sanitize_key( (string) end( $route ) ),
			'site'   => $out['domain'],
			'plugin' => $out['plugin'],
		);
		return $out;
	}

	/**
	 * Finds and checks a license. Returns [license, null] or [null, refusal].
	 *
	 * @param array $p      Cleaned params.
	 * @param bool  $strict Email required (all new clients).
	 */
	private static function check( $p, $strict = true ) {
		if ( ! cls_rate_limit( 'api-' . cls_client_ip(), 120, 10 * MINUTE_IN_SECONDS ) ) {
			return array( null, self::answer( array( 'status' => 'rate_limited', 'error' => __( 'Too many requests. Try again in a few minutes.', 'cielo-license-server' ) ), 429 ) );
		}
		// Unknown keys are counted apart: 30 an hour from one address, then wait.
		if ( cls_rate_limited( 'miss-' . cls_client_ip(), 30 ) ) {
			return array( null, self::answer( array( 'status' => 'rate_limited', 'error' => __( 'Too many requests. Try again in a few minutes.', 'cielo-license-server' ) ), 429 ) );
		}
		// Limits per site and per key as well as per address, so one busy or
		// misbehaving site or key never holds off anyone else.
		if ( '' !== $p['domain'] && ! cls_rate_limit( 'site-' . $p['domain'], 60, 10 * MINUTE_IN_SECONDS ) ) {
			return array( null, self::answer( array( 'status' => 'rate_limited', 'error' => __( 'Too many requests. Try again in a few minutes.', 'cielo-license-server' ) ), 429 ) );
		}
		$id = cls_find_license( $p['key'] );
		if ( $id && ! cls_rate_limit( 'key-' . $id, 60, 10 * MINUTE_IN_SECONDS ) ) {
			return array( null, self::answer( array( 'status' => 'rate_limited', 'error' => __( 'Too many requests. Try again in a few minutes.', 'cielo-license-server' ) ), 429 ) );
		}
		if ( ! $id ) {
			cls_rate_limit( 'miss-' . cls_client_ip(), 30, HOUR_IN_SECONDS );
			return array( null, self::answer( array( 'status' => 'invalid', 'error' => __( 'License key not found.', 'cielo-license-server' ) ) ) );
		}
		$license = cls_license( $id );
		if ( ( $strict || null !== $p['email'] ) && ( null === $p['email'] || '' === $license['email'] || $license['email'] !== $p['email'] ) ) {
			return array( null, self::answer( array( 'status' => 'email_mismatch', 'error' => __( 'This key belongs to a different email address.', 'cielo-license-server' ) ) ) );
		}
		if ( ! cls_license_covers( $license, $p['plugin'] ) ) {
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

	/** Adds a domain if the license has room. Returns null or a domain_limit answer. */
	private static function add_domain( $license, $domain ) {
		if ( in_array( $domain, $license['domains'], true ) ) {
			cls_mark_seen( $license['id'], $domain );
			return null;
		}
		// Local and test sites (localhost, .local, .test, IPs) never use up the limit.
		$counted = cls_counted_domains( $license['domains'] );
		if ( ! cls_is_dev_domain( $domain ) && $license['max_domains'] > 0 && count( $counted ) >= $license['max_domains'] ) {
			return self::answer(
				array(
					'status' => 'domain_limit',
					'domain' => implode( ', ', $counted ),
					'error'  => __( 'This license is active on another site. Deactivate it there first, or free it under My licenses.', 'cielo-license-server' ),
				)
			);
		}
		$license['domains'][] = $domain;
		update_post_meta( $license['id'], '_license_domains', $license['domains'] );
		cls_log( $license['id'], 'activated', $domain );
		cls_mark_seen( $license['id'], $domain );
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
		$limit = self::add_domain( $license, $p['domain'] );
		return $limit ? $limit : self::answer( self::valid( $license, $p['plugin'] ) );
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
		if ( ! in_array( $p['domain'], $license['domains'], true ) ) {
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
				$limit = self::add_domain( $license, $p['domain'] );
				if ( $limit ) {
					return $limit;
				}
			}
			return self::answer( self::valid( $license, $p['plugin'] ) );
		}
		if ( ! in_array( $p['domain'], $license['domains'], true ) ) {
			return self::answer( array( 'status' => 'site_inactive', 'expires' => '' === $license['expires'] ? 'lifetime' : $license['expires'] ) );
		}
		cls_mark_seen( $license['id'], $p['domain'] );
		return self::answer( self::valid( $license, $p['plugin'] ) );
	}

	public static function update( WP_REST_Request $request ) {
		$p = self::params( $request );
		if ( '' === $p['key'] ) {
			return self::unlicensed( $p );
		}
		list( $license, $refusal ) = self::check( $p );
		$product = cls_product( $p['plugin'] );
		$release = $product ? self::release_for( $product ) : null;
		$version = $release ? $release['version'] : '';
		if ( $refusal ) {
			$data                = $refusal->get_data();
			$data['new_version'] = $version;
			$data['package']     = '';
			return self::answer( $data, $refusal->get_status() );
		}
		if ( ! in_array( $p['domain'], $license['domains'], true ) ) {
			return self::answer( array( 'status' => 'site_inactive', 'new_version' => $version, 'package' => '' ) );
		}
		cls_mark_seen( $license['id'], $p['domain'] );
		$out                = self::valid( $license, $p['plugin'] );
		$out['new_version'] = $version;
		$out['package']     = '';
		if ( in_array( 'updates', cls_license_includes( $license ), true ) ) {
			$out = self::add_package( $out, $release, $license['id'], $p, $product );
		}
		return self::answer( $out );
	}

	/**
	 * An update call without a key, from a site with no license saved. The
	 * product's "Sites without a license" setting decides the answer: nothing,
	 * the new version number, or the download as well. Signed like any answer.
	 */
	private static function unlicensed( $p ) {
		if ( ! cls_rate_limit( 'api-' . cls_client_ip(), 120, 10 * MINUTE_IN_SECONDS ) || ( '' !== $p['domain'] && ! cls_rate_limit( 'site-' . $p['domain'], 60, 10 * MINUTE_IN_SECONDS ) ) ) {
			return self::answer( array( 'status' => 'rate_limited', 'error' => __( 'Too many requests. Try again in a few minutes.', 'cielo-license-server' ) ), 429 );
		}
		cls_mark_unlicensed_seen( $p['plugin'], $p['domain'] ); // Counted under Licenses > Installations.
		$product = cls_product( $p['plugin'] );
		$out     = array(
			'status'      => 'no_license',
			'new_version' => '',
			'package'     => '',
		);
		if ( ! $product || '' === $p['domain'] || 'nothing' === $product['unlicensed'] ) {
			return self::answer( $out );
		}
		$release            = self::release_for( $product );
		$out['new_version'] = $release ? $release['version'] : '';
		if ( 'update' === $product['unlicensed'] ) {
			$out = self::add_package( $out, $release, 0, $p, $product );
		}
		return self::answer( $out );
	}

	/**
	 * Tells a site that may update where to get the update, in the signed
	 * answer's "package" (none once the product's announced updates_end has
	 * passed). The product's "Updates from" setting decides:
	 * - github (default): "github:owner/name". The plugin finds the newest
	 *   release there itself and downloads its first asset from GitHub,
	 *   checked against GitHub's SHA-256 digest.
	 * - url: "url:https://…/latest.json". The same from another host.
	 * - server: a one-hour signed link on this server, with package_sha256.
	 * For github and url, "#betas" is added when this site may take betas and
	 * release candidates too (product setting "Betas": a site already running a
	 * beta, or every site). This server never hands out or passes on the zip
	 * except for "server" products.
	 */
	private static function add_package( $out, $release, $license_id, $p, $product ) {
		if ( ! $product || cls_updates_ended( $product ) ) {
			return $out;
		}
		$betas = 'everyone' === $product['betas'] || ( 'beta_sites' === $product['betas'] && false !== strpos( $p['version'], '-' ) );
		if ( 'server' === $product['updates_from'] ) {
			if ( $release && '' !== $release['zip'] ) {
				$out['package'] = self::signed_link( $license_id, $p['domain'], $p['plugin'] );
				if ( ! empty( $release['sha256'] ) ) {
					$out['package_sha256'] = $release['sha256']; // Clients check the zip against it.
				}
			}
		} elseif ( 'url' === $product['updates_from'] ) {
			$out['package'] = '' !== $product['updates_url'] ? 'url:' . $product['updates_url'] . ( $betas ? '#betas' : '' ) : '';
		} else {
			$out['package'] = '' !== $product['repo'] ? 'github:' . $product['repo'] . ( $betas ? '#betas' : '' ) : '';
		}
		return $out;
	}

	/** A product's latest release, from where its updates come from. */
	public static function release_for( $product ) {
		if ( 'url' === $product['updates_from'] ) {
			return self::host_release( $product['updates_url'] );
		}
		return self::latest_release( $product['repo'] );
	}

	/** A download link that works for one hour, for one license, domain and product. */
	public static function signed_link( $license_id, $domain, $plugin ) {
		$expires = time() + HOUR_IN_SECONDS;
		$args    = array(
			'l' => (int) $license_id,
			'd' => $domain,
			'p' => $plugin,
			'e' => $expires,
		);
		$args['s'] = self::sign( $args );
		return add_query_arg( array_map( 'rawurlencode', $args ), cls_api_url() . 'download' );
	}

	private static function sign( $args ) {
		return hash_hmac( 'sha256', $args['l'] . '|' . $args['d'] . '|' . $args['p'] . '|' . $args['e'], wp_salt( 'auth' ) . 'cls-download' );
	}

	/** The public key that client plugins build in, to check signatures. */
	public static function public_key() {
		return new WP_REST_Response(
			array(
				'alg'        => 'ed25519',
				'kid'        => CLS_Signing::key_id(),
				'public_key' => CLS_Signing::public_key(),
			)
		);
	}

	public static function download( WP_REST_Request $request ) {
		$args = array(
			'l' => (int) $request->get_param( 'l' ),
			'd' => cls_normalize_domain( (string) $request->get_param( 'd' ) ),
			'p' => sanitize_key( (string) $request->get_param( 'p' ) ),
			'e' => (int) $request->get_param( 'e' ),
		);
		$sig = (string) $request->get_param( 's' );
		if ( $args['e'] < time() || ! hash_equals( self::sign( $args ), $sig ) ) {
			return self::answer( array( 'status' => 'link_expired', 'error' => __( 'This download link has expired. Check for updates again in WordPress.', 'cielo-license-server' ) ), 403 );
		}
		$product = cls_product( $args['p'] );
		$license = $args['l'] ? cls_license( $args['l'] ) : array();
		if ( 0 === $args['l'] ) {
			// A link for a site without a license: only while the product lets them update.
			if ( ! $product || 'update' !== $product['unlicensed'] ) {
				return self::answer( array( 'status' => 'invalid' ), 403 );
			}
		} elseif ( 'cielo_license' !== get_post_type( $args['l'] ) || 'revoked' === $license['status'] || cls_is_past( $license['expires'] ) || ! in_array( 'updates', cls_license_includes( $license ), true ) || ! in_array( $args['d'], $license['domains'], true ) || ! cls_license_covers( $license, $args['p'] ) ) {
			return self::answer( array( 'status' => 'invalid' ), 403 );
		}
		if ( $product && 'server' !== $product['updates_from'] ) {
			// Updates for this product come straight from GitHub or another host: this server serves no downloads.
			return self::answer( array( 'status' => 'not_served', 'error' => __( 'Updates for this plugin are not downloaded from this server. Check for updates again in WordPress.', 'cielo-license-server' ) ), 404 );
		}
		$release = ( $product && ! cls_updates_ended( $product ) ) ? self::release_for( $product ) : null;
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
		$zip      = apply_filters( 'cls_download_url', $release['zip'], $license, $product );
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', esc_url_raw( $zip ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Latest GitHub release of owner/name: version and first asset's URL. Cached for an hour.
	 * When GitHub cannot be reached or refuses (60 calls an hour without a token),
	 * the last release seen is used and GitHub is asked again after 5 minutes.
	 *
	 * @return array|null { version, zip }
	 */
	public static function latest_release( $repo ) {
		if ( ! preg_match( '#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', (string) $repo ) ) {
			return null;
		}
		$cache_key = 'cls_release_' . md5( $repo );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$last    = get_option( 'cls_last_release_' . md5( $repo ) );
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
			'https://api.github.com/repos/' . $repo . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => $headers,
			)
		);
		$data = ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
		if ( empty( $data['tag_name'] ) ) {
			if ( $last ) {
				set_transient( $cache_key, $last, 5 * MINUTE_IN_SECONDS );
			}
			return $last;
		}
		$release = array(
			'version' => ltrim( (string) $data['tag_name'], 'v' ),
			'zip'     => isset( $data['assets'][0]['browser_download_url'] ) ? (string) $data['assets'][0]['browser_download_url'] : '',
			// GitHub gives each asset's checksum as "sha256:<hex>".
			'sha256'  => isset( $data['assets'][0]['digest'] ) && preg_match( '/^sha256:([0-9a-f]{64})$/', (string) $data['assets'][0]['digest'], $m ) ? $m[1] : '',
		);
		set_transient( $cache_key, $release, HOUR_IN_SECONDS );
		update_option( 'cls_last_release_' . md5( $repo ), $release, false );
		return $release;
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
			return null;
		}
		$cache_key = 'cls_release_' . md5( 'url:' . $url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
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
			if ( $last ) {
				set_transient( $cache_key, $last, 5 * MINUTE_IN_SECONDS );
			}
			return $last;
		}
		$sha     = isset( $data['sha256'] ) && is_string( $data['sha256'] ) ? strtolower( $data['sha256'] ) : '';
		$release = array(
			'version' => $version,
			'zip'     => $zip,
			'sha256'  => preg_match( '/^[0-9a-f]{64}$/', $sha ) ? $sha : '',
		);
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
	if ( ! in_array( $domain, $license['domains'], true ) ) {
		return;
	}
	$domains = array_values( array_diff( $license['domains'], array( $domain ) ) );
	update_post_meta( $license_id, '_license_domains', $domains );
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
