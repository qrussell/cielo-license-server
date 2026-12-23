<?php
/**
 * Signing in to My licenses with a link sent by email, next to the password
 * form. Both always work: the link needs no password, and a customer can choose
 * a password at any time.
 *
 * The link works once, for 15 minutes, and opens a page with a button, so mail
 * scanners that open links don't use it up. Accounts that can edit the site
 * (authors, shop managers, administrators) get no link: they sign in with their
 * password, and whatever else the site asks of them.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Signin {

	const TTL = 15 * MINUTE_IN_SECONDS;

	public static function init() {
		add_action( 'admin_post_nopriv_cls_signin_send', array( __CLASS__, 'post_send' ) );
		add_action( 'admin_post_cls_signin_send', array( __CLASS__, 'post_send' ) );
		add_action( 'admin_post_nopriv_cls_signin', array( __CLASS__, 'open' ) );
		add_action( 'admin_post_cls_signin', array( __CLASS__, 'open' ) );
		add_action( 'admin_post_cls_password', array( __CLASS__, 'post_password' ) );
	}

	private static function key( $token ) {
		return 'cls_signin_' . hash( 'sha256', (string) $token );
	}

	/** The sign-in forms, for the signed-out My licenses page (HTML). */
	public static function forms( $back ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which message to show after a redirect.
		$done = isset( $_GET['cls_signin'] ) ? sanitize_key( wp_unslash( $_GET['cls_signin'] ) ) : '';
		ob_start();
		if ( 'sent' === $done ) {
			echo '<p class="cls-notice"><span><strong>' . esc_html__( 'Check your email.', 'cielo-license-server' ) . '</strong> ' . esc_html__( 'If that address has a license here, a sign-in link is on its way. It works once, for 15 minutes.', 'cielo-license-server' ) . '</span></p>';
		} elseif ( 'slow' === $done ) {
			echo '<p class="cls-notice cls-notice-warn"><span>' . esc_html__( 'Too many tries just now. Please try again in an hour, or use your password.', 'cielo-license-server' ) . '</span></p>';
		} elseif ( 'email' === $done ) {
			echo '<p class="cls-notice cls-notice-warn"><span>' . esc_html__( 'Please enter a valid email address.', 'cielo-license-server' ) . '</span></p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cls-signin">
			<input type="hidden" name="action" value="cls_signin_send">
			<input type="hidden" name="back" value="<?php echo esc_url( $back ); ?>">
			<?php wp_nonce_field( 'cls_signin_send', 'cls_nonce' ); ?>
			<p><label for="cls-signin-email"><?php esc_html_e( 'License email', 'cielo-license-server' ); ?></label>
				<input type="email" id="cls-signin-email" name="email" required autocomplete="email" placeholder="you@example.com"></p>
			<p><button type="submit"><?php esc_html_e( 'Email me a sign-in link', 'cielo-license-server' ); ?></button></p>
			<p class="cls-small"><?php esc_html_e( 'No password needed. Use the email your license key was sent to.', 'cielo-license-server' ); ?></p>
		</form>
		<details class="cls-password"><summary><?php esc_html_e( 'Sign in with a password', 'cielo-license-server' ); ?></summary>
		<?php
		wp_login_form( array( 'redirect' => $back ) );
		echo '<p class="cls-small"><a href="' . esc_url( wp_lostpassword_url( $back ) ) . '">' . esc_html__( 'Forgot or never chose a password?', 'cielo-license-server' ) . '</a></p></details>';
		return ob_get_clean();
	}

	/** Under My licenses, signed in: choose a password (HTML). */
	public static function password_form() {
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cls-password">
			<input type="hidden" name="action" value="cls_password">
			<?php wp_nonce_field( 'cls_password', 'cls_nonce' ); ?>
			<button type="submit" class="cls-chip-btn"><?php esc_html_e( 'Choose or change my password', 'cielo-license-server' ); ?></button>
			<a class="cls-small" href="<?php echo esc_url( wp_logout_url( (string) get_permalink() ) ); ?>"><?php esc_html_e( 'Sign out', 'cielo-license-server' ); ?></a>
		</form>
		<?php
		return ob_get_clean();
	}

	private static function back( $url, $result ) {
		wp_safe_redirect( add_query_arg( 'cls_signin', $result, $url ) );
		exit;
	}

	public static function post_send() {
		check_admin_referer( 'cls_signin_send', 'cls_nonce' );
		$back  = isset( $_POST['back'] ) ? esc_url_raw( wp_unslash( $_POST['back'] ) ) : '';
		$back  = wp_validate_redirect( $back, cls_account_url() );
		$email = isset( $_POST['email'] ) ? strtolower( sanitize_email( wp_unslash( $_POST['email'] ) ) ) : '';
		if ( ! is_email( $email ) ) {
			self::back( $back, 'email' );
		}
		if ( ! cls_rate_limit( 'signin-' . cls_client_ip(), 10, HOUR_IN_SECONDS ) || ! cls_rate_limit( 'signin-' . $email, 3, HOUR_IN_SECONDS ) ) {
			self::back( $back, 'slow' );
		}
		$user = self::customer( $email );
		if ( $user ) {
			self::send( $user, $back );
		}
		self::back( $back, 'sent' ); // The same answer either way: it says nothing about who is a customer.
	}

	/** The account to sign in to for an email, made now for a license holder without one, or null. */
	private static function customer( $email ) {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			$found = get_posts(
				array(
					'post_type'      => 'cielo_license',
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_key'       => '_license_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Rate limited.
					'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Rate limited.
				)
			);
			$user  = $found ? cls_get_or_create_customer( $email, '', false ) : null;
		}
		return $user && self::may_use_link( $user ) ? $user : null;
	}

	/** Whether an account may sign in with a link: customers only, never someone who can edit the site. */
	public static function may_use_link( $user ) {
		$may = ! user_can( $user, 'edit_posts' ) && ! user_can( $user, 'manage_options' ) && ! user_can( $user, 'manage_woocommerce' );
		/**
		 * Filters whether an account may sign in to My licenses with an emailed link.
		 *
		 * @param bool    $may  True for customers, false for anyone who can edit the site.
		 * @param WP_User $user The account.
		 */
		return (bool) apply_filters( 'cls_signin_link_allowed', $may, $user );
	}

	private static function send( $user, $back ) {
		$token = wp_generate_password( 43, false );
		set_transient(
			self::key( $token ),
			array(
				'user' => (int) $user->ID,
				'back' => $back,
			),
			self::TTL
		);
		$link  = add_query_arg(
			array(
				'action' => 'cls_signin',
				't'      => $token,
			),
			admin_url( 'admin-post.php' )
		);
		$store = cls_store_name();
		CLS_Emails::send(
			'signin',
			$user->user_email,
			/* translators: %s: store name */
			sprintf( __( 'Sign in to your licenses at %s', 'cielo-license-server' ), $store ),
			implode(
				"\n",
				array(
					__( 'Open this link and click Sign in to see your licenses:', 'cielo-license-server' ),
					$link,
					'',
					__( 'The link works once, for 15 minutes.', 'cielo-license-server' ),
					__( 'If you did not ask for this, ignore this email: nobody can sign in without the link.', 'cielo-license-server' ),
				)
			),
			array(
				'store' => $store,
				'link'  => $link,
			)
		);
	}

	/** The link: a page with a button (GET), then signs in (POST). */
	public static function open() {
		// phpcs:disable WordPress.Security.NonceVerification -- The token from the email is the proof.
		$token = isset( $_REQUEST['t'] ) && is_string( $_REQUEST['t'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_REQUEST['t'] ) ) ) : '';
		// phpcs:enable
		$saved = '' !== $token ? get_transient( self::key( $token ) ) : false;
		$user  = is_array( $saved ) ? get_userdata( $saved['user'] ) : false;
		if ( ! $user || ! self::may_use_link( $user ) ) {
			CLS_Claims::page( __( 'This link has run out', 'cielo-license-server' ), '<p>' . esc_html__( 'Sign-in links work once, for 15 minutes. Ask for a new one on the My licenses page.', 'cielo-license-server' ) . '</p><p><a class="btn" href="' . esc_url( cls_account_url() ) . '">' . esc_html__( 'My licenses', 'cielo-license-server' ) . '</a></p>' );
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			CLS_Claims::page(
				__( 'Sign in', 'cielo-license-server' ),
				/* translators: %s: email address */
				'<p>' . sprintf( esc_html__( 'Sign in as %s to see your licenses.', 'cielo-license-server' ), '<strong>' . esc_html( $user->user_email ) . '</strong>' ) . '</p>'
				. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cls_signin"><input type="hidden" name="t" value="' . esc_attr( $token ) . '">'
				. '<p><button type="submit">' . esc_html__( 'Sign in', 'cielo-license-server' ) . '</button></p></form>'
			);
		}
		delete_transient( self::key( $token ) ); // Works once.
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, false );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, for its login logs and checks.
		wp_safe_redirect( $saved['back'] );
		exit;
	}

	/** Emails a signed-in customer WordPress's link to choose a password. */
	public static function post_password() {
		check_admin_referer( 'cls_password', 'cls_nonce' );
		$user = wp_get_current_user();
		$back = wp_get_referer() ? wp_get_referer() : cls_account_url();
		if ( $user->ID && cls_rate_limit( 'password-' . $user->ID, 3, HOUR_IN_SECONDS ) ) {
			retrieve_password( $user->user_login );
		}
		wp_safe_redirect( add_query_arg( 'cls_account', 'password', $back ) );
		exit;
	}
}
