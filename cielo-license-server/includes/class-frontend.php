<?php
/**
 * Pages on the store's site:
 *   [cielo_license_signup product="slug"]  free license by email (creates a subscriber account)
 *   [cielo_my_licenses]                    the signed-in subscriber's licenses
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
	}

	private static function back( $args ) {
		$referer = wp_get_referer();
		wp_safe_redirect( add_query_arg( $args, $referer ? $referer : home_url( '/' ) ) );
		exit;
	}

	/* ---------- Free license sign-up ---------- */

	public static function signup_shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'product' => '' ), $atts, 'cielo_license_signup' );
		$slug    = sanitize_key( $atts['product'] );
		$product = cls_product( $slug );
		if ( ! $product ) {
			return current_user_can( 'manage_options' ) ? '<p>' . esc_html__( 'Cielo License Server: set product="…" to a product slug from Licenses > Settings.', 'cielo-license-server' ) . '</p>' : '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which message to show after a redirect.
		$done = isset( $_GET['cls_signup'] ) ? sanitize_key( wp_unslash( $_GET['cls_signup'] ) ) : '';
		ob_start();
		echo '<div class="cls-signup">';
		if ( 'sent' === $done ) {
			echo '<p class="cls-notice"><strong>' . esc_html__( 'Check your email.', 'cielo-license-server' ) . '</strong> ' . esc_html__( 'Your license key is on its way. If you are new here, the email also has a link to choose a password for your account.', 'cielo-license-server' ) . '</p>';
		} elseif ( 'slow' === $done ) {
			echo '<p class="cls-notice">' . esc_html__( 'Too many sign-ups from here just now. Please try again in an hour.', 'cielo-license-server' ) . '</p>';
		} elseif ( 'email' === $done ) {
			echo '<p class="cls-notice">' . esc_html__( 'Please enter a valid email address.', 'cielo-license-server' ) . '</p>';
		}
		if ( ! cls_free_window_open( $product ) ) {
			if ( '' !== $product['free_from'] && gmdate( 'Y-m-d' ) < $product['free_from'] ) {
				/* translators: 1: product name, 2: date */
				echo '<p>' . esc_html( sprintf( __( 'Free %1$s licenses open on %2$s.', 'cielo-license-server' ), $product['name'], date_i18n( get_option( 'date_format' ), strtotime( $product['free_from'] . ' 12:00:00 UTC' ) ) ) ) . '</p>';
			} else {
				/* translators: %s: product name */
				echo '<p>' . esc_html( sprintf( __( 'Free %s licenses are no longer offered.', 'cielo-license-server' ), $product['name'] ) );
				if ( '' !== $product['buy_url'] ) {
					/* translators: %s: product name */
					echo ' <a href="' . esc_url( $product['buy_url'] ) . '">' . esc_html( sprintf( __( 'Buy a %s license', 'cielo-license-server' ), $product['name'] ) ) . '</a>';
				}
				echo '</p>';
			}
			echo '</div>';
			return ob_get_clean();
		}
		$user  = wp_get_current_user();
		$email = $user->ID ? $user->user_email : '';
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cls_signup">
			<input type="hidden" name="product" value="<?php echo esc_attr( $slug ); ?>">
			<?php wp_nonce_field( 'cls_signup', 'cls_nonce' ); ?>
			<p><label for="cls-email"><?php esc_html_e( 'Email', 'cielo-license-server' ); ?></label><br>
				<input type="email" id="cls-email" name="email" required value="<?php echo esc_attr( $email ); ?>" autocomplete="email"></p>
			<p><label for="cls-name"><?php esc_html_e( 'Name (optional)', 'cielo-license-server' ); ?></label><br>
				<input type="text" id="cls-name" name="name" maxlength="80" autocomplete="name"></p>
			<p style="position:absolute;left:-9999px" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>
			<p><label><input type="checkbox" name="news" value="1"> <?php echo esc_html( self::news_text() ); ?></label></p>
			<p><button type="submit"><?php echo esc_html( sprintf( /* translators: %s: product name */ __( 'Email me a free %s license', 'cielo-license-server' ), $product['name'] ) ); ?></button></p>
			<p class="cls-small"><?php echo esc_html( sprintf( /* translators: 1: store name, 2: when updates end */ __( 'You get a %1$s account to manage your licenses. %2$s.', 'cielo-license-server' ), cls_store_name(), cls_expiry_text( cls_expiry_from_rule( cls_plan( $slug, 'free' )['term'] ) ) ) ); ?></p>
			<p class="cls-small cls-terms"><?php echo esc_html( cls_terms_text() ); ?></p>
		</form>
		<?php
		echo '</div>';
		return ob_get_clean();
	}

	private static function news_text() {
		$text = (string) get_option( 'cls_news_text', '' );
		/* translators: %s: store name */
		return $text ? $text : sprintf( __( 'Send me news and offers from %s by email. You can stop them at any time.', 'cielo-license-server' ), cls_store_name() );
	}

	public static function handle_signup() {
		check_admin_referer( 'cls_signup', 'cls_nonce' );
		$slug    = isset( $_POST['product'] ) ? sanitize_key( wp_unslash( $_POST['product'] ) ) : '';
		$product = cls_product( $slug );
		if ( ! $product || ! cls_free_window_open( $product ) ) {
			self::back( array( 'cls_signup' => 'closed' ) );
		}
		if ( ! empty( $_POST['website'] ) ) { // Honeypot: answer as if it worked.
			self::back( array( 'cls_signup' => 'sent' ) );
		}
		$email = isset( $_POST['email'] ) ? strtolower( sanitize_email( wp_unslash( $_POST['email'] ) ) ) : '';
		if ( ! is_email( $email ) ) {
			self::back( array( 'cls_signup' => 'email' ) );
		}
		if ( ! cls_rate_limit( 'signup-' . cls_client_ip(), 5, HOUR_IN_SECONDS ) || ! cls_rate_limit( 'signup-' . $email, 3, DAY_IN_SECONDS ) ) {
			self::back( array( 'cls_signup' => 'slow' ) );
		}
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$news = ! empty( $_POST['news'] );

		$user = cls_get_or_create_customer( $email, $name );
		if ( ! $user ) {
			self::back( array( 'cls_signup' => 'email' ) );
		}
		if ( $news ) {
			update_user_meta(
				$user->ID,
				'cls_news_consent',
				array(
					'granted' => true,
					'at'      => gmdate( 'c' ),
					'text'    => self::news_text(),
					'source'  => $slug,
				)
			);
		}

		// One free license per person and product: signing up again resends it.
		$existing = 0;
		foreach ( cls_user_licenses( $user ) as $license ) {
			if ( $license['plugin'] === $slug && 'free' === $license['kind'] ) {
				$existing = $license['id'];
				break;
			}
		}
		$free_plan = cls_plan( $slug, 'free' );
		$id = $existing ? $existing : cls_create_license(
			array(
				'plugin'      => $slug,
				'email'       => $email,
				'kind'        => 'free',
				'plan'        => 'free',
				'expires'     => cls_expiry_from_rule( $free_plan['term'] ),
				'max_domains' => (int) $free_plan['max_domains'],
				'owner'       => $user->ID,
				/* translators: 1: email, 2: product name */
				'title'       => sprintf( __( '%1$s (free %2$s)', 'cielo-license-server' ), $email, $product['name'] ),
			)
		);
		if ( $id ) {
			cls_send_license_email( $id );
		}
		self::back( array( 'cls_signup' => 'sent' ) );
	}

	/* ---------- My licenses ---------- */

	public static function account_shortcode() {
		if ( ! is_user_logged_in() ) {
			ob_start();
			echo '<p>' . esc_html__( 'Sign in to see your licenses.', 'cielo-license-server' ) . '</p>';
			wp_login_form( array( 'redirect' => get_permalink() ) );
			echo '<p><a href="' . esc_url( wp_lostpassword_url( get_permalink() ) ) . '">' . esc_html__( 'Forgot or never chose a password?', 'cielo-license-server' ) . '</a></p>';
			return ob_get_clean();
		}
		$user     = wp_get_current_user();
		$licenses = cls_user_licenses( $user );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which message to show after a redirect.
		$done = isset( $_GET['cls_account'] ) ? sanitize_key( wp_unslash( $_GET['cls_account'] ) ) : '';
		ob_start();
		echo '<div class="cls-account">';
		if ( 'freed' === $done ) {
			echo '<p class="cls-notice">' . esc_html__( 'Site freed. You can now activate this license on another site.', 'cielo-license-server' ) . '</p>';
		} elseif ( 'sent' === $done ) {
			echo '<p class="cls-notice">' . esc_html__( 'License email sent.', 'cielo-license-server' ) . '</p>';
		}
		if ( ! $licenses ) {
			echo '<p>' . esc_html__( 'You have no licenses yet.', 'cielo-license-server' ) . '</p></div>';
			return ob_get_clean();
		}
		echo '<table class="cls-licenses"><thead><tr><th>' . esc_html__( 'Plugin', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'License key', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Updates', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Active on', 'cielo-license-server' ) . '</th></tr></thead><tbody>';
		foreach ( $licenses as $license ) {
			$product = cls_product( $license['plugin'] );
			$name    = 'all-access' === $license['plugin'] ? __( 'All plugins', 'cielo-license-server' ) : ( $product ? $product['name'] : $license['plugin'] );
			if ( 'revoked' === $license['status'] ) {
				$updates = __( 'Turned off', 'cielo-license-server' );
			} elseif ( cls_is_past( $license['expires'] ) ) {
				$updates = __( 'Ended', 'cielo-license-server' );
			} else {
				$updates = cls_expiry_text( $license['expires'] );
			}
			$plan     = cls_plan( $license['plugin'], $license['plan'] );
			$types    = cls_include_types();
			$includes = array_map(
				function ( $type ) use ( $types ) {
					return isset( $types[ $type ] ) ? $types[ $type ] : $type;
				},
				cls_license_includes( $license )
			);
			echo '<tr><td>' . esc_html( $name ) . ' <small>(' . esc_html( $plan ? $plan['name'] : $license['plan'] ) . ')</small>';
			echo '<br><small class="cls-includes">' . esc_html( implode( ', ', $includes ) ) . '</small></td>';
			echo '<td><code>' . esc_html( $license['key'] ) . '</code><br>';
			self::account_button( $license['id'], 'resend', '', __( 'Email it to me', 'cielo-license-server' ) );
			$end = cls_updates_end_text( $product );
			echo '</td><td>' . esc_html( $updates ) . ( $end ? '<br><strong>' . esc_html( $end ) . '</strong>' : '' ) . '</td><td>';
			if ( ! $license['domains'] ) {
				esc_html_e( 'Not active on any site', 'cielo-license-server' );
			}
			foreach ( $license['domains'] as $domain ) {
				echo '<div>' . esc_html( $domain ) . ' ';
				self::account_button( $license['id'], 'free', $domain, __( 'Free this site', 'cielo-license-server' ) );
				echo '</div>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="cls-small">' . esc_html__( 'Moving a site? Deactivate the license in the plugin\'s settings, or free the old site here, then activate it on the new site.', 'cielo-license-server' ) . '</p>';
		echo '<p class="cls-small cls-terms">' . esc_html( cls_terms_text() ) . '</p></div>';
		return ob_get_clean();
	}

	private static function account_button( $license_id, $do, $domain, $label ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
			<input type="hidden" name="action" value="cls_account">
			<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
			<input type="hidden" name="license" value="<?php echo esc_attr( $license_id ); ?>">
			<input type="hidden" name="domain" value="<?php echo esc_attr( $domain ); ?>">
			<?php wp_nonce_field( 'cls_account_' . $license_id, 'cls_nonce' ); ?>
			<button type="submit" class="cls-link"><?php echo esc_html( $label ); ?></button>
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
