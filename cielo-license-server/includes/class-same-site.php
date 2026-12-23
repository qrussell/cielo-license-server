<?php
/**
 * Plugins on the same WordPress as the license server. Their License API calls
 * are answered here directly instead of over HTTP, because a site often can't
 * call itself: while WordPress installs an update it is in maintenance mode and
 * answers every visitor, itself included, with a 503, and some hosts block such
 * calls altogether. The plugins need no change: this answers the request
 * WordPress's HTTP functions are about to send, with the same signed answer.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Same_Site {

	/** The calls answered here. "download" is apart: it leads to a file. */
	const CALLS = array( 'activate', 'deactivate', 'verify', 'update', 'update-many', 'event', 'catalog', 'fetch', 'claim', 'claim/status' );

	public static function init() {
		add_filter( 'pre_http_request', array( __CLASS__, 'answer' ), 5, 3 );
	}

	/** What follows an address of the License API in a URL ("update", "download?l=…"), or ''. */
	private static function after( $url, $base ) {
		$url  = preg_replace( '#^https?://#i', '', (string) $url );
		$base = preg_replace( '#^https?://#i', '', trailingslashit( $base ) );
		return 0 === strpos( $url, $base ) ? substr( $url, strlen( $base ) ) : '';
	}

	/**
	 * Answers a request to this server's own License API. Only this site's own REST
	 * address counts, not the "License API address" setting: on a copy or a backup
	 * of a store that setting can name another server. Plugins try both.
	 *
	 * @param false|array|WP_Error $pre  Another filter's answer.
	 * @param array                $args The request.
	 * @param string               $url  Its address.
	 * @return false|array|WP_Error
	 */
	public static function answer( $pre, $args, $url ) {
		if ( false !== $pre || ! did_action( 'init' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $pre;
		}
		$method = isset( $args['method'] ) ? strtoupper( $args['method'] ) : 'GET';
		if ( 'GET' === $method ) {
			return self::download( $pre, $args, $url );
		}
		$call = self::after( $url, rest_url( CLS_API::NS ) );
		if ( 'POST' !== $method || ! in_array( $call, self::CALLS, true ) || ! isset( $args['body'] ) || ! is_string( $args['body'] ) ) {
			return $pre;
		}
		$request = new WP_REST_Request( 'POST', '/' . CLS_API::NS . '/' . $call );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $args['body'] );
		$response = self::ask( $request, $url );
		return self::http( $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * A signed download link of this server ("Updates from: This server"): finds
	 * where it leads and fetches the zip from there. The link is signed with this
	 * site's own secret, so the License API address counts here too. A store that
	 * serves its zips itself with cls_download_url may end the request while doing
	 * so; its links are left to HTTP.
	 */
	private static function download( $pre, $args, $url ) {
		$rest = self::after( $url, rest_url( CLS_API::NS ) );
		$rest = '' !== $rest ? $rest : self::after( $url, cls_api_url() );
		if ( ! preg_match( '/^download[?&](.+)$/', $rest, $m ) || has_filter( 'cls_download_url' ) ) {
			return $pre;
		}
		wp_parse_str( $m[1], $query );
		$request = new WP_REST_Request( 'GET', '/' . CLS_API::NS . '/download' );
		$request->set_query_params( $query );
		$response = self::ask( $request, $url );
		$headers  = $response->get_headers();
		if ( 302 !== $response->get_status() || empty( $headers['Location'] ) ) {
			return self::http( $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		}
		return wp_remote_get( $headers['Location'], $args );
	}

	/** Runs a call as the visitor without an account it would be over HTTP, on the address it was made to. */
	private static function ask( WP_REST_Request $request, $url ) {
		$user = get_current_user_id();
		$host = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only put back below.
		wp_set_current_user( 0 );
		$_SERVER['HTTP_HOST'] = (string) wp_parse_url( $url, PHP_URL_HOST ); // Recorded as the address the site calls.
		try {
			return rest_do_request( $request );
		} finally {
			wp_set_current_user( $user );
			if ( null === $host ) {
				unset( $_SERVER['HTTP_HOST'] );
			} else {
				$_SERVER['HTTP_HOST'] = $host;
			}
		}
	}

	/** An answer in the form WordPress's HTTP functions give. */
	private static function http( $code, $body ) {
		return array(
			'headers'  => array( 'content-type' => 'application/json; charset=UTF-8' ),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
