<?php
/**
 * Get license: a client plugin's one-click button.
 *
 *   POST claim         { email, domain, plugin, version, plan, return_url }
 *                      plan "free" (default): emails a verify link, answers
 *                      pending + claim + token. Any plan sold in WooCommerce:
 *                      answers checkout + claim + token + checkout_url.
 *   POST claim/status  { claim, token }: pending | ready (+ license_key, email) | expired
 *   GET  claim/verify  ?c=&t= : the link in the email; a page with a Confirm button
 *   POST claim/verify  the Confirm button: makes (or finds) the free license
 *
 * The client then activates the key it was given with the usual activate call,
 * so the signed answer, site limit and everything else stay as they are.
 * Claims are kept for a day. One free license per site: a site that already
 * holds another address's free license for the product is refused (local and
 * test sites excepted).
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Claims {

	/** How long a claim and its verify link last. */
	const TTL = DAY_IN_SECONDS;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'cls_order_licenses', array( __CLASS__, 'order_licenses' ), 10, 3 );
		add_action( 'wp_loaded', array( __CLASS__, 'remember_checkout_claim' ), 30 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'order_claim' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'order_claim' ) );
		add_filter( 'woocommerce_checkout_get_value', array( __CLASS__, 'checkout_email' ), 10, 2 );
	}

	public static function routes() {
		$routes = array(
			'/claim'        => array( 'POST', 'start' ),
			'/claim/status' => array( 'POST', 'status' ),
			'/claim/verify' => array( 'GET, POST', 'verify' ),
		);
		foreach ( $routes as $route => list( $methods, $callback ) ) {
			register_rest_route(
				CLS_API::NS,
				$route,
				array(
					'methods'             => $methods,
					'callback'            => array( __CLASS__, $callback ),
					'permission_callback' => '__return_true', // Public: the email link or the claim's token is the proof.
				)
			);
		}
	}

	/* ---------- Storage ---------- */

	/** A claim, or null once it has run out. */
	public static function get( $id ) {
		$id = preg_replace( '/[^A-Za-z0-9]/', '', (string) $id );
		if ( '' === $id ) {
			return null;
		}
		$claim = get_transient( 'cls_claim_' . $id );
		return is_array( $claim ) ? $claim : null;
	}

	private static function put( array $claim ) {
		set_transient( 'cls_claim_' . $claim['id'], $claim, max( 60, $claim['created'] + self::TTL - time() ) );
	}

	private static function hash( $token ) {
		return hash( 'sha256', (string) $token );
	}

	private static function answer( $data, $code = 200 ) {
		$response = new WP_REST_Response( $data, $code );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private static function slow() {
		return self::answer(
			array(
				'status' => 'rate_limited',
				'error'  => __( 'Too many requests. Try again later.', 'cielo-license-server' ),
			),
			429
		);
	}

	/* ---------- The free license rule ---------- */

	/**
	 * Whether a site already holds a free license for the product under another
	 * address (one free license per site). Local and test sites never do.
	 */
	public static function site_has_other_free( $slug, $domain, $email ) {
		if ( cls_is_dev_domain( $domain ) ) {
			return false;
		}
		if ( CLS_Store::live() ) {
			foreach ( CLS_Store::ids_on_site( $domain ) as $id ) {
				$license = cls_license( $id );
				if ( $slug === $license['plugin'] && 'free' === $license['kind'] && $license['email'] !== $email && 'publish' === get_post_status( $id ) ) {
					return true;
				}
			}
			return false;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'cielo_license',
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only on a Get license click.
					'relation' => 'AND',
					array(
						'key'   => '_license_plugin',
						'value' => $slug,
					),
					array(
						'key'   => '_license_kind',
						'value' => 'free',
					),
					array(
						'key'     => '_license_domains',
						'value'   => '"' . $domain . '"',
						'compare' => 'LIKE',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			$license = cls_license( $id );
			if ( in_array( $domain, $license['domains'], true ) && $license['email'] !== $email ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- POST claim ---------- */

	public static function start( WP_REST_Request $request ) {
		$p = $request->get_json_params();
		$p = is_array( $p ) ? $p : $request->get_body_params();
		if ( ! cls_rate_limit( 'api-' . cls_client_ip(), 120, 10 * MINUTE_IN_SECONDS ) ) {
			return self::slow();
		}
		$slug    = isset( $p['plugin'] ) ? sanitize_key( (string) $p['plugin'] ) : '';
		$email   = isset( $p['email'] ) ? strtolower( sanitize_email( (string) $p['email'] ) ) : '';
		$domain  = isset( $p['domain'] ) ? cls_normalize_domain( (string) $p['domain'] ) : '';
		$plan    = isset( $p['plan'] ) && '' !== $p['plan'] ? sanitize_key( (string) $p['plan'] ) : 'free';
		$return  = isset( $p['return_url'] ) ? esc_url_raw( (string) $p['return_url'], array( 'https', 'http' ) ) : '';
		$product = cls_product( $slug );
		if ( ! $product ) {
			return self::answer( array( 'status' => 'wrong_plugin', 'error' => __( 'This plugin is not sold here.', 'cielo-license-server' ) ) );
		}
		if ( '' === $domain ) {
			return self::answer( array( 'status' => 'invalid', 'error' => __( 'No domain given.', 'cielo-license-server' ) ) );
		}
		if ( CLS_Sites::blocked( $domain ) ) {
			return self::answer( array( 'status' => 'site_blocked', 'error' => __( 'This store does not serve this site. Please contact the store.', 'cielo-license-server' ) ) );
		}
		// The way back must be on the site asking, never somewhere else.
		if ( '' !== $return && cls_normalize_domain( $return ) !== $domain ) {
			$return = '';
		}
		if ( 'free' === $plan ) {
			return self::start_free( $product, $slug, $email, $domain, $return, $p );
		}
		return self::start_checkout( $product, $slug, $plan, $email, $domain, $return );
	}

	private static function new_claim( $fields ) {
		$token = wp_generate_password( 32, false );
		$claim = array_merge(
			array(
				'id'          => strtolower( wp_generate_password( 20, false ) ),
				'product'     => '',
				'plan'        => 'free',
				'email'       => '',
				'domain'      => '',
				'return'      => '',
				'token'       => self::hash( $token ),
				'verify'      => '',
				'license'     => 0,
				'created'     => time(),
				'name'        => '',
				'news'        => false,
			),
			$fields
		);
		return array( $claim, $token );
	}

	private static function start_free( $product, $slug, $email, $domain, $return, $p ) {
		if ( ! cls_free_window_open( $product ) ) {
			return self::answer(
				array(
					'status'  => 'free_closed',
					'buy_url' => (string) $product['buy_url'],
					'error'   => __( 'Free licenses are not offered for this plugin right now.', 'cielo-license-server' ),
				)
			);
		}
		if ( ! is_email( $email ) ) {
			return self::answer( array( 'status' => 'email', 'error' => __( 'Please enter a valid email address.', 'cielo-license-server' ) ) );
		}
		// The same limits as the sign-up form, plus one per site.
		if ( ! cls_rate_limit( 'signup-' . cls_client_ip(), 5, HOUR_IN_SECONDS ) || ! cls_rate_limit( 'signup-' . $email, 3, DAY_IN_SECONDS ) || ! cls_rate_limit( 'claim-' . $domain, 5, DAY_IN_SECONDS ) ) {
			return self::slow();
		}
		if ( self::site_has_other_free( $slug, $domain, $email ) ) {
			return self::answer( array( 'status' => 'site_has_license', 'error' => __( 'This site already has a free license for this plugin under another email address. Use that license, or free this site under My licenses first.', 'cielo-license-server' ) ) );
		}
		$verify = wp_generate_password( 32, false );
		list( $claim, $token ) = self::new_claim(
			array(
				'product' => $slug,
				'email'   => $email,
				'domain'  => $domain,
				'return'  => $return,
				'verify'  => self::hash( $verify ),
				'name'    => isset( $p['name'] ) ? substr( sanitize_text_field( (string) $p['name'] ), 0, 80 ) : '',
				'news'    => ! empty( $p['news'] ),
			)
		);
		self::put( $claim );
		self::send_verify_email( $claim, $verify, $product );
		return self::answer(
			array(
				'status'     => 'pending',
				'claim'      => $claim['id'],
				'token'      => $token,
				'email'      => $email,
				'poll_after' => 5,
			)
		);
	}

	private static function start_checkout( $product, $slug, $plan_slug, $email, $domain, $return ) {
		$plan = cls_plan( $slug, $plan_slug );
		if ( 'paid' === $plan_slug && ( ! $plan || (int) $plan['woo_product_id'] <= 0 ) ) {
			// "paid" means the product's first plan sold in WooCommerce.
			foreach ( cls_plans( $slug ) as $candidate_slug => $candidate ) {
				if ( (int) $candidate['woo_product_id'] > 0 ) {
					list( $plan_slug, $plan ) = array( $candidate_slug, $candidate );
					break;
				}
			}
		}
		if ( ! $plan || (int) $plan['woo_product_id'] <= 0 || ! function_exists( 'wc_get_checkout_url' ) ) {
			return self::answer(
				array(
					'status'  => 'no_checkout',
					'buy_url' => (string) $product['buy_url'],
					'error'   => __( 'This license cannot be bought from the plugin. Use the store\'s page instead.', 'cielo-license-server' ),
				)
			);
		}
		if ( ! cls_rate_limit( 'checkout-' . cls_client_ip(), 20, HOUR_IN_SECONDS ) ) {
			return self::slow();
		}
		list( $claim, $token ) = self::new_claim(
			array(
				'product' => $slug,
				'plan'    => $plan_slug,
				'email'   => is_email( $email ) ? $email : '',
				'domain'  => $domain,
				'return'  => $return,
			)
		);
		self::put( $claim );
		return self::answer(
			array(
				'status'       => 'checkout',
				'claim'        => $claim['id'],
				'token'        => $token,
				'checkout_url' => add_query_arg(
					array(
						'add-to-cart' => (int) $plan['woo_product_id'],
						'cls_claim'   => $claim['id'],
					),
					wc_get_checkout_url()
				),
				'poll_after'   => 10,
			)
		);
	}

	private static function send_verify_email( $claim, $verify, $product ) {
		$link  = add_query_arg(
			array(
				'c' => $claim['id'],
				't' => $verify,
			),
			cls_api_url() . 'claim/verify'
		);
		$store = cls_store_name();
		$lines = array(
			/* translators: 1: product name, 2: site address */
			sprintf( __( 'Someone asked for a free %1$s license for %2$s with this email address.', 'cielo-license-server' ), $product['name'], $claim['domain'] ),
			'',
			__( 'To confirm it is you, open this link and click Confirm:', 'cielo-license-server' ),
			$link,
			'',
			__( 'The license then turns on by itself in the plugin. The link works for 24 hours.', 'cielo-license-server' ),
			__( 'If you did not ask for this, ignore this email: nothing happens without the link.', 'cielo-license-server' ),
			'',
			cls_terms_text(),
		);
		return CLS_Emails::send(
			'verify',
			$claim['email'],
			/* translators: 1: product name, 2: store name */
			sprintf( __( 'Confirm your email for your %1$s license from %2$s', 'cielo-license-server' ), $product['name'], $store ),
			implode( "\n", $lines ),
			array(
				'product' => $product['name'],
				'store'   => $store,
				'site'    => $claim['domain'],
				'link'    => $link,
				'terms'   => cls_terms_text(),
			)
		);
	}

	/* ---------- POST claim/status ---------- */

	public static function status( WP_REST_Request $request ) {
		$p = $request->get_json_params();
		$p = is_array( $p ) ? $p : $request->get_body_params();
		if ( ! cls_rate_limit( 'api-' . cls_client_ip(), 120, 10 * MINUTE_IN_SECONDS ) ) {
			return self::slow();
		}
		$claim = self::get( isset( $p['claim'] ) ? $p['claim'] : '' );
		$token = isset( $p['token'] ) ? (string) $p['token'] : '';
		if ( ! $claim || '' === $token || ! hash_equals( $claim['token'], self::hash( $token ) ) ) {
			return self::answer( array( 'status' => 'expired', 'error' => __( 'This request has run out. Click Get license again.', 'cielo-license-server' ) ) );
		}
		if ( ! cls_rate_limit( 'poll-' . $claim['id'], 300, self::TTL ) ) {
			return self::slow();
		}
		if ( ! $claim['license'] ) {
			return self::answer( array( 'status' => 'pending' ) );
		}
		$license = cls_license( $claim['license'] );
		return self::answer(
			array(
				'status'      => 'ready',
				'license_key' => $license['key'],
				'email'       => $license['email'],
			)
		);
	}

	/* ---------- claim/verify (the email link) ---------- */

	public static function verify( WP_REST_Request $request ) {
		$id     = (string) $request->get_param( 'c' );
		$token  = (string) $request->get_param( 't' );
		$claim  = self::get( $id );
		$ok     = $claim && '' !== $claim['verify'] && '' !== $token && hash_equals( $claim['verify'], self::hash( $token ) );
		$product = $ok ? cls_product( $claim['product'] ) : null;
		if ( ! $ok || ! $product ) {
			self::page( __( 'This link has run out', 'cielo-license-server' ), '<p>' . esc_html__( 'Links last 24 hours. Click Get license in the plugin again to get a new one.', 'cielo-license-server' ) . '</p>' );
		}
		$name = esc_html( $product['name'] );
		$site = esc_html( $claim['domain'] );
		if ( 'POST' !== $request->get_method() && ! $claim['license'] ) {
			// A page with a button, not an action, so mail scanners that open links confirm nothing.
			$form = '<p>' . sprintf( /* translators: 1: product name, 2: site address, 3: email address */ esc_html__( 'Confirm your free %1$s license for %2$s, sent to %3$s.', 'cielo-license-server' ), '<strong>' . $name . '</strong>', '<strong>' . $site . '</strong>', '<strong>' . esc_html( $claim['email'] ) . '</strong>' ) . '</p>'
				. '<form method="post" action="' . esc_url( cls_api_url() . 'claim/verify' ) . '">'
				. '<input type="hidden" name="c" value="' . esc_attr( $claim['id'] ) . '"><input type="hidden" name="t" value="' . esc_attr( $token ) . '">'
				. '<p><button type="submit">' . esc_html__( 'Confirm', 'cielo-license-server' ) . '</button></p></form>'
				. '<p><small>' . esc_html( cls_terms_text() ) . '</small></p>';
			self::page( __( 'Confirm your email', 'cielo-license-server' ), $form );
		}
		if ( ! $claim['license'] ) {
			$refusal = self::issue_free( $claim );
			if ( $refusal ) {
				self::page( __( 'No license was made', 'cielo-license-server' ), '<p>' . esc_html( $refusal ) . '</p>' );
			}
			$claim = self::get( $claim['id'] );
		}
		$back = '' !== $claim['return'] ? '<p><a class="btn" href="' . esc_url( $claim['return'] ) . '">' . esc_html__( 'Back to your site', 'cielo-license-server' ) . '</a></p>' : '';
		self::page(
			__( 'Email confirmed', 'cielo-license-server' ),
			'<p>' . sprintf( /* translators: 1: product name, 2: site address */ esc_html__( 'Your free %1$s license turns on by itself on %2$s in a few seconds. Your key is also on its way by email.', 'cielo-license-server' ), $name, $site ) . '</p>' . $back
		);
	}

	/**
	 * Makes (or finds) the free license for a verified claim and marks it ready.
	 *
	 * @return string '' when done, else why not.
	 */
	private static function issue_free( array $claim ) {
		$product = cls_product( $claim['product'] );
		if ( ! cls_free_window_open( $product ) ) {
			return __( 'Free licenses are not offered for this plugin right now.', 'cielo-license-server' );
		}
		if ( self::site_has_other_free( $claim['product'], $claim['domain'], $claim['email'] ) ) {
			return __( 'This site already has a free license for this plugin under another email address.', 'cielo-license-server' );
		}
		$id = cls_free_license_for( $claim['product'], $claim['email'] );
		if ( ! $id ) {
			return __( 'Something went wrong. Please try again later.', 'cielo-license-server' );
		}
		if ( $claim['news'] ) {
			cls_save_news_consent( $id, $claim['product'] );
		}
		$claim['license'] = $id;
		$claim['verify']  = ''; // Single use.
		self::put( $claim );
		cls_log( $id, 'claimed', $claim['domain'] );
		cls_send_license_email( $id );
		return '';
	}

	/** Prints a small page on the store and stops. */
	private static function page( $title, $body ) {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'" );
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title>'
			. '<style>'
			. ':root{' . esc_html( CLS_Theme::css_vars() ) . '}'
			. 'body{font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;margin:0;padding:3rem 1rem;color:#15211f;background:radial-gradient(80% 60% at 100% 0%,color-mix(in srgb,var(--cls-brass) 22%,#fff) 0%,transparent 60%),radial-gradient(70% 60% at 0% 100%,color-mix(in srgb,var(--cls-brand) 16%,#fff) 0%,transparent 60%),#f4f7f6;min-height:100vh;box-sizing:border-box}'
			. '.card{max-width:34rem;margin:0 auto;background:#fff;border-radius:20px;overflow:hidden;box-shadow:0 1px 2px rgba(15,40,35,.06),0 18px 40px -20px rgba(15,40,35,.35)}'
			. '.top{padding:1.75rem 2rem;color:#fff;background:radial-gradient(120% 140% at 100% 0%,rgba(var(--cls-brass-rgb),.5) 0%,rgba(var(--cls-brass-rgb),0) 45%),radial-gradient(90% 120% at 0% 100%,rgba(var(--cls-brand-rgb),.7) 0%,rgba(var(--cls-brand-rgb),0) 55%),linear-gradient(135deg,var(--cls-brand-deep),var(--cls-brand-mid))}'
			. '.top small{display:block;font-size:.78rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--cls-eyebrow)}h1{margin:.35rem 0 0;font-size:1.8rem;line-height:1.2}'
			. '.body{padding:1.75rem 2rem 2rem}small{color:#5b6b67}a{color:var(--cls-brand);font-weight:600}'
			. 'button,.btn{display:block;box-sizing:border-box;text-align:center;text-decoration:none;font:inherit;font-weight:650;width:100%;padding:.9rem 1.5rem;border:0;border-radius:999px;color:var(--cls-brand-ink);background:linear-gradient(135deg,var(--cls-brand),var(--cls-brand-2));box-shadow:0 8px 20px -8px rgba(var(--cls-brand-rgb),.65),inset 0 1px 0 rgba(255,255,255,.25);cursor:pointer;transition:transform .15s,filter .15s}'
			. '.btn{color:var(--cls-brand-ink)}button:hover,.btn:hover{transform:translateY(-1px);filter:saturate(1.15) brightness(1.04)}button:focus-visible,a:focus-visible{outline:3px solid var(--cls-brass);outline-offset:2px}'
			. '</style></head><body><div class="card">'
			. '<div class="top"><small>' . esc_html( cls_store_name() ) . '</small><h1>' . esc_html( $title ) . '</h1></div><div class="body">' . $body // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
			. '</div></div></body></html>';
		exit;
	}

	/* ---------- Checkout (paid licenses) ---------- */

	/** The checkout link's claim, kept in the WooCommerce session until the order is made. */
	public static function remember_checkout_claim() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A claim id from the plugin's checkout link; checked against stored claims.
		if ( empty( $_GET['cls_claim'] ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
		$claim = self::get( sanitize_key( wp_unslash( $_GET['cls_claim'] ) ) );
		if ( $claim && 'free' !== $claim['plan'] ) {
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			WC()->session->set( 'cls_claim', $claim['id'] );
		}
	}

	/** Saves the session's claim on the new order. */
	public static function order_claim( $order ) {
		if ( function_exists( 'WC' ) && WC()->session && WC()->session->get( 'cls_claim' ) ) {
			$order->update_meta_data( '_cls_claim', (string) WC()->session->get( 'cls_claim' ) );
			WC()->session->set( 'cls_claim', null );
		}
	}

	/** Fills in the plugin's email on the checkout form. */
	public static function checkout_email( $value, $input ) {
		if ( 'billing_email' === $input && empty( $value ) && function_exists( 'WC' ) && WC()->session && WC()->session->get( 'cls_claim' ) ) {
			$claim = self::get( WC()->session->get( 'cls_claim' ) );
			return $claim && '' !== $claim['email'] ? $claim['email'] : $value;
		}
		return $value;
	}

	/**
	 * A paid order made its licenses: hands the first one for the claim's
	 * product to the plugin that sent the buyer to checkout.
	 *
	 * @param WC_Order $order    The order.
	 * @param string   $slug     Product slug.
	 * @param int[]    $ids      License ids made or renewed for it.
	 */
	public static function order_licenses( $order, $slug, $ids ) {
		$claim = self::get( (string) $order->get_meta( '_cls_claim' ) );
		if ( ! $claim || $claim['license'] || $claim['product'] !== $slug || ! $ids ) {
			return;
		}
		$claim['license'] = (int) $ids[0];
		self::put( $claim );
		cls_log( $claim['license'], 'claimed', $claim['domain'] );
	}
}
