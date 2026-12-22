<?php
/**
 * Changing plans and renewing on My licenses, credit for unused time, and
 * asking for a refund.
 *
 * A customer keeps the key. What was paid for the days left on the old plan
 * counts toward the new one; what is left over stays on the account and pays
 * for renewals and other plan changes. The screen says all of it before the
 * customer goes to the checkout.
 *
 * Kept on a license:
 *   _cls_paid_terms   [ { order, amount, from, until } ]: what each term cost
 *                     (Unix times; until 0 = lifetime, which has no credit).
 *   _cls_bought       when the license was first paid for (Unix time).
 *   _cls_refund_asked when its refund was asked for.
 * On an account: cls_credit (an amount in the store's currency), cls_credit_log
 * [ { at, amount, why } ] and cls_credit_order (the last checkout using credit).
 * On an order: _cls_credit { user, license, unused, used, held }, and on its item
 * _cls_switch (the license it changes or renews).
 *
 * In the cart and on the order the credit is a coupon made on the fly (COUPON),
 * so WooCommerce works out the tax, and WooCommerce Subscriptions takes it off
 * the first payment only. Money itself is only ever paid back by the store.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Switch {

	const COUPON = 'license-credit';

	/** Days from the first purchase of a product in which its refund can be asked for. */
	const REFUND_DAYS = 30;

	public static function init() {
		add_action( 'wp_loaded', array( __CLASS__, 'to_cart' ), 15 ); // Before WooCommerce's own add to cart, at 20.
		add_action( 'admin_post_cls_refund', array( __CLASS__, 'post_refund' ) );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'keep_coupon' ), 5 );
		add_filter( 'woocommerce_get_shop_coupon_data', array( __CLASS__, 'coupon' ), 10, 2 );
		add_filter( 'woocommerce_cart_totals_coupon_label', array( __CLASS__, 'coupon_label' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'order_item' ), 10, 3 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'order_made' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'order_made' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'order_dropped' ), 5 );
		add_filter( 'wcs_renewal_order_created', array( __CLASS__, 'subscription_renewal' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile' ) );
	}

	/* ---------- Account credit ---------- */

	public static function balance( $user_id ) {
		return $user_id ? max( 0, round( (float) get_user_meta( $user_id, 'cls_credit', true ), 2 ) ) : 0;
	}

	/**
	 * Unpaid orders a new checkout replaces, by id: the customer's last one using
	 * credit, unless it waits for a payment already sent (on hold), and the last one
	 * for the same license, also on hold.
	 */
	private static function replaced( $user_id, $license_id = 0 ) {
		$out = array();
		foreach ( array( get_user_meta( $user_id, 'cls_credit_order', true ), $license_id ? get_post_meta( $license_id, '_cls_switch_order', true ) : 0 ) as $n => $id ) {
			$order = $id && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $id ) : null;
			if ( $order && (int) $order->get_customer_id() === (int) $user_id && $order->has_status( array_merge( array( 'pending', 'failed', 'checkout-draft' ), $n ? array( 'on-hold' ) : array() ) ) ) {
				$out[ $order->get_id() ] = $order;
			}
		}
		return $out;
	}

	/** Credit a customer can use at the checkout: the balance, and what the orders it replaces had set aside. */
	public static function available( $user_id, $license_id = 0 ) {
		$sum = self::balance( $user_id );
		foreach ( self::replaced( $user_id, $license_id ) as $order ) {
			$credit = $order->get_meta( '_cls_credit' );
			$sum   += is_array( $credit ) && $credit['held'] ? max( 0, $credit['used'] - $credit['unused'] ) : 0;
		}
		return round( $sum, 2 );
	}

	/** Adds to an account's credit (or takes off, with a negative amount; never below 0). */
	public static function add_credit( $user_id, $amount, $why ) {
		$amount = round( (float) $amount, 2 );
		if ( ! $user_id || 0.0 === $amount ) {
			return;
		}
		update_user_meta( $user_id, 'cls_credit', (string) max( 0, round( self::balance( $user_id ) + $amount, 2 ) ) );
		$log   = get_user_meta( $user_id, 'cls_credit_log', true );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'at'     => time(),
			'amount' => $amount,
			'why'    => (string) $why,
		);
		update_user_meta( $user_id, 'cls_credit_log', array_slice( $log, -100 ) );
	}

	/* ---------- What a license is worth ---------- */

	/** @return array[] The terms paid for, oldest first. */
	public static function terms( $license_id ) {
		$terms = get_post_meta( $license_id, '_cls_paid_terms', true );
		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * What was paid for the days a license still has: whole days left of each paid
	 * term over its length. Nothing for lifetime, ended, revoked or unpaid licenses.
	 *
	 * @return array{amount: float, left: int, days: int}
	 */
	public static function unused( array $license ) {
		$out = array(
			'amount' => 0.0,
			'left'   => 0,
			'days'   => 0,
		);
		if ( 'active' !== $license['status'] || '' === $license['expires'] || cls_is_past( $license['expires'] ) ) {
			return $out;
		}
		foreach ( self::terms( $license['id'] ) as $term ) {
			$days = (int) round( ( $term['until'] - $term['from'] ) / DAY_IN_SECONDS );
			$left = min( $days, (int) floor( ( $term['until'] - max( time(), $term['from'] ) ) / DAY_IN_SECONDS ) );
			if ( $term['until'] && $days > 0 && $left > 0 ) {
				$out['amount'] += $term['amount'] * $left / $days;
				$out['left']   += $left;
				$out['days']   += $days;
			}
		}
		$out['amount'] = floor( $out['amount'] * 100 + 0.0001 ) / 100;
		return $out;
	}

	/**
	 * Notes a paid term. A plan change starts the list again: the old terms were
	 * credited. $was_paid: the license had been paid for before.
	 */
	public static function add_term( $license_id, array $term, $fresh, $was_paid ) {
		$terms   = $fresh ? array() : self::terms( $license_id );
		$terms[] = $term;
		update_post_meta( $license_id, '_cls_paid_terms', array_slice( $terms, -20 ) );
		if ( ! get_post_meta( $license_id, '_cls_bought', true ) ) {
			update_post_meta( $license_id, '_cls_bought', $was_paid ? self::bought( $license_id ) : time() );
		}
	}

	/** When a paid license was first paid for; one from before this was noted counts from the day it was made. */
	private static function bought( $license_id ) {
		$at = (int) get_post_meta( $license_id, '_cls_bought', true );
		return $at ? $at : (int) get_post_time( 'U', true, $license_id );
	}

	/** What one unit of an order's item was worth: what was paid, plus the credit used on it. */
	public static function item_value( $order, $item ) {
		$with_tax = function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax();
		$paid     = (float) $item->get_total() + ( $with_tax ? (float) $item->get_total_tax() : 0 );
		$off      = (float) $item->get_subtotal() + ( $with_tax ? (float) $item->get_subtotal_tax() : 0 ) - $paid;
		$credit   = $order->get_meta( '_cls_credit' );
		if ( $off > 0 && is_array( $credit ) ) {
			$paid += min( $off, $credit['used'] );
		}
		return round( $paid / max( 1, (int) $item->get_quantity() ), 2 );
	}

	/**
	 * What changing to (or renewing) a plan means today.
	 *
	 * @return array|WP_Error { renew, plan, price, price_text, unused (see unused()), balance, pay, keep, expires }
	 */
	public static function quote( array $license, $plan_slug, $user_id ) {
		$sale  = CLS_Prices::on_sale( $license['plugin'] );
		$renew = $plan_slug === $license['plan'];
		if ( ! isset( $sale[ $plan_slug ] ) || 'revoked' === $license['status'] || ( $renew && '' === $license['expires'] ) || '' !== CLS_Nodes::sold_by( $license['id'] ) ) {
			return new WP_Error( 'cls_switch_plan', __( 'This plan can\'t be chosen for this license.', 'cielo-license-server' ) );
		}
		if ( '' === $license['expires'] && 'paid' === $license['kind'] ) {
			return new WP_Error( 'cls_switch_lifetime', __( 'A lifetime license has no other plan to change to.', 'cielo-license-server' ) );
		}
		$plan = $sale[ $plan_slug ]['plan'];
		$used = count( cls_counted_domains( $license['domains'], cls_license_networks( $license['id'] ) ) );
		if ( ! $renew && $plan['max_domains'] > 0 && $used > $plan['max_domains'] ) {
			/* translators: 1: sites the plan allows, 2: sites in use */
			return new WP_Error( 'cls_switch_sites', sprintf( __( 'This plan is for %1$d sites and the license is active on %2$d. Free some sites first.', 'cielo-license-server' ), $plan['max_domains'], $used ) );
		}
		$unused  = $renew ? array(
			'amount' => 0.0,
			'left'   => 0,
			'days'   => 0,
		) : self::unused( $license );
		$price   = round( (float) $sale[ $plan_slug ]['product']->get_price(), 2 );
		$balance = self::available( $user_id, $license['id'] );
		$from    = $renew && ! cls_is_past( $license['expires'] ) ? strtotime( $license['expires'] . ' 12:00:00 UTC' ) : time();
		return array(
			'renew'      => $renew,
			'plan'       => $plan,
			'product'    => $sale[ $plan_slug ]['product'],
			'price'      => $price,
			'price_text' => CLS_Prices::price_text( $sale[ $plan_slug ]['product'], $plan ),
			'unused'     => $unused,
			'balance'    => $balance,
			'pay'        => round( max( 0, $price - $unused['amount'] - $balance ), 2 ),
			'keep'       => round( max( 0, $unused['amount'] + $balance - $price ), 2 ),
			'expires'    => cls_expiry_from_rule( $plan['term'], $from ),
		);
	}

	/** A quote in sentences, for the screen before the checkout. */
	public static function explain( array $quote, array $license ) {
		$old   = cls_plan( $license['plugin'], $license['plan'] );
		$lines = array();
		if ( $quote['unused']['amount'] > 0 ) {
			/* translators: 1: days left, 2: days in the term, 3: plan, 4: amount */
			$lines[] = sprintf( __( 'You have %1$d of %2$d days left on %3$s. They count for %4$s.', 'cielo-license-server' ), $quote['unused']['left'], $quote['unused']['days'], $old ? $old['name'] : $license['plan'], CLS_Prices::display( $quote['unused']['amount'] ) );
		}
		if ( $quote['balance'] > 0 ) {
			/* translators: %s: amount */
			$lines[] = sprintf( __( 'Your account has %s in credit.', 'cielo-license-server' ), CLS_Prices::display( $quote['balance'] ) );
		}
		/* translators: 1: price, 2: amount to pay */
		$lines[] = sprintf( __( 'Price: %1$s. You pay %2$s today; the checkout adds any tax.', 'cielo-license-server' ), $quote['price_text'], CLS_Prices::display( $quote['pay'] ) );
		if ( $quote['keep'] > 0 ) {
			/* translators: %s: amount */
			$lines[] = sprintf( __( '%s stays on your account and pays for renewals. It is not paid out.', 'cielo-license-server' ), CLS_Prices::display( $quote['keep'] ) );
		}
		if ( $quote['renew'] ) {
			/* translators: %s: date */
			$lines[] = sprintf( __( 'Your license then runs through %s.', 'cielo-license-server' ), $quote['expires'] );
		} else {
			$lines[] = '' === $quote['expires']
				? __( 'The new plan starts today and does not end. Your key stays the same.', 'cielo-license-server' )
				/* translators: %s: date */
				: sprintf( __( 'The new plan starts today and runs through %s. Your key stays the same.', 'cielo-license-server' ), $quote['expires'] );
		}
		return $lines;
	}

	/* ---------- On My licenses ---------- */

	/** Renew, Change plan and refund for one license (HTML). */
	public static function panel( array $license, $user_id ) {
		$shop = CLS_Nodes::sold_by( $license['id'] );
		if ( '' !== $shop ) {
			// Its money, renewals and refunds are at the shop that sold it.
			$url  = CLS_Nodes::shop_url( $license['id'] );
			/* translators: %s: shop */
			$text = esc_html( sprintf( __( 'Bought at %s. Renew, change or refund it there.', 'cielo-license-server' ), $shop ) );
			return '<p class="cls-small">' . $text . ( '' !== $url ? ' <a href="' . esc_url( $url ) . '">' . esc_html( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . '</a>' : '' ) . '</p>';
		}
		$out  = '';
		$sale = 'revoked' === $license['status'] ? array() : CLS_Prices::on_sale( $license['plugin'] );
		foreach ( array_keys( $sale ) as $plan_slug ) {
			$quote = self::quote( $license, (string) $plan_slug, $user_id );
			if ( is_wp_error( $quote ) && 'cls_switch_sites' !== $quote->get_error_code() ) {
				continue;
			}
			$name = $sale[ $plan_slug ]['plan']['name'];
			$out .= '<details class="cls-switch"><summary>' . esc_html( (string) $plan_slug === $license['plan'] ? sprintf( /* translators: %s: plan */ __( 'Renew %s', 'cielo-license-server' ), $name ) : sprintf( /* translators: %s: plan */ __( 'Change to %s', 'cielo-license-server' ), $name ) ) . ' <span class="cls-small">' . esc_html( CLS_Prices::price_text( $sale[ $plan_slug ]['product'], $sale[ $plan_slug ]['plan'] ) ) . '</span></summary>';
			if ( is_wp_error( $quote ) ) {
				$out .= '<p>' . esc_html( $quote->get_error_message() ) . '</p></details>';
				continue;
			}
			$out .= '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', self::explain( $quote, $license ) ) ) . '</li></ul>';
			$out .= '<p><a class="cls-btn" rel="nofollow" href="' . esc_url( self::link( $license['id'], $plan_slug ) ) . '">' . esc_html__( 'Continue to checkout', 'cielo-license-server' ) . '</a></p></details>';
		}
		$asked = (int) get_post_meta( $license['id'], '_cls_refund_asked', true );
		if ( $asked && 'revoked' !== $license['status'] ) {
			/* translators: %s: date */
			$out .= '<p class="cls-small">' . esc_html( sprintf( __( 'Refund asked for on %s. The store answers by email.', 'cielo-license-server' ), gmdate( 'Y-m-d', $asked ) ) ) . '</p>';
		} elseif ( self::refund_until( $license, $user_id ) > time() ) {
			ob_start();
			?>
			<details class="cls-switch"><summary><?php esc_html_e( 'Ask for a refund', 'cielo-license-server' ); ?></summary>
			<p>
			<?php
			/* translators: 1: days, 2: date */
			echo esc_html( sprintf( __( 'You can ask within %1$d days of first buying this product: through %2$s. Changing plans does not restart those days. Once the store has paid you back, this license is turned off.', 'cielo-license-server' ), self::REFUND_DAYS, gmdate( 'Y-m-d', self::refund_until( $license, $user_id ) ) ) );
			?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cls_refund"><input type="hidden" name="license" value="<?php echo esc_attr( $license['id'] ); ?>">
				<?php wp_nonce_field( 'cls_refund_' . $license['id'], 'cls_nonce' ); ?>
				<button type="submit" class="cls-chip-btn cls-chip-coral"><?php esc_html_e( 'Ask the store for a refund', 'cielo-license-server' ); ?></button>
			</form></details>
			<?php
			$out .= ob_get_clean();
		}
		return $out;
	}

	/** The checkout address that puts a plan in the cart for a license. */
	private static function link( $license_id, $plan_slug ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'cls_switch' => (int) $license_id,
					'cls_plan'   => rawurlencode( (string) $plan_slug ),
				),
				wc_get_checkout_url()
			),
			'cls_switch_' . (int) $license_id,
			'cls_nonce'
		);
	}

	/** The link above: a cart with only this plan, for this license. */
	public static function to_cart() {
		if ( ! isset( $_GET['cls_switch'], $_GET['cls_plan'], $_GET['cls_nonce'] ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$id   = absint( $_GET['cls_switch'] );
		$plan = sanitize_key( wp_unslash( $_GET['cls_plan'] ) );
		$user = wp_get_current_user();
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['cls_nonce'] ) ), 'cls_switch_' . $id ) || 'cielo_license' !== get_post_type( $id ) || ! cls_user_owns( $user, cls_license( $id ) ) ) {
			wp_safe_redirect( cls_account_url() );
			exit;
		}
		$quote = self::quote( cls_license( $id ), $plan, $user->ID );
		if ( is_wp_error( $quote ) ) {
			wc_add_notice( $quote->get_error_message(), 'error' );
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $quote['product']->get_id(), 1, 0, array(), array( 'cls_switch' => $id ) );
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/* ---------- The credit in the cart ---------- */

	/** The license a cart changes, with its plan: [ license, plan slug ] or null. */
	private static function in_cart( $cart ) {
		foreach ( $cart->get_cart() as $item ) {
			$found = ! empty( $item['cls_switch'] ) ? cls_plan_for_woo_product( $item['product_id'] ) : null;
			if ( $found && 'cielo_license' === get_post_type( $item['cls_switch'] ) ) {
				$license = cls_license( $item['cls_switch'] );
				if ( $license['plugin'] === $found[0] && cls_user_owns( wp_get_current_user(), $license ) ) {
					return array( $license, $found[1] );
				}
			}
		}
		return null;
	}

	/** Credit for a cart: [ unused time of the license being changed, account credit, what its licenses cost at most ]. */
	private static function cart_credit( $cart ) {
		$switch = self::in_cart( $cart );
		$cost   = 0;
		foreach ( $cart->get_cart() as $item ) {
			if ( cls_plan_for_woo_product( $item['product_id'] ) ) {
				$cost += (float) $item['data']->get_price() * (int) $item['quantity'];
			}
		}
		return array( $switch && $switch[0]['plan'] !== $switch[1] ? self::unused( $switch[0] )['amount'] : 0, self::available( get_current_user_id(), $switch ? $switch[0]['id'] : 0 ), $cost );
	}

	/** The credit coupon is in the cart exactly when there is credit for something in it. */
	public static function keep_coupon( $cart ) {
		if ( ! get_current_user_id() ) {
			return;
		}
		list( $unused, $balance, $cost ) = self::cart_credit( $cart );
		$codes = array_values( array_diff( $cart->get_applied_coupons(), array( self::COUPON ) ) );
		if ( min( $unused + $balance, $cost ) > 0 ) {
			$codes[] = self::COUPON;
		}
		$cart->set_applied_coupons( $codes );
	}

	/** @var float|null Credit for an order being given its coupon outside the cart. */
	private static $for_order = null;

	/** The coupon itself, worth what this customer has. For anyone else it is worth nothing. */
	public static function coupon( $data, $code ) {
		if ( self::COUPON !== $code ) {
			return $data;
		}
		$amount = 0;
		if ( null !== self::$for_order ) {
			$amount = self::$for_order;
		} elseif ( function_exists( 'WC' ) && WC()->cart && get_current_user_id() ) {
			list( $unused, $balance, $cost ) = self::cart_credit( WC()->cart );
			$amount = min( $unused + $balance, $cost );
		}
		return array(
			'discount_type' => 'fixed_cart',
			'amount'        => round( $amount, 2 ),
		);
	}

	public static function coupon_label( $label, $coupon ) {
		return self::COUPON === $coupon->get_code() ? __( 'License credit', 'cielo-license-server' ) : $label;
	}

	/* ---------- Orders ---------- */

	public static function order_item( $item, $key, $values ) {
		if ( ! empty( $values['cls_switch'] ) && 'cielo_license' === get_post_type( $values['cls_switch'] ) && cls_user_owns( wp_get_current_user(), cls_license( $values['cls_switch'] ) ) ) {
			$item->add_meta_data( '_cls_switch', (int) $values['cls_switch'], true );
		}
	}

	/** The license an order's item changes or renews, or 0. */
	public static function item_license( $item, $slug ) {
		$id = (int) $item->get_meta( '_cls_switch' );
		return $id && 'cielo_license' === get_post_type( $id ) && cls_license( $id )['plugin'] === $slug && 'revoked' !== cls_license( $id )['status'] ? $id : 0;
	}

	/** What an order took off with the credit coupon. */
	private static function used( $order ) {
		$used = 0;
		foreach ( $order->get_items( 'coupon' ) as $coupon ) {
			if ( self::COUPON === $coupon->get_code() ) {
				$used += (float) $coupon->get_discount() + ( function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax() ? (float) $coupon->get_discount_tax() : 0 );
			}
		}
		return round( $used, 2 );
	}

	/**
	 * A checkout made (or picked up again) an order: the account credit it uses is
	 * set aside now, so it can't be used twice. The customer's earlier checkout that
	 * was not paid is cancelled first: this one counted the same credit.
	 */
	public static function order_made( $order ) {
		if ( ! $order ) {
			return;
		}
		self::release( $order );
		$credit = self::order_credit( $order );
		if ( ! $credit ) {
			$order->delete_meta_data( '_cls_credit' );
			$order->save();
			return;
		}
		foreach ( self::replaced( $credit['user'], $credit['license'] ) as $id => $old ) {
			if ( $id !== $order->get_id() ) {
				$old->update_status( 'cancelled', __( 'Replaced by a newer order that uses the same credit.', 'cielo-license-server' ) );
			}
		}
		if ( $credit['license'] ) {
			update_post_meta( $credit['license'], '_cls_switch_order', $order->get_id() );
		}
		if ( $credit['user'] ) {
			update_user_meta( $credit['user'], 'cls_credit_order', $order->get_id() );
		}
		self::hold( $order, $credit );
	}

	/** An order's credit: { user, license, unused, used, held }, or null when it uses none and changes no license. */
	private static function order_credit( $order ) {
		$license = 0;
		$unused  = 0;
		foreach ( $order->get_items() as $item ) {
			$found = cls_plan_for_woo_product( $item->get_product_id() );
			$id    = $found ? self::item_license( $item, $found[0] ) : 0;
			if ( $id ) {
				$license = $id;
				$unused  = cls_license( $id )['plan'] !== $found[1] ? self::unused( cls_license( $id ) )['amount'] : 0;
			}
		}
		$used = self::used( $order );
		return $license || $used > 0 ? array(
			'user'    => (int) $order->get_customer_id(),
			'license' => $license,
			'unused'  => $unused,
			'used'    => $used,
			'held'    => true,
		) : null;
	}

	/** Notes an order's credit on it and takes it off the account. */
	private static function hold( $order, array $credit ) {
		$order->update_meta_data( '_cls_credit', $credit );
		$order->save();
		self::add_credit( $credit['user'], -max( 0, $credit['used'] - $credit['unused'] ), 'order #' . $order->get_order_number() );
	}

	/** Puts the account credit an unpaid order set aside back on the account. */
	private static function release( $order ) {
		$credit = $order->get_meta( '_cls_credit' );
		if ( ! is_array( $credit ) || ! $credit['held'] || $order->get_meta( '_cielo_license_generated' ) ) {
			return;
		}
		$credit['held'] = false;
		$order->update_meta_data( '_cls_credit', $credit );
		$order->save();
		self::add_credit( $credit['user'], max( 0, $credit['used'] - $credit['unused'] ), 'order #' . $order->get_order_number() . ' not paid' );
	}

	/** An unpaid order was cancelled: the account credit set aside comes back. */
	public static function order_dropped( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			self::release( $order );
		}
	}

	/** An order was paid: unused time it did not need goes to the account. */
	public static function order_paid( $order ) {
		$credit = $order->get_meta( '_cls_credit' );
		if ( ! is_array( $credit ) ) {
			return;
		}
		if ( ! $credit['held'] ) { // It had been cancelled first; the credit was given back then.
			self::add_credit( $credit['user'], -max( 0, $credit['used'] - $credit['unused'] ), 'order #' . $order->get_order_number() );
			$credit['held'] = true;
			$order->update_meta_data( '_cls_credit', $credit );
			$order->save();
		}
		self::add_credit( $credit['user'], max( 0, $credit['unused'] - $credit['used'] ), 'order #' . $order->get_order_number() );
	}

	/** A paid order was refunded in full or cancelled: its credit goes back to how it was. */
	public static function order_reversed( $order ) {
		$credit = $order->get_meta( '_cls_credit' );
		if ( is_array( $credit ) && empty( $credit['returned'] ) ) {
			$credit['returned'] = true;
			$order->update_meta_data( '_cls_credit', $credit );
			$order->save();
			self::add_credit( $credit['user'], $credit['used'] - $credit['unused'], 'order #' . $order->get_order_number() . ' refunded' );
		}
	}

	/** WooCommerce Subscriptions made a renewal order: account credit pays first. */
	public static function subscription_renewal( $order ) {
		return is_object( $order ) ? self::credit_order( $order ) : $order;
	}

	/** Takes account credit off an unpaid order for licenses. */
	public static function credit_order( $order ) {
		$cost = 0;
		foreach ( $order->get_items() as $item ) {
			if ( cls_plan_for_woo_product( $item->get_product_id() ) ) {
				$cost += (float) $item->get_total();
			}
		}
		self::$for_order = min( $cost, self::balance( (int) $order->get_customer_id() ) );
		if ( self::$for_order > 0 && ! $order->get_meta( '_cls_credit' ) ) {
			$order->apply_coupon( self::COUPON );
			$credit = self::order_credit( $order );
			if ( $credit ) {
				self::hold( $order, $credit );
			}
		}
		self::$for_order = null;
		return $order;
	}

	/** After a plan change: the old plan's subscription (WooCommerce Subscriptions) must not renew any more. */
	public static function stop_subscription( array $order_ids, $new_order ) {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}
		$new = array_keys( (array) wcs_get_subscriptions_for_order( $new_order, array( 'order_type' => 'any' ) ) );
		foreach ( array_unique( array_filter( $order_ids ) ) as $order_id ) {
			foreach ( (array) wcs_get_subscriptions_for_order( $order_id, array( 'order_type' => 'any' ) ) as $id => $subscription ) {
				if ( ! in_array( $id, $new, true ) && $subscription->can_be_updated_to( 'cancelled' ) ) {
					$subscription->update_status( 'cancelled', __( 'The customer changed to another plan.', 'cielo-license-server' ) );
				}
			}
		}
	}

	/* ---------- Refunds ---------- */

	/**
	 * Until when a license's refund can be asked for (Unix time), or 0. The days
	 * run from the customer's first purchase of the product on any license.
	 */
	public static function refund_until( array $license, $user_id ) {
		if ( 'revoked' === $license['status'] || ! self::terms( $license['id'] ) ) {
			return 0;
		}
		$first = self::bought( $license['id'] );
		$user  = $user_id ? get_userdata( $user_id ) : null;
		foreach ( $user ? cls_user_licenses( $user ) : array() as $other ) {
			if ( $other['plugin'] === $license['plugin'] && 'paid' === $other['kind'] ) {
				$first = min( $first, self::bought( $other['id'] ) );
			}
		}
		return $first + self::REFUND_DAYS * DAY_IN_SECONDS;
	}

	/** Tells the store. Paying back stays with the store: a full refund in WooCommerce turns the license off. */
	public static function post_refund() {
		$id = isset( $_POST['license'] ) ? absint( $_POST['license'] ) : 0;
		check_admin_referer( 'cls_refund_' . $id, 'cls_nonce' );
		$user    = wp_get_current_user();
		$license = 'cielo_license' === get_post_type( $id ) ? cls_license( $id ) : null;
		$back    = wp_get_referer() ? wp_get_referer() : cls_account_url();
		if ( ! $license || ! cls_user_owns( $user, $license ) ) {
			wp_die( esc_html__( 'This is not your license.', 'cielo-license-server' ), 403 );
		}
		if ( self::refund_until( $license, $user->ID ) <= time() || get_post_meta( $id, '_cls_refund_asked', true ) ) {
			wp_safe_redirect( add_query_arg( 'cls_account', 'no_refund', $back ) );
			exit;
		}
		update_post_meta( $id, '_cls_refund_asked', time() );
		cls_log( $id, 'refund_asked' );
		$links = array();
		foreach ( array_unique( wp_list_pluck( self::terms( $id ), 'order' ) ) as $order_id ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
			if ( $order ) {
				$order->add_order_note( __( 'The customer asked for a refund of this license, within 30 days of first buying the product. A full refund here turns the license off.', 'cielo-license-server' ) );
				$links[] = '#' . $order->get_order_number() . ': ' . $order->get_edit_order_url();
			}
		}
		$product = cls_product( $license['plugin'] );
		CLS_Emails::send(
			'refund',
			(string) get_option( 'admin_email' ),
			/* translators: %s: product name */
			sprintf( __( 'Refund asked for: %s', 'cielo-license-server' ), $product ? $product['name'] : $license['plugin'] ),
			implode(
				"\n",
				array_merge(
					array(
						/* translators: %s: email address */
						sprintf( __( '%s asked for a refund, within 30 days of first buying the product.', 'cielo-license-server' ), $license['email'] ),
						__( 'To pay it back, refund these orders in full in WooCommerce, the newest first. That turns the license off.', 'cielo-license-server' ),
						'',
					),
					$links
				)
			),
			array(
				'product' => $product ? $product['name'] : $license['plugin'],
				'email'   => $license['email'],
				'orders'  => implode( "\n", $links ),
			)
		);
		wp_safe_redirect( add_query_arg( 'cls_account', 'refund', $back ) );
		exit;
	}

	/* ---------- The account's credit, for the store ---------- */

	public static function profile( $user ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$log = get_user_meta( $user->ID, 'cls_credit_log', true );
		?>
		<h2><?php esc_html_e( 'License credit', 'cielo-license-server' ); ?></h2>
		<table class="form-table" role="presentation"><tr>
			<th><label for="cls-credit"><?php esc_html_e( 'Credit', 'cielo-license-server' ); ?></label></th>
			<td>
				<input type="text" inputmode="decimal" id="cls-credit" name="cls_credit" class="small-text" value="<?php echo esc_attr( number_format( self::balance( $user->ID ), 2, '.', '' ) ); ?>"> <?php echo esc_html( CLS_Prices::currency() ); ?>
				<p class="description"><?php esc_html_e( 'Unused time from plan changes. It comes off the next license this customer buys or renews, and is not paid out.', 'cielo-license-server' ); ?></p>
				<?php foreach ( array_slice( array_reverse( is_array( $log ) ? $log : array() ), 0, 10 ) as $entry ) : ?>
					<div><?php echo esc_html( gmdate( 'Y-m-d', $entry['at'] ) . ' · ' . number_format_i18n( $entry['amount'], 2 ) . ' · ' . $entry['why'] ); ?></div>
				<?php endforeach; ?>
			</td>
		</tr></table>
		<?php
	}

	public static function save_profile( $user_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WordPress checks the profile form's nonce before this hook.
		$new = isset( $_POST['cls_credit'] ) ? cls_clean_price( sanitize_text_field( wp_unslash( $_POST['cls_credit'] ) ) ) : null;
		// phpcs:enable
		if ( current_user_can( 'manage_options' ) && null !== $new && '' !== $new ) {
			self::add_credit( $user_id, (float) $new - self::balance( $user_id ), 'set by ' . wp_get_current_user()->user_login );
		}
	}
}
