<?php
/**
 * Release signatures for plugins that use the Cielo License Server client.
 *
 * A release signature is an Ed25519 signature, made with the plugin's release
 * key, over four lines:
 *
 *     cls-release-v1
 *     <product slug>
 *     <version>
 *     <sha256 of the zip, lowercase hex>
 *
 * It is published next to the zip as "<zip name>.sig" (a GitHub release asset)
 * or as "signature" in latest.json. The release key is separate from the
 * store's signing key: it lives only where releases are built (a protected,
 * masked CI variable) and in an offline backup, never on a WordPress site.
 *
 * Usage:
 *   php bin/release-sign.php keygen <secret-file>
 *       Makes a new release key. Writes the secret (base64, 64 bytes) to
 *       <secret-file> with mode 0600 and prints only the key id and public key,
 *       for "release_keys" in the plugin's cielo-license.json.
 *   php bin/release-sign.php public
 *       Prints the key id and public key of the secret in CLS_RELEASE_SECRET.
 *   php bin/release-sign.php sign <zip> <slug> <version> [out.sig]
 *       Signs with the secret in the environment variable CLS_RELEASE_SECRET.
 *       Writes <zip>.sig (or out.sig).
 *   php bin/release-sign.php verify <zip> <sig> <slug> <version> <public key>
 *       Exits 0 when the signature checks out.
 *
 * The secret is never printed.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
	fwrite( STDERR, "This needs PHP's sodium extension.\n" );
	exit( 2 );
}

function cls_rs_fail( $message, $code = 1 ) {
	fwrite( STDERR, $message . "\n" );
	exit( $code );
}

function cls_rs_message( $slug, $version, $sha256 ) {
	return implode( "\n", array( 'cls-release-v1', $slug, $version, strtolower( $sha256 ) ) );
}

function cls_rs_kid( $public ) {
	return substr( hash( 'sha256', $public ), 0, 16 );
}

function cls_rs_secret() {
	$raw    = trim( (string) getenv( 'CLS_RELEASE_SECRET' ) );
	$secret = '' !== $raw ? base64_decode( $raw, true ) : false;
	if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
		cls_rs_fail( 'CLS_RELEASE_SECRET is missing or is not a base64 Ed25519 secret key.' );
	}
	return $secret;
}

$args = array_slice( $argv, 1 );
$cmd  = isset( $args[0] ) ? $args[0] : '';

switch ( $cmd ) {
	case 'keygen':
		if ( empty( $args[1] ) ) {
			cls_rs_fail( 'Usage: release-sign.php keygen <secret-file>' );
		}
		if ( file_exists( $args[1] ) ) {
			cls_rs_fail( $args[1] . ' already exists; not overwriting a key.' );
		}
		$pair   = sodium_crypto_sign_keypair();
		$public = sodium_crypto_sign_publickey( $pair );
		$old    = umask( 077 );
		$ok     = file_put_contents( $args[1], base64_encode( sodium_crypto_sign_secretkey( $pair ) ) . "\n" );
		umask( $old );
		if ( false === $ok ) {
			cls_rs_fail( 'Could not write ' . $args[1] );
		}
		chmod( $args[1], 0600 );
		echo json_encode( array( cls_rs_kid( $public ) => base64_encode( $public ) ), JSON_UNESCAPED_SLASHES ) . "\n";
		break;

	case 'public':
		$public = sodium_crypto_sign_publickey_from_secretkey( cls_rs_secret() );
		echo json_encode( array( cls_rs_kid( $public ) => base64_encode( $public ) ), JSON_UNESCAPED_SLASHES ) . "\n";
		break;

	case 'sign':
		if ( count( $args ) < 4 ) {
			cls_rs_fail( 'Usage: release-sign.php sign <zip> <slug> <version> [out.sig]' );
		}
		list( , $zip, $slug, $version ) = $args;
		if ( ! is_file( $zip ) ) {
			cls_rs_fail( 'No such zip: ' . $zip );
		}
		$version = preg_replace( '/^v/', '', $version );
		$secret  = cls_rs_secret();
		$public  = sodium_crypto_sign_publickey_from_secretkey( $secret );
		$sha256  = hash_file( 'sha256', $zip );
		$sig     = array(
			'v'       => 1,
			'alg'     => 'ed25519',
			'kid'     => cls_rs_kid( $public ),
			'slug'    => $slug,
			'version' => $version,
			'sha256'  => $sha256,
			'sig'     => base64_encode( sodium_crypto_sign_detached( cls_rs_message( $slug, $version, $sha256 ), $secret ) ),
		);
		$out = isset( $args[4] ) ? $args[4] : $zip . '.sig';
		file_put_contents( $out, json_encode( $sig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
		echo 'Signed ' . basename( $zip ) . ' ' . $version . ' (' . $sha256 . ') with key ' . $sig['kid'] . ': ' . $out . "\n";
		break;

	case 'verify':
		if ( count( $args ) < 6 ) {
			cls_rs_fail( 'Usage: release-sign.php verify <zip> <sig> <slug> <version> <public key>' );
		}
		list( , $zip, $sig_file, $slug, $version, $key ) = $args;
		$version = preg_replace( '/^v/', '', $version );
		$sig     = json_decode( (string) file_get_contents( $sig_file ), true );
		$public  = base64_decode( $key, true );
		$raw     = is_array( $sig ) && isset( $sig['sig'] ) ? base64_decode( (string) $sig['sig'], true ) : false;
		if ( false === $public || 32 !== strlen( $public ) || false === $raw || 64 !== strlen( $raw ) ) {
			cls_rs_fail( 'Unreadable key or signature.' );
		}
		if ( ! isset( $sig['kid'] ) || cls_rs_kid( $public ) !== $sig['kid'] ) {
			cls_rs_fail( 'Signed with another key (' . ( isset( $sig['kid'] ) ? $sig['kid'] : '?' ) . ').' );
		}
		if ( ! sodium_crypto_sign_verify_detached( $raw, cls_rs_message( $slug, $version, hash_file( 'sha256', $zip ) ), $public ) ) {
			cls_rs_fail( 'The signature does not check out.' );
		}
		echo "OK\n";
		break;

	default:
		cls_rs_fail( "Usage: release-sign.php keygen|public|sign|verify …\nSee the comment at the top of this file.", 2 );
}
