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
 * Answers also carry a second signature, `signature2` (v 2), over:
 *   cls-sig-v2, action, site, plugin, status, expires, updates_end,
 *   new_version, package, package_sha256, includes, offers, unlicensed,
 *   buy_url, features, ts
 * so newer clients can trust the product's offers (what the License box shows)
 * too. `signature` (v 1) stays exactly as before, so clients already shipped
 * keep checking it and ignore the new fields.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Signing {

	/** Fields covered by the signature, in order. */
	const FIELDS = array( 'action', 'site', 'plugin', 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes', 'ts' );

	/** Fields covered by the second (v2) signature, in order. */
	const FIELDS_V2 = array( 'action', 'site', 'plugin', 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes', 'offers', 'unlicensed', 'buy_url', 'features', 'ts' );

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
	/** A base64 secret key decoded, or '' when it is not a valid Ed25519 secret key. */
	private static function decode( $b64 ) {
		$secret = base64_decode( (string) $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
		return ( false !== $secret && SODIUM_CRYPTO_SIGN_SECRETKEYBYTES === strlen( $secret ) ) ? $secret : '';
	}

	/** The key id of a secret key (see key_id()). */
	private static function id_of( $secret ) {
		return substr( hash( 'sha256', sodium_crypto_sign_publickey_from_secretkey( $secret ) ), 0, 16 );
	}

	/**
	 * Where the signing key is kept, for Setup and Site Health:
	 *   constant  unset | invalid | ok   (CLS_SIGNING_SECRET in wp-config.php)
	 *   db_copy   whether wp_options still holds a key (cls_signing_secret)
	 *   db_id     that key's id, or ''
	 *   same      true when the constant and the database copy are the same key,
	 *             false when they differ (answers are signed with the constant's
	 *             key, which client plugins built with the other one refuse)
	 *
	 * @return array{constant: string, db_copy: bool, db_id: string, same: bool|null}
	 */
	public static function key_state() {
		$state = array(
			'constant' => 'unset',
			'db_copy'  => false,
			'db_id'    => '',
			'same'     => null,
		);
		if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
			return $state;
		}
		$constant = '';
		if ( defined( 'CLS_SIGNING_SECRET' ) && CLS_SIGNING_SECRET ) {
			$constant          = self::decode( CLS_SIGNING_SECRET );
			$state['constant'] = '' === $constant ? 'invalid' : 'ok';
		}
		$saved = self::decode( get_option( 'cls_signing_secret', '' ) );
		if ( '' !== $saved ) {
			$state['db_copy'] = true;
			$state['db_id']   = self::id_of( $saved );
			if ( '' !== $constant ) {
				$state['same'] = hash_equals( $saved, $constant );
			}
		}
		return $state;
	}

	/**
	 * Removes the database copy of the signing key once wp-config.php holds the
	 * same key, so a database backup or leak no longer carries it. Refused (false)
	 * in every other case.
	 */
	public static function drop_database_copy() {
		$state = self::key_state();
		if ( 'ok' !== $state['constant'] || ! $state['db_copy'] || true !== $state['same'] ) {
			return false;
		}
		return delete_option( 'cls_signing_secret' );
	}

	public static function public_key() {
		$secret = self::secret();
		return '' === $secret ? '' : base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
	}

	/** Key id: the first 16 hex characters of the public key's SHA-256. */
	public static function key_id() {
		$public = self::public_key();
		return '' === $public ? '' : substr( hash( 'sha256', base64_decode( $public ) ), 0, 16 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
	}

	/** The text that is signed for an answer (version 1 or 2). */
	public static function message( $fields, $version = 1 ) {
		$lines = array( 2 === $version ? 'cls-sig-v2' : 'cls-sig-v1' );
		foreach ( 2 === $version ? self::FIELDS_V2 : self::FIELDS as $field ) {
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
		foreach ( array( 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes', 'offers', 'unlicensed', 'buy_url', 'features' ) as $field ) {
			$fields[ $field ] = isset( $data[ $field ] ) && is_scalar( $data[ $field ] ) ? (string) $data[ $field ] : '';
		}
		foreach ( array( 1 => 'signature', 2 => 'signature2' ) as $version => $key ) {
			$data[ $key ] = array(
				'v'    => $version,
				'alg'  => 'ed25519',
				'kid'  => self::key_id(),
				'site' => $site,
				'ts'   => $fields['ts'],
				'sig'  => base64_encode( sodium_crypto_sign_detached( self::message( $fields, $version ), $secret ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A signature, not code.
			);
		}
		return $data;
	}
}
