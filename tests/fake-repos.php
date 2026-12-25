<?php
// Test site only (mu-plugin, put there by product_page_test.py): answers GitHub's file list
// and file contents for repos kept as folders, <CLS_FAKE_REPOS>/<owner>/<name>/.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( ! preg_match( '#^https://api\.github\.com/repos/([\w.-]+/[\w.-]+)/git/(trees/HEAD\?recursive=1|blobs/([0-9a-f]{40}))$#', $url, $m ) ) {
		return $pre;
	}
	$log = get_option( 'cls_fake_calls', array() );
	update_option( 'cls_fake_calls', array_merge( $log, array( $url ) ), false );
	$root   = ( getenv( 'CLS_FAKE_REPOS' ) ? getenv( 'CLS_FAKE_REPOS' ) : '/tmp/cls-fake-repos' ) . '/' . $m[1];
	$answer = function ( $code, $body ) {
		return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};
	if ( get_option( 'cls_test_github_down' ) ) {
		return new WP_Error( 'http_request_failed', 'GitHub is down (test)' );
	}
	if ( ! is_dir( $root ) || ( is_file( "$root/.private" ) && empty( $args['headers']['Authorization'] ) ) ) {
		return $answer( 404, '{"message":"Not Found"}' );
	}
	$tree = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		$body = file_get_contents( $file );
		$sha  = sha1( 'blob ' . strlen( $body ) . "\0" . $body );
		if ( isset( $m[3] ) && $m[3] === $sha ) {
			return $answer( 200, $body );
		}
		$tree[] = array( 'path' => substr( $file, strlen( $root ) + 1 ), 'type' => 'blob', 'sha' => $sha, 'size' => strlen( $body ) );
	}
	return isset( $m[3] ) ? $answer( 404, '{}' ) : $answer( 200, wp_json_encode( array( 'tree' => $tree, 'truncated' => false ) ) );
}, 9, 3 );
