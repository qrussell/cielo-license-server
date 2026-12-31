<?php
// Test site only (mu-plugin, put there by private_zip_test.py): a private GitHub repo,
// acme/secret, whose releases only answer a call with the right token. The file's own
// address works without it, as GitHub's does, and must never be sent the token.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$answer = function ( $code, $body, $headers = array() ) {
		return array( 'headers' => $headers, 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};
	$auth = isset( $args['headers']['Authorization'] ) ? $args['headers']['Authorization'] : '';
	if ( preg_match( '#^https://files\.example\.net/([\w.-]+)\.zip\?sig=1$#', $url, $m ) ) {
		$bytes = 'all' === get_option( 'cls_test_swap' ) ? 'evil' : 'zip ' . $m[1]; // 'all': the file itself was replaced, not only its digest.
		if ( '' !== $auth ) {
			update_option( 'cls_test_token_leaked', 1 );
		}
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $bytes );
		}
		return array_merge( $answer( 200, $bytes ), array( 'filename' => $args['filename'] ) );
	}
	if ( 0 === strpos( $url, 'https://github.com/acme/secret/' ) ) {
		return $answer( 404, 'Not Found' );
	}
	if ( ! preg_match( '#^https://api\.github\.com/repos/acme/secret/(.+)$#', $url, $m ) ) {
		return $pre;
	}
	if ( 'Bearer good_token' !== $auth ) {
		return $answer( 404, array( 'message' => 'Not Found' ) );
	}
	$release = function ( $id, $v, $more = array() ) {
		return $more + array(
			'tag_name'   => 'v' . $v,
			'draft'      => false,
			'prerelease' => false !== strpos( $v, '-' ),
			'body'       => 'Notes ' . $v,
			'assets'     => array( array(
				'url'                  => 'https://api.github.com/repos/acme/secret/releases/assets/' . $id,
				'browser_download_url' => 'https://github.com/acme/secret/releases/download/v' . $v . '/secret.zip',
				'digest'               => 'sha256:' . hash( 'sha256', get_option( 'cls_test_swap' ) ? 'evil' : 'zip ' . $v ),
			) ),
		);
	};
	$stable = get_option( 'cls_test_stable' );
	if ( 'releases/latest' === $m[1] ) {
		return $stable ? $answer( 200, $release( 3, $stable ) ) : $answer( 404, array( 'message' => 'Not Found' ) );
	}
	if ( 'releases?per_page=30' === $m[1] ) {
		$list = array( $release( 9, '9.0.0', array( 'draft' => true ) ), $release( 1, '1.0.0-beta.9' ), $release( 2, '1.0.0-beta.10' ) );
		return $answer( 200, get_option( 'cls_test_empty' ) ? array() : array_merge( $list, $stable ? array( $release( 3, $stable ) ) : array() ) );
	}
	if ( preg_match( '#^releases/assets/(\d)$#', $m[1], $a ) ) {
		$names = array( 1 => '1.0.0-beta.9', 2 => '1.0.0-beta.10', 3 => $stable );
		if ( 'application/octet-stream' !== $args['headers']['Accept'] || 0 !== $args['redirection'] ) {
			return $answer( 500, 'The call should ask for the file and not follow it.' );
		}
		return $answer( 302, '', array( 'location' => 'https://files.example.net/' . $names[ (int) $a[1] ] . '.zip?sig=1' ) );
	}
	return $answer( 404, '{}' );
}, 20, 3 ); // After test-helpers.php, which answers "no release" for every other repo.
