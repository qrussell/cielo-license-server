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
			? array( 'tag_name' => 'v2.0.0', 'assets' => array( array( 'browser_download_url' => 'https://github.com/acme/notebook/releases/download/v2.0.0/notebook.zip', 'digest' => 'sha256:' . str_repeat( 'ab', 32 ) ) ) )
			: array( 'message' => 'Not Found' );
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => isset( $body['tag_name'] ) ? 200 : 404, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	return $pre;
}, 10, 3 );

// Lets the tests act as if requests from this machine came from Cloudflare.
add_filter( 'cls_cloudflare_ranges', function ( $ranges ) {
	return get_option( 'cls_test_cf_local' ) ? array_merge( $ranges, array( '127.0.0.0/8', '::1/128' ) ) : $ranges;
} );
