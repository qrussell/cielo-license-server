<?php
/**
 * Licenses > Nodes, the other side: this site works for another license server,
 * the master (class-nodes.php there). As a "shop" it sells the master's licenses
 * in its own WooCommerce: it keeps a product for every plan it may sell, asks the
 * master for a license when an order is paid, and shows and emails the key.
 *
 * What it asks goes through a table first (cls_node_queue): while the master is
 * down the order waits there, the buyer reads that the key follows by email, and
 * it is asked for again later. The master knows a sale by its order, so asking
 * twice never makes two licenses.
 *
 * Kept here: cls_master (the connection), cls_node_secret (this site's own key,
 * or CLS_NODE_SECRET in wp-config.php), cls_node_catalog (the plans) and
 * cls_node_map (their WooCommerce products). On an order: _cls_node_order (asked
 * for) and _cls_node_reversed; on its items: _cls_node_keys.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Node {

	/** Calls a shop can pass on to the master for the products it sells. */
	const RELAYED = array( 'activate', 'deactivate', 'verify', 'update', 'update-many', 'event', 'catalog', 'fetch', 'claim', 'claim/status' );

	public static function init() {
		add_action( 'admin_post_cls_node_connect', array( __CLASS__, 'post_connect' ) );
		add_action( 'admin_post_cls_node_here', array( __CLASS__, 'post_here' ) );
		add_action( 'cls_node_hourly', array( __CLASS__, 'hourly' ) );
		add_action( 'cls_node_work', array( __CLASS__, 'work' ) );
		if ( 'shop' !== self::role() ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'relay' ), 10, 3 );
		foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_completed', 'woocommerce_order_status_processing' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'order_paid' ) );
		}
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'order_reversed' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'order_reversed' ) );
		add_action( 'woocommerce_order_item_meta_end', array( __CLASS__, 'show_key' ), 10, 4 );
		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'admin_key' ), 10, 2 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hidden_meta' ) );
		add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'purchasable' ), 10, 2 );
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'keep_price' ) );
		add_action( 'woocommerce_before_add_to_cart_form', array( __CLASS__, 'product_terms' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_cls_node_revoke', array( __CLASS__, 'order_revoke' ) );
	}

	/* ---------- The connection ---------- */

	/** @return array { role, node, name, store, servers, keys, relay, synced, error }, empty when this site works on its own. */
	public static function master() {
		$saved = get_option( 'cls_master', array() );
		return is_array( $saved ) && ! empty( $saved['role'] ) ? $saved : array();
	}

	/** "shop", "backup" or "" (a license server of its own). */
	public static function role() {
		$master = self::master();
		return $master ? (string) $master['role'] : '';
	}

	public static function change( array $values ) {
		update_option( 'cls_master', array_merge( self::master(), $values ) );
	}

	/** This site's own secret key, made when first needed. */
	private static function secret() {
		$saved = defined( 'CLS_NODE_SECRET' ) && CLS_NODE_SECRET ? CLS_NODE_SECRET : get_option( 'cls_node_secret', '' );
		$raw   = base64_decode( (string) $saved, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
		if ( false === $raw || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $raw ) ) {
			$raw = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
			update_option( 'cls_node_secret', base64_encode( $raw ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
		}
		return $raw;
	}

	public static function public_key() {
		return base64_encode( sodium_crypto_sign_publickey_from_secretkey( self::secret() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A key, not code.
	}

	private static function sign( $text ) {
		return base64_encode( sodium_crypto_sign_detached( $text, self::secret() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A signature, not code.
	}

	/**
	 * Asks the master something, at each of its addresses until one gives a signed answer.
	 *
	 * @param string $action enroll, catalog, issue, renew, refund, revoke or copy.
	 * @param array  $data   What to ask.
	 * @param array  $to     For enroll: servers and the key id to expect.
	 * @param int    $wait   Seconds.
	 * @return array|WP_Error The answer (always has "status"), or WP_Error when none came.
	 */
	public static function ask( $action, array $data, array $to = array(), $wait = 15 ) {
		$master = $to ? $to : self::master();
		$keys   = isset( $master['keys'] ) ? (array) $master['keys'] : array();
		$error  = new WP_Error( 'cls_node_down', __( 'The license server did not answer.', 'cielo-license-server' ) );
		$json   = (string) wp_json_encode( $data );
		$node   = isset( $master['node'] ) ? (string) $master['node'] : '';
		foreach ( isset( $master['servers'] ) ? (array) $master['servers'] : array() as $server ) {
			$id       = wp_generate_uuid4();
			$time     = (string) time();
			$kid      = isset( $master['kid'] ) ? (string) $master['kid'] : (string) key( $keys );
			$response = wp_remote_post(
				$server . 'node/' . $action,
				array(
					'timeout' => $wait,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'node'      => $node,
							'time'      => $time,
							'id'        => $id,
							'kid'       => $kid,
							'data'      => $json,
							'signature' => self::sign( CLS_Nodes::message( $action, $node, $time, $id, $kid, $json ) ),
						)
					),
				)
			);
			if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) >= 500 ) {
				continue; // Down, or a backup that only answers products.
			}
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$out  = is_array( $body ) && isset( $body['data'], $body['signature'] ) && is_string( $body['data'] ) ? json_decode( $body['data'], true ) : null;
			if ( ! is_array( $out ) || empty( $out['status'] ) || ! is_string( $out['status'] ) ) {
				if ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
					$error = new WP_Error( 'cls_node_refused', sanitize_text_field( $body['error'] ) );
				}
				continue;
			}
			// When joining, the answer brings the store's keys; the code said which one is right.
			$try = 'enroll' === $action && isset( $out['keys'] ) && is_array( $out['keys'] ) ? array_intersect_key( $out['keys'], array( $kid => true ) ) : $keys;
			foreach ( $try as $key_id => $key ) {
				$raw = base64_decode( (string) $key, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
				if ( substr( hash( 'sha256', (string) $raw ), 0, 16 ) === (string) $key_id && CLS_Nodes::verified( $body['signature'], CLS_Nodes::answer_message( $action, $node, $id, $body['data'] ), $key ) ) {
					return $out;
				}
			}
			$error = new WP_Error( 'cls_node_signature', __( 'The answer was not signed by the license server this site joined.', 'cielo-license-server' ) );
		}
		return $error;
	}

	/** Joins a master with its address and one-time code. @return true|WP_Error */
	public static function join( $url, $code ) {
		$code = trim( (string) $code );
		$url  = trailingslashit( esc_url_raw( trim( (string) $url ), array( 'https', 'http' ) ) );
		if ( ! preg_match( '/^([0-9a-f]{16})-(shop|backup)-[A-Za-z0-9]{32}$/', $code, $m ) ) {
			return new WP_Error( 'cls_node_code', __( 'That is not a one-time code from a license server. Copy all of it.', 'cielo-license-server' ) );
		}
		if ( false === strpos( $url, 'cielo-licenses/v1' ) ) {
			$url .= 'wp-json/cielo-licenses/v1/'; // The site's address is enough.
		}
		if ( 0 !== strpos( $url, 'https://' ) && ! cls_is_dev_domain( cls_normalize_domain( $url ) ) ) {
			return new WP_Error( 'cls_node_https', __( 'The license server\'s address must start with https://.', 'cielo-license-server' ) );
		}
		if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
			return new WP_Error( 'cls_node_sodium', __( 'This server\'s PHP has no sodium extension.', 'cielo-license-server' ) );
		}
		if ( $url === cls_api_url() ) {
			return new WP_Error( 'cls_node_self', __( 'That is this site\'s own address.', 'cielo-license-server' ) );
		}
		if ( 'shop' === $m[2] && ! CLS_Prices::woo() ) {
			return new WP_Error( 'cls_node_woo', __( 'A shop needs WooCommerce. Turn it on first.', 'cielo-license-server' ) );
		}
		if ( 'backup' === $m[2] ) {
			$ready = CLS_Backup::ready( $m[1] );
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
		}
		$out = self::ask(
			'enroll',
			array(
				'code'     => $code,
				'key'      => self::public_key(),
				'url'      => 'backup' === $m[2] ? cls_api_url() : home_url( '/' ),
				'currency' => CLS_Prices::currency(),
			),
			array(
				'servers' => array( $url ),
				'kid'     => $m[1],
			)
		);
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		update_option(
			'cls_master',
			array(
				'role'    => $m[2],
				'node'    => sanitize_key( $out['node'] ),
				'name'    => sanitize_text_field( $out['name'] ),
				'store'   => sanitize_text_field( $out['store'] ),
				'servers' => array( $url ),
				'home'    => $url,
				'keys'    => self::clean_keys( $out['keys'] ),
				'relay'   => false,
				'synced'  => 0,
				'error'   => '',
			)
		);
		return true;
	}

	/** Public keys as key id => base64, only those whose id fits. */
	private static function clean_keys( $keys ) {
		$out = array();
		foreach ( is_array( $keys ) ? $keys : array() as $id => $key ) {
			$raw = is_string( $key ) ? base64_decode( $key, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
			if ( false !== $raw && 32 === strlen( $raw ) && substr( hash( 'sha256', $raw ), 0, 16 ) === (string) $id ) {
				$out[ (string) $id ] = $key;
			}
		}
		return $out;
	}

	/** What every signed answer with them brings: the store's keys and addresses. The address typed here stays the last resort. */
	public static function learned( array $out ) {
		$master  = self::master();
		$keys    = self::clean_keys( isset( $out['keys'] ) ? $out['keys'] : array() );
		$servers = array();
		foreach ( isset( $out['servers'] ) && is_array( $out['servers'] ) ? array_slice( $out['servers'], 0, 6 ) : array() as $server ) {
			$server = is_string( $server ) ? esc_url_raw( $server, array( 'https' ) ) : '';
			if ( '' !== $server ) {
				$servers[] = trailingslashit( $server );
			}
		}
		$servers[] = $master['home'];
		self::change(
			array(
				'keys'    => $keys ? $keys : $master['keys'],
				'servers' => array_values( array_unique( array_diff( $servers, array( cls_api_url() ) ) ) ),
				'synced'  => time(),
				'error'   => '',
			)
		);
	}

	/* ---------- The plans and their WooCommerce products ---------- */

	/** @return array[] product id => { name, plans: plan id => { name, term, sites, price } }. */
	public static function catalog() {
		$saved = get_option( 'cls_node_catalog', array() );
		return isset( $saved['products'] ) && is_array( $saved['products'] ) ? $saved['products'] : array();
	}

	private static function from_store( $key ) {
		$saved = get_option( 'cls_node_catalog', array() );
		return isset( $saved[ $key ] ) ? (string) $saved[ $key ] : '';
	}

	/** @return array[] product id => plan id => WooCommerce product id. */
	public static function map() {
		$saved = get_option( 'cls_node_map', array() );
		return is_array( $saved ) ? $saved : array();
	}

	/** The master's plan a WooCommerce product sells: [ product, plan, details or null when no longer offered ], or null. */
	public static function plan_for( $woo_id ) {
		foreach ( self::map() as $slug => $plans ) {
			$plan = array_search( (int) $woo_id, array_map( 'intval', (array) $plans ), true );
			if ( false !== $plan && $woo_id ) {
				$catalog = self::catalog();
				return array( (string) $slug, (string) $plan, isset( $catalog[ $slug ]['plans'][ $plan ] ) ? $catalog[ $slug ]['plans'][ $plan ] : null );
			}
		}
		return null;
	}

	/** Gets the plans and puts them on WooCommerce products. @return true|WP_Error */
	public static function sync() {
		$out = self::ask( 'catalog', array( 'currency' => CLS_Prices::currency() ) );
		if ( ! is_wp_error( $out ) && 'ok' !== $out['status'] ) {
			$out = new WP_Error( 'cls_node_' . sanitize_key( $out['status'] ), isset( $out['error'] ) ? sanitize_text_field( $out['error'] ) : $out['status'] );
			if ( 'cls_node_node_revoked' === $out->get_error_code() ) {
				update_option( 'cls_node_catalog', array() ); // Nothing more to sell.
			}
		}
		if ( is_wp_error( $out ) ) {
			self::change( array( 'error' => $out->get_error_message() ) );
			return $out;
		}
		$products = array();
		foreach ( is_array( $out['products'] ) ? $out['products'] : array() as $slug => $product ) {
			$slug = sanitize_key( $slug );
			foreach ( isset( $product['plans'] ) && is_array( $product['plans'] ) ? $product['plans'] : array() as $plan_slug => $plan ) {
				$price = cls_clean_price( isset( $plan['price'] ) && is_scalar( $plan['price'] ) ? $plan['price'] : '' );
				$products[ $slug ]['name'] = sanitize_text_field( (string) $product['name'] );
				$products[ $slug ]['plans'][ sanitize_key( $plan_slug ) ] = array(
					'name'  => sanitize_text_field( (string) $plan['name'] ),
					'term'  => sanitize_text_field( (string) $plan['term'] ),
					'sites' => (int) $plan['sites'],
					'price' => null === $price ? '' : $price,
				);
			}
		}
		update_option(
			'cls_node_catalog',
			array(
				'products' => $products,
				'store'    => sanitize_text_field( (string) $out['store'] ),
				'account'  => esc_url_raw( (string) $out['account'] ),
				'terms'    => sanitize_textarea_field( (string) $out['terms'] ),
			)
		);
		self::learned( $out );
		self::make_products();
		return true;
	}

	/** A WooCommerce product for every plan: a new one starts as a draft; one that is there gets the plan's price. */
	private static function make_products() {
		if ( ! CLS_Prices::woo() ) {
			return;
		}
		$map = self::map();
		foreach ( self::catalog() as $slug => $product ) {
			foreach ( $product['plans'] as $plan_slug => $plan ) {
				$woo = empty( $map[ $slug ][ $plan_slug ] ) ? null : wc_get_product( $map[ $slug ][ $plan_slug ] );
				if ( $woo && 'trash' !== $woo->get_status() ) {
					if ( '' !== $plan['price'] && self::simple( $woo ) && CLS_Prices::apply( $woo, $plan ) ) {
						$woo->save();
					}
					continue;
				}
				$woo = new WC_Product_Simple();
				$woo->set_name( $product['name'] . ' – ' . $plan['name'] );
				$woo->set_status( 'draft' );
				$woo->set_virtual( true );
				if ( '' !== $plan['price'] ) {
					$woo->set_regular_price( $plan['price'] );
				}
				$map[ $slug ][ $plan_slug ] = (int) $woo->save();
			}
		}
		update_option( 'cls_node_map', $map );
	}

	/** Whether a product has one price of its own. */
	private static function simple( $product ) {
		return ! $product->is_type( 'variation' ) && ! $product->is_type( 'variable' ) && ! $product->is_type( 'variable-subscription' ) && ! $product->is_type( 'grouped' );
	}

	/** Before WooCommerce saves a product: the master's price wins over the one typed there. */
	public static function keep_price( $product ) {
		$found = $product && $product->get_id() && self::simple( $product ) ? self::plan_for( $product->get_id() ) : null;
		if ( $found && $found[2] && '' !== $found[2]['price'] ) {
			CLS_Prices::apply( $product, $found[2] );
		}
	}

	/** A plan this shop may no longer sell can't be bought. */
	public static function purchasable( $can, $product ) {
		$found = $can ? self::plan_for( $product->get_id() ) : null;
		return $found && ! $found[2] ? false : $can;
	}

	public static function product_terms() {
		global $product;
		if ( $product && self::plan_for( $product->get_id() ) && '' !== self::from_store( 'terms' ) ) {
			echo '<p class="cls-terms"><small>' . esc_html( self::from_store( 'terms' ) ) . '</small></p>';
		}
	}

	/* ---------- Waiting requests ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_node_queue';
	}

	/** @return string[] For dbDelta(). */
	public static function schema( $charset ) {
		$table = self::table();
		return array(
			"CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
action varchar(20) NOT NULL,
order_id bigint(20) unsigned NOT NULL DEFAULT 0,
item_id bigint(20) unsigned NOT NULL DEFAULT 0,
data longtext NOT NULL,
state varchar(10) NOT NULL DEFAULT 'wait',
tries int(10) unsigned NOT NULL DEFAULT 0,
next_at bigint(20) unsigned NOT NULL DEFAULT 0,
made bigint(20) unsigned NOT NULL DEFAULT 0,
error varchar(190) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
KEY due (state,next_at),
KEY order_id (order_id)
) {$charset};",
		);
	}

	private static function add( $action, $order_id, $item_id, array $data ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			self::table(),
			array(
				'action'   => $action,
				'order_id' => (int) $order_id,
				'item_id'  => (int) $item_id,
				'data'     => (string) wp_json_encode( $data ),
				'next_at'  => time(),
				'made'     => time(),
			)
		);
	}

	private static function set( $id, array $values ) {
		global $wpdb;
		$wpdb->update( self::table(), $values, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/** Requests still waiting, oldest first. */
	public static function waiting( $order_id = 0, $limit = 100 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		if ( $order_id ) {
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE state = 'wait' AND order_id = %d ORDER BY id LIMIT %d", $order_id, $limit ) );
		}
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE state = 'wait' ORDER BY id LIMIT %d", $limit ) );
		// phpcs:enable
	}

	/** Puts what an order's items sold in the queue, once, and asks right away. */
	public static function order_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->is_paid() || $order->get_meta( '_cls_node_order' ) ) {
			return;
		}
		$items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$found = self::plan_for( $item->get_product_id() );
			if ( $found ) {
				$items[ $item_id ] = array( $item, $found[0], $found[1] );
			}
		}
		if ( ! $items ) {
			return;
		}
		// Mark first, so the several "paid" hooks WooCommerce fires never ask twice.
		$order->update_meta_data( '_cls_node_order', 'yes' );
		$order->save();
		$old = self::subscription_keys( $order );
		foreach ( $items as $item_id => list( $item, $slug, $plan ) ) {
			for ( $n = 0; $n < max( 1, (int) $item->get_quantity() ); $n++ ) {
				$key = isset( $old[ $slug ] ) ? array_shift( $old[ $slug ] ) : null;
				self::add(
					$key ? 'renew' : 'issue',
					$order->get_id(),
					$item_id,
					array_filter(
						array(
							'ref'      => $order->get_id() . ':' . $item_id . ':' . $n,
							'order'    => (string) $order->get_order_number(),
							'product'  => $slug,
							'plan'     => $plan,
							'email'    => strtolower( (string) $order->get_billing_email() ),
							'license'  => (string) $key,
							'amount'   => (string) CLS_Switch::item_value( $order, $item ),
							'currency' => (string) $order->get_currency(),
						),
						'strlen'
					)
				);
			}
		}
		self::work( $order->get_id() );
	}

	/**
	 * For a WooCommerce Subscriptions renewal or plan change: the keys its
	 * subscription already has, by product.
	 *
	 * @return array[] product id => keys.
	 */
	private static function subscription_keys( $order ) {
		$subscriptions = array();
		if ( function_exists( 'wcs_order_contains_renewal' ) && function_exists( 'wcs_get_subscriptions_for_renewal_order' ) && wcs_order_contains_renewal( $order ) ) {
			$subscriptions = (array) wcs_get_subscriptions_for_renewal_order( $order );
		} elseif ( function_exists( 'wcs_order_contains_switch' ) && function_exists( 'wcs_get_subscriptions_for_switch_order' ) && wcs_order_contains_switch( $order ) ) {
			$subscriptions = (array) wcs_get_subscriptions_for_switch_order( $order );
		}
		$keys = array();
		foreach ( $subscriptions as $subscription ) {
			$parent = is_object( $subscription ) && method_exists( $subscription, 'get_parent' ) ? $subscription->get_parent() : null;
			foreach ( $parent ? $parent->get_items() : array() as $item_id => $item ) {
				$found = self::plan_for( $item->get_product_id() );
				foreach ( $found ? self::item_keys( $item_id ) : array() as $one ) {
					$keys[ $found[0] ][] = $one['key'];
				}
			}
		}
		return $keys;
	}

	/** @return array[] An item's licenses: { key, expires }. */
	private static function item_keys( $item_id ) {
		$keys = wc_get_order_item_meta( $item_id, '_cls_node_keys', true );
		return is_array( $keys ) ? $keys : array();
	}

	/**
	 * Asks the master what is due: for one order while its buyer waits, or, from
	 * the scheduled task, everything; keys that arrive that way go out by email.
	 */
	public static function work( $order_id = 0 ) {
		global $wpdb;
		$order_id = (int) $order_id;
		if ( 'shop' !== self::role() || ( $order_id && get_transient( 'cls_node_down' ) ) ) {
			self::next_run();
			return;
		}
		$late = array();
		foreach ( self::waiting( $order_id, 50 ) as $row ) {
			if ( (int) $row->next_at > time() ) {
				continue;
			}
			$table = self::table();
			// Taken by one run at a time.
			if ( ! $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET next_at = %d, tries = tries + 1 WHERE id = %d AND next_at = %d AND state = 'wait'", time() + 5 * MINUTE_IN_SECONDS, $row->id, $row->next_at ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
				continue;
			}
			$out  = self::ask( $row->action, (array) json_decode( $row->data, true ), array(), $order_id ? 8 : 20 );
			$down = is_wp_error( $out );
			$ok   = ! $down && 'ok' === $out['status'];
			if ( ! $down && 'taken_back' === $out['status'] ) {
				self::set( $row->id, array( 'state' => 'done', 'error' => '' ) );
				continue;
			}
			if ( ! $ok ) {
				$why  = $down ? $out->get_error_message() : ( isset( $out['error'] ) ? sanitize_text_field( $out['error'] ) : $out['status'] );
				$soon = $down || 'busy' === $out['status'];
				self::set(
					$row->id,
					array(
						'next_at' => time() + ( $soon ? min( 6 * HOUR_IN_SECONDS, MINUTE_IN_SECONDS * pow( 2, min( 9, (int) $row->tries ) ) ) : 6 * HOUR_IN_SECONDS ),
						'error'   => substr( $why, 0, 190 ),
					)
				);
				$order = '' === $row->error ? wc_get_order( $row->order_id ) : null;
				if ( $order ) {
					/* translators: %s: reason */
					$order->add_order_note( sprintf( __( 'The license server could not be asked yet: %s It is tried again by itself.', 'cielo-license-server' ), $why ) );
				}
				if ( $down ) {
					set_transient( 'cls_node_down', 1, 2 * MINUTE_IN_SECONDS ); // Other buyers don't wait for it.
					break;
				}
				continue;
			}
			self::set( $row->id, array( 'state' => 'done', 'error' => '' ) );
			delete_transient( 'cls_node_down' );
			$order = wc_get_order( $row->order_id );
			if ( ! $order ) {
				continue;
			}
			if ( isset( $out['key'] ) && in_array( $row->action, array( 'issue', 'renew' ), true ) ) {
				$keys   = self::item_keys( $row->item_id );
				$one    = array(
					'key'     => sanitize_text_field( (string) $out['key'] ),
					'expires' => sanitize_text_field( (string) $out['expires'] ),
				);
				$keys[] = $one;
				wc_update_order_item_meta( $row->item_id, '_cls_node_keys', $keys );
				/* translators: %s: license key */
				$order->add_order_note( sprintf( $out['renewed'] ? __( 'License renewed: %s', 'cielo-license-server' ) : __( 'License made: %s', 'cielo-license-server' ), $one['key'] ) );
				if ( ! $order_id ) {
					$data                    = json_decode( $row->data, true );
					$late[ $row->order_id ][] = $one + array( 'product' => $data['product'] );
				}
			} elseif ( ! empty( $out['keys'] ) ) {
				/* translators: %s: license keys */
				$order->add_order_note( sprintf( __( 'Licenses taken back: %s', 'cielo-license-server' ), implode( ', ', array_map( 'sanitize_text_field', (array) $out['keys'] ) ) ) );
			}
		}
		foreach ( $late as $id => $keys ) {
			self::email_keys( wc_get_order( $id ), $keys );
		}
		self::next_run();
	}

	/** Plans the next run for when the first waiting request is due. */
	private static function next_run() {
		global $wpdb;
		$at = $wpdb->get_var( 'SELECT MIN(next_at) FROM ' . self::table() . " WHERE state = 'wait'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
		if ( null === $at ) {
			return;
		}
		$planned = wp_next_scheduled( 'cls_node_work' );
		if ( ! $planned || $planned > (int) $at + MINUTE_IN_SECONDS ) {
			wp_clear_scheduled_hook( 'cls_node_work' );
			wp_schedule_single_event( max( time() + 30, (int) $at ), 'cls_node_work' );
		}
	}

	/** Keys that came after the order email. */
	private static function email_keys( $order, array $keys ) {
		if ( ! $order ) {
			return;
		}
		$catalog = self::catalog();
		$store   = cls_store_name();
		$lines   = array(
			/* translators: %s: order number */
			sprintf( __( 'Here are the license keys of your order #%s.', 'cielo-license-server' ), $order->get_order_number() ),
			'',
		);
		foreach ( $keys as $one ) {
			$name    = isset( $catalog[ $one['product'] ]['name'] ) ? $catalog[ $one['product'] ]['name'] : $one['product'];
			$lines[] = $name;
			/* translators: %s: license key */
			$lines[] = sprintf( __( 'License key: %s', 'cielo-license-server' ), $one['key'] );
			$lines[] = cls_expiry_text( $one['expires'] );
			$lines[] = '';
		}
		/* translators: %s: email address */
		$lines[] = sprintf( __( 'License email: %s', 'cielo-license-server' ), $order->get_billing_email() );
		$lines[] = __( 'Enter the email and the key on the plugin\'s settings page in WordPress, and click Activate.', 'cielo-license-server' );
		$lines[] = '';
		$lines[] = self::from_store( 'terms' );
		CLS_Emails::send(
			'node_keys',
			$order->get_billing_email(),
			/* translators: %s: store name */
			sprintf( __( 'Your license keys from %s', 'cielo-license-server' ), $store ),
			implode( "\n", $lines ),
			array(
				'order' => $order->get_order_number(),
				'keys'  => implode( ', ', wp_list_pluck( $keys, 'key' ) ),
				'email' => $order->get_billing_email(),
				'store' => $store,
				'terms' => self::from_store( 'terms' ),
			)
		);
	}

	/** A refunded or cancelled order: nothing more is asked for it, and the master takes its licenses back. */
	public static function order_reversed( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && $order->get_meta( '_cls_node_order' ) && ! $order->get_meta( '_cls_node_reversed' ) ) {
			self::take_back( $order, 'refund' );
		}
	}

	private static function take_back( $order, $action ) {
		$order->update_meta_data( '_cls_node_reversed', $action );
		$order->save();
		foreach ( self::waiting( $order->get_id() ) as $row ) {
			self::set( $row->id, array( 'state' => 'dropped' ) );
		}
		// Also when a sale was still waiting: it may have reached the master without an answer.
		self::add(
			$action,
			$order->get_id(),
			0,
			array(
				'sale'  => (string) $order->get_id(),
				'order' => (string) $order->get_order_number(),
			)
		);
		self::work( $order->get_id() );
	}

	/** "Turn off this order's licenses" on the order screen, for a chargeback. */
	public static function order_actions( $actions, $order = null ) {
		$order = $order ? $order : ( isset( $GLOBALS['theorder'] ) ? $GLOBALS['theorder'] : null );
		if ( is_object( $order ) && is_callable( array( $order, 'get_meta' ) ) && $order->get_meta( '_cls_node_order' ) && ! $order->get_meta( '_cls_node_reversed' ) ) {
			$actions['cls_node_revoke'] = __( 'Turn off this order\'s licenses', 'cielo-license-server' );
		}
		return $actions;
	}

	public static function order_revoke( $order ) {
		if ( $order->get_meta( '_cls_node_order' ) && ! $order->get_meta( '_cls_node_reversed' ) ) {
			self::take_back( $order, 'revoke' );
		}
	}

	/* ---------- The key on the order ---------- */

	/** The keys on the order screen, receipt and order emails, or that they follow. */
	public static function show_key( $item_id, $item, $order, $plain_text ) {
		// Read again: WooCommerce's emails hold the order as it was before it was marked here.
		$order = $order ? wc_get_order( $order->get_id() ) : null;
		if ( ! $order || ! $order->get_meta( '_cls_node_order' ) || ! is_callable( array( $item, 'get_product_id' ) ) || ! ( self::item_keys( $item_id ) || self::plan_for( $item->get_product_id() ) ) ) {
			return;
		}
		$keys  = wp_list_pluck( self::item_keys( $item_id ), 'key' );
		$lines = array();
		if ( $order->get_meta( '_cls_node_reversed' ) ) {
			$lines[] = __( 'The license of this order was turned off or put back as it was.', 'cielo-license-server' );
		} else {
			if ( $keys ) {
				$lines[] = ( count( $keys ) > 1 ? __( 'License keys:', 'cielo-license-server' ) : __( 'License key:', 'cielo-license-server' ) ) . ' ' . implode( ', ', $keys );
				$lines[] = __( 'Activate it in the plugin\'s settings with your order email.', 'cielo-license-server' );
			}
			if ( count( $keys ) < $item->get_quantity() ) {
				$lines[] = __( 'Your license key follows by email shortly.', 'cielo-license-server' );
			}
		}
		if ( $plain_text ) {
			echo "\n" . esc_html( implode( "\n", $lines ) ) . "\n";
			return;
		}
		echo '<div style="margin-top:10px;padding:10px;background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;border-radius:4px">' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped here.
	}

	public static function admin_key( $item_id, $item ) {
		if ( is_object( $item ) && is_callable( array( $item, 'get_order' ) ) && $item->is_type( 'line_item' ) ) {
			self::show_key( $item_id, $item, $item->get_order(), false );
		}
	}

	public static function hidden_meta( $keys ) {
		$keys[] = '_cls_node_keys';
		return $keys;
	}

	/* ---------- Passing on what products ask ---------- */

	/** The products a License API call is about. */
	private static function asked_for( $request, $what ) {
		$body  = json_decode( (string) $request->get_body(), true );
		$items = 'update-many' === $what && isset( $body['items'] ) && is_array( $body['items'] ) ? $body['items'] : array( $body );
		$out   = array();
		foreach ( $items as $item ) {
			$out[] = is_array( $item ) && isset( $item['plugin'] ) && is_string( $item['plugin'] ) ? sanitize_key( $item['plugin'] ) : '';
		}
		return $out;
	}

	/**
	 * When turned on: a License API call about the master's products goes to the
	 * master, and its signed answer comes back unchanged. Calls about products of
	 * this site's own are answered here.
	 */
	public static function relay( $result, $server, $request ) {
		$master = self::master();
		$what   = substr( $request->get_route(), strlen( '/' . CLS_API::NS . '/' ) );
		if ( null !== $result || empty( $master['relay'] ) || 'POST' !== $request->get_method() || 0 !== strpos( $request->get_route(), '/' . CLS_API::NS . '/' ) || ! in_array( $what, self::RELAYED, true ) ) {
			return $result;
		}
		$products = self::asked_for( $request, $what );
		if ( ! $products || array_diff( $products, array_map( 'strval', array_keys( self::catalog() ) ) ) || array_intersect( $products, array_map( 'strval', array_keys( cls_products() ) ) ) ) {
			return $result;
		}
		$body = (string) $request->get_body();
		$ip   = cls_client_ip();
		$time = (string) time();
		foreach ( $master['servers'] as $address ) {
			$response = wp_remote_post(
				$address . $what,
				array(
					'timeout' => 20,
					'headers' => array(
						'Content-Type'  => 'application/json',
						'X-Cielo-Relay' => $master['node'] . ';' . $time . ';' . $ip . ';' . self::sign( CLS_Nodes::relay_message( $master['node'], $time, $ip, $body ) ),
					),
					'body'    => $body,
				)
			);
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$text = $code ? (string) wp_remote_retrieve_body( $response ) : '';
			if ( ! $code || $code >= 500 || null === json_decode( $text ) ) {
				continue;
			}
			add_filter(
				'rest_pre_serve_request',
				function ( $served ) use ( $text ) {
					if ( ! $served ) {
						echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The master's JSON answer, byte for byte.
					}
					return true;
				}
			);
			return new WP_REST_Response( json_decode( $text ), $code );
		}
		return new WP_REST_Response( array( 'status' => 'unavailable', 'error' => __( 'The license server did not answer. Please try again later.', 'cielo-license-server' ) ), 503 );
	}

	/* ---------- Background tasks and notices ---------- */

	public static function schedule() {
		if ( ! wp_next_scheduled( 'cls_node_hourly' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', 'cls_node_hourly' );
		}
	}

	public static function hourly() {
		if ( 'shop' !== self::role() ) {
			wp_clear_scheduled_hook( 'cls_node_hourly' );
			return;
		}
		self::sync();
		self::work();
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE state <> 'wait' AND made < %d", time() - 30 * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
	}

	/** Orders that wait for more than an hour, on every admin screen of who can fix it. */
	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$late = 0;
		foreach ( self::waiting() as $row ) {
			$late += (int) $row->made < time() - HOUR_IN_SECONDS ? 1 : 0;
		}
		if ( $late ) {
			printf(
				'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
				/* translators: %d: requests */
				esc_html( sprintf( _n( '%d license request has waited for the license server for more than an hour.', '%d license requests have waited for the license server for more than an hour.', $late, 'cielo-license-server' ), $late ) ),
				esc_url( CLS_Nodes::url() ),
				esc_html__( 'See why', 'cielo-license-server' )
			);
		}
	}

	/* ---------- On Licenses > Nodes ---------- */

	public static function post_connect() {
		CLS_Nodes::guard( 'cls_node_connect' );
		if ( '' !== self::role() ) {
			CLS_Nodes::back( 'error', __( 'This site already works for a license server. Disconnect it first.', 'cielo-license-server' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked by guard().
		$url  = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		// phpcs:enable
		$done = self::join( $url, $code );
		if ( is_wp_error( $done ) ) {
			CLS_Nodes::back( 'error', $done->get_error_message() );
		}
		$master = self::master();
		CLS_Audit::log( 'node_joined', 0, array( 'node' => $master['store'] ) );
		$next = 'backup' === $master['role'] ? CLS_Backup::refresh() : self::sync();
		if ( is_wp_error( $next ) ) {
			CLS_Nodes::back( 'error', $next->get_error_message() );
		}
		CLS_Nodes::back( 'success', 'backup' === $master['role'] ? __( 'Connected. The first copy is here.', 'cielo-license-server' ) : __( 'Connected. Each plan has a WooCommerce product, as a draft: publish the ones you want to sell.', 'cielo-license-server' ) );
	}

	/** The buttons of a connected site. */
	public static function post_here() {
		CLS_Nodes::guard( 'cls_node_here' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked by guard().
		$what = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
		$sure = ! empty( $_POST['sure'] );
		// phpcs:enable
		$role = self::role();
		if ( 'leave' === $what && $sure ) {
			CLS_Audit::log( 'node_left', 0, array( 'node' => self::master()['store'] ) );
			delete_option( 'cls_master' );
			delete_option( 'cls_node_catalog' );
			wp_clear_scheduled_hook( 'cls_node_hourly' );
			wp_clear_scheduled_hook( 'cls_node_work' );
			wp_clear_scheduled_hook( 'cls_backup_copy' );
			CLS_Nodes::back( 'success', 'backup' === $role ? __( 'Disconnected. This site keeps the copy it has, and now works as a license server of its own.', 'cielo-license-server' ) : __( 'Disconnected. The WooCommerce products are still here, but no longer give out licenses.', 'cielo-license-server' ) );
		}
		if ( 'leave' === $what ) {
			CLS_Nodes::back( 'error', __( 'Nothing was changed: tick the box first.', 'cielo-license-server' ) );
		}
		if ( 'backup' === $role ) {
			CLS_Backup::act( $what, $sure );
		}
		if ( 'shop' === $role && 'sync' === $what ) {
			$done = self::sync();
			CLS_Nodes::back( is_wp_error( $done ) ? 'error' : 'success', is_wp_error( $done ) ? $done->get_error_message() : __( 'The plans and prices are up to date.', 'cielo-license-server' ) );
		}
		if ( 'shop' === $role && 'retry' === $what ) {
			global $wpdb;
			delete_transient( 'cls_node_down' );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET next_at = %d WHERE state = 'wait'", time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
			self::work();
			$left = count( self::waiting() );
			/* translators: %d: requests */
			CLS_Nodes::back( $left ? 'error' : 'success', $left ? sprintf( _n( '%d request still waits.', '%d requests still wait.', $left, 'cielo-license-server' ), $left ) : __( 'Nothing waits any more.', 'cielo-license-server' ) );
		}
		if ( 'shop' === $role && 'save' === $what ) {
			$map = self::map();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked by guard(); numbers, below.
			foreach ( isset( $_POST['woo'] ) && is_array( $_POST['woo'] ) ? wp_unslash( $_POST['woo'] ) : array() as $pair => $woo ) {
				list( $slug, $plan ) = array_pad( explode( '|', sanitize_text_field( $pair ), 2 ), 2, '' );
				if ( isset( self::catalog()[ $slug ]['plans'][ $plan ] ) ) {
					$map[ $slug ][ $plan ] = absint( $woo );
				}
			}
			update_option( 'cls_node_map', $map );
			self::change( array( 'relay' => ! empty( $_POST['relay'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by guard().
			self::make_products();
			CLS_Nodes::back( 'success', __( 'Saved.', 'cielo-license-server' ) );
		}
		CLS_Nodes::back( 'error', __( 'Nothing was changed.', 'cielo-license-server' ) );
	}

	/** Opens a form for post_here(). */
	public static function open_form( $what ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cls_node_here"><input type="hidden" name="what" value="' . esc_attr( $what ) . '">';
		wp_nonce_field( 'cls_node_here', 'cls_nonce', false );
	}

	public static function leave_form( $text ) {
		echo '<h3>' . esc_html__( 'Disconnect', 'cielo-license-server' ) . '</h3>';
		self::open_form( 'leave' );
		echo '<p><label><input type="checkbox" name="sure" value="1"> ' . esc_html( $text ) . '</label></p><p><button type="submit" class="button">' . esc_html__( 'Disconnect', 'cielo-license-server' ) . '</button></p></form>';
	}

	public static function section() {
		if ( 'shop' !== self::role() ) {
			?>
			<h2><?php esc_html_e( 'Work for another license server', 'cielo-license-server' ); ?></h2>
			<p><?php esc_html_e( 'Sell another server\'s licenses in this site\'s WooCommerce, or be its backup. On that server, add this site under Licenses > Nodes to get a code.', 'cielo-license-server' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cls_node_connect">
				<?php wp_nonce_field( 'cls_node_connect', 'cls_nonce', false ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="cls-master-url"><?php esc_html_e( 'License server\'s address', 'cielo-license-server' ); ?></label></th>
						<td><input type="url" id="cls-master-url" name="url" class="regular-text" required placeholder="https://licenses.example.com/"></td></tr>
					<tr><th scope="row"><label for="cls-master-code"><?php esc_html_e( 'One-time code', 'cielo-license-server' ); ?></label></th>
						<td><input type="text" id="cls-master-code" name="code" class="large-text code" required autocomplete="off"></td></tr>
				</table>
				<p class="submit"><button type="submit" class="button"><?php esc_html_e( 'Connect', 'cielo-license-server' ); ?></button></p>
			</form>
			<?php
			return;
		}
		$master  = self::master();
		$map     = self::map();
		$waiting = self::waiting();
		?>
		<h2><?php echo esc_html( sprintf( /* translators: %s: store */ __( 'This site sells for %s', 'cielo-license-server' ), $master['store'] ) ); ?></h2>
		<p>
		<?php
		/* translators: 1: address, 2: time, such as "5 minutes" */
		echo esc_html( $master['synced'] ? sprintf( __( 'License server: %1$s. Plans last fetched %2$s ago.', 'cielo-license-server' ), $master['servers'][0], human_time_diff( $master['synced'] ) ) : sprintf( /* translators: %s: address */ __( 'License server: %s. Its plans have not been fetched yet.', 'cielo-license-server' ), $master['servers'][0] ) );
		?>
		</p>
		<?php if ( '' !== $master['error'] ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $master['error'] ); ?></p></div>
		<?php endif; ?>
		<?php self::open_form( 'sync' ); ?><p><button type="submit" class="button"><?php esc_html_e( 'Get the plans again', 'cielo-license-server' ); ?></button></p></form>

		<h3><?php esc_html_e( 'What it sells', 'cielo-license-server' ); ?></h3>
		<?php self::open_form( 'save' ); ?>
		<table class="widefat striped">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Plan', 'cielo-license-server' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Price', 'cielo-license-server' ); ?></th>
				<th scope="col"><?php esc_html_e( 'WooCommerce product', 'cielo-license-server' ); ?></th>
			</tr></thead><tbody>
			<?php
			foreach ( self::catalog() as $slug => $product ) :
				foreach ( $product['plans'] as $plan_slug => $plan ) :
					$id    = isset( $map[ $slug ][ $plan_slug ] ) ? (int) $map[ $slug ][ $plan_slug ] : 0;
					$woo   = $id && CLS_Prices::woo() ? wc_get_product( $id ) : null;
					$state = $woo ? get_post_status_object( $woo->get_status() ) : null;
					?>
					<tr>
						<td><?php echo esc_html( $product['name'] . ', ' . $plan['name'] ); ?></td>
						<td><?php echo esc_html( '' !== $plan['price'] ? CLS_Prices::display( $plan['price'] ) : __( 'Set it on the WooCommerce product: the license server has no price in this shop\'s currency.', 'cielo-license-server' ) ); ?></td>
						<td><label class="screen-reader-text" for="<?php echo esc_attr( 'cls-woo-' . $slug . '-' . $plan_slug ); ?>"><?php esc_html_e( 'WooCommerce product ID', 'cielo-license-server' ); ?></label>
							<input type="number" min="0" class="small-text" id="<?php echo esc_attr( 'cls-woo-' . $slug . '-' . $plan_slug ); ?>" name="woo[<?php echo esc_attr( $slug . '|' . $plan_slug ); ?>]" value="<?php echo esc_attr( $id ); ?>">
							<?php echo $woo ? '<a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( $woo->get_name() ) . '</a> ' . esc_html( $state ? '(' . $state->label . ')' : '' ) : esc_html__( 'Not found', 'cielo-license-server' ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p><label><input type="checkbox" name="relay" value="1"<?php checked( ! empty( $master['relay'] ) ); ?>> <?php esc_html_e( 'Also pass on what plugins ask: this site\'s License API address then works for these products too, with the license server\'s own signed answers.', 'cielo-license-server' ); ?></label></p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'cielo-license-server' ); ?></button></p></form>

		<h3><?php esc_html_e( 'Waiting for the license server', 'cielo-license-server' ); ?></h3>
		<?php if ( ! $waiting ) : ?>
			<p><?php esc_html_e( 'Nothing waits.', 'cielo-license-server' ); ?></p>
		<?php else : ?>
			<table class="widefat striped"><thead><tr><th scope="col"><?php esc_html_e( 'Order', 'cielo-license-server' ); ?></th><th scope="col"><?php esc_html_e( 'Since', 'cielo-license-server' ); ?></th><th scope="col"><?php esc_html_e( 'Tried', 'cielo-license-server' ); ?></th><th scope="col"><?php esc_html_e( 'Why it waits', 'cielo-license-server' ); ?></th></tr></thead><tbody>
			<?php foreach ( $waiting as $row ) : ?>
				<?php $order = wc_get_order( $row->order_id ); ?>
				<tr><td><?php echo $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '#' . (int) $row->order_id; ?></td>
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $row->made ) ); ?></td><td><?php echo esc_html( number_format_i18n( (int) $row->tries ) ); ?></td><td><?php echo esc_html( $row->error ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
			<?php self::open_form( 'retry' ); ?><p><button type="submit" class="button"><?php esc_html_e( 'Try now', 'cielo-license-server' ); ?></button></p></form>
		<?php endif; ?>
		<?php
		self::leave_form( __( 'This shop stops selling for the license server. Requests that still wait are not sent.', 'cielo-license-server' ) );
	}
}
