<?php
/**
 * Pages on the store's site:
 *   [cielo_license_signup product="slug"]  free license by email (no account needed)
 *   [cielo_license_signup]                 one shared sign-up page: the product comes from the
 *                                          address (/sign-up/acme-widgets/ or ?cls_product=acme-widgets)
 *   [cielo_my_licenses]                    the signed-in subscriber's licenses
 * A product's own page, [cielo_product_page], is in class-product-page.php.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Frontend {

	public static function init() {
		add_shortcode( 'cielo_license_signup', array( __CLASS__, 'signup_shortcode' ) );
		add_shortcode( 'cielo_my_licenses', array( __CLASS__, 'account_shortcode' ) );
		add_action( 'admin_post_nopriv_cls_signup', array( __CLASS__, 'handle_signup' ) );
		add_action( 'admin_post_cls_signup', array( __CLASS__, 'handle_signup' ) );
		add_action( 'admin_post_cls_account', array( __CLASS__, 'handle_account' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'init', array( __CLASS__, 'add_rewrite' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
	}

	/**
	 * The shared sign-up page (Settings > Store > Sign-up page) also answers at
	 * <page address>/<product id>/, such as /sign-up/acme-widgets/.
	 */
	public static function add_rewrite() {
		$page = (int) get_option( 'cls_signup_page', 0 );
		$uri  = $page ? get_page_uri( $page ) : '';
		if ( $uri ) {
			add_rewrite_rule( '^' . preg_quote( $uri, '#' ) . '/([a-z0-9_-]+)/?$', 'index.php?page_id=' . $page . '&cls_product=$matches[1]', 'top' );
		}
	}

	public static function query_vars( $vars ) {
		$vars[] = 'cls_product';
		return $vars;
	}

	/**
	 * The product a shared sign-up page was opened for: from /sign-up/<id>/ or, with plain
	 * permalinks, ?cls_product=<id> (not ?product=, which WooCommerce takes for its own products).
	 */
	private static function product_from_address() {
		return sanitize_key( (string) get_query_var( 'cls_product' ) );
	}

	/** The shared sign-up page with no product in its address: every product that gives free licenses now. */
	private static function signup_list( $unknown ) {
		$open = array_filter( cls_products(), 'cls_free_window_open' );
		ob_start();
		echo '<div class="cls-ui cls-signup"><div class="cls-panel-card">';
		echo self::hero( __( 'Get a free license', 'cielo-license-server' ), __( 'Pick a plugin. One email, one key.', 'cielo-license-server' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in hero().
		echo '<div class="cls-panel-body">';
		if ( $unknown ) {
			echo '<p class="cls-notice cls-notice-warn"><span>' . esc_html__( 'We could not find that plugin.', 'cielo-license-server' ) . '</span></p>';
		}
		if ( ! $open ) {
			echo '<p>' . esc_html__( 'No free licenses are offered just now.', 'cielo-license-server' ) . '</p>';
		} else {
			echo '<ul class="cls-product-list">';
			foreach ( $open as $slug => $product ) {
				echo '<li><a class="cls-btn" href="' . esc_url( cls_signup_url( $slug ) ) . '">' . esc_html( sprintf( /* translators: %s: product name */ __( 'Free %s license', 'cielo-license-server' ), $product['name'] ) ) . '</a></li>';
			}
			echo '</ul>';
		}
		echo '</div></div></div>';
		return ob_get_clean();
	}

	/**
	 * Registers the customer pages' stylesheet and script, and loads them in the
	 * head when the page being shown holds one of the shortcodes. The shortcodes
	 * also ask for them, for pages a builder puts together some other way.
	 */
	public static function register_assets() {
		wp_register_style( 'cls-frontend', plugins_url( 'assets/frontend.css', CLS_FILE ), array(), CLS_VERSION );
		wp_register_script( 'cls-frontend', plugins_url( 'assets/frontend.js', CLS_FILE ), array(), CLS_VERSION, true );
		wp_add_inline_style( 'cls-frontend', '.cls-ui{' . CLS_Theme::css_vars() . '}' );
		$post = get_post();
		if ( is_singular() && $post && ( has_shortcode( $post->post_content, 'cielo_license_signup' ) || has_shortcode( $post->post_content, 'cielo_my_licenses' ) || has_shortcode( $post->post_content, 'cielo_product_page' ) ) ) {
			wp_enqueue_style( 'cls-frontend' );
		}
	}

	public static function assets() {
		if ( ! wp_style_is( 'cls-frontend', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'cls-frontend' );
		wp_enqueue_script( 'cls-frontend' );
	}

	/** The colorful banner at the top of each customer page. */
	private static function hero( $title, $lead, $extra = '' ) {
		return '<header class="cls-hero"><div><p class="cls-eyebrow">' . esc_html( cls_store_name() ) . '</p><h2>' . esc_html( $title ) . '</h2>'
			. ( '' !== $lead ? '<p class="cls-lead">' . esc_html( $lead ) . '</p>' : '' ) . '</div>' . $extra . '</header>';
	}

	/** Back to the page the form was on, at the element with this id if given. */
	private static function back( $args, $id = '' ) {
		$referer = wp_get_referer();
		wp_safe_redirect( add_query_arg( $args, $referer ? $referer : home_url( '/' ) ) . ( '' !== $id ? '#' . $id : '' ) );
		exit;
	}

	/* ---------- Free license sign-up ---------- */

	public static function signup_shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'product' => '' ), $atts, 'cielo_license_signup' );
		$slug    = sanitize_key( $atts['product'] );
		$shared  = '' === $slug;
		if ( $shared ) {
			// One page for every product: the product comes from the address.
			$slug = self::product_from_address();
		}
		$product = '' !== $slug ? cls_product( $slug ) : null;
		if ( ! $product ) {
			if ( ! $shared ) {
				return current_user_can( 'manage_options' ) ? '<p>' . esc_html( sprintf( /* translators: %s: product id */ __( 'Cielo License Server: no product has the ID "%s". Use a Product ID from Licenses > Settings > Products, such as [cielo_license_signup product="acme-widgets"], or leave product out to make this the shared sign-up page.', 'cielo-license-server' ), $slug ) ) . '</p>' : '';
			}
			self::assets();
			return self::signup_list( '' !== $slug );
		}
		self::assets();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which message to show after a redirect.
		$done = isset( $_GET['cls_signup'] ) ? sanitize_key( wp_unslash( $_GET['cls_signup'] ) ) : '';
		ob_start();
		echo '<div class="cls-ui cls-signup" id="cls-signup-' . esc_attr( $slug ) . '"><div class="cls-panel-card">';
		/* translators: %s: product name */
		echo self::hero( sprintf( __( 'Get your free %s license', 'cielo-license-server' ), $product['name'] ), __( 'One email, one key. Updates start right away.', 'cielo-license-server' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in hero().
		echo '<div class="cls-panel-body">';
		if ( 'sent' === $done ) {
			echo '<p class="cls-notice"><span><strong>' . esc_html__( 'Check your email.', 'cielo-license-server' ) . '</strong> ' . esc_html__( 'Your license key is on its way.', 'cielo-license-server' ) . '</span></p>';
		} elseif ( 'slow' === $done ) {
			echo '<p class="cls-notice cls-notice-warn"><span>' . esc_html__( 'Too many sign-ups from here just now. Please try again in an hour.', 'cielo-license-server' ) . '</span></p>';
		} elseif ( 'email' === $done ) {
			echo '<p class="cls-notice cls-notice-warn"><span>' . esc_html__( 'Please enter a valid email address.', 'cielo-license-server' ) . '</span></p>';
		}
		if ( ! cls_free_window_open( $product ) ) {
			if ( '' !== $product['free_from'] && gmdate( 'Y-m-d' ) < $product['free_from'] ) {
				/* translators: 1: product name, 2: date */
				echo '<p>' . esc_html( sprintf( __( 'Free %1$s licenses open on %2$s.', 'cielo-license-server' ), $product['name'], date_i18n( get_option( 'date_format' ), strtotime( $product['free_from'] . ' 12:00:00 UTC' ) ) ) ) . '</p>';
			} else {
				/* translators: %s: product name */
				echo '<p>' . esc_html( sprintf( __( 'Free %s licenses are no longer offered.', 'cielo-license-server' ), $product['name'] ) ) . '</p>';
				if ( '' !== $product['buy_url'] ) {
					/* translators: %s: product name */
					echo '<p><a class="cls-btn cls-btn-brass" href="' . esc_url( $product['buy_url'] ) . '">' . esc_html( sprintf( __( 'Buy a %s license', 'cielo-license-server' ), $product['name'] ) ) . '</a></p>';
				}
			}
			echo '</div></div></div>';
			return ob_get_clean();
		}
		$user  = wp_get_current_user();
		$email = $user->ID ? $user->user_email : '';
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cls_signup">
			<input type="hidden" name="product" value="<?php echo esc_attr( $slug ); ?>">
			<?php wp_nonce_field( 'cls_signup', 'cls_nonce' ); ?>
			<p><label for="cls-email"><?php esc_html_e( 'Email', 'cielo-license-server' ); ?></label>
				<input type="email" id="cls-email" name="email" required value="<?php echo esc_attr( $email ); ?>" autocomplete="email" placeholder="you@example.com"></p>
			<p style="position:absolute;left:-9999px" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>
			<p><label class="cls-check"><input type="checkbox" name="news" value="1"> <?php echo esc_html( self::news_text() ); ?></label></p>
			<p><button type="submit"><?php echo esc_html( sprintf( /* translators: %s: product name */ __( 'Email me a free %s license', 'cielo-license-server' ), $product['name'] ) ); ?></button></p>
			<p class="cls-small"><?php echo esc_html( sprintf( /* translators: %s: when updates end */ __( 'No account needed: the key comes by email. %s.', 'cielo-license-server' ), cls_expiry_text( cls_expiry_from_rule( cls_plan( $slug, 'free' )['term'] ) ) ) ); ?></p>
			<p class="cls-small cls-terms"><?php echo esc_html( cls_terms_text() ); ?></p>
		</form>
		<?php
		echo '</div></div></div>';
		return ob_get_clean();
	}

	public static function news_text() {
		$text = (string) get_option( 'cls_news_text', '' );
		/* translators: %s: store name */
		return $text ? $text : sprintf( __( 'Send me news and offers from %s by email. You can stop them at any time.', 'cielo-license-server' ), cls_store_name() );
	}

	public static function handle_signup() {
		check_admin_referer( 'cls_signup', 'cls_nonce' );
		$slug    = isset( $_POST['product'] ) ? sanitize_key( wp_unslash( $_POST['product'] ) ) : '';
		$product = cls_product( $slug );
		if ( ! $product || ! cls_free_window_open( $product ) ) {
			self::back( array( 'cls_signup' => 'closed' ), 'cls-signup-' . $slug );
		}
		if ( ! empty( $_POST['website'] ) ) { // Honeypot: answer as if it worked.
			self::back( array( 'cls_signup' => 'sent' ), 'cls-signup-' . $slug );
		}
		$email = isset( $_POST['email'] ) ? strtolower( sanitize_email( wp_unslash( $_POST['email'] ) ) ) : '';
		if ( ! is_email( $email ) ) {
			self::back( array( 'cls_signup' => 'email' ), 'cls-signup-' . $slug );
		}
		if ( ! cls_rate_limit( 'signup-' . cls_client_ip(), 5, HOUR_IN_SECONDS ) || ! cls_rate_limit( 'signup-' . $email, 3, DAY_IN_SECONDS ) ) {
			self::back( array( 'cls_signup' => 'slow' ), 'cls-signup-' . $slug );
		}
		$news = ! empty( $_POST['news'] );

		$id = cls_free_license_for( $slug, $email );
		if ( $id ) {
			if ( $news ) {
				cls_save_news_consent( $id, $slug );
			}
			cls_send_license_email( $id );
		}
		self::back( array( 'cls_signup' => 'sent' ), 'cls-signup-' . $slug );
	}

	/* ---------- My licenses ---------- */

	public static function account_shortcode() {
		self::assets();
		if ( ! is_user_logged_in() ) {
			ob_start();
			echo '<div class="cls-ui cls-account"><div class="cls-panel-card">';
			echo self::hero( __( 'Your licenses', 'cielo-license-server' ), __( 'Sign in to see your licenses.', 'cielo-license-server' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in hero().
			echo '<div class="cls-panel-body">';
			echo CLS_Signin::forms( (string) get_permalink() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in forms().
			echo '</div></div></div>';
			return ob_get_clean();
		}
		$user     = wp_get_current_user();
		$licenses = cls_user_licenses( $user );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which message to show after a redirect.
		$done = isset( $_GET['cls_account'] ) ? sanitize_key( wp_unslash( $_GET['cls_account'] ) ) : '';

		$rows  = array();
		$sites = 0;
		$live  = 0;
		foreach ( $licenses as $license ) {
			$state = self::license_state( $license );
			$rows[] = array( $license, $state );
			$sites += count( $license['domains'] );
			$live  += in_array( $state[0], array( 'ok', 'soon' ), true ) ? 1 : 0;
		}

		ob_start();
		echo '<div class="cls-ui cls-account">';
		$name  = '' !== $user->first_name ? $user->first_name : $user->display_name;
		$stats = $licenses ? '<div class="cls-stats">'
			. self::stat( count( $licenses ), _n( 'License', 'Licenses', count( $licenses ), 'cielo-license-server' ), '' )
			. self::stat( $live, __( 'Getting updates', 'cielo-license-server' ), 'cls-stat-ok' )
			. self::stat( $sites, _n( 'Site in use', 'Sites in use', $sites, 'cielo-license-server' ), 'cls-stat-gold' )
			. '</div>' : '';
		/* translators: %s: the customer's first or display name */
		echo self::hero( __( 'Your licenses', 'cielo-license-server' ), sprintf( __( 'Hi %s. Your keys, updates and the sites that use them, all in one place.', 'cielo-license-server' ), $name ), $stats ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in hero() and stat().
		if ( 'freed' === $done ) {
			echo '<p class="cls-notice"><span>' . esc_html__( 'Site freed. You can now activate this license on another site.', 'cielo-license-server' ) . '</span></p>';
		} elseif ( 'sent' === $done ) {
			echo '<p class="cls-notice"><span>' . esc_html__( 'License email sent.', 'cielo-license-server' ) . '</span></p>';
		} elseif ( 'password' === $done ) {
			echo '<p class="cls-notice"><span>' . esc_html__( 'Check your email for a link to choose your password. The sign-in link by email keeps working too.', 'cielo-license-server' ) . '</span></p>';
		}
		if ( 'refund' === $done ) {
			echo '<p class="cls-notice"><span>' . esc_html__( 'The store has your refund request and answers by email.', 'cielo-license-server' ) . '</span></p>';
		} elseif ( 'no_refund' === $done ) {
			echo '<p class="cls-notice"><span>' . esc_html__( 'A refund can no longer be asked for here, or was asked for already.', 'cielo-license-server' ) . '</span></p>';
		}
		$credit = CLS_Switch::balance( $user->ID );
		if ( $credit > 0 ) {
			/* translators: %s: amount */
			echo '<p class="cls-notice"><span>' . esc_html( sprintf( __( 'Your account has %s in credit. It comes off the next license you buy or renew here.', 'cielo-license-server' ), CLS_Prices::display( $credit ) ) ) . '</span></p>';
		}
		if ( ! $licenses ) {
			echo '<div class="cls-blank"><p>' . esc_html__( 'You have no licenses yet.', 'cielo-license-server' ) . '</p></div>' . CLS_Signin::password_form() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in password_form().
			return ob_get_clean();
		}
		$types = cls_include_types();
		echo '<div class="cls-cards cls-licenses">';
		foreach ( $rows as $row ) {
			list( $license, $state ) = $row;
			$product  = cls_product( $license['plugin'] );
			$name     = 'all-access' === $license['plugin'] ? __( 'All plugins', 'cielo-license-server' ) : ( $product ? $product['name'] : $license['plugin'] );
			$plan     = cls_plan( $license['plugin'], $license['plan'] );
			$includes = cls_license_includes( $license );
			$colors   = CLS_Theme::product_colors( $license['plugin'] );
			$end      = cls_updates_end_text( $product );
			$used     = count( $license['domains'] );
			$max      = (int) $license['max_domains'];

			echo '<article class="cls-card" style="--cls-accent:' . esc_attr( $colors[0] ) . ';--cls-accent-2:' . esc_attr( $colors[1] ) . '">';
			echo '<div class="cls-card-head"><span class="cls-avatar" aria-hidden="true">' . esc_html( function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) : strtoupper( substr( $name, 0, 1 ) ) ) . '</span>';
			echo '<div class="cls-card-title"><h3>' . esc_html( $name ) . '</h3><span class="cls-plan">' . esc_html( sprintf( /* translators: %s: plan name */ __( '%s plan', 'cielo-license-server' ), $plan ? $plan['name'] : $license['plan'] ) ) . '</span></div>';
			echo '<span class="cls-pill cls-pill-' . esc_attr( $state[0] ) . '">' . esc_html( $state[1] ) . '</span></div>';

			if ( $includes ) {
				echo '<div class="cls-includes" aria-label="' . esc_attr__( 'Includes', 'cielo-license-server' ) . '">';
				foreach ( $includes as $type ) {
					echo '<span class="cls-tag">' . esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type ) . '</span>';
				}
				echo '</div>';
			}

			echo '<div class="cls-grid">';
			echo '<div class="cls-panel"><span class="cls-label">' . esc_html__( 'License key', 'cielo-license-server' ) . '</span>';
			echo '<div class="cls-keybox"><code>' . esc_html( $license['key'] ) . '</code>';
			echo '<button type="button" class="cls-chip-btn cls-chip-teal cls-copy" hidden data-copy="' . esc_attr( $license['key'] ) . '" data-done="' . esc_attr__( 'Copied', 'cielo-license-server' ) . '">' . esc_html__( 'Copy', 'cielo-license-server' ) . '</button></div>';
			echo '<div class="cls-actions">';
			self::account_button( $license['id'], 'resend', '', __( 'Email it to me', 'cielo-license-server' ), 'cls-chip-brass' );
			echo '</div></div>';

			echo '<div class="cls-panel"><span class="cls-label">' . esc_html__( 'Updates', 'cielo-license-server' ) . '</span>';
			echo '<p class="cls-updates">' . esc_html( $state[2] ) . '</p>';
			if ( $end ) {
				echo '<p class="cls-end"><strong>' . esc_html( $end ) . '</strong></p>';
			}
			echo '</div>';

			echo '<div class="cls-panel cls-panel-wide"><span class="cls-label">';
			if ( $max ) {
				/* translators: 1: sites in use, 2: sites allowed */
				echo esc_html( sprintf( __( 'Active on %1$d of %2$d sites', 'cielo-license-server' ), $used, $max ) ) . '</span>';
				echo '<div class="cls-meter" role="presentation"><span style="width:' . esc_attr( min( 100, round( 100 * $used / $max ) ) ) . '%"></span></div>';
			} else {
				echo esc_html__( 'Active on', 'cielo-license-server' ) . '</span>';
			}
			if ( ! $license['domains'] ) {
				echo '<p class="cls-empty">' . esc_html__( 'Not active on any site', 'cielo-license-server' ) . '</p>';
			} else {
				echo '<ul class="cls-sites">';
				foreach ( $license['domains'] as $domain ) {
					echo '<li class="cls-site"><span class="cls-site-name">' . esc_html( $domain ) . '</span>';
					self::account_button( $license['id'], 'free', $domain, __( 'Free this site', 'cielo-license-server' ), 'cls-chip-coral' );
					echo '</li>';
				}
				echo '</ul>';
			}
			$panel = CLS_Switch::panel( $license, $user->ID );
			if ( '' !== $panel ) {
				echo '</div><div class="cls-panel cls-panel-wide"><span class="cls-label">' . esc_html__( 'Plan', 'cielo-license-server' ) . '</span>' . $panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in panel().
			}
			echo '</div></div></article>';
		}
		echo '</div>';
		echo '<div class="cls-foot"><p class="cls-small">' . esc_html__( 'Moving a site? Deactivate the license in the plugin\'s settings, or free the old site here, then activate it on the new site.', 'cielo-license-server' ) . '</p>';
		echo '<p class="cls-small cls-terms">' . esc_html( cls_terms_text() ) . '</p>' . CLS_Signin::password_form() . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in password_form().
		return ob_get_clean();
	}

	/**
	 * A license's state for My licenses: pill class, pill label, updates line.
	 *
	 * @return string[]
	 */
	private static function license_state( $license ) {
		if ( 'revoked' === $license['status'] ) {
			return array( 'off', __( 'Turned off', 'cielo-license-server' ), __( 'Turned off', 'cielo-license-server' ) );
		}
		if ( cls_is_past( $license['expires'] ) ) {
			return array( 'ended', __( 'Ended', 'cielo-license-server' ), __( 'Ended', 'cielo-license-server' ) );
		}
		$text = cls_expiry_text( $license['expires'] );
		$ends = '' === (string) $license['expires'] || 'lifetime' === $license['expires'] ? false : strtotime( $license['expires'] . ' 23:59:59 UTC' );
		if ( $ends && $ends - time() < 30 * DAY_IN_SECONDS ) {
			return array( 'soon', __( 'Ends soon', 'cielo-license-server' ), $text );
		}
		return array( 'ok', __( 'Active', 'cielo-license-server' ), $text );
	}

	private static function stat( $number, $label, $class ) {
		return '<div class="cls-stat ' . esc_attr( $class ) . '"><strong>' . esc_html( number_format_i18n( $number ) ) . '</strong><span>' . esc_html( $label ) . '</span></div>';
	}

	private static function account_button( $license_id, $do, $domain, $label, $color ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cls_account">
			<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
			<input type="hidden" name="license" value="<?php echo esc_attr( $license_id ); ?>">
			<input type="hidden" name="domain" value="<?php echo esc_attr( $domain ); ?>">
			<?php wp_nonce_field( 'cls_account_' . $license_id, 'cls_nonce' ); ?>
			<button type="submit" class="cls-chip-btn <?php echo esc_attr( $color ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	public static function handle_account() {
		$id = isset( $_POST['license'] ) ? absint( $_POST['license'] ) : 0;
		check_admin_referer( 'cls_account_' . $id, 'cls_nonce' );
		$user = wp_get_current_user();
		if ( 'cielo_license' !== get_post_type( $id ) || ! cls_user_owns( $user, cls_license( $id ) ) ) {
			wp_die( esc_html__( 'This is not your license.', 'cielo-license-server' ), 403 );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'free' === $do ) {
			$domain = isset( $_POST['domain'] ) ? cls_normalize_domain( sanitize_text_field( wp_unslash( $_POST['domain'] ) ) ) : '';
			cls_remove_domain( $id, $domain, 'freed_account' );
			self::back( array( 'cls_account' => 'freed' ) );
		}
		if ( 'resend' === $do && cls_rate_limit( 'resend-' . $id, 5, HOUR_IN_SECONDS ) ) {
			cls_send_license_email( $id );
		}
		self::back( array( 'cls_account' => 'sent' ) );
	}
}
