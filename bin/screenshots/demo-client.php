<?php
// The customer's site for the screenshots (see setup.sh): two made-up plugins that ship
// the SDK, one with premium features and a trial, one with an update waiting.
$_SERVER['HTTP_HOST']   = 'pat-plans.example.com';
$_SERVER['REQUEST_URI'] = '/';
require getenv( 'SITE' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
update_option( 'blogname', 'Pat Plans' );
wp_update_user( array( 'ID' => 1, 'display_name' => 'Pat', 'user_email' => 'pat@example.com' ) );
update_option( 'admin_email', 'pat@example.com' );
$active = array();
foreach ( array( 'task-board' => array( 'Task Board', '1.5.2', 'Boards, lists and due dates.' ), 'recipe-box' => array( 'Recipe Box', '3.2.1', 'Recipes with photos, ratings and shopping lists.' ) ) as $slug => $p ) {
	$dir = WP_PLUGIN_DIR . '/' . $slug;
	wp_mkdir_p( $dir );
	exec( escapeshellarg( getenv( 'REPO' ) . '/bin/copy-sdk.sh' ) . ' ' . escapeshellarg( $dir . '/cielo-license' ) );
	$json = (string) shell_exec( 'SITE=' . escapeshellarg( getenv( 'STORE' ) ) . ' php ' . escapeshellarg( __DIR__ . '/demo-store.php' ) . ' config ' . $slug );
	// The pages show https addresses; this computer answers on http.
	file_put_contents( $dir . '/cielo-license.json', str_replace( 'https://licenses.example.com', 'http://licenses.example.com', $json ) );
	file_put_contents( "$dir/$slug.php", "<?php\n/**\n * Plugin Name: {$p[0]}\n * Description: {$p[2]}\n * Version: {$p[1]}\n * Author: Example Plugins\n * Update URI: https://shop.example.com/$slug\n */\nrequire_once __DIR__ . '/cielo-license/cielo-license.php';\ncielo_license_register( __FILE__ );\n" );
	$active[] = "$slug/$slug.php";
}
foreach ( array( 'hello.php', 'akismet/akismet.php' ) as $extra ) {
	if ( file_exists( WP_PLUGIN_DIR . '/' . $extra ) ) {
		is_dir( WP_PLUGIN_DIR . '/' . dirname( $extra ) ) && 'hello.php' !== $extra ? exec( 'rm -rf ' . escapeshellarg( WP_PLUGIN_DIR . '/' . dirname( $extra ) ) ) : unlink( WP_PLUGIN_DIR . '/' . $extra );
	}
}
update_option( 'active_plugins', $active );
echo "Customer's site is ready\n";
