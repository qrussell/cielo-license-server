<?php
/**
 * Licenses > Nodes, the master's side: other sites that work for this license
 * server. A "shop" is a WooCommerce site that sells its licenses; a "backup"
 * keeps a copy and answers products while this server is down (class-backup.php).
 *
 * This server stays the only one that makes licenses and signs answers products
 * trust. A node signs what it asks with a key of its own, which it hands over
 * once, with a one-time code from this screen. Every request is good for one use
 * and a few minutes, may only touch what the node is allowed, and is logged.
 *
 *   POST /node/<action>   { node, time, id, kid, data, signature }
 *
 * data is a JSON text; the signature covers message(). The answer is
 * { data, signature }, signed with the store's key over answer_message(). See
 * docs/API.md, "Nodes".
 *
 * On a license a node sold: _cls_node (the node) and _cls_node_refs (its sales,
 * "order:item:unit").
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Nodes {

	/** Option: node id => { name, url, role, key, sell, prices, currency, status, code, code_until, listed, created }. */
	const OPTION = 'cls_nodes';

	const PAGE = 'cls-nodes';

	/** Seconds a request's time may be off. */
	const CLOCK = 600;

	/** Hours a one-time code works. */
	const CODE_HOURS = 48;

	/** Days requests other than sales stay in the log. */
	const LOG_DAYS = 90;

	/** The visitor's address a node vouches for in the call it passes on, or ''. */
	private static $relayed_ip = '';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'relayed' ), 5, 3 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_cls_node_save', array( __CLASS__, 'post_save' ) );
		add_action( 'admin_post_cls_node_act', array( __CLASS__, 'post_act' ) );
		add_action( 'cls_audit_purge', array( __CLASS__, 'purge' ) );
		add_filter( 'cls_signed_terms', array( __CLASS__, 'signed_servers' ), 5 );
	}

	/* ---------- Who works for this server ---------- */

	/** @return array[] Every node, by id. */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$out   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $id => $node ) {
			$out[ (string) $id ] = array_merge(
				array(
					'name'       => (string) $id,
					'url'        => '',
					'role'       => 'shop',
					'key'        => '',
					'sell'       => array(),
					'prices'     => array(),
					'currency'   => '',
					'status'     => 'waiting',
					'code'       => '',
					'code_until' => 0,
					'listed'     => false,
					'created'    => 0,
				),
				(array) $node
			);
		}
		return $out;
	}

	/** One node, or null. */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ (string) $id ] ) ? $all[ (string) $id ] : null;
	}

	private static function put( $id, array $node ) {
		$all        = self::all();
		$all[ $id ] = $node;
		update_option( self::OPTION, $all, false );
	}

	/** The name of the node that sold a license, or ''. */
	public static function sold_by( $license_id ) {
		$id   = (string) get_post_meta( $license_id, '_cls_node', true );
		$node = '' === $id ? null : self::get( $id );
		return $node ? $node['name'] : $id;
	}

	/** The shop's address for a license a node sold, or ''. */
	public static function shop_url( $license_id ) {
		$node = self::get( (string) get_post_meta( $license_id, '_cls_node', true ) );
		return $node ? $node['url'] : '';
	}

	/**
	 * The License API addresses in the order products should try them: this server,
	 * then its backups that have a copy. Just this one when there is no such backup.
	 */
	public static function servers() {
		$out = array( cls_api_url() );
		foreach ( self::all() as $id => $node ) {
			if ( 'backup' === $node['role'] && 'active' === $node['status'] && $node['listed'] && 0 === strpos( $node['url'], 'https://' ) && self::last( $id, 'copy' ) ) {
				$out[] = $node['url'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Adds the address list to a product's signed terms while there is a backup. */
	public static function signed_servers( $terms ) {
		$servers = CLS_Backup::on() ? CLS_Backup::servers() : self::servers();
		if ( count( $servers ) > 1 ) {
			$terms['servers'] = $servers;
		}
		return $terms;
	}

	/* ---------- Table: requests and sales ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_node_log';
	}

	/** @return string[] For dbDelta(). */
	public static function schema( $charset ) {
		$table = self::table();
		return array(
			"CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
node varchar(40) NOT NULL,
request varchar(120) NOT NULL,
action varchar(20) NOT NULL,
at bigint(20) unsigned NOT NULL DEFAULT 0,
license_id bigint(20) unsigned NOT NULL DEFAULT 0,
result varchar(20) NOT NULL DEFAULT '',
detail varchar(190) NOT NULL DEFAULT '',
amount varchar(20) NOT NULL DEFAULT '',
currency varchar(3) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
UNIQUE KEY request (node,request),
KEY at (at)
) {$charset};",
		);
	}

	/**
	 * Adds a row that may exist only once.
	 *
	 * @return int The row, or 0 when it was already there.
	 */
	private static function once( $node, $request, $action, $detail = '' ) {
		global $wpdb;
		$quiet = $wpdb->suppress_errors(); // A row that is there already is an answer, not an error.
		$done  = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			self::table(),
			array(
				'node'    => $node,
				'request' => $request,
				'action'  => $action,
				'at'      => time(),
				'detail'  => substr( $detail, 0, 190 ),
			)
		);
		$id    = $done ? (int) $wpdb->insert_id : 0;
		$wpdb->suppress_errors( $quiet );
		return $id;
	}

	private static function update( $row, array $values ) {
		global $wpdb;
		$wpdb->update( self::table(), $values, array( 'id' => (int) $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/** When a node last asked something (one action, or any), as a Unix time, or 0. */
	public static function last( $id, $action = '' ) {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		if ( '' === $action ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(at) FROM {$table} WHERE node = %s AND action <> 'sale'", $id ) );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(at) FROM {$table} WHERE node = %s AND action = %s AND result = 'ok'", $id, $action ) );
		// phpcs:enable
	}

	/** What a node has sold and not refunded: currency => { sales, amount }. */
	public static function sales( $id ) {
		global $wpdb;
		$table = self::table();
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT currency, amount FROM {$table} WHERE node = %s AND action = 'sale' AND result = 'ok'", $id ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
			$sum                    = isset( $out[ $row->currency ] ) ? $out[ $row->currency ] : array( 0, 0.0 );
			$out[ $row->currency ] = array( $sum[0] + 1, $sum[1] + (float) $row->amount );
		}
		return $out;
	}

	public static function purge() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE action <> 'sale' AND at < %d", time() - self::LOG_DAYS * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/**
	 * After licenses came from the master: knows their sales again, so a shop that
	 * asks once more about an order gets the license it already has.
	 */
	public static function remember_sales( $license_id ) {
		$node = (string) get_post_meta( $license_id, '_cls_node', true );
		$refs = get_post_meta( $license_id, '_cls_node_refs', true );
		foreach ( '' !== $node && is_array( $refs ) ? $refs : array() as $ref => $result ) {
			$row = self::once( $node, 'sale:' . $ref, 'sale' );
			if ( $row ) {
				self::update(
					$row,
					array(
						'license_id' => (int) $license_id,
						'result'     => (string) $result,
					)
				);
			}
		}
	}

	/* ---------- The conversation ---------- */

	/** The text a node signs. $kid is the store's key: a request for one store is worth nothing at another. */
	public static function message( $action, $node, $time, $id, $kid, $data ) {
		return implode( "\n", array( 'cls-node-v1', $action, $node, $time, $id, $kid, hash( 'sha256', $data ) ) );
	}

	/** The text this server signs for its answer to one request. */
	public static function answer_message( $action, $node, $id, $data ) {
		return implode( "\n", array( 'cls-node-answer-v1', $action, $node, $id, hash( 'sha256', $data ) ) );
	}

	/** Checks a base64 signature with a base64 public key. */
	public static function verified( $signature, $message, $key ) {
		$sig = base64_decode( (string) $signature, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A signature, not code.
		$key = base64_decode( (string) $key, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
		return function_exists( 'sodium_crypto_sign_verify_detached' ) && false !== $sig && 64 === strlen( $sig ) && false !== $key && 32 === strlen( $key ) && sodium_crypto_sign_verify_detached( $sig, $message, $key );
	}

	public static function routes() {
		register_rest_route(
			CLS_API::NS,
			'/node/(?P<what>enroll|catalog|issue|renew|refund|revoke|copy)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Public: the node's signature is the proof.
			)
		);
	}

	private static function reply( $action, $node, $id, array $out ) {
		$data     = (string) wp_json_encode( $out );
		$response = new WP_REST_Response(
			array(
				'data'      => $data,
				'signature' => CLS_Signing::sign_text( self::answer_message( $action, $node, $id, $data ) ),
			)
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private static function no( $status, $error ) {
		return array(
			'status' => $status,
			'error'  => $error,
		);
	}

	/** Answers one signed request. */
	public static function handle( WP_REST_Request $request ) {
		$action = (string) $request['what'];
		$body   = $request->get_json_params();
		$get    = function ( $key ) use ( $body ) {
			return is_array( $body ) && isset( $body[ $key ] ) && is_scalar( $body[ $key ] ) ? (string) $body[ $key ] : '';
		};
		$id     = $get( 'node' );
		$nonce  = $get( 'id' );
		$json   = $get( 'data' );
		$data   = json_decode( $json, true );
		if ( CLS_Backup::on() ) {
			return new WP_REST_Response( self::no( 'read_only', 'This server is a backup.' ), 503 );
		}
		$ip = cls_client_ip();
		if ( cls_rate_limited( 'node-' . $ip, 30 ) ) {
			return new WP_REST_Response( self::no( 'rate_limited', 'Too many bad requests.' ), 429 );
		}
		$refuse = function ( $why ) use ( $ip ) {
			cls_rate_limit( 'node-' . $ip, 30, 10 * MINUTE_IN_SECONDS );
			return new WP_REST_Response( self::no( 'bad_request', $why ), 403 );
		};
		if ( ! is_array( $data ) || ! preg_match( '/^[a-zA-Z0-9-]{16,64}$/', $nonce ) ) {
			return $refuse( 'Not a request.' );
		}
		$enroll = 'enroll' === $action;
		$node   = $enroll ? null : self::get( $id );
		$key    = $enroll ? ( isset( $data['key'] ) && is_string( $data['key'] ) ? $data['key'] : '' ) : ( $node ? $node['key'] : '' );
		if ( ! isset( CLS_Signing::keys()[ $get( 'kid' ) ] ) || ! self::verified( $get( 'signature' ), self::message( $action, $id, $get( 'time' ), $nonce, $get( 'kid' ), $json ), $key ) ) {
			return $refuse( 'The signature does not match.' );
		}
		if ( abs( time() - (int) $get( 'time' ) ) > self::CLOCK ) {
			/* translators: %s: date and time */
			return self::reply( $action, $id, $nonce, self::no( 'clock', sprintf( __( 'This site\'s clock is off: the license server has %s UTC.', 'cielo-license-server' ), gmdate( 'Y-m-d H:i' ) ) ) );
		}
		if ( $enroll ) {
			$out = self::enroll( $data );
			return 'ok' === $out['status'] ? self::reply( $action, $id, $nonce, $out ) : $refuse( $out['error'] );
		}
		$row = self::once( $id, $nonce, $action, isset( $data['order'] ) && is_scalar( $data['order'] ) ? '#' . sanitize_text_field( (string) $data['order'] ) : '' );
		if ( ! $row ) {
			return self::reply( $action, $id, $nonce, self::no( 'replayed', __( 'This request was already used.', 'cielo-license-server' ) ) );
		}
		if ( 'active' !== $node['status'] ) {
			$out = self::no( 'node_revoked', __( 'The license server has ended this site\'s access.', 'cielo-license-server' ) );
		} elseif ( ( 'backup' === $node['role'] ) !== ( 'copy' === $action ) ) {
			$out = self::no( 'not_allowed', __( 'This site may not ask for this.', 'cielo-license-server' ) );
		} else {
			$out = call_user_func( array( __CLASS__, 'do_' . $action ), $id, $node, $data );
		}
		self::update(
			$row,
			array(
				'result'     => substr( $out['status'], 0, 20 ),
				'license_id' => isset( $out['id'] ) ? (int) $out['id'] : 0,
			)
		);
		return self::reply( $action, $id, $nonce, $out );
	}

	/** A one-time code becomes a node with its own key. */
	private static function enroll( array $data ) {
		$code = isset( $data['code'] ) && is_string( $data['code'] ) ? trim( $data['code'] ) : '';
		$bad  = self::no( 'bad_code', 'This code is not known, was used, or is too old.' );
		foreach ( self::all() as $id => $node ) {
			if ( '' === $node['code'] || 'waiting' !== $node['status'] || $node['code_until'] < time() || ! hash_equals( $node['code'], hash( 'sha256', $code ) ) ) {
				continue;
			}
			if ( ! self::once( $id, 'code:' . substr( $node['code'], 0, 40 ), 'enroll' ) ) {
				return $bad; // Another request used it a moment ago.
			}
			$url = isset( $data['url'] ) && is_string( $data['url'] ) ? esc_url_raw( $data['url'], array( 'https', 'http' ) ) : '';
			self::put(
				$id,
				array_merge(
					$node,
					array(
						'key'        => $data['key'],
						'url'        => $url,
						'currency'   => self::currency( $data ),
						'status'     => 'active',
						'code'       => '',
						'code_until' => 0,
					)
				)
			);
			CLS_Audit::log( 'node_joined', 0, array( 'node' => $node['name'] . ' (' . $url . ')' ) );
			return array(
				'status' => 'ok',
				'node'   => $id,
				'role'   => $node['role'],
				'name'   => $node['name'],
				'store'  => cls_store_name(),
				'keys'   => CLS_Signing::keys(),
			);
		}
		return $bad;
	}

	private static function currency( array $data ) {
		return isset( $data['currency'] ) && is_string( $data['currency'] ) && preg_match( '/^[A-Z]{3}$/', $data['currency'] ) ? $data['currency'] : '';
	}

	/** The plans a shop may sell and what they cost there. */
	private static function do_catalog( $id, array $node, array $data ) {
		$currency = self::currency( $data );
		if ( '' !== $currency && $currency !== $node['currency'] ) {
			$node['currency'] = $currency;
			self::put( $id, $node );
		}
		$products = array();
		foreach ( $node['sell'] as $slug => $plans ) {
			$product = cls_product( $slug );
			if ( ! $product || CLS_Closing::closed( $slug ) ) {
				continue;
			}
			$list = array();
			foreach ( cls_plans( $slug ) as $plan_slug => $plan ) {
				if ( ! in_array( (string) $plan_slug, $plans, true ) ) {
					continue;
				}
				$list[ (string) $plan_slug ] = array(
					'name'  => (string) $plan['name'],
					'term'  => (string) $plan['term'],
					'sites' => (int) $plan['max_domains'],
					'price' => self::price( $node, $slug, (string) $plan_slug, $plan ),
				);
			}
			if ( $list ) {
				$products[ $slug ] = array(
					'name'  => (string) $product['name'],
					'plans' => $list,
				);
			}
		}
		return array(
			'status'   => 'ok',
			'store'    => cls_store_name(),
			'account'  => cls_account_url(),
			'terms'    => cls_terms_text(),
			'keys'     => CLS_Signing::keys(),
			'servers'  => self::servers(),
			'products' => (object) $products,
		);
	}

	/** A plan's price at a shop: its own, else the plan's when the currencies match, else "" (the shop sets one). */
	private static function price( array $node, $slug, $plan_slug, array $plan ) {
		if ( isset( $node['prices'][ $slug ][ $plan_slug ] ) && '' !== $node['prices'][ $slug ][ $plan_slug ] ) {
			return (string) $node['prices'][ $slug ][ $plan_slug ];
		}
		return CLS_Prices::currency() === $node['currency'] ? (string) $plan['price'] : '';
	}

	private static function allowed( array $node, $slug, $plan_slug ) {
		return isset( $node['sell'][ $slug ] ) && in_array( (string) $plan_slug, $node['sell'][ $slug ], true ) && cls_plan( $slug, $plan_slug );
	}

	/** A sale: a new license, or a new term on one this shop sold the same buyer (as the store's own orders do). */
	private static function do_issue( $id, array $node, array $data ) {
		return self::sale( $id, $node, $data, 0 );
	}

	/** A paid renewal or plan change of a license this shop sold. */
	private static function do_renew( $id, array $node, array $data ) {
		$license = cls_find_license( isset( $data['license'] ) && is_string( $data['license'] ) ? $data['license'] : '' );
		if ( ! $license || (string) get_post_meta( $license, '_cls_node', true ) !== (string) $id ) {
			return self::no( 'not_yours', __( 'This site did not sell that license.', 'cielo-license-server' ) );
		}
		return self::sale( $id, $node, $data, $license );
	}

	private static function sale( $id, array $node, array $data, $license_id ) {
		$get   = function ( $key ) use ( $data ) {
			return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : '';
		};
		$ref   = $get( 'ref' );
		$slug  = sanitize_key( $get( 'product' ) );
		$plan  = sanitize_key( $get( 'plan' ) );
		$email = strtolower( sanitize_email( $get( 'email' ) ) );
		if ( ! preg_match( '/^[0-9]{1,20}:[0-9]{1,20}:[0-9]{1,6}$/', $ref ) || ( ! $license_id && ! is_email( $email ) ) ) {
			return self::no( 'bad_request', __( 'The sale has no order or no email.', 'cielo-license-server' ) );
		}
		global $wpdb;
		$row = self::once( $id, 'sale:' . $ref, 'sale', '#' . sanitize_text_field( $get( 'order' ) ) );
		if ( ! $row ) {
			// Asked before: the same answer, or, when that attempt broke off, a new try.
			$was = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE node = %s AND request = %s', $id, 'sale:' . $ref ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
			if ( ! $was || in_array( $was->result, array( 'refunded', 'revoked' ), true ) ) {
				return self::no( 'taken_back', __( 'This order was refunded.', 'cielo-license-server' ) );
			}
			if ( $was->license_id ) {
				return self::shape( (int) $was->license_id, true );
			}
			$mine = (int) $was->at < time() - 2 * MINUTE_IN_SECONDS && $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET at = %d WHERE id = %d AND at = %d', time(), $was->id, $was->at ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
			if ( ! $mine ) {
				return self::no( 'busy', __( 'This sale is being worked on.', 'cielo-license-server' ) );
			}
			$row = (int) $was->id;
		}
		$drop = function ( $answer ) use ( $wpdb, $row ) {
			$wpdb->delete( self::table(), array( 'id' => $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table. Nothing was made: a later try starts over.
			return $answer;
		};
		if ( $license_id ) {
			$slug = cls_license( $license_id )['plugin'];
		}
		if ( ! self::allowed( $node, $slug, $plan ) ) {
			return $drop( self::no( 'not_allowed', __( 'This site may not sell this plan. Allow it on the license server under Licenses > Nodes.', 'cielo-license-server' ) ) );
		}
		if ( $license_id && 'revoked' === get_post_meta( $license_id, '_license_status', true ) ) {
			return $drop( self::no( 'revoked', __( 'This license was turned off.', 'cielo-license-server' ) ) );
		}
		$what  = cls_plan( $slug, $plan );
		$order = strtok( $ref, ':' );
		foreach ( $license_id ? array() : CLS_Customer::license_ids( $email ) as $other ) {
			$one  = cls_license( $other );
			$refs = get_post_meta( $other, '_cls_node_refs', true );
			$same = preg_grep( '/^' . $order . ':/', array_keys( is_array( $refs ) ? $refs : array() ) );
			if ( $one['plugin'] !== $slug || $one['email'] !== $email || '' === $one['expires'] || 'revoked' === $one['status'] || $same || 'publish' !== get_post_status( $other ) || (string) get_post_meta( $other, '_cls_node', true ) !== (string) $id ) {
				continue;
			}
			if ( cls_is_past( $one['expires'] ) || ( $one['plan'] === $plan && $one['expires'] <= gmdate( 'Y-m-d', time() + CLS_Woo::RENEW_WINDOW_DAYS * DAY_IN_SECONDS ) ) ) {
				$license_id = $other;
				break;
			}
		}
		$renewed = (bool) $license_id;
		$changes = $license_id && cls_license( $license_id )['plan'] !== $plan;
		$expires = cls_expiry_from_rule( $what['term'], $license_id && ! $changes ? CLS_Woo::renews_from( $license_id ) : time() );
		if ( $license_id ) {
			CLS_Woo::renew( $license_id, $id . ':' . $ref, $plan, $what, $expires, $changes );
		} else {
			$license_id = cls_create_license(
				array(
					'plugin'      => $slug,
					'email'       => $email,
					'kind'        => 'paid',
					'plan'        => $plan,
					'expires'     => $expires,
					'max_domains' => (int) $what['max_domains'],
					/* translators: 1: email, 2: shop, 3: order number */
					'title'       => sprintf( __( '%1$s (%2$s order #%3$s)', 'cielo-license-server' ), $email, $node['name'], sanitize_text_field( $get( 'order' ) ) ),
				)
			);
			if ( ! $license_id ) {
				return $drop( self::no( 'locked', __( 'The license server makes no new licenses now.', 'cielo-license-server' ) ) );
			}
			update_post_meta( $license_id, '_cls_node', $id );
		}
		self::mark( $license_id, $ref, 'ok' );
		$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			self::table(),
			array(
				'license_id' => $license_id,
				'result'     => 'ok',
				'amount'     => substr( (string) round( (float) $get( 'amount' ), 2 ), 0, 20 ),
				'currency'   => self::currency( $data ),
			),
			array(
				'id'     => $row,
				'result' => '',
			)
		);
		if ( ! $done ) {
			// Refunded while this was being made.
			CLS_Woo::put_back( $license_id, $id . ':' . $ref );
			self::mark( $license_id, $ref, 'refunded' );
			return self::no( 'taken_back', __( 'This order was refunded.', 'cielo-license-server' ) );
		}
		cls_log( $license_id, 'order', $node['name'] . ' #' . sanitize_text_field( $get( 'order' ) ) );
		/**
		 * Fires when another store's sale has made or renewed a license here.
		 *
		 * @param int    $license_id The license.
		 * @param string $id         The node that sold it.
		 * @param array  $data       What the node sent: ref, order, product, plan, email, amount, currency.
		 */
		do_action( 'cls_node_sale', $license_id, $id, $data );
		return self::shape( $license_id, $renewed );
	}

	/** Notes on the license what became of a sale, so a backup made of it knows too. */
	private static function mark( $license_id, $ref, $result ) {
		$refs         = get_post_meta( $license_id, '_cls_node_refs', true );
		$refs         = is_array( $refs ) ? $refs : array();
		$refs[ $ref ] = $result;
		update_post_meta( $license_id, '_cls_node_refs', $refs );
	}

	/** What a shop learns about a license it sold. */
	private static function shape( $license_id, $renewed ) {
		$license = cls_license( $license_id );
		return array(
			'status'  => 'ok',
			'id'      => $license_id,
			'key'     => $license['key'],
			'email'   => $license['email'],
			'plan'    => $license['plan'],
			'expires' => $license['expires'],
			'sites'   => $license['max_domains'],
			'renewed' => $renewed,
		);
	}

	/** A refunded or cancelled order: its new licenses are revoked, its renewals undone. */
	private static function do_refund( $id, array $node, array $data ) {
		return self::take_back( $id, $node, $data, 'refunded' );
	}

	/** The shop turns off the licenses of an order without a refund, such as after a chargeback. */
	private static function do_revoke( $id, array $node, array $data ) {
		return self::take_back( $id, $node, $data, 'revoked' );
	}

	private static function take_back( $id, array $node, array $data, $result ) {
		global $wpdb;
		$order = isset( $data['sale'] ) && is_scalar( $data['sale'] ) ? preg_replace( '/[^0-9]/', '', (string) $data['sale'] ) : '';
		if ( '' === $order ) {
			return self::no( 'bad_request', __( 'No order was named.', 'cielo-license-server' ) );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE node = %s AND action = %s AND request LIKE %s ORDER BY id DESC', $id, 'sale', 'sale:' . $order . ':%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
		$keys = array();
		foreach ( (array) $rows as $row ) {
			if ( in_array( $row->result, array( 'refunded', 'revoked' ), true ) ) {
				continue;
			}
			self::update( $row->id, array( 'result' => $result ) );
			$license_id = (int) $row->license_id;
			if ( ! $license_id || 'cielo_license' !== get_post_type( $license_id ) || (string) get_post_meta( $license_id, '_cls_node', true ) !== (string) $id ) {
				continue;
			}
			$ref = substr( $row->request, 5 );
			self::mark( $license_id, $ref, $result );
			if ( 'revoked' !== get_post_meta( $license_id, '_license_status', true ) ) {
				CLS_Woo::put_back( $license_id, 'revoked' === $result ? '' : $id . ':' . $ref );
				cls_log( $license_id, 'refunded', $node['name'] . ' ' . sanitize_text_field( $row->detail ) );
				/** This action is documented in includes/class-woo.php */
				do_action( 'cls_license_refunded', $license_id, null );
			}
			$keys[] = (string) get_post_meta( $license_id, '_license_key', true );
		}
		return array(
			'status' => 'ok',
			'keys'   => $keys,
		);
	}

	/** Everything a backup needs, or only "same" when it has it already. */
	private static function do_copy( $id, array $node, array $data ) {
		$copy = CLS_Backup::copy();
		$out  = array(
			'status'  => 'ok',
			'hash'    => hash( 'sha256', (string) wp_json_encode( $copy ) ),
			'servers' => self::servers(),
			'keys'    => CLS_Signing::keys(),
		);
		if ( ! isset( $data['have'] ) || $data['have'] !== $out['hash'] ) {
			$out['copy'] = $copy;
		}
		return $out;
	}

	/* ---------- Calls passed on by a node ---------- */

	/** The text a node signs for the visitor's address in a call it passes on. */
	public static function relay_message( $node, $time, $ip, $body ) {
		return implode( "\n", array( 'cls-relay-v1', $node, $time, $ip, hash( 'sha256', $body ) ) );
	}

	/**
	 * A call a shop passes on comes from the shop's address. The shop says, signed,
	 * whose call it is, so the limits per address count the visitor.
	 */
	public static function relayed( $result, $server, $request ) {
		self::$relayed_ip = '';
		$parts            = explode( ';', (string) $request->get_header( 'x_cielo_relay' ) );
		if ( 4 === count( $parts ) && 0 === strpos( $request->get_route(), '/' . CLS_API::NS . '/' ) ) {
			list( $id, $time, $ip, $signature ) = $parts;
			$node = self::get( $id );
			if ( $node && 'active' === $node['status'] && abs( time() - (int) $time ) <= self::CLOCK && filter_var( $ip, FILTER_VALIDATE_IP ) && self::verified( $signature, self::relay_message( $id, $time, $ip, $request->get_body() ), $node['key'] ) ) {
				self::$relayed_ip = $ip;
			}
		}
		return $result;
	}

	/** See relayed(). */
	public static function relayed_ip() {
		return self::$relayed_ip;
	}

	/* ---------- Licenses > Nodes ---------- */

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Nodes', 'cielo-license-server' ), __( 'Nodes', 'cielo-license-server' ), 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'edit.php?post_type=cielo_license&page=' . self::PAGE ) );
	}

	public static function guard( $nonce = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		if ( '' !== $nonce ) {
			check_admin_referer( $nonce, 'cls_nonce' );
		}
	}

	/** Back to the page with a message shown once: success|error, text, and a code to copy. */
	public static function back( $type, $text, $code = '' ) {
		set_transient( 'cls_nodes_note_' . get_current_user_id(), array( $type, $text, $code ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url() );
		exit;
	}

	/** Makes a new one-time code for a node and returns it. The first part names the store's key, so the node knows whom it talks to. */
	private static function new_code( $id, array $node ) {
		$code = CLS_Signing::key_id() . '-' . $node['role'] . '-' . wp_generate_password( 32, false );
		self::put(
			$id,
			array_merge(
				$node,
				array(
					'status'     => 'waiting',
					'key'        => '',
					'code'       => hash( 'sha256', $code ),
					'code_until' => time() + self::CODE_HOURS * HOUR_IN_SECONDS,
				)
			)
		);
		return $code;
	}

	/** Adds or changes a node. */
	public static function post_save() {
		self::guard( 'cls_node_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked by guard().
		$id   = isset( $_POST['node'] ) ? sanitize_key( wp_unslash( $_POST['node'] ) ) : '';
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$node = '' === $id ? null : self::get( $id );
		if ( '' === $name ) {
			self::back( 'error', __( 'Give the site a name.', 'cielo-license-server' ) );
		}
		$new  = ! $node;
		$role = $new ? ( isset( $_POST['role'] ) && 'backup' === $_POST['role'] ? 'backup' : 'shop' ) : $node['role'];
		$sell = array();
		$cost = array();
		foreach ( 'shop' === $role && isset( $_POST['sell'] ) && is_array( $_POST['sell'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['sell'] ) ) : array() as $pair ) {
			list( $slug, $plan ) = array_pad( explode( '|', $pair, 2 ), 2, '' );
			if ( cls_product( $slug ) && cls_plan( $slug, $plan ) ) {
				$sell[ $slug ][] = $plan;
			}
		}
		foreach ( isset( $_POST['price'] ) && is_array( $_POST['price'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['price'] ) ) : array() as $pair => $price ) {
			list( $slug, $plan ) = array_pad( explode( '|', (string) $pair, 2 ), 2, '' );
			if ( isset( $sell[ $slug ] ) && in_array( $plan, $sell[ $slug ], true ) && '' !== (string) cls_clean_price( $price ) ) {
				$cost[ $slug ][ $plan ] = (string) cls_clean_price( $price );
			}
		}
		$listed = ! empty( $_POST['listed'] );
		// phpcs:enable
		if ( $new ) {
			$id   = substr( sanitize_key( sanitize_title( $name ) ), 0, 24 );
			$id   = ( '' === $id ? 'node' : $id ) . '-' . strtolower( wp_generate_password( 6, false ) );
			$node = array( 'role' => $role, 'created' => time(), 'url' => '', 'currency' => '' );
		}
		$node = array_merge(
			$node,
			array(
				'name'   => $name,
				'sell'   => $sell,
				'prices' => $cost,
				'listed' => 'backup' === $role && $listed,
			)
		);
		CLS_Audit::log( $new ? 'node_added' : 'node_changed', 0, array( 'node' => $name ) );
		if ( ! $new ) {
			self::put( $id, $node );
			self::back( 'success', __( 'Saved. A shop picks this up within the hour, or with "Get the plans again" there.', 'cielo-license-server' ) );
		}
		/* translators: %d: hours */
		self::back( 'success', sprintf( __( 'Added. Copy this code now: it is shown once, works once and for %d hours. Enter it on the other site under Licenses > Nodes.', 'cielo-license-server' ), self::CODE_HOURS ), self::new_code( $id, $node ) );
	}

	/** New code, end or remove. */
	public static function post_act() {
		$id   = isset( $_POST['node'] ) ? sanitize_key( wp_unslash( $_POST['node'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked next, with the node in it.
		self::guard( 'cls_node_act_' . $id );
		$what = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
		$node = self::get( $id );
		if ( ! $node ) {
			self::back( 'error', __( 'That site is no longer here.', 'cielo-license-server' ) );
		}
		if ( 'code' === $what ) {
			CLS_Audit::log( 'node_code', 0, array( 'node' => $node['name'] ) );
			/* translators: %d: hours */
			self::back( 'success', sprintf( __( 'Copy this new code now: it is shown once, works once and for %d hours. The site\'s old connection has ended.', 'cielo-license-server' ), self::CODE_HOURS ), self::new_code( $id, $node ) );
		}
		if ( 'end' === $what ) {
			self::put( $id, array_merge( $node, array( 'status' => 'revoked', 'code' => '', 'code_until' => 0 ) ) );
			CLS_Audit::log( 'node_ended', 0, array( 'node' => $node['name'] ) );
			self::back( 'success', __( 'Access ended. The licenses it sold keep working.', 'cielo-license-server' ) );
		}
		if ( 'remove' === $what && 'active' !== $node['status'] ) {
			$all = self::all();
			unset( $all[ $id ] );
			update_option( self::OPTION, $all, false );
			CLS_Audit::log( 'node_removed', 0, array( 'node' => $node['name'] ) );
			self::back( 'success', __( 'Removed from the list. The licenses it sold keep working.', 'cielo-license-server' ) );
		}
		self::back( 'error', __( 'Nothing was changed.', 'cielo-license-server' ) );
	}

	public static function page() {
		self::guard();
		$note = get_transient( 'cls_nodes_note_' . get_current_user_id() );
		delete_transient( 'cls_nodes_note_' . get_current_user_id() );
		?>
		<div class="wrap cls-nodes">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Nodes', 'cielo-license-server' ); ?></h1> <?php CLS_Help::the_link( 'sell-from-several-stores', __( 'Help guide', 'cielo-license-server' ) ); ?>
			<p><?php esc_html_e( 'Several sites can work together with one license server, the master. Shops sell its licenses in their own WooCommerce; a backup answers your products while the master is down. Your plugins need no change.', 'cielo-license-server' ); ?></p>
			<?php if ( is_array( $note ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $note[0] ); ?> inline"><p><?php echo esc_html( $note[1] ); ?></p>
				<?php if ( '' !== $note[2] ) : ?>
					<p><input type="text" class="large-text code" readonly value="<?php echo esc_attr( $note[2] ); ?>" aria-label="<?php esc_attr_e( 'One-time code', 'cielo-license-server' ); ?>" onfocus="this.select()"></p>
				<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php
			if ( 'backup' === CLS_Node::role() ) {
				CLS_Backup::section();
			} else {
				if ( 'shop' !== CLS_Node::role() || self::all() ) {
					self::master_section();
				}
				CLS_Node::section();
			}
			?>
		</div>
		<?php
	}

	private static function button( $id, $what, $label, $class = 'button', $confirm = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline"<?php echo '' !== $confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : ''; ?>>
			<input type="hidden" name="action" value="cls_node_act"><input type="hidden" name="node" value="<?php echo esc_attr( $id ); ?>"><input type="hidden" name="what" value="<?php echo esc_attr( $what ); ?>">
			<?php wp_nonce_field( 'cls_node_act_' . $id, 'cls_nonce', false ); ?>
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	private static function master_section() {
		$nodes  = self::all();
		$states = array(
			'waiting' => __( 'Waiting for its code', 'cielo-license-server' ),
			'active'  => __( 'Connected', 'cielo-license-server' ),
			'revoked' => __( 'Access ended', 'cielo-license-server' ),
		);
		$edit = isset( $_GET['node'] ) ? sanitize_key( wp_unslash( $_GET['node'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only fills in the form.
		?>
		<h2><?php esc_html_e( 'Sites that work for this server', 'cielo-license-server' ); ?></h2>
		<?php if ( ! $nodes ) : ?>
			<p><em><?php esc_html_e( 'None yet. This server works on its own.', 'cielo-license-server' ); ?></em></p>
		<?php else : ?>
		<table class="widefat striped">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Site', 'cielo-license-server' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Kind', 'cielo-license-server' ); ?></th>
				<th scope="col"><?php esc_html_e( 'State', 'cielo-license-server' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last heard from', 'cielo-license-server' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Sells', 'cielo-license-server' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Sold', 'cielo-license-server' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'cielo-license-server' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $nodes as $id => $node ) : ?>
				<?php $last = self::last( $id ); ?>
				<tr>
					<td><strong><?php echo esc_html( $node['name'] ); ?></strong><?php echo '' !== $node['url'] ? '<br><a href="' . esc_url( $node['url'] ) . '">' . esc_html( $node['url'] ) . '</a>' : ''; ?></td>
					<td><?php echo esc_html( 'backup' === $node['role'] ? __( 'Backup', 'cielo-license-server' ) : __( 'Shop', 'cielo-license-server' ) ); ?></td>
					<td><?php echo esc_html( isset( $states[ $node['status'] ] ) ? $states[ $node['status'] ] : $node['status'] ); ?></td>
					<td><?php echo esc_html( $last ? sprintf( /* translators: %s: time, such as "5 minutes" */ __( '%s ago', 'cielo-license-server' ), human_time_diff( $last ) ) : __( 'Never', 'cielo-license-server' ) ); ?></td>
					<td>
					<?php
					if ( 'backup' === $node['role'] ) {
						echo esc_html( $node['listed'] ? __( 'Told to your plugins as a second address', 'cielo-license-server' ) : __( 'Not told to your plugins', 'cielo-license-server' ) );
					}
					foreach ( $node['sell'] as $slug => $plans ) {
						$product = cls_product( $slug );
						echo '<div>' . esc_html( ( $product ? $product['name'] : $slug ) . ': ' . implode( ', ', array_map( function ( $plan ) use ( $slug ) {
							$found = cls_plan( $slug, $plan );
							return $found ? $found['name'] : $plan;
						}, $plans ) ) ) . '</div>';
					}
					?>
					</td>
					<td>
					<?php
					foreach ( self::sales( $id ) as $currency => $sum ) {
						/* translators: 1: number of sales, 2: amount, 3: currency code */
						echo '<div>' . esc_html( sprintf( _n( '%1$s sale, %2$s %3$s', '%1$s sales, %2$s %3$s', $sum[0], 'cielo-license-server' ), number_format_i18n( $sum[0] ), number_format_i18n( $sum[1], 2 ), $currency ) ) . '</div>';
					}
					?>
					</td>
					<td>
						<a class="button" href="<?php echo esc_url( self::url( array( 'node' => $id ) ) . '#cls-node-form' ); ?>"><?php esc_html_e( 'Edit', 'cielo-license-server' ); ?></a>
						<?php
						self::button( $id, 'code', __( 'New code', 'cielo-license-server' ), 'button', 'active' === $node['status'] ? __( 'The site\'s connection ends until the new code is entered there. Go on?', 'cielo-license-server' ) : '' );
						if ( 'revoked' !== $node['status'] ) {
							self::button( $id, 'end', __( 'End access', 'cielo-license-server' ), 'button button-link-delete', __( 'This site can no longer ask for anything. The licenses it sold keep working. Go on?', 'cielo-license-server' ) );
						}
						if ( 'active' !== $node['status'] ) {
							self::button( $id, 'remove', __( 'Remove', 'cielo-license-server' ), 'button button-link-delete', __( 'Remove this site from the list?', 'cielo-license-server' ) );
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
			<?php
		endif;
		self::form( $edit, isset( $nodes[ $edit ] ) ? $nodes[ $edit ] : null );
		self::log_table( $nodes );
	}

	private static function form( $id, $node ) {
		?>
		<h2 id="cls-node-form"><?php echo esc_html( $node ? sprintf( /* translators: %s: site */ __( 'Edit %s', 'cielo-license-server' ), $node['name'] ) : __( 'Add a site', 'cielo-license-server' ) ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cls_node_save"><input type="hidden" name="node" value="<?php echo esc_attr( $node ? $id : '' ); ?>">
			<?php wp_nonce_field( 'cls_node_save', 'cls_nonce' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="cls-node-name"><?php esc_html_e( 'Name', 'cielo-license-server' ); ?></label></th>
					<td><input type="text" id="cls-node-name" name="name" class="regular-text" required maxlength="60" value="<?php echo esc_attr( $node ? $node['name'] : '' ); ?>"><p class="description"><?php esc_html_e( 'For you, and in the title of the licenses it sells.', 'cielo-license-server' ); ?></p></td></tr>
				<?php if ( ! $node ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Kind', 'cielo-license-server' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Kind', 'cielo-license-server' ); ?></legend>
						<label><input type="radio" name="role" value="shop" checked> <?php esc_html_e( 'Shop: a WooCommerce site that sells licenses made here', 'cielo-license-server' ); ?></label><br>
						<label><input type="radio" name="role" value="backup"> <?php esc_html_e( 'Backup: keeps a copy of this server and answers your plugins while this one is down. It gets every license and customer email, and needs this server\'s signing key.', 'cielo-license-server' ); ?></label>
					</fieldset></td></tr>
				<?php endif; ?>
				<?php if ( ! $node || 'shop' === $node['role'] ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'May sell', 'cielo-license-server' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'May sell', 'cielo-license-server' ); ?></legend>
					<?php
					foreach ( cls_products() as $slug => $product ) {
						foreach ( cls_plans( $slug ) as $plan_slug => $plan ) {
							if ( 'free' === $plan_slug ) {
								continue;
							}
							$pair  = $slug . '|' . $plan_slug;
							$label = $product['name'] . ', ' . $plan['name'];
							$on    = $node && isset( $node['sell'][ $slug ] ) && in_array( (string) $plan_slug, $node['sell'][ $slug ], true );
							?>
							<p><label style="display:inline-block;min-width:20em"><input type="checkbox" name="sell[]" value="<?php echo esc_attr( $pair ); ?>"<?php checked( $on ); ?>> <?php echo esc_html( $label ); ?></label>
							<input type="text" inputmode="decimal" name="price[<?php echo esc_attr( $pair ); ?>]" size="8" value="<?php echo esc_attr( $node && isset( $node['prices'][ $slug ][ $plan_slug ] ) ? $node['prices'][ $slug ][ $plan_slug ] : '' ); ?>" placeholder="<?php echo esc_attr( $plan['price'] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: plan */ __( 'Price of %s at this shop', 'cielo-license-server' ), $label ) ); ?>"> <?php echo esc_html( $node ? $node['currency'] : '' ); ?></p>
							<?php
						}
					}
					?>
					<p class="description"><?php echo esc_html( sprintf( /* translators: %s: currency code */ __( 'The price is optional: fill it in when this shop charges another price, or another currency than %s. Left empty, a shop in the same currency uses the plan\'s price.', 'cielo-license-server' ), CLS_Prices::currency() ) ); ?></p>
					</fieldset></td></tr>
				<?php endif; ?>
				<?php if ( ! $node || 'backup' === $node['role'] ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Backup address', 'cielo-license-server' ); ?></th>
					<td><label><input type="checkbox" name="listed" value="1"<?php checked( $node && $node['listed'] ); ?>> <?php esc_html_e( 'Tell your plugins to try this backup when this server does not answer (SDK 1.2.5 and later)', 'cielo-license-server' ); ?></label><p class="description"><?php esc_html_e( 'For a backup only. Its address must start with https://, and it is told once it has its first copy.', 'cielo-license-server' ); ?></p></td></tr>
				<?php endif; ?>
			</table>
			<p class="submit"><button type="submit" class="button button-primary"><?php echo esc_html( $node ? __( 'Save', 'cielo-license-server' ) : __( 'Add and make a code', 'cielo-license-server' ) ); ?></button>
			<?php if ( $node ) : ?>
				<a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Cancel', 'cielo-license-server' ); ?></a>
			<?php endif; ?>
			</p>
		</form>
		<?php
	}

	private static function log_table( array $nodes ) {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE action NOT IN ( 'sale', 'catalog', 'copy' ) OR result NOT IN ( 'ok', '' ) ORDER BY id DESC LIMIT 30" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
		$rows = array_filter(
			(array) $rows,
			function ( $row ) {
				return 'sale' !== $row->action;
			}
		);
		if ( ! $rows ) {
			return;
		}
		$labels = array(
			'enroll'  => __( 'Connected', 'cielo-license-server' ),
			'catalog' => __( 'Asked for its plans', 'cielo-license-server' ),
			'issue'   => __( 'Sold a license', 'cielo-license-server' ),
			'renew'   => __( 'Sold a renewal or another plan', 'cielo-license-server' ),
			'refund'  => __( 'Refunded an order', 'cielo-license-server' ),
			'revoke'  => __( 'Turned off an order\'s licenses', 'cielo-license-server' ),
			'copy'    => __( 'Asked for a copy', 'cielo-license-server' ),
		);
		?>
		<h2><?php esc_html_e( 'Latest requests', 'cielo-license-server' ); ?></h2>
		<table class="widefat striped">
			<thead><tr><th scope="col"><?php esc_html_e( 'When', 'cielo-license-server' ); ?></th><th scope="col"><?php esc_html_e( 'Site', 'cielo-license-server' ); ?></th><th scope="col"><?php esc_html_e( 'What', 'cielo-license-server' ); ?></th><th scope="col"><?php esc_html_e( 'Result', 'cielo-license-server' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $row->at ) ); ?></td>
					<td><?php echo esc_html( isset( $nodes[ $row->node ] ) ? $nodes[ $row->node ]['name'] : $row->node ); ?></td>
					<td><?php echo esc_html( ( isset( $labels[ $row->action ] ) ? $labels[ $row->action ] : $row->action ) . ( '' !== $row->detail ? ' ' . $row->detail : '' ) ); ?><?php echo $row->license_id ? ' <a href="' . esc_url( admin_url( 'post.php?action=edit&post=' . (int) $row->license_id ) ) . '">' . esc_html__( 'License', 'cielo-license-server' ) . '</a>' : ''; ?></td>
					<td><?php echo esc_html( in_array( $row->result, array( 'ok', '' ), true ) ? __( 'Done', 'cielo-license-server' ) : sprintf( /* translators: %s: reason code */ __( 'Refused: %s', 'cielo-license-server' ), $row->result ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
