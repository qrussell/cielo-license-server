<?php
// Demo sites only (mu-plugin, see setup.sh): no email leaves, GitHub answers with
// made-up releases, no rate limits, and nothing on the screen that says "test site".
define( 'CLS_LIBRARY_DIR', '/tmp/cls-demo/library' );
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'cls_rate_limits', function ( $limits ) {
	return array_map( function () {
		return 100000;
	}, $limits );
} );
add_filter( 'cielo_license_server_license_servers', '__return_empty_array' );
add_filter( 'pre_option_show_avatars', '__return_zero' );
add_action( 'admin_bar_menu', function ( $bar ) {
	foreach ( array( 'sqlite-db-integration', 'woocommerce-site-visibility-badge', 'comments', 'updates' ) as $node ) {
		$bar->remove_node( $node );
	}
}, 9999 );
add_filter( 'all_plugins', function ( $plugins ) {
	unset( $plugins['sqlite-database-integration/load.php'] );
	return $plugins;
} );
add_filter( 'home_url', function ( $url ) { // Shown as https in texts to copy.
	return isset( $_GET['page'] ) && 'cls-integrate' === $_GET['page'] ? str_replace( 'http://', 'https://', $url ) : $url;
} );
add_filter( 'admin_footer_text', '__return_empty_string' );
add_filter( 'update_footer', '__return_empty_string', 99 );
add_filter( 'woocommerce_admin_disabled', '__return_true' );
add_action( 'admin_init', function () {
	remove_action( 'admin_notices', 'update_nag', 3 );
} );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( preg_match( '/\.example\.com$/', $host ) ) {
		return $pre;
	}
	$answer  = function ( $body, $code = 200 ) {
		return array( 'headers' => array(), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};
	$release = array( 'task-board' => '1.6.0', 'recipe-box' => '3.2.1', 'project-docs' => '2.0.3', 'recipe-box-sync' => '1.1.0' );
	if ( preg_match( '#^https://api\.github\.com/repos/example/([a-z-]+)/releases(/latest|\?.*)?$#', $url, $m ) && isset( $release[ $m[1] ] ) ) {
		$v    = $release[ $m[1] ];
		$body = array( 'tag_name' => 'v' . $v, 'draft' => false, 'prerelease' => false, 'body' => "- New calendar view\n- Faster search", 'assets' => array( array( 'name' => $m[1] . '.zip', 'browser_download_url' => "https://github.com/example/{$m[1]}/releases/download/v{$v}/{$m[1]}.zip", 'digest' => 'sha256:' . hash( 'sha256', $m[1] ) ) ) );
		return $answer( '/latest' === ( isset( $m[2] ) ? $m[2] : '' ) ? $body : array( $body ) );
	}
	if ( preg_match( '#^https://github\.com/example/([a-z-]+)/releases/download/#', $url, $m ) ) {
		return $answer( $m[1] );
	}
	if ( 'https://api.github.com/repos/example/task-board/git/trees/HEAD?recursive=1' === $url ) {
		return $answer( array( 'tree' => array( array( 'path' => 'product-page.md', 'type' => 'blob', 'sha' => str_repeat( 'a', 40 ), 'size' => 900 ) ) ) );
	}
	if ( 'https://api.github.com/repos/example/task-board/git/blobs/' . str_repeat( 'a', 40 ) === $url ) {
		return $answer( "---\ntagline: Plan your team's work on one clear board.\nwebsite: https://task-board.example.com/\ndocumentation: https://task-board.example.com/guide/\n---\n\nTask Board adds a shared board to your WordPress site. It is for small teams and clubs who want to see who does what, without another account to sign in to.\n\n## Features\n\n- **Boards**: drag tasks from one column to the next.\n- **Calendar view**: every due date on one month.\n- **Reminders**: an email the day before something is due.\n- **Your data stays yours**: everything is in your own WordPress database.\n\n## Frequently asked questions\n\n### Does it work with any theme?\n\nYes. The board takes your theme's fonts.\n\n### What happens to my tasks if I turn it off?\n\nThey stay, and are back when you turn it on again.\n" );
	}
	if ( 'https://api.github.com/repos/example/time-sheets' === $url ) {
		return $answer( array( 'full_name' => 'example/time-sheets' ) );
	}
	return $answer( array( 'message' => 'Not Found' ), 404 );
}, 10, 3 );
