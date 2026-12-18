<?php
/**
 * Signed answers. Every answer to a client plugin carries an Ed25519 signature
 * that clients check with the public key built into them, so an answer (and an
 * update package link) can only come from this server, even if its domain
 * lapses or is taken over.
 *
 * The secret key is the constant CLS_SIGNING_SECRET in wp-config.php (base64 of
 * the 64-byte Ed25519 secret key) when defined, otherwise a key made on first
 * use and kept in the option cls_signing_secret. Back it up: a lost key means
 * every client plugin needs an update with a new public key.
 *
 * Signed text (lines joined by "\n", missing fields as ""):
 *   cls-sig-v1, action, site, plugin, status, expires, updates_end,
 *   new_version, package, package_sha256, includes, ts
 * `site` is the domain as the server stored it; clients check it is their own
 * and that `ts` is recent.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Signing {

	/** Fields covered by the signature, in order. */
	const FIELDS = array( 'action', 'site', 'plugin', 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes', 'ts' );

	/** The 64-byte secret key, or '' when signing is not possible. */
	private static function secret() {
		if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
			return '';
		}
		if ( defined( 'CLS_SIGNING_SECRET' ) && CLS_SIGNING_SECRET ) {
			$secret = base64_decode( (string) CLS_SIGNING_SECRET, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
			return ( false !== $secret && SODIUM_CRYPTO_SIGN_SECRETKEYBYTES === strlen( $secret ) ) ? $secret : '';
		}
		$saved  = (string) get_option( 'cls_signing_secret', '' );
		$secret = '' === $saved ? false : base64_decode( $saved, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
		if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			$secret = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
			add_option( 'cls_signing_secret', base64_encode( $secret ), '', false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
			// Another request may have made one first: use whichever was saved.
			$secret = base64_decode( (string) get_option( 'cls_signing_secret' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
		}
		return (string) $secret;
	}

	/** The public key, base64, or ''. */
	public static function public_key() {
		$secret = self::secret();
		return '' === $secret ? '' : base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
	}

	/** Key id: the first 16 hex characters of the public key's SHA-256. */
	public static function key_id() {
		$public = self::public_key();
		return '' === $public ? '' : substr( hash( 'sha256', base64_decode( $public ) ), 0, 16 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
	}

	/** The text that is signed for an answer. */
	public static function message( $fields ) {
		$lines = array( 'cls-sig-v1' );
		foreach ( self::FIELDS as $field ) {
			$lines[] = isset( $fields[ $field ] ) ? (string) $fields[ $field ] : '';
		}
		return implode( "\n", $lines );
	}

	/**
	 * Adds `signature` to an answer.
	 *
	 * @param array  $data   The answer.
	 * @param string $action activate | deactivate | verify | update.
	 * @param string $site   The domain as stored.
	 * @param string $plugin The product slug the call was for.
	 */
	public static function sign( $data, $action, $site, $plugin ) {
		$secret = self::secret();
		if ( '' === $secret || ! is_array( $data ) ) {
			return $data;
		}
		$fields = array(
			'action' => $action,
			'site'   => $site,
			'plugin' => $plugin,
			'ts'     => time(),
		);
		foreach ( array( 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes' ) as $field ) {
			$fields[ $field ] = isset( $data[ $field ] ) ? (string) $data[ $field ] : '';
		}
		$data['signature'] = array(
			'v'    => 1,
			'alg'  => 'ed25519',
			'kid'  => self::key_id(),
			'site' => $site,
			'ts'   => $fields['ts'],
			'sig'  => base64_encode( sodium_crypto_sign_detached( self::message( $fields ), $secret ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A signature, not code.
		);
		return $data;
	}
}
