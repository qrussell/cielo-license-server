<?php
/**
 * Test receiver for tests/webhooks_test.py (php -S localhost:8099): saves each
 * request's headers and body as one JSON line, and answers with the HTTP code in
 * the file "code" next to the log (200 when there is none).
 */
$dir  = getenv( 'CLS_HOOK_DIR' ) ? getenv( 'CLS_HOOK_DIR' ) : sys_get_temp_dir() . '/cls-hooks';
$code = is_file( $dir . '/code' ) ? (int) trim( file_get_contents( $dir . '/code' ) ) : 200;
file_put_contents(
	$dir . '/requests.log',
	json_encode(
		array(
			'path'      => $_SERVER['REQUEST_URI'],
			'event'     => isset( $_SERVER['HTTP_X_CIELO_EVENT'] ) ? $_SERVER['HTTP_X_CIELO_EVENT'] : '',
			'delivery'  => isset( $_SERVER['HTTP_X_CIELO_DELIVERY'] ) ? $_SERVER['HTTP_X_CIELO_DELIVERY'] : '',
			'signature' => isset( $_SERVER['HTTP_X_CIELO_SIGNATURE'] ) ? $_SERVER['HTTP_X_CIELO_SIGNATURE'] : '',
			'body'      => file_get_contents( 'php://input' ),
		)
	) . "\n",
	FILE_APPEND
);
http_response_code( $code );
echo 'ok';
