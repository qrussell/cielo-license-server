<?php
/**
 * Plan prices: set on Licenses > Settings, kept in step on WooCommerce.
 *
 * A plan (or a product's built-in paid plan) with a price is the one place that
 * price is set. Saving the settings puts it on the plan's WooCommerce product:
 * the regular price, and for a WooCommerce Subscriptions product also the
 * subscription price and billing period from the plan's term (+1 month bills
 * monthly, +1 year yearly). A plan with a price and no WooCommerce product gets
 * a new one, saved as a draft so nothing goes on sale until it is published in
 * WooCommerce. Any later save of that product (the product screen, quick edit,
 * the REST API, an import) puts the plan's price back, and the product screen
 * says where the price is set. A plan whose price is empty leaves WooCommerce's
 * price alone, as before.
 *
 * Sale prices, taxes, stock and everything else stay WooCommerce's.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Prices {

	public static function init() {
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'keep_price' ) );
		add_action( 'woocommerce_product_options_pricing', array( __CLASS__, 'product_screen_note' ) );
	}

	/** Whether WooCommerce is running. */
	public static function woo() {
		return function_exists( 'wc_get_product' ) && class_exists( 'WC_Product_Simple' );
	}

	/** A price for people to read, in the store's currency when WooCommerce runs. */
	public static function display( $price ) {
		if ( '' === (string) $price ) {
			return '';
		}
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( $price ) ), ENT_QUOTES, 'UTF-8' );
		}
		return (string) $price;
	}

	/** The store's currency code (USD when WooCommerce isn't running). */
	public static function currency() {
		return function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
	}

	/**
	 * The plan whose price this server sets for a WooCommerce product, or null.
	 *
	 * @return array|null [ product slug, plan slug, plan ]
	 */
	public static function plan_for( $woo_product_id ) {
		$found = cls_plan_for_woo_product( $woo_product_id );
		if ( ! $found ) {
			return null;
		}
		$plan = cls_plan( $found[0], $found[1] );
		if ( ! $plan || '' === $plan['price'] || 'free' === $found[1] ) {
			return null;
		}
		return array( $found[0], $found[1], $plan );
	}

	/**
	 * The plans a customer can buy now, cheapest first: linked to a WooCommerce
	 * product that is published and can be bought (a draft is not on sale).
	 *
	 * @return array[] plan slug => { product (WC_Product), plan }
	 */
	public static function on_sale( $slug ) {
		if ( ! self::woo() || ! function_exists( 'wc_get_checkout_url' ) ) {
			return array();
		}
		$out = array();
		foreach ( cls_plans( $slug ) as $plan_slug => $plan ) {
			$product = 'free' !== $plan_slug && (int) $plan['woo_product_id'] > 0 ? wc_get_product( (int) $plan['woo_product_id'] ) : null;
			if ( $product && 'publish' === $product->get_status() && $product->is_purchasable() && $product->is_in_stock() ) {
				$out[ $plan_slug ] = array(
					'product' => $product,
					'plan'    => $plan,
				);
			}
		}
		uasort(
			$out,
			function ( $a, $b ) {
				return (float) $a['product']->get_price() <=> (float) $b['product']->get_price();
			}
		);
		return $out;
	}

	/** What a plan costs in words, as the shop shows it: "$20.00 every year", "$20.00 for 1 year", "$99.00 once". */
	public static function price_text( $product, array $plan ) {
		$price   = self::display( function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product ) : $product->get_price() );
		// As written on the plan ("+18 months"), not capped the way a subscription's billing() is.
		$billing = preg_match( '/^\+(\d+) (day|week|month|year)s?$/', (string) $plan['term'], $m ) ? array( $m[2], max( 1, (int) $m[1] ) ) : null;
		if ( ! $billing ) {
			/* translators: %s: price */
			return '' === $plan['term'] ? sprintf( __( '%s once', 'cielo-license-server' ), $price ) : sprintf( /* translators: 1: price, 2: date */ __( '%1$s through %2$s', 'cielo-license-server' ), $price, cls_expiry_from_rule( $plan['term'] ) );
		}
		$units = array(
			/* translators: %d: days */
			'day'   => _n( '%d day', '%d days', $billing[1], 'cielo-license-server' ),
			/* translators: %d: weeks */
			'week'  => _n( '%d week', '%d weeks', $billing[1], 'cielo-license-server' ),
			/* translators: %d: months */
			'month' => _n( '%d month', '%d months', $billing[1], 'cielo-license-server' ),
			/* translators: %d: years */
			'year'  => _n( '%d year', '%d years', $billing[1], 'cielo-license-server' ),
		);
		$term = sprintf( $units[ $billing[0] ], $billing[1] );
		return self::is_subscription( $product )
			/* translators: 1: price, 2: such as "1 year" */
			? sprintf( __( '%1$s every %2$s', 'cielo-license-server' ), $price, $term )
			/* translators: 1: price, 2: such as "1 year" */
			: sprintf( __( '%1$s for %2$s', 'cielo-license-server' ), $price, $term );
	}

	/** The plans on sale for the signed terms (docs/API.md): [ { id, name, price, sites, includes } ], ten at most. */
	public static function signed( $slug ) {
		$out = CLS_Backup::copied( $slug, 'plans' );
		if ( null !== $out ) {
			return $out;
		}
		$out = array();
		foreach ( array_slice( self::on_sale( $slug ), 0, 10, true ) as $plan_slug => $sale ) {
			$out[] = array(
				'id'       => (string) $plan_slug,
				'name'     => (string) $sale['plan']['name'],
				'price'    => self::price_text( $sale['product'], $sale['plan'] ),
				'sites'    => (int) $sale['plan']['max_domains'],
				'includes' => array_values( (array) $sale['plan']['includes'] ),
			);
		}
		return $out;
	}

	/**
	 * Products sold as add-ons of this one (its "Add-on of"), for the signed terms:
	 * [ { id, name, price, url } ], twenty at most. The price is the lowest one on
	 * sale, or "" when there is none; only add-ons with a Buy page are listed.
	 */
	public static function addons( $slug ) {
		$out = CLS_Backup::copied( $slug, 'addons' );
		if ( null !== $out ) {
			return $out;
		}
		$out = array();
		foreach ( cls_products() as $id => $product ) {
			if ( $product['addon_of'] !== $slug || (string) $id === (string) $slug || CLS_Closing::closed( $id ) ) {
				continue;
			}
			$sale = current( self::on_sale( $id ) );
			$url  = '' !== $product['buy_url'] || ! $sale ? $product['buy_url'] : $sale['product']->get_permalink();
			if ( '' !== $url && count( $out ) < 20 ) {
				$out[] = array(
					'id'    => (string) $id,
					'name'  => (string) $product['name'],
					'price' => $sale ? self::price_text( $sale['product'], $sale['plan'] ) : '',
					'url'   => (string) $url,
				);
			}
		}
		return $out;
	}

	/**
	 * A subscription's billing period from a plan term: "+1 month" gives
	 * [ 'month', 1 ], "+2 weeks" [ 'week', 2 ]. Null for lifetime or a date.
	 */
	public static function billing( $term ) {
		if ( preg_match( '/^\+(\d+) (day|week|month|year)s?$/', (string) $term, $m ) ) {
			return array( $m[2], max( 1, min( 6, (int) $m[1] ) ) );
		}
		return null;
	}

	/** Whether a product is a WooCommerce Subscriptions simple subscription. */
	private static function is_subscription( $product ) {
		return $product->is_type( 'subscription' );
	}

	/**
	 * Puts a plan's price (and billing period, for a subscription) on a product
	 * object without saving it.
	 *
	 * @return bool Whether anything changed.
	 */
	public static function apply( $product, array $plan ) {
		$changed = false;
		if ( (string) $product->get_regular_price( 'edit' ) !== $plan['price'] ) {
			$product->set_regular_price( $plan['price'] );
			$changed = true;
		}
		if ( self::is_subscription( $product ) ) {
			if ( (string) $product->get_meta( '_subscription_price', true, 'edit' ) !== $plan['price'] ) {
				$product->update_meta_data( '_subscription_price', $plan['price'] );
				$changed = true;
			}
			$billing = self::billing( $plan['term'] );
			if ( $billing && ( (string) $product->get_meta( '_subscription_period', true, 'edit' ) !== $billing[0] || (int) $product->get_meta( '_subscription_period_interval', true, 'edit' ) !== $billing[1] ) ) {
				$product->update_meta_data( '_subscription_period', $billing[0] );
				$product->update_meta_data( '_subscription_period_interval', (string) $billing[1] );
				$changed = true;
			}
		}
		return $changed;
	}

	/** Before WooCommerce saves a product: a plan's price wins over the one typed there. */
	public static function keep_price( $product ) {
		if ( ! $product || ! $product->get_id() || $product->is_type( 'variation' ) || $product->is_type( 'variable' ) ) {
			return;
		}
		$found = self::plan_for( $product->get_id() );
		if ( $found ) {
			self::apply( $product, $found[2] );
		}
	}

	/** On the WooCommerce product screen: where this product's price is set. */
	public static function product_screen_note() {
		global $post;
		$found = $post ? self::plan_for( $post->ID ) : null;
		if ( ! $found ) {
			return;
		}
		list( $slug, $plan_slug, $plan ) = $found;
		$product = cls_product( $slug );
		$url     = admin_url( 'edit.php?post_type=cielo_license&page=cls-settings&tab=plans#cls-plans' );
		?>
		<p class="cls-price-note" style="background:#f0f6fc;border-left:4px solid #2271b1;padding:8px 12px;margin:8px 12px;">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: price, 2: product name, 3: plan name */
					__( 'The price, %1$s, is set on the license server for %2$s, plan %3$s. A price typed here is replaced with it when you save.', 'cielo-license-server' ),
					self::display( $plan['price'] ),
					$product ? $product['name'] : $slug,
					$plan['name']
				)
			);
			?>
			<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Change it in Licenses > Settings', 'cielo-license-server' ); ?></a>
		</p>
		<script>
			document.querySelectorAll( '#_regular_price, #_subscription_price' ).forEach( function ( input ) {
				input.readOnly = true;
				input.title = <?php echo wp_json_encode( __( 'Set on Licenses > Settings', 'cielo-license-server' ) ); ?>;
			} );
		</script>
		<?php
	}

	/**
	 * Puts every plan price on its WooCommerce product, making a draft product
	 * for a priced plan that has none. Run after the settings are saved.
	 *
	 * @return array[] Notes for the settings screen: [ type (success|warning|error), text ].
	 */
	public static function sync() {
		$notes  = array();
		$priced = array();
		foreach ( array_keys( cls_products() ) as $slug ) {
			foreach ( cls_plans( $slug ) as $plan_slug => $plan ) {
				if ( 'free' !== $plan_slug && '' !== $plan['price'] ) {
					$priced[] = array( $slug, $plan_slug, $plan );
				}
			}
		}
		if ( ! $priced ) {
			return $notes;
		}
		if ( ! self::woo() ) {
			$notes[] = array( 'warning', __( 'WooCommerce is not running, so the plan prices are kept here and put on WooCommerce products the next time you save these settings with WooCommerce on.', 'cielo-license-server' ) );
			return $notes;
		}
		$saved_plans = (array) get_option( 'cls_plans', array() );
		$products    = (array) get_option( 'cls_products', array() );
		$made        = false;
		foreach ( $priced as list( $slug, $plan_slug, $plan ) ) {
			$name     = isset( $products[ $slug ]['name'] ) ? $products[ $slug ]['name'] : $slug;
			$built_in = 'paid' === $plan_slug && empty( $saved_plans[ $slug ]['paid'] );
			$label    = $built_in ? $name : $name . ' – ' . $plan['name'];
			$id       = (int) $plan['woo_product_id'];
			if ( $id <= 0 ) {
				$product = new WC_Product_Simple();
				$product->set_name( $label );
				$product->set_status( 'draft' );
				$product->set_virtual( true );
				$product->set_regular_price( $plan['price'] );
				$id = $product->save();
				if ( ! $id ) {
					/* translators: %s: plan */
					$notes[] = array( 'error', sprintf( __( 'Could not make a WooCommerce product for %s.', 'cielo-license-server' ), $label ) );
					continue;
				}
				if ( $built_in ) {
					$products[ $slug ]['woo_product_id'] = $id;
				} else {
					$saved_plans[ $slug ][ $plan_slug ]['woo_product_id'] = $id;
				}
				$made    = true;
				$notes[] = array(
					'success',
					sprintf(
						/* translators: 1: plan, 2: product id, 3: price */
						__( 'Made WooCommerce product #%2$d for %1$s at %3$s, as a draft: publish it in WooCommerce when you want to sell it.', 'cielo-license-server' ),
						$label,
						$id,
						self::display( $plan['price'] )
					),
				);
				continue;
			}
			$product = wc_get_product( $id );
			if ( ! $product ) {
				/* translators: 1: plan, 2: product id */
				$notes[] = array( 'error', sprintf( __( '%1$s: WooCommerce product #%2$d was not found, so its price was not set. Fix the product id, or set it to 0 to have a new product made.', 'cielo-license-server' ), $label, $id ) );
				continue;
			}
			if ( $product->is_type( 'variable' ) || $product->is_type( 'variable-subscription' ) || $product->is_type( 'grouped' ) ) {
				/* translators: 1: plan, 2: product id */
				$notes[] = array( 'error', sprintf( __( '%1$s: WooCommerce product #%2$d has variations, which each have their own price. Link the plan to a simple product, or clear the plan\'s price and set it in WooCommerce.', 'cielo-license-server' ), $label, $id ) );
				continue;
			}
			// keep_price() applies the plan's price as the product saves.
			if ( self::apply( $product, $plan ) ) {
				$product->save();
				/* translators: 1: plan, 2: product id, 3: price */
				$notes[] = array( 'success', sprintf( __( '%1$s: WooCommerce product #%2$d now costs %3$s.', 'cielo-license-server' ), $label, $id, self::display( $plan['price'] ) ) );
			}
		}
		if ( $made ) {
			update_option( 'cls_products', $products );
			update_option( 'cls_plans', $saved_plans );
		}
		return $notes;
	}

	/** Keeps notes for the next settings screen this user sees. */
	public static function remember( array $notes ) {
		if ( $notes ) {
			set_transient( 'cls_price_notes_' . get_current_user_id(), $notes, 10 * MINUTE_IN_SECONDS );
		}
	}

	/** Shows and forgets the notes from the last save. */
	public static function show_notes() {
		$key   = 'cls_price_notes_' . get_current_user_id();
		$notes = get_transient( $key );
		if ( ! is_array( $notes ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( $notes as list( $type, $text ) ) {
			echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $text ) . '</p></div>';
		}
	}
}
