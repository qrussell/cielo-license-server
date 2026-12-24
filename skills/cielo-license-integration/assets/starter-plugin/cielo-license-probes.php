<?php
/**
 * For the conformance test kit only; left out of the release zip. One function per
 * premium feature that uses it the way the plugin does and says whether it worked.
 *
 * @package Acme_Widgets
 */

return array(
	'export-csv' => function () {
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		wp_set_current_user( $admins ? (int) $admins[0] : 0 );
		return 200 === rest_do_request( new WP_REST_Request( 'GET', '/acme-widgets/v1/export' ) )->get_status();
	},
);
