<?php
/**
 * Customer view: everything about one email on one screen, for support. Its
 * licenses with their sites and notes, its WooCommerce orders, its account, and
 * what administrators changed on its licenses.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Customer {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
	}

	/** The customer view of an email. */
	public static function url( $email ) {
		return add_query_arg(
			array(
				'post_type' => 'cielo_license',
				'page'      => 'cls-customer',
				'email'     => rawurlencode( strtolower( (string) $email ) ),
			),
			admin_url( 'edit.php' )
		);
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Customer', 'cielo-license-server' ), '', cls_license_capability(), 'cls-customer', array( __CLASS__, 'page' ) );
		add_action(
			'admin_head',
			function () {
				remove_submenu_page( 'edit.php?post_type=cielo_license', 'cls-customer' );
			}
		);
	}

	/** "Customer" under each license on the list. */
	public static function row_action( $actions, $post ) {
		if ( 'cielo_license' === $post->post_type && current_user_can( cls_license_capability() ) ) {
			$email = (string) get_post_meta( $post->ID, '_license_email', true );
			if ( '' !== $email ) {
				$actions['cls_customer'] = '<a href="' . esc_url( self::url( $email ) ) . '">' . esc_html__( 'Customer', 'cielo-license-server' ) . '</a>';
			}
		}
		return $actions;
	}

	/**
	 * License ids for an email: licenses with that owner email, and licenses owned
	 * by the account with that email. Trashed ones too, so support sees them.
	 *
	 * @param string $email Email address.
	 * @return int[]
	 */
	public static function license_ids( $email ) {
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return array();
		}
		$ids  = get_posts(
			array(
				'post_type'        => 'cielo_license',
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'posts_per_page'   => 200,
				'fields'           => 'ids',
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- License lookups must not be changed by other plugins' query filters (or the license list's own search).
				'meta_key'         => '_license_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One support lookup.
				'meta_value'       => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One support lookup.
			)
		);
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$ids = array_merge(
				$ids,
				get_posts(
					array(
						'post_type'        => 'cielo_license',
						'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
						'posts_per_page'   => 200,
						'fields'           => 'ids',
						'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- License lookups must not be changed by other plugins' query filters (or the license list's own search).
						'author'           => (int) $user->ID,
					)
				)
			);
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/** WooCommerce orders for an email, newest first (none without WooCommerce). */
	public static function orders( $email ) {
		if ( ! function_exists( 'wc_get_orders' ) || '' === $email ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => 50,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'type'          => 'shop_order',
			)
		);
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$orders = array_merge(
				$orders,
				wc_get_orders(
					array(
						'customer_id' => $user->ID,
						'limit'       => 50,
						'type'        => 'shop_order',
					)
				)
			);
		}
		$seen = array();
		$out  = array();
		foreach ( $orders as $order ) {
			if ( isset( $seen[ $order->get_id() ] ) ) {
				continue;
			}
			$seen[ $order->get_id() ] = true;
			$out[]                    = $order;
		}
		return $out;
	}

	public static function page() {
		if ( ! current_user_can( cls_license_capability() ) ) {
			return;
		}
		$email = isset( $_GET['email'] ) ? strtolower( sanitize_email( rawurldecode( wp_unslash( $_GET['email'] ) ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A read-only lookup; sanitize_email cleans it.
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Customer', 'cielo-license-server' ); ?></h1>
			<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
				<input type="hidden" name="post_type" value="cielo_license">
				<input type="hidden" name="page" value="cls-customer">
				<label for="cls-customer-email" class="screen-reader-text"><?php esc_html_e( 'Email', 'cielo-license-server' ); ?></label>
				<input type="email" id="cls-customer-email" name="email" value="<?php echo esc_attr( $email ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Customer email', 'cielo-license-server' ); ?>">
				<?php submit_button( __( 'Show', 'cielo-license-server' ), 'secondary', '', false ); ?>
			</form>
		<?php
		if ( '' === $email ) {
			echo '<p>' . esc_html__( 'Enter an email to see its licenses, sites, orders and changes. "Customer" under a license on the list opens this screen too.', 'cielo-license-server' ) . '</p></div>';
			return;
		}
		$ids  = self::license_ids( $email );
		$user = get_user_by( 'email', $email );
		echo '<h2>' . esc_html( $email ) . '</h2><p>';
		if ( $user ) {
			/* translators: %s: user name */
			echo '<a href="' . esc_url( get_edit_user_link( $user->ID ) ) . '">' . esc_html( sprintf( __( 'Account: %s', 'cielo-license-server' ), $user->user_login ) ) . '</a>';
			$credit = CLS_Switch::balance( $user->ID );
			if ( $credit > 0 ) {
				/* translators: %s: amount */
				echo ' &middot; ' . esc_html( sprintf( __( 'License credit: %s', 'cielo-license-server' ), CLS_Prices::display( $credit ) ) );
			}
		} else {
			esc_html_e( 'No account on this store (free licenses need none).', 'cielo-license-server' );
		}
		echo ' · <a href="' . esc_url( admin_url( 'export-personal-data.php' ) ) . '">' . esc_html__( 'Export personal data', 'cielo-license-server' ) . '</a> · <a href="' . esc_url( admin_url( 'erase-personal-data.php' ) ) . '">' . esc_html__( 'Erase personal data', 'cielo-license-server' ) . '</a></p>';

		echo '<h3>' . esc_html__( 'Licenses', 'cielo-license-server' ) . '</h3>';
		if ( ! $ids ) {
			echo '<p>' . esc_html__( 'No licenses for this email.', 'cielo-license-server' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'License', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Key', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Plugin', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Plan', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Updates', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Active on', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Internal notes', 'cielo-license-server' ) . '</th></tr></thead><tbody>';
			foreach ( $ids as $id ) {
				$license = cls_license( $id );
				$state   = 'trash' === get_post_status( $id ) ? __( 'In the trash', 'cielo-license-server' ) : ( 'revoked' === $license['status'] ? __( 'Revoked', 'cielo-license-server' ) : ( cls_is_past( $license['expires'] ) ? __( 'Ended', 'cielo-license-server' ) : cls_expiry_text( $license['expires'] ) ) );
				echo '<tr><td><a href="' . esc_url( get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a>';
				if ( $license['email'] !== $email ) {
					/* translators: %s: email address */
					echo '<br><small>' . esc_html( sprintf( __( 'Owned by the account; license email %s', 'cielo-license-server' ), $license['email'] ) ) . '</small>';
				}
				echo '</td><td><code>' . esc_html( $license['key'] ) . '</code></td><td>' . esc_html( $license['plugin'] ) . '</td><td>' . esc_html( $license['plan'] ) . '</td><td>' . esc_html( $state ) . '</td><td>' . esc_html( $license['domains'] ? implode( ', ', $license['domains'] ) : '—' ) . '</td><td>' . nl2br( esc_html( (string) get_post_meta( $id, '_license_notes', true ) ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = self::orders( $email );
			echo '<h3>' . esc_html__( 'Orders', 'cielo-license-server' ) . '</h3>';
			if ( ! $orders ) {
				echo '<p>' . esc_html__( 'No orders for this email.', 'cielo-license-server' ) . '</p>';
			} else {
				echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Date', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Status', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Total', 'cielo-license-server' ) . '</th></tr></thead><tbody>';
				foreach ( $orders as $order ) {
					$date = $order->get_date_created();
					echo '<tr><td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td><td>' . esc_html( $date ? $date->date_i18n( get_option( 'date_format' ) ) : '' ) . '</td><td>' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</td><td>' . wp_kses_post( $order->get_formatted_order_total() ) . '</td></tr>';
				}
				echo '</tbody></table>';
			}
		}

		echo '<h3>' . esc_html__( 'Changes by administrators', 'cielo-license-server' ) . '</h3>';
		$entries = $ids ? CLS_Audit::entries(
			array(
				'license_ids' => $ids,
				'limit'       => 100,
			)
		) : array();
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'None.', 'cielo-license-server' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Who', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'License', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'What', 'cielo-license-server' ) . '</th><th>' . esc_html__( 'Details', 'cielo-license-server' ) . '</th></tr></thead><tbody>';
			CLS_Audit::rows( $entries, true );
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
