<?php
// Test site only (mu-plugin): writes every email to wp-content/mail.log (one JSON per line)
// and answers GitHub's "latest release" with a pretend release.
add_filter( 'pre_wp_mail', function ( $null, $atts ) {
	file_put_contents( WP_CONTENT_DIR . '/mail.log', wp_json_encode( array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message'] ) ) . "\n", FILE_APPEND );
	return true;
}, 10, 2 );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( get_option( 'cls_test_github_down' ) && 0 === strpos( $url, 'https://api.github.com/' ) ) {
		return new WP_Error( 'http_request_failed', 'GitHub is down (test)' );
	}
	if ( preg_match( '#^https://api\.github\.com/repos/([^/]+/[^/]+)/releases/latest$#', $url, $m ) ) {
		$body = 'acme/notebook' === $m[1]
			? array( 'tag_name' => 'v2.0.0', 'assets' => array( array( 'browser_download_url' => 'https://github.com/acme/notebook/releases/download/v2.0.0/notebook.zip', 'digest' => 'sha256:' . hash( 'sha256', get_option( 'cls_test_swap' ) ? 'evil-bytes' : 'zip-bytes' ) ) ) )
			: array( 'message' => 'Not Found' );
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => isset( $body['tag_name'] ) ? 200 : 404, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	// The release list plugins read when the server points them at GitHub: a beta,
	// the 2.0.0 release and a draft (zips hold "zip-bytes").
	if ( 'https://api.github.com/repos/acme/notebook/releases?per_page=30' === $url ) {
		$asset = function ( $v ) {
			return array( array( 'browser_download_url' => 'https://github.com/acme/notebook/releases/download/v' . $v . '/notebook.zip', 'digest' => 'sha256:' . hash( 'sha256', 'zip-bytes' ) ) );
		};
		$body = array(
			array( 'tag_name' => 'v9.0.0', 'draft' => true, 'prerelease' => false, 'assets' => $asset( '9.0.0' ) ),
			array( 'tag_name' => 'v2.1.0-beta.1', 'draft' => false, 'prerelease' => true, 'assets' => $asset( '2.1.0-beta.1' ) ),
			array( 'tag_name' => 'v2.0.0', 'draft' => false, 'prerelease' => false, 'assets' => $asset( '2.0.0' ) ),
		);
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	// cielo-license.json in a public repo, and in a private one that needs the token.
	if ( preg_match( '#^https://api\.github\.com/repos/acme/(widgets|private-widgets)/contents/cielo-license\.json#', $url, $m ) ) {
		$private = 'private-widgets' === $m[1];
		if ( $private && empty( $args['headers']['Authorization'] ) ) {
			return array( 'headers' => array(), 'body' => '{"message":"Not Found"}', 'response' => array( 'code' => 404, 'message' => 'Not Found' ), 'cookies' => array(), 'filename' => null );
		}
		$body = array(
			'slug'         => $private ? 'private-widgets' : 'widgets',
			'name'         => $private ? 'Private Widgets' : 'Acme Widgets <b>Pro</b>',
			'repo'         => $private ? 'acme/private-widgets-releases' : '',
			'free_from'    => '2027-01-01',
			'free_until'   => '2027-12-31',
			'paid_expires' => '+1 year',
			'sites'        => 2,
			'buy_url'      => 'https://store.example.com/widgets/',
			'updates_from' => 'github',
			'unlicensed'   => 'notify',
			'betas'        => 'everyone',
			'features'     => 'licensed',
			'updates_end'  => '2020-01-01',
			'plans'        => array(
				'free'   => array( 'name' => 'Free', 'includes' => array( 'templates' ) ),
				'yearly' => array( 'name' => 'Yearly', 'term' => '+1 year', 'sites' => 3, 'includes' => array( 'updates', 'support', 'bogus' ) ),
			),
		);
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	// A repo with no cielo-license.json yet, and one that doesn't exist.
	if ( preg_match( '#^https://api\.github\.com/repos/acme/(Recipe-Box|nope|private-widgets)(/contents/cielo-license\.json)?$#i', $url, $m ) ) {
		$found = 'recipe-box' === strtolower( $m[1] ) && empty( $m[2] );
		return array( 'headers' => array(), 'body' => wp_json_encode( $found ? array( 'full_name' => 'acme/Recipe-Box' ) : array( 'message' => 'Not Found' ) ), 'response' => array( 'code' => $found ? 200 : 404, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	// Another update host's latest.json.
	if ( 'https://dl.example.com/notebook/latest.json' === $url ) {
		$body = array(
			'version' => '2.2.0',
			'package' => 'https://dl.example.com/notebook/notebook-2.2.0.zip',
			'sha256'  => get_option( 'cls_test_no_sha' ) ? '' : ( get_option( 'cls_test_bad_sha' ) ? str_repeat( '0', 64 ) : hash( 'sha256', 'zip-bytes' ) ),
			'beta'    => array( 'version' => '2.3.0-rc.1', 'package' => 'https://dl.example.com/notebook/notebook-2.3.0-rc.1.zip', 'sha256' => hash( 'sha256', 'zip-bytes' ) ),
		);
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	// The server pins a release by downloading its zip once (no filename: the body).
	if ( empty( $args['filename'] ) && get_option( 'cls_test_no_sha' ) && preg_match( '#^https://dl\.example\.com/notebook/#', $url ) ) {
		return new WP_Error( 'http_request_failed', 'Host down for the server (test)' );
	}
	if ( empty( $args['filename'] ) && preg_match( '#^https://(github\.com/acme/notebook/releases/download/|dl\.example\.com/notebook/)#', $url ) ) {
		return array( 'headers' => array(), 'body' => get_option( 'cls_test_swap' ) ? 'evil-bytes' : 'zip-bytes', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	// Zips from GitHub or the other host.
	if ( ! empty( $args['filename'] ) && preg_match( '#^https://(github\.com/acme/notebook/releases/download/|dl\.example\.com/notebook/)#', $url ) ) {
		file_put_contents( $args['filename'], get_option( 'cls_test_swap' ) ? 'evil-bytes' : 'zip-bytes' );
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
	}
	return $pre;
}, 10, 3 );

// Lets the tests act as if requests from this machine came from Cloudflare.
add_filter( 'cls_cloudflare_ranges', function ( $ranges ) {
	return get_option( 'cls_test_cf_local' ) ? array_merge( $ranges, array( '127.0.0.0/8', '::1/128' ) ) : $ranges;
} );

// The server's own update check (its SDK copy, pointed at cielocloud.org) stays off
// on the test site: no addresses, so it never calls out.
add_filter( 'cielo_license_server_license_servers', '__return_empty_array' );

// Lets security_test.py act as if wp-config.php set CLS_SIGNING_SECRET.
if ( get_option( 'cls_test_secret' ) && ! defined( 'CLS_SIGNING_SECRET' ) ) {
	define( 'CLS_SIGNING_SECRET', get_option( 'cls_test_secret' ) );
}
