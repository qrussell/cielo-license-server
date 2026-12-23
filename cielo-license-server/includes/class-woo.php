<?php
/**
 * WooCommerce: a paid order for a licensed product gives the buyer a license.
 *
 * Products are matched by "WooCommerce product id" on Licenses > Settings. A
 * buyer whose license for that plugin has ended keeps the same key (renewal):
 * it becomes paid with the product's paid end date. Otherwise the order makes a
 * new license, one per unit bought. A guest buyer gets a subscriber account. A
 * full refund or cancellation takes the licenses back. Works with WooCommerce's
 * order tables (HPOS) and with posts.
 *
 * Subscriptions (WooCommerce Subscriptions): sell a plan with a term (such as
 * "+1 year" or "+1 month") as a subscription product. Each renewal order
 * renews the licenses its subscription's first order made, keeping the keys
 * and adding the term from their end date, so updates and support (whatever
 * the plan includes) carry on. When the subscription stops, the license runs
 * to its end date and then ends; the plugin keeps working.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Woo {

	public static function init() {
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'order_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'order_paid' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'order_paid' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'order_reversed' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'order_reversed' ) );
		add_action( 'woocommerce_order_item_meta_end', array( __CLASS__, 'show_key' ), 10, 4 );
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_hpos' ) );
		add_action( 'woocommerce_before_add_to_cart_form', array( __CLASS__, 'product_terms' ) );
	}

	public static function declare_hpos() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CLS_FILE, true );
		}
	}

	/** Product slug for a WooCommerce product id, or ''. */
	private static function slug_for( $product_id ) {
		$found = cls_plan_for_woo_product( $product_id );
		return $found ? $found[0] : '';
	}

	/** Days before a yearly (or other dated) license ends when buying the same plan renews it. */
	const RENEW_WINDOW_DAYS = 30;

	public static function order_paid( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order || ! $order->is_paid() || $order->get_meta( '_cielo_license_generated' ) ) {
			return;
		}
		$items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$found = cls_plan_for_woo_product( $item->get_product_id() );
			if ( $found ) {
				$items[ $item_id ] = array( $item, $found[0], $found[1] );
			}
		}
		if ( ! $items ) {
			return;
		}
		// Mark first, so the several "paid" hooks WooCommerce fires never make two sets.
		$order->update_meta_data( '_cielo_license_generated', 'yes' );
		$order->save();
		$email = strtolower( (string) $order->get_billing_email() );
		$user  = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : null;
		if ( ! $user ) {
			// Guest checkout: licenses are managed from an account, so find or make one.
			$user = cls_get_or_create_customer( $email, trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) );
		}
		$subscribed = self::subscription_licenses( $order );
		CLS_Switch::order_paid( $order );
		foreach ( $items as $item_id => list( $item, $slug, $plan_slug ) ) {
			$plan = cls_plan( $slug, $plan_slug );
			$ids  = array();
			// One license per unit bought.
			for ( $n = 0; $n < max( 1, (int) $item->get_quantity() ); $n++ ) {
				// A plan change or renewal from My licenses names its license.
				$switch = $n ? 0 : CLS_Switch::item_license( $item, $slug );
				$id     = $switch;
				// Renewal keeps the key: a buyer whose license for this plugin has ended,
				// or whose license on this same dated plan (such as yearly) ends within
				// RENEW_WINDOW_DAYS, renews it; a running license's new term starts from
				// its end date. Anyone else gets a new license (for example a second site).
				$renew_by = gmdate( 'Y-m-d', time() + self::RENEW_WINDOW_DAYS * DAY_IN_SECONDS );
				// A subscription's renewal order renews that subscription's own licenses.
				foreach ( $switch ? array() : $subscribed as $sub_id ) {
					$license = cls_license( $sub_id );
					if ( 'cielo_license' === get_post_type( $sub_id ) && $license['plugin'] === $slug && 'revoked' !== $license['status'] && ! in_array( $sub_id, $ids, true ) ) {
						$id = $sub_id;
						break;
					}
				}
				foreach ( ( $id || ! $user ) ? array() : cls_user_licenses( $user ) as $license ) {
					if ( $license['plugin'] !== $slug || 'revoked' === $license['status'] || in_array( $license['id'], $ids, true ) || '' === $license['expires'] || '' !== CLS_Nodes::sold_by( $license['id'] ) ) {
						continue;
					}
					if ( cls_is_past( $license['expires'] ) || ( $license['plan'] === $plan_slug && $license['expires'] <= $renew_by ) ) {
						$id = $license['id'];
						break;
					}
				}
				$was_paid = $id && 'paid' === get_post_meta( $id, '_license_kind', true );
				$changes = $switch && cls_license( $id )['plan'] !== $plan_slug;
				$from    = $id && ! $changes ? self::renews_from( $id ) : time();
				$expires = cls_expiry_from_rule( $plan['term'], $from );
				if ( $id ) {
					$orders = self::renew( $id, $order->get_id(), $plan_slug, $plan, $expires, $changes );
					if ( $changes ) {
						$old_orders = array_merge( wp_list_pluck( CLS_Switch::terms( $id ), 'order' ), $orders );
						CLS_Switch::stop_subscription( array_diff( $old_orders, array( $order->get_id() ) ), $order );
					}
				} else {
					$id = cls_create_license(
						array(
							'plugin'      => $slug,
							'email'       => $user ? $user->user_email : $email,
							'kind'        => 'paid',
							'plan'        => $plan_slug,
							'expires'     => $expires,
							'max_domains' => (int) $plan['max_domains'],
							'owner'       => $user ? $user->ID : 0,
							/* translators: 1: email, 2: order number */
							'title'       => sprintf( __( '%1$s (order #%2$s)', 'cielo-license-server' ), $email, $order->get_order_number() ),
						)
					);
				}
				if ( $id ) {
					$ids[] = $id;
					CLS_Switch::add_term(
						$id,
						array(
							'order'  => $order->get_id(),
							'amount' => CLS_Switch::item_value( $order, $item ),
							'from'   => $from,
							'until'  => '' === $expires ? 0 : strtotime( $expires . ' 12:00:00 UTC' ),
						),
						$changes,
						$was_paid
					);
					cls_log( $id, 'order', '#' . $order->get_order_number() );
				} elseif ( CLS_Self_License::locked() ) {
					$order->add_order_note( __( 'No license was made: Cielo License Server needs its own license on this store first.', 'cielo-license-server' ) );
				}
			}
			if ( $ids ) {
				wc_update_order_item_meta( $item_id, '_cielo_license_id', $ids[0] );
				wc_update_order_item_meta( $item_id, '_cielo_license_ids', $ids );
				/**
				 * Fires when a paid order has made or renewed licenses for a product.
				 *
				 * @param WC_Order $order The order.
				 * @param string   $slug  Product slug.
				 * @param int[]    $ids   License ids.
				 */
				do_action( 'cls_order_licenses', $order, $slug, $ids );
			}
		}
	}

	/** When a renewal's new term starts: the day the license ends, or now when it has ended. */
	public static function renews_from( $id ) {
		$ends = (string) get_post_meta( $id, '_license_expires', true );
		return cls_is_past( $ends ) ? time() : strtotime( $ends . ' 12:00:00 UTC' );
	}

	/**
	 * Puts a license on a paid plan for a new term, keeping its key, and remembers
	 * how it was so a refund can put it back.
	 *
	 * @param int        $id        The license.
	 * @param int|string $ref       What paid for it: an order here, or a node's order ("node:order:...").
	 * @param string     $plan_slug The plan.
	 * @param array      $plan      cls_plan().
	 * @param string     $expires   The new end date, or "" for lifetime.
	 * @param bool       $changes   Whether the plan is another one than before.
	 * @return array The refs of everything that has renewed this license, this one included.
	 */
	public static function renew( $id, $ref, $plan_slug, array $plan, $expires, $changes ) {
		$renewed         = get_post_meta( $id, '_cls_renewed', true );
		$renewed         = is_array( $renewed ) ? $renewed : array();
		$renewed[ $ref ] = array(
			'expires' => (string) get_post_meta( $id, '_license_expires', true ),
			'kind'    => (string) get_post_meta( $id, '_license_kind', true ),
			'plan'    => (string) get_post_meta( $id, '_license_plan', true ),
			'status'  => (string) get_post_meta( $id, '_license_status', true ),
			'sites'   => (int) get_post_meta( $id, '_license_max_domains', true ),
			'terms'   => CLS_Switch::terms( $id ),
		);
		update_post_meta( $id, '_cls_renewed', $renewed );
		cls_terms_accept( $id ); // Accepted again at checkout.
		update_post_meta( $id, '_license_kind', 'paid' );
		update_post_meta( $id, '_license_plan', $plan_slug );
		update_post_meta( $id, '_license_status', 'active' );
		if ( $changes ) {
			update_post_meta( $id, '_license_max_domains', (int) $plan['max_domains'] );
		}
		if ( '' === $expires ) {
			delete_post_meta( $id, '_license_expires' );
		} else {
			update_post_meta( $id, '_license_expires', $expires );
		}
		return array_keys( $renewed );
	}

	/**
	 * Undoes what an order did to a license: a renewed one goes back to how it was,
	 * a new one is revoked and its sites are freed.
	 *
	 * @param int        $id  The license.
	 * @param int|string $ref As given to renew().
	 * @return array For a revoked license, the refs of what renewed it later.
	 */
	public static function put_back( $id, $ref ) {
		$renewed = get_post_meta( $id, '_cls_renewed', true );
		$renewed = is_array( $renewed ) ? $renewed : array();
		if ( ! isset( $renewed[ $ref ] ) ) {
			foreach ( cls_license( $id )['domains'] as $domain ) {
				cls_remove_domain( $id, $domain, 'refunded' );
			}
			update_post_meta( $id, '_license_status', 'revoked' );
			return array_keys( $renewed );
		}
		$before = $renewed[ $ref ];
		update_post_meta( $id, '_license_kind', $before['kind'] ? $before['kind'] : 'paid' );
		update_post_meta( $id, '_license_expires', $before['expires'] );
		if ( ! empty( $before['plan'] ) ) {
			update_post_meta( $id, '_license_plan', $before['plan'] );
		} else {
			delete_post_meta( $id, '_license_plan' );
		}
		if ( isset( $before['sites'], $before['terms'] ) ) {
			update_post_meta( $id, '_license_max_domains', $before['sites'] );
			update_post_meta( $id, '_cls_paid_terms', $before['terms'] );
		}
		// Back to how it was: ended, or still running until its old end date.
		update_post_meta( $id, '_license_status', cls_is_past( $before['expires'] ) ? 'expired' : ( ! empty( $before['status'] ) ? $before['status'] : 'active' ) );
		return array();
	}

	/**
	 * For a WooCommerce Subscriptions renewal order: the licenses made by the
	 * first order of its subscriptions (and earlier renewals' items). Empty for
	 * any other order, or without WooCommerce Subscriptions.
	 *
	 * @return int[]
	 */
	private static function subscription_licenses( $order ) {
		if ( ! function_exists( 'wcs_order_contains_renewal' ) || ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) || ! wcs_order_contains_renewal( $order ) ) {
			return array();
		}
		$ids = array();
		foreach ( (array) wcs_get_subscriptions_for_renewal_order( $order ) as $subscription ) {
			$parent = is_object( $subscription ) && method_exists( $subscription, 'get_parent' ) ? $subscription->get_parent() : null;
			if ( ! $parent ) {
				continue;
			}
			foreach ( $parent->get_items() as $item_id => $item ) {
				$ids = array_merge( $ids, self::item_license_ids( $item_id ) );
			}
		}
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/** License ids given by an order item. */
	private static function item_license_ids( $item_id ) {
		$ids = wc_get_order_item_meta( $item_id, '_cielo_license_ids', true );
		if ( is_array( $ids ) && $ids ) {
			return array_map( 'intval', $ids );
		}
		$id = (int) wc_get_order_item_meta( $item_id, '_cielo_license_id', true );
		return $id ? array( $id ) : array();
	}

	/**
	 * A fully refunded or cancelled order takes its licenses back: new ones are
	 * revoked and their sites freed; a renewed one goes back to how it was.
	 */
	public static function order_reversed( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order || 'yes' !== $order->get_meta( '_cielo_license_generated' ) || $order->get_meta( '_cielo_license_reversed' ) ) {
			return;
		}
		$order->update_meta_data( '_cielo_license_reversed', 'yes' );
		$order->save();
		CLS_Switch::order_reversed( $order );
		$keys = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			foreach ( self::item_license_ids( $item_id ) as $id ) {
				// A license turned off since (its first order was refunded) stays off.
				if ( 'cielo_license' !== get_post_type( $id ) || 'revoked' === get_post_meta( $id, '_license_status', true ) ) {
					continue;
				}
				foreach ( self::put_back( $id, $order->get_id() ) as $later ) {
					// Credit that later plan changes made from this order goes too.
					$later = is_numeric( $later ) ? wc_get_order( $later ) : null;
					if ( $later ) {
						CLS_Switch::order_reversed( $later );
					}
				}
				cls_log( $id, 'refunded', '#' . $order->get_order_number() );
				/**
				 * Fires for each license a full refund or cancellation took back
				 * (revoked, or put back as it was before a renewal).
				 *
				 * @param int      $id    The license.
				 * @param WC_Order $order The order, or null for a sale by another store (Licenses > Nodes).
				 */
				do_action( 'cls_license_refunded', (int) $id, $order );
				$keys[] = (string) get_post_meta( $id, '_license_key', true );
			}
		}
		if ( $keys ) {
			/* translators: %s: license keys */
			$order->add_order_note( sprintf( __( 'Licenses taken back: %s', 'cielo-license-server' ), implode( ', ', $keys ) ) );
		}
	}

	/** The keys on the order screen, receipt and order emails. */
	public static function show_key( $item_id, $item, $order, $plain_text ) {
		$keys = array();
		foreach ( self::item_license_ids( $item_id ) as $id ) {
			$keys[] = (string) get_post_meta( $id, '_license_key', true );
		}
		if ( ! $keys ) {
			$old  = (string) wc_get_order_item_meta( $item_id, 'Your Pro License Key', true ); // 1.0.x orders.
			$keys = '' === $old ? array() : array( $old );
		}
		$keys = array_filter( $keys );
		if ( ! $keys ) {
			return;
		}
		$label = count( $keys ) > 1 ? __( 'License keys:', 'cielo-license-server' ) : __( 'License key:', 'cielo-license-server' );
		if ( $plain_text ) {
			echo "\n" . esc_html( $label ) . ' ' . esc_html( implode( ', ', $keys ) ) . "\n" . esc_html( cls_terms_text() ) . "\n";
			return;
		}
		echo '<div style="margin-top:10px;padding:10px;background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;border-radius:4px">';
		echo '<strong>' . esc_html( $label ) . '</strong>';
		foreach ( $keys as $key ) {
			echo '<br><code style="font-size:14px">' . esc_html( $key ) . '</code>';
		}
		echo '<br>';
		/* translators: %s: link to the My licenses page */
		echo wp_kses( sprintf( __( 'Activate it in the plugin\'s settings with your order email. Manage it under <a href="%s">My licenses</a>.', 'cielo-license-server' ), esc_url( cls_account_url() ) ), array( 'a' => array( 'href' => array() ) ) );
		echo '<br><small>' . esc_html( cls_terms_text() ) . '</small></div>';
	}

	/** The terms on the product page of every licensed product, above Add to cart. */
	public static function product_terms() {
		global $product;
		if ( $product && '' !== self::slug_for( $product->get_id() ) ) {
			echo '<p class="cls-terms"><small>' . esc_html( cls_terms_text() ) . '</small></p>';
		}
	}
}
