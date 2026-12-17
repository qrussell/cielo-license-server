<?php
/**
 * WooCommerce: a paid order for a licensed product gives the buyer a license.
 *
 * Products are matched by "WooCommerce product id" on Licenses > Settings. A
 * buyer whose license for that plugin has ended keeps the same key (renewal):
 * it becomes paid with the product's paid end date. Otherwise the order makes a
 * new license. Works with WooCommerce's order tables (HPOS) and with posts.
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
		foreach ( cls_products() as $slug => $product ) {
			if ( (int) $product['woo_product_id'] > 0 && (int) $product['woo_product_id'] === (int) $product_id ) {
				return $slug;
			}
		}
		return '';
	}

	public static function order_paid( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order || ! $order->is_paid() || $order->get_meta( '_cielo_license_generated' ) ) {
			return;
		}
		$email = strtolower( (string) $order->get_billing_email() );
		$user  = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : get_user_by( 'email', $email );
		$given = false;
		foreach ( $order->get_items() as $item_id => $item ) {
			$slug = self::slug_for( $item->get_product_id() );
			if ( '' === $slug ) {
				continue;
			}
			$product = cls_product( $slug );
			$expires = cls_expiry_from_rule( $product['paid_expires'] );
			$id      = 0;
			// Renewal: a buyer whose license for this plugin has ended keeps the same
			// key. Anyone else (no license, or one still running) gets a new license,
			// for example for a second site.
			foreach ( $user ? cls_user_licenses( $user ) : array() as $license ) {
				if ( $license['plugin'] === $slug && 'revoked' !== $license['status'] && cls_is_past( $license['expires'] ) ) {
					$id = $license['id'];
					break;
				}
			}
			if ( $id ) {
				update_post_meta( $id, '_license_kind', 'paid' );
				update_post_meta( $id, '_license_status', 'active' );
				if ( '' === $expires ) {
					delete_post_meta( $id, '_license_expires' );
				} else {
					update_post_meta( $id, '_license_expires', $expires );
				}
			} else {
				$id = cls_create_license(
					array(
						'plugin'      => $slug,
						'email'       => $user ? $user->user_email : $email,
						'kind'        => 'paid',
						'expires'     => $expires,
						'max_domains' => (int) $product['max_domains'],
						'owner'       => $user ? $user->ID : 0,
						/* translators: 1: email, 2: order number */
						'title'       => sprintf( __( '%1$s (order #%2$s)', 'cielo-license-server' ), $email, $order->get_order_number() ),
					)
				);
			}
			if ( $id ) {
				wc_update_order_item_meta( $item_id, '_cielo_license_id', $id );
				$given = true;
			}
		}
		if ( $given ) {
			$order->update_meta_data( '_cielo_license_generated', 'yes' );
			$order->save();
		}
	}

	/** The key on the order screen, receipt and order emails. */
	public static function show_key( $item_id, $item, $order, $plain_text ) {
		$id  = (int) wc_get_order_item_meta( $item_id, '_cielo_license_id', true );
		$key = $id ? (string) get_post_meta( $id, '_license_key', true ) : (string) wc_get_order_item_meta( $item_id, 'Your Pro License Key', true ); // 1.0.x orders.
		if ( '' === $key ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'License key:', 'cielo-license-server' ) . ' ' . esc_html( $key ) . "\n" . esc_html( cls_terms_text() ) . "\n";
			return;
		}
		echo '<div style="margin-top:10px;padding:10px;background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;border-radius:4px">';
		echo '<strong>' . esc_html__( 'License key:', 'cielo-license-server' ) . '</strong><br><code style="font-size:14px">' . esc_html( $key ) . '</code><br>';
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
