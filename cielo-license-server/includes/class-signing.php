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
 * too. A third one, `signature3` (v 3, first line cls-sig-v3), covers the same
 * fields and then `terms`, before ts: a JSON text with the product's other
 * terms (trial, what happens after the end, usage terms; docs/API.md). New
 * settings go into that text, so they need no further signature. The earlier
 * signatures stay exactly as before, so clients already shipped keep checking
 * them and ignore the new fields.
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

	/** Fields covered by the third (v3) signature, in order: v2's and the terms. */
	const FIELDS_V3 = array( 'action', 'site', 'plugin', 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes', 'offers', 'unlicensed', 'buy_url', 'features', 'terms', 'ts' );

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

	/**
	 * The next signing key, prepared for a key change: CLS_SIGNING_SECRET_NEXT in
	 * wp-config.php, or the option cls_signing_next. '' when none, or when it is
	 * already the current key.
	 */
	private static function next_secret() {
		if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
			return '';
		}
		$next = defined( 'CLS_SIGNING_SECRET_NEXT' ) && CLS_SIGNING_SECRET_NEXT ? self::decode( CLS_SIGNING_SECRET_NEXT ) : self::decode( get_option( 'cls_signing_next', '' ) );
		$now  = self::secret();
		return ( '' === $next || ( '' !== $now && hash_equals( $now, $next ) ) ) ? '' : $next;
	}

	/** The next key as {kid, public_key}, or null when none is prepared. */
	public static function next_key() {
		$next = self::next_secret();
		if ( '' === $next ) {
			return null;
		}
		$public = sodium_crypto_sign_publickey_from_secretkey( $next );
		return array(
			'kid'        => self::id_of( $next ),
			'public_key' => base64_encode( $public ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
		);
	}

	/** The next key's secret, base64, for its backup; '' when none. */
	public static function next_secret_b64() {
		$next = self::next_secret();
		return '' === $next ? '' : base64_encode( $next ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
	}

	/**
	 * Every public key client plugins should carry: key id => base64 public key,
	 * the current key first, then the next one when prepared. Answers are signed
	 * with the current key only.
	 */
	public static function keys() {
		$keys = array();
		if ( '' !== self::public_key() ) {
			$keys[ self::key_id() ] = self::public_key();
		}
		$next = self::next_key();
		if ( $next ) {
			$keys[ $next['kid'] ] = $next['public_key'];
		}
		return $keys;
	}

	/**
	 * Makes the next signing key (kept in the option cls_signing_next until the
	 * change) unless one is prepared already. Returns its key id, or ''.
	 */
	public static function prepare_next() {
		if ( '' === self::secret() ) {
			return '';
		}
		if ( '' === self::next_secret() ) {
			delete_option( 'cls_signing_next' );
			add_option( 'cls_signing_next', base64_encode( sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) ), '', false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
		}
		$next = self::next_key();
		return $next ? $next['kid'] : '';
	}

	/** Forgets a prepared next key that was never switched to. */
	public static function discard_next() {
		return delete_option( 'cls_signing_next' );
	}

	/**
	 * Switches to the next key when the key lives in the database (no
	 * CLS_SIGNING_SECRET): answers are signed with it from now on, and the old
	 * key is kept as cls_signing_previous so the change can be undone. With the
	 * constant, the change is made in wp-config.php instead (see settle()).
	 */
	public static function switch_to_next() {
		if ( defined( 'CLS_SIGNING_SECRET' ) && CLS_SIGNING_SECRET ) {
			return false;
		}
		$next = self::next_secret();
		$now  = self::secret();
		if ( '' === $next || '' === $now ) {
			return false;
		}
		update_option( 'cls_signing_previous', base64_encode( $now ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
		update_option( 'cls_signing_secret', base64_encode( $next ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
		delete_option( 'cls_signing_next' );
		update_option( 'cls_signing_switched_at', time(), false );
		return true;
	}

	/** The key id of the key used before the last change, or ''. */
	public static function previous_id() {
		$previous = self::decode( get_option( 'cls_signing_previous', '' ) );
		return '' === $previous ? '' : self::id_of( $previous );
	}

	/**
	 * Undoes the last key change (database key only): the previous key signs
	 * again, and the key switched away from becomes the prepared next key.
	 */
	public static function switch_back() {
		if ( defined( 'CLS_SIGNING_SECRET' ) && CLS_SIGNING_SECRET ) {
			return false;
		}
		$previous = self::decode( get_option( 'cls_signing_previous', '' ) );
		$now      = self::secret();
		if ( '' === $previous || '' === $now ) {
			return false;
		}
		update_option( 'cls_signing_next', base64_encode( $now ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
		update_option( 'cls_signing_secret', base64_encode( $previous ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
		delete_option( 'cls_signing_previous' );
		return true;
	}

	/**
	 * Finishes a key change made in wp-config.php: when CLS_SIGNING_SECRET now
	 * holds the prepared next key, the old key's database copy (if any) is kept
	 * as cls_signing_previous instead, and the prepared key is no longer "next".
	 * Without this, Setup would warn that the constant is not the key used before.
	 */
	public static function settle() {
		if ( ! function_exists( 'sodium_crypto_sign_detached' ) || ! defined( 'CLS_SIGNING_SECRET' ) || ! CLS_SIGNING_SECRET ) {
			return false;
		}
		$constant = self::decode( CLS_SIGNING_SECRET );
		$next     = defined( 'CLS_SIGNING_SECRET_NEXT' ) && CLS_SIGNING_SECRET_NEXT ? self::decode( CLS_SIGNING_SECRET_NEXT ) : self::decode( get_option( 'cls_signing_next', '' ) );
		if ( '' === $constant || '' === $next || ! hash_equals( $constant, $next ) ) {
			return false;
		}
		$old = self::decode( get_option( 'cls_signing_secret', '' ) );
		if ( '' !== $old && ! hash_equals( $old, $constant ) ) {
			update_option( 'cls_signing_previous', base64_encode( $old ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
		}
		delete_option( 'cls_signing_secret' );
		delete_option( 'cls_signing_next' );
		update_option( 'cls_signing_switched_at', time(), false );
		return true;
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

	/** The text that is signed for an answer (version 1, 2 or 3). */
	public static function message( $fields, $version = 1 ) {
		$sets  = array( 1 => self::FIELDS, 2 => self::FIELDS_V2, 3 => self::FIELDS_V3 );
		$lines = array( 'cls-sig-v' . $version );
		foreach ( $sets[ $version ] as $field ) {
			$lines[] = isset( $fields[ $field ] ) ? (string) $fields[ $field ] : '';
		}
		return implode( "\n", $lines );
	}

	/** Signs a text with the current key, for answers to nodes (its first line says what it is). Base64, or "". */
	public static function sign_text( $text ) {
		$secret = self::secret();
		return '' === $secret ? '' : base64_encode( sodium_crypto_sign_detached( (string) $text, $secret ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A signature, not code.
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
		foreach ( array( 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes', 'offers', 'unlicensed', 'buy_url', 'features', 'terms' ) as $field ) {
			$fields[ $field ] = isset( $data[ $field ] ) && is_scalar( $data[ $field ] ) ? (string) $data[ $field ] : '';
		}
		foreach ( array( 1 => 'signature', 2 => 'signature2', 3 => 'signature3' ) as $version => $key ) {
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
