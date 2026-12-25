<?php
// The demo store for the screenshots (see setup.sh): products, plans, licenses, sites,
// library, shops and history, all made up. "demo-store.php config <slug>" prints a
// product's cielo-license.json instead.
$_SERVER['HTTP_HOST']   = 'shop.example.com';
$_SERVER['REQUEST_URI'] = '/';
require getenv( 'SITE' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if ( isset( $argv[1] ) && 'config' === $argv[1] ) {
	echo CLS_Integrate::config_json( $argv[2] );
	exit;
}
global $wpdb;
wp_set_current_user( 1 );
mt_srand( 7 );
$now = time();
$day = DAY_IN_SECONDS;

/* ---------- The site ---------- */
wp_update_user( array( 'ID' => 1, 'display_name' => 'Jordan', 'user_email' => 'jordan@example.com' ) );
foreach ( array(
	'blogname'                   => 'Example Plugins',
	'admin_email'                => 'jordan@example.com',
	'cls_store_name'             => 'Example Plugins',
	'cls_api_url'                => 'https://licenses.example.com/wp-json/cielo-licenses/v1/',
	'cls_address_check'          => array( 'url' => 'https://licenses.example.com/wp-json/cielo-licenses/v1/', 'ok' => true, 'at' => $now ),
	'cls_test_email_at'          => $now,
	'cls_account_url'            => 'https://shop.example.com/my-licenses/',
	'cls_look'                   => array( 'mode' => 'preset', 'preset' => (string) key( CLS_Theme::presets() ), 'brand' => '#1d4ed8', 'accent' => '#f59e0b' ),
	'woocommerce_coming_soon'    => 'no',
	'woocommerce_currency'       => 'USD',
	'woocommerce_onboarding_profile'    => array( 'skipped' => true, 'completed' => true ),
	'woocommerce_task_list_hidden'      => 'yes',
	'woocommerce_allow_tracking' => 'no',
) as $name => $value ) {
	update_option( $name, $value );
}
$signup = get_page_by_path( 'free' );
wp_update_post( array( 'ID' => $signup->ID, 'post_title' => 'Sign up', 'post_name' => 'sign-up', 'post_content' => '[cielo_license_signup]' ) );
update_option( 'cls_signup_page', $signup->ID );

/* ---------- Products and plans ---------- */
update_option( 'cls_products', array(
	'task-board'      => array( 'name' => 'Task Board', 'repo' => 'example/task-board', 'free_from' => '2026-12-01', 'free_until' => '2027-12-31', 'buy_url' => 'https://shop.example.com/task-board/' ),
	'recipe-box'      => array(
		'name' => 'Recipe Box', 'repo' => 'example/recipe-box', 'buy_url' => 'https://shop.example.com/recipe-box/', 'features' => 'licensed', 'trial_days' => 14, 'grace_days' => 7,
		'premium_features' => 'export-pdf, meal-planner', 'premium_off' => 'PDF export and the meal planner are off. Recipes and plans already made stay available.',
		'usage_terms' => 'The free version is yours to keep. A license adds PDF export, the meal planner and support.',
	),
	'recipe-box-sync' => array( 'name' => 'Recipe Box Sync', 'repo' => 'example/recipe-box-sync', 'buy_url' => 'https://shop.example.com/recipe-box-sync/', 'features' => 'licensed', 'addon_of' => 'recipe-box' ),
	'project-docs'    => array( 'name' => 'Project Docs', 'repo' => 'example/project-docs', 'buy_url' => 'https://shop.example.com/project-docs/', 'unlicensed' => 'notify', 'multisite' => 'site' ),
) );
$plan = function ( $name, $price, $term, $sites, $includes ) {
	return array( 'name' => $name, 'price' => $price, 'term' => $term, 'max_domains' => $sites, 'includes' => $includes, 'woo_product_id' => 0 );
};
update_option( 'cls_plans', array(
	'recipe-box'      => array(
		'personal' => $plan( 'Personal', '39', '+1 year', 1, array( 'updates', 'templates' ) ),
		'business' => $plan( 'Business', '89', '+1 year', 5, array( 'updates', 'templates', 'support' ) ),
		'lifetime' => $plan( 'Lifetime', '149', '', 1, array( 'updates', 'templates' ) ),
	),
	'recipe-box-sync' => array( 'yearly' => $plan( 'Yearly', '19', '+1 year', 1, array( 'updates' ) ) ),
	'project-docs'    => array(
		'yearly' => $plan( 'Yearly', '49', '+1 year', 1, array( 'updates' ) ),
		'agency' => $plan( 'Agency', '199', '+1 year', 0, array( 'updates', 'support' ) ),
	),
) );
CLS_Prices::sync();
foreach ( get_option( 'cls_plans' ) as $slug => $plans ) {
	foreach ( $plans as $p ) {
		wp_update_post( array( 'ID' => $p['woo_product_id'], 'post_status' => 'publish' ) );
	}
}

CLS_Product_Page::make( 'task-board' );
wp_update_post( array( 'ID' => CLS_Product_Page::get( 'task-board' )['page'], 'post_status' => 'publish' ) );

/* ---------- Licenses and sites ---------- */
cls_terms_record();
$_SERVER['HTTP_HOST'] = 'licenses.example.com';
$call = function ( $action, $body ) {
	$request = new WP_REST_Request( 'POST', '/cielo-licenses/v1/' . $action );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request )->get_data();
};
$themes = array( array( 'Twenty Twenty-Five', '1.3' ), array( 'Paper', '2.1' ), array( 'Granite', '4.0' ), array( 'Bakery', '1.8' ) );
$wps    = array( '6.9.1', '6.9.1', '6.9.1', '6.8.3', '6.7.4' );
$phps   = array( '8.3.14', '8.3.14', '8.2.26', '8.4.2', '7.4.33' );
$report = function ( $n, $licensed ) use ( $themes, $wps, $phps ) {
	$t = $themes[ $n % 4 ];
	return array(
		'level' => 'full', 'wp' => $wps[ $n % 5 ], 'php' => $phps[ ( $n * 3 ) % 5 ], 'active' => true, 'licensed' => $licensed, 'sdk' => $n % 6 ? '1.2.6' : '1.2.4',
		'env'   => array( 'server' => $n % 2 ? 'nginx/1.26' : 'Apache/2.4', 'db' => '10.11.8-MariaDB', 'multisite' => false, 'locale' => 'en_US', 'php_memory' => '256M', 'wp_memory' => '40M', 'theme' => array( 'name' => $t[0], 'version' => $t[1] ), 'parent_theme' => array( 'name' => '', 'version' => '' ), 'plugins' => array( 'contact-forms/contact-forms.php' => '5.1.2', 'photo-gallery/photo-gallery.php' => '3.0.4' ) ),
	);
};
$versions = array( 'task-board' => array( '1.6.0', '1.6.0', '1.6.0', '1.5.2', '1.5.2', '1.4.0' ), 'recipe-box' => array( '3.2.1', '3.2.1', '3.2.0', '3.1.4' ), 'recipe-box-sync' => array( '1.1.0' ), 'project-docs' => array( '2.0.3', '2.0.3', '1.9.8' ) );
$n        = 0;
$check_in = function ( $slug, $domain, $license = null ) use ( &$n, $call, $report, $versions ) {
	++$n;
	$v    = $versions[ $slug ];
	$body = array( 'domain' => $domain, 'plugin' => $slug, 'version' => $v[ $n % count( $v ) ] );
	if ( $license ) {
		$body += array( 'license_key' => $license['key'], 'email' => $license['email'] );
		$call( 'activate', $body );
	}
	return $call( 'update', $body + array( 'report' => $report( $n, (bool) $license ) ) );
};
$ids = array();
foreach ( array(
	array( 'pat@example.com', 'task-board', 'free', 'free', '', 1, array() ),
	array( 'pat@example.com', 'recipe-box', 'paid', 'business', '+1 year', 5, array( 'pat-bakes.example.com', 'pat-cooks.example.net', 'staging.pat-bakes.example.com' ) ),
	array( 'mia@example.org', 'project-docs', 'paid', 'agency', '+11 months', 0, array( 'studio-mia.example.org', 'client-one.example.org', 'client-two.example.org' ) ),
	array( 'lee@example.net', 'task-board', 'free', 'free', '', 1, array( 'lee-plans.example.net' ) ),
	array( 'sam@example.org', 'recipe-box', 'paid', 'personal', '+7 months', 1, array( 'sams-kitchen.example.org' ) ),
	array( 'ana@example.com', 'project-docs', 'paid', 'yearly', '-9 days', 1, array( 'ana-writes.example.com' ) ),
	array( 'noor@example.net', 'recipe-box', 'paid', 'lifetime', '', 1, array( 'noor.example.net' ) ),
	array( 'kai@example.com', 'task-board', 'free', 'free', '', 1, array( 'kai-tasks.example.com' ) ),
	array( 'press@example.org', 'all-access', 'manual', '', '+1 year', 3, array( 'reviews.example.org' ) ),
	array( 'eli@example.net', 'recipe-box-sync', 'paid', 'yearly', '+4 months', 1, array( 'eli-eats.example.net' ) ),
) as $l ) {
	$expires = '' === $l[4] ? '' : gmdate( 'Y-m-d', strtotime( $l[4], $now ) );
	$user    = 'free' === $l[2] ? 0 : cls_get_or_create_customer( $l[0], ucfirst( strtok( $l[0], '@' ) ), false );
	$id      = cls_create_license( array( 'plugin' => $l[1], 'email' => $l[0], 'kind' => $l[2], 'plan' => $l[3], 'expires' => '' !== $expires && $expires < gmdate( 'Y-m-d' ) ? '' : $expires, 'max_domains' => $l[5], 'owner' => is_object( $user ) ? $user->ID : (int) $user ) );
	$ids[]   = $id;
	cls_log( $id, 'created' );
	foreach ( $l[6] as $domain ) {
		$check_in( 'all-access' === $l[1] ? 'task-board' : $l[1], $domain, cls_license( $id ) );
	}
	if ( '' !== $expires && $expires < gmdate( 'Y-m-d' ) ) {
		update_post_meta( $id, '_license_expires', $expires );
	}
}
wp_set_password( 'pat-pass-123', get_user_by( 'email', 'pat@example.com' )->ID );
$words = array( 'garden', 'corner', 'river', 'maple', 'north', 'sunny', 'little', 'copper', 'harbor', 'willow', 'amber', 'cedar' );
$kinds = array( 'cafe', 'studio', 'school', 'shop', 'club', 'blog' );
foreach ( array( 'task-board' => 46, 'recipe-box' => 21, 'project-docs' => 9 ) as $slug => $many ) {
	for ( $i = 0; $i < $many; $i++ ) {
		$check_in( $slug, $words[ $i % 12 ] . '-' . $kinds[ ( $i + intdiv( $i, 12 ) ) % 6 ] . '.example.' . array( 'com', 'net', 'org' )[ ( $i + strlen( $slug ) ) % 3 ] );
	}
}
$check_in( 'recipe-box', 'recipes.test' );
$call( 'event', array( 'domain' => 'copper-shop.example.com', 'plugin' => 'task-board', 'version' => '1.5.2', 'event' => 'deactivated' ) );

// Spread the check-ins over the last weeks, so the 7 and 30 day counts differ.
$sites = $wpdb->get_results( 'SELECT plugin, domain FROM ' . CLS_Product_Terms::table(), ARRAY_A );
foreach ( $sites as $i => $s ) {
	$last = $now - ( $i % 4 ? $i * 1100 : ( 8 + $i % 20 ) * $day );
	$wpdb->update( CLS_Product_Terms::table(), array( 'last_seen' => $last, 'first_seen' => $now - ( 20 + ( $i * 7 ) % 200 ) * $day ), $s );
	$wpdb->update( cls_sites_table(), array( 'seen' => $last ), $s );
}

/* ---------- Trends: 90 days ---------- */
foreach ( array( 'task-board' => array( 18, 50 ), 'recipe-box' => array( 8, 26 ), 'project-docs' => array( 4, 13 ), 'recipe-box-sync' => array( 0, 1 ) ) as $slug => $range ) {
	for ( $d = 90; $d >= 0; $d-- ) {
		$d30 = (int) round( $range[0] + ( $range[1] - $range[0] ) * pow( ( 90 - $d ) / 90, 1.2 ) );
		$wpdb->replace( CLS_Trends::table(), array(
			'day' => gmdate( 'Y-m-d', $now - $d * $day ), 'plugin' => $slug, 'd30' => $d30, 'd7' => (int) round( $d30 * ( 0.74 + 0.05 * sin( $d / 6 ) ) ), 'free_d30' => (int) round( $d30 * 0.85 ),
			'new_sites' => 0 === $d % 3 ? 1 + $d % 2 : 0, 'lost_sites' => 0 === $d % 17 ? 1 : 0, 'versions' => '{}',
			'wp' => wp_json_encode( array( '6.9' => (int) ( $d30 * .6 ), '6.8' => (int) ( $d30 * .25 ), '6.7' => (int) ( $d30 * .1 ) ) ), 'php' => wp_json_encode( array( '8.3' => (int) ( $d30 * .5 ), '8.2' => (int) ( $d30 * .3 ), '8.4' => (int) ( $d30 * .1 ), '7.4' => (int) ( $d30 * .05 ) ) ),
		) );
	}
}

/* ---------- Library, shops, webhooks, emails, audit log ---------- */
$tmp = tempnam( sys_get_temp_dir(), 'item' );
foreach ( array( array( 'template', 'holiday-menu', '1.2.0', 'Holiday menu cards' ), array( 'content', 'spice-list', '2.0', 'Spice list, 120 entries' ), array( 'template', 'meal-pack', '1.0.0', 'Weekly meal planner pack' ) ) as $item ) {
	file_put_contents( $tmp, wp_json_encode( array( 'title' => $item[3], 'cards' => range( 1, 400 ) ) ) );
	$id = CLS_Library::add( array( 'plugin' => 'recipe-box', 'kind' => $item[0], 'slug' => $item[1], 'version' => $item[2], 'title' => $item[3] ), $tmp );
	foreach ( array( 'pat-bakes.example.com', 'sams-kitchen.example.org', 'noor.example.net' ) as $i => $domain ) {
		if ( $i < 4 - strlen( $item[2] ) / 2 + 1 ) {
			$wpdb->replace( $wpdb->prefix . 'cls_item_downloads', array( 'item_id' => $id, 'domain' => $domain, 'times' => 1 + $i, 'last' => $now - $i * $day ) );
		}
	}
}
update_option( 'cls_nodes', array(
	'garden-shop-a1b2c3' => array( 'name' => 'Garden Shop', 'url' => 'https://garden.example.net/', 'role' => 'shop', 'key' => base64_encode( random_bytes( 32 ) ), 'sell' => array( 'recipe-box' => array( 'personal', 'lifetime' ) ), 'prices' => array( 'recipe-box' => array( 'personal' => '35' ) ), 'currency' => 'USD', 'status' => 'active', 'created' => $now - 40 * $day ),
	'backup-d4e5f6'      => array( 'name' => 'Backup in Dallas', 'url' => 'https://backup.example.org/wp-json/cielo-licenses/v1/', 'role' => 'backup', 'key' => base64_encode( random_bytes( 32 ) ), 'status' => 'active', 'listed' => true, 'created' => $now - 12 * $day ),
), false );
foreach ( array( array( 'garden-shop-a1b2c3', 'catalog', 600, '', '', '3 plans' ), array( 'backup-d4e5f6', 'copy', 420, '', '', '' ), array( 'garden-shop-a1b2c3', 'sale', 9000, '35', 'USD', 'Order 1042' ), array( 'garden-shop-a1b2c3', 'sale', 190000, '149', 'USD', 'Order 1039' ) ) as $i => $r ) {
	$wpdb->insert( CLS_Nodes::table(), array( 'node' => $r[0], 'request' => $r[1] . ':' . $i, 'action' => $r[1], 'at' => $now - $r[2], 'license_id' => 'sale' === $r[1] ? $ids[4 + $i % 3] : 0, 'result' => 'ok', 'detail' => $r[5], 'amount' => $r[3], 'currency' => $r[4] ) );
}
update_option( 'cls_webhooks', array( 'wh_demo1234' => array( 'url' => 'https://crm.example.com/hooks/licenses', 'secret' => 'whsec_example', 'events' => array_slice( array_keys( CLS_Webhooks::events() ), 0, 4 ), 'keys' => false, 'active' => true ) ), false );
$mails = array();
foreach ( array( array( 'pat@example.com', 'license' ), array( 'ana@example.com', 'reminder' ), array( 'lee@example.net', 'claim' ), array( 'kai@example.com', 'license' ) ) as $i => $m ) {
	$keys    = array_keys( CLS_Emails::templates() );
	$mails[] = array( 'at' => $now - ( 5 - $i ) * 7000, 'to' => $m[0], 'template' => in_array( $m[1], $keys, true ) ? $m[1] : $keys[ $i % count( $keys ) ], 'ok' => true, 'custom' => false );
}
update_option( 'cls_mail_log', $mails, false );
CLS_Audit::log( 'edit', $ids[2], array( 'max_domains' => array( '5', '0' ) ) );
CLS_Audit::log( 'cls_backup_licenses' );
CLS_Audit::log( 'node_added', 0, array( 'node' => 'Garden Shop' ) );
$offline = CLS_Offline::make( $ids[8], 'WORKSHOP-PC-7F3A', gmdate( 'Y-m-d', $now + 365 * $day ) );
if ( is_wp_error( $offline ) ) {
	fwrite( STDERR, $offline->get_error_message() . "\n" );
}
foreach ( $ids as $i => $id ) { // Made on different days.
	$made = $now - ( abs( $i - 1 ) * 9 + 1 ) * $day - $i * 4000;
	wp_update_post( array( 'ID' => $id, 'post_date' => gmdate( 'Y-m-d H:i:s', $made ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $made ) ) );
}
CLS_Store::flush();
CLS_Store::start();
CLS_Store::migrate( 500 );
CLS_Store::migrate( 500 ); // The second run finds nothing left, and ends it.
file_put_contents( dirname( ABSPATH ) . '/keys.json', wp_json_encode( array( 'recipe-box' => cls_license( $ids[1] )['key'], 'task-board' => cls_license( $ids[0] )['key'] ) ) );
delete_option( 'rewrite_rules' ); // Made again on the next page, with the sign-up page's addresses.
echo 'Store is ready: licenses ' . implode( ', ', $ids ) . "\n";
