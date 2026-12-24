<?php
/**
 * Tools > Site Health checks for the license server (the signing key check is
 * in CLS_Setup): scheduled tasks, GitHub, WooCommerce for priced plans, email,
 * and release signatures.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Health {

	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'tests' ) );
	}

	public static function tests( $tests ) {
		$checks = array(
			'cls_cron'    => __( 'License server scheduled tasks', 'cielo-license-server' ),
			'cls_github'  => __( 'License server can reach GitHub', 'cielo-license-server' ),
			'cls_woo'     => __( 'WooCommerce for priced plans', 'cielo-license-server' ),
			'cls_email'   => __( 'License server email', 'cielo-license-server' ),
			'cls_signing' => __( 'Release signatures', 'cielo-license-server' ),
		);
		foreach ( $checks as $id => $label ) {
			$tests['direct'][ $id ] = array(
				'label' => $label,
				'test'  => array( __CLASS__, substr( $id, 4 ) ),
			);
		}
		return $tests;
	}

	/** A Site Health result. */
	private static function result( $test, $status, $label, $text, $link = '' ) {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Licenses', 'cielo-license-server' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $text ) . '</p>',
			'actions'     => $link ? '<p><a href="' . esc_url( admin_url( $link ) ) . '">' . esc_html__( 'Open the license settings', 'cielo-license-server' ) . '</a></p>' : '',
			'test'        => $test,
		);
	}

	/** Daily tasks are scheduled and not more than a day late. */
	public static function cron() {
		$hooks = array( 'cls_audit_purge', 'cls_license_ends', 'cls_trends_snapshot' );
		if ( 'off' !== get_option( 'cls_reminders', 'paid' ) ) {
			$hooks[] = 'cls_renewal_reminders';
		}
		$late = array();
		foreach ( $hooks as $hook ) {
			$next = wp_next_scheduled( $hook );
			if ( ! $next || $next < time() - DAY_IN_SECONDS ) {
				$late[] = $hook;
			}
		}
		if ( ! $late ) {
			return self::result( 'cls_cron', 'good', __( 'The license server\'s daily tasks run', 'cielo-license-server' ), __( 'Renewal reminders and log clean-up are scheduled and on time.', 'cielo-license-server' ) );
		}
		$text = sprintf(
			/* translators: %s: task names */
			__( 'These daily tasks are missing or more than a day late: %s. Renewal reminders and log clean-up then do not happen. WordPress runs scheduled tasks when the site gets visits; on a quiet site, or with DISABLE_WP_CRON, add a server cron job that opens wp-cron.php every few minutes.', 'cielo-license-server' ),
			implode( ', ', $late )
		);
		return self::result( 'cls_cron', 'recommended', __( 'The license server\'s daily tasks do not run on time', 'cielo-license-server' ), $text );
	}

	/** GitHub answers, when a product gets its updates from GitHub. */
	public static function github() {
		$uses = false;
		foreach ( cls_products() as $product ) {
			if ( 'github' === $product['updates_from'] && '' !== $product['repo'] ) {
				$uses = true;
			}
		}
		if ( ! $uses ) {
			return self::result( 'cls_github', 'good', __( 'No product gets its updates from GitHub', 'cielo-license-server' ), __( 'Nothing to check.', 'cielo-license-server' ) );
		}
		$code = get_transient( 'cls_health_github' );
		if ( false === $code ) {
			$response = wp_remote_head( 'https://api.github.com/', array( 'timeout' => 5 ) );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			set_transient( 'cls_health_github', $code, HOUR_IN_SECONDS );
		}
		if ( $code >= 200 && $code < 500 ) {
			return self::result( 'cls_github', 'good', __( 'The license server can reach GitHub', 'cielo-license-server' ), __( 'Update answers can name the latest GitHub release of each product.', 'cielo-license-server' ) );
		}
		return self::result( 'cls_github', 'critical', __( 'The license server cannot reach GitHub', 'cielo-license-server' ), __( 'Products that get their updates from GitHub cannot find new releases: sites are offered the last release seen. Ask your host to allow outgoing connections to api.github.com and github.com.', 'cielo-license-server' ) );
	}

	/** WooCommerce is active when a plan is sold through it or has a price. */
	public static function woo() {
		$sold = array();
		foreach ( cls_products() as $slug => $product ) {
			foreach ( cls_plans( $slug ) as $plan_slug => $plan ) {
				if ( ! empty( $plan['woo_product_id'] ) || ( isset( $plan['price'] ) && '' !== (string) $plan['price'] ) ) {
					$sold[] = $slug . ' ' . $plan_slug;
				}
			}
		}
		if ( ! $sold || class_exists( 'WooCommerce' ) ) {
			return self::result( 'cls_woo', 'good', __( 'WooCommerce is ready for the plans that need it', 'cielo-license-server' ), $sold ? __( 'Plans with a price or a WooCommerce product can be sold.', 'cielo-license-server' ) : __( 'No plan has a price or a WooCommerce product.', 'cielo-license-server' ) );
		}
		/* translators: %s: plans */
		return self::result( 'cls_woo', 'recommended', __( 'Some plans need WooCommerce, which is not active', 'cielo-license-server' ), sprintf( __( 'These plans have a price or a WooCommerce product, but WooCommerce is not active, so they cannot be sold and paid licenses are not made: %s.', 'cielo-license-server' ), implode( ', ', $sold ) ), 'edit.php?post_type=cielo_license&page=cls-settings&tab=plans' );
	}

	/** The last email went out, and a test email was sent once. */
	public static function email() {
		$log  = CLS_Emails::entries();
		$last = $log ? end( $log ) : null;
		if ( $last && empty( $last['ok'] ) ) {
			return self::result( 'cls_email', 'critical', __( 'The license server\'s last email was not sent', 'cielo-license-server' ), __( 'The mail server refused the last email (see Licenses > Settings > Emails). Customers may not get their keys. Check the site\'s email setup (an SMTP plugin helps), then send a test email from Licenses > Setup.', 'cielo-license-server' ), 'edit.php?post_type=cielo_license&page=cls-setup' );
		}
		if ( ! get_option( 'cls_test_email_at', 0 ) && ! $last ) {
			return self::result( 'cls_email', 'recommended', __( 'The license server\'s email has not been tested', 'cielo-license-server' ), __( 'License keys are sent by email. Send a test email from Licenses > Setup and check that it arrives.', 'cielo-license-server' ), 'edit.php?post_type=cielo_license&page=cls-setup' );
		}
		return self::result( 'cls_email', 'good', __( 'The license server\'s email works', 'cielo-license-server' ), __( 'The mail server took the last email.', 'cielo-license-server' ) );
	}

	/** Whether products require signed releases. */
	public static function signing() {
		$products = cls_products();
		$off      = array();
		foreach ( $products as $slug => $product ) {
			if ( 'require' !== $product['signed'] ) {
				$off[] = $slug;
			}
		}
		if ( ! $products || ! $off ) {
			return self::result( 'cls_signing', 'good', __( 'Every product requires signed releases', 'cielo-license-server' ), __( 'Sites install only releases signed with the product\'s release key.', 'cielo-license-server' ) );
		}
		/* translators: %s: product ids */
		return self::result( 'cls_signing', 'recommended', __( 'Some products do not require signed releases yet', 'cielo-license-server' ), sprintf( __( 'Sites of these products accept a release whose zip matches the checksum this store pinned, signed or not: %s. Once the product\'s releases are signed and most of its sites run SDK 1.2.0 or later (Licenses > Installations), set its Release signatures to Required.', 'cielo-license-server' ), implode( ', ', $off ) ), 'edit.php?post_type=cielo_license&page=cls-settings' );
	}
}
