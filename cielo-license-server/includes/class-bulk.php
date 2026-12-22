<?php
/**
 * Bulk actions on the license list: revoke, turn back on, extend by a term,
 * change plan and email the key. Each one first shows what it will change and
 * asks to confirm; every license changed is written to the audit log.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Bulk {

	/** Licenses one bulk action may change at a time. */
	const MAX = 500;

	public static function init() {
		add_filter( 'bulk_actions-edit-cielo_license', array( __CLASS__, 'actions' ) );
		add_filter( 'handle_bulk_actions-edit-cielo_license', array( __CLASS__, 'chosen' ), 10, 3 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_cls_bulk_apply', array( __CLASS__, 'apply' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/** Bulk actions: slug => label. */
	public static function labels() {
		return array(
			'cls_revoke'   => __( 'Revoke', 'cielo-license-server' ),
			'cls_activate' => __( 'Turn back on', 'cielo-license-server' ),
			'cls_extend'   => __( 'Extend by a term', 'cielo-license-server' ),
			'cls_plan'     => __( 'Change plan', 'cielo-license-server' ),
			'cls_send'     => __( 'Email the key to the owner', 'cielo-license-server' ),
		);
	}

	/** Terms "Extend by a term" offers: relative time => label. */
	public static function terms() {
		return array(
			'+1 month'  => __( '1 month', 'cielo-license-server' ),
			'+3 months' => __( '3 months', 'cielo-license-server' ),
			'+6 months' => __( '6 months', 'cielo-license-server' ),
			'+1 year'   => __( '1 year', 'cielo-license-server' ),
			'+2 years'  => __( '2 years', 'cielo-license-server' ),
		);
	}

	public static function actions( $actions ) {
		if ( ! current_user_can( cls_license_capability() ) ) {
			return $actions;
		}
		return array_merge( $actions, self::labels() );
	}

	/** A bulk action was chosen: keep the selection and show the confirm screen. */
	public static function chosen( $redirect, $action, $ids ) {
		if ( ! isset( self::labels()[ $action ] ) || ! current_user_can( cls_license_capability() ) ) {
			return $redirect;
		}
		$ids = array_slice( array_values( array_unique( array_map( 'absint', (array) $ids ) ) ), 0, self::MAX );
		set_transient( self::key(), array( 'action' => $action, 'ids' => $ids ), HOUR_IN_SECONDS );
		return admin_url( 'edit.php?post_type=cielo_license&page=cls-bulk' );
	}

	private static function key() {
		return 'cls_bulk_' . get_current_user_id();
	}

	public static function menu() {
		// A page without a menu item: reached only from a bulk action.
		$hook = add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Change licenses', 'cielo-license-server' ), '', cls_license_capability(), 'cls-bulk', array( __CLASS__, 'page' ) );
		add_action(
			'admin_head',
			function () {
				remove_submenu_page( 'edit.php?post_type=cielo_license', 'cls-bulk' );
			}
		);
		return $hook;
	}

	/** Licenses in the saved selection that the user may change. */
	private static function selection() {
		$saved = get_transient( self::key() );
		if ( ! is_array( $saved ) || empty( $saved['action'] ) || ! isset( self::labels()[ $saved['action'] ] ) ) {
			return null;
		}
		$ids = array();
		foreach ( (array) $saved['ids'] as $id ) {
			if ( 'cielo_license' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return array( 'action' => $saved['action'], 'ids' => $ids );
	}

	/** Plans that can be chosen for the selected licenses: "product:plan" => label. */
	private static function plan_choices( $ids ) {
		$choices = array();
		$done    = array();
		foreach ( $ids as $id ) {
			$slug = (string) get_post_meta( $id, '_license_plugin', true );
			if ( isset( $done[ $slug ] ) ) {
				continue;
			}
			$done[ $slug ] = true;
			$product       = cls_product( $slug );
			foreach ( cls_plans( $slug ) as $plan_slug => $plan ) {
				$choices[ $slug . ':' . $plan_slug ] = ( $product ? $product['name'] : $slug ) . ' – ' . $plan['name'];
			}
		}
		return $choices;
	}

	public static function page() {
		if ( ! current_user_can( cls_license_capability() ) ) {
			return;
		}
		$sel = self::selection();
		echo '<div class="wrap"><h1>' . esc_html__( 'Change licenses', 'cielo-license-server' ) . '</h1>';
		if ( ! $sel || ! $sel['ids'] ) {
			echo '<p>' . esc_html__( 'No licenses are chosen. Tick licenses on the list, then pick a bulk action.', 'cielo-license-server' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( admin_url( 'edit.php?post_type=cielo_license' ) ) . '">' . esc_html__( 'Back to licenses', 'cielo-license-server' ) . '</a></p></div>';
			return;
		}
		$action = $sel['action'];
		$plans  = 'cls_plan' === $action ? self::plan_choices( $sel['ids'] ) : array();
		?>
		<p>
		<?php
		/* translators: 1: bulk action, 2: number of licenses */
		echo esc_html( sprintf( _n( '%1$s: %2$d license. Nothing changes until you confirm.', '%1$s: %2$d licenses. Nothing changes until you confirm.', count( $sel['ids'] ), 'cielo-license-server' ), self::labels()[ $action ], count( $sel['ids'] ) ) );
		?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cls_bulk_apply">
			<?php wp_nonce_field( 'cls_bulk_apply', 'cls_nonce' ); ?>
			<?php if ( 'cls_extend' === $action ) : ?>
				<p><label for="cls-bulk-term"><?php esc_html_e( 'Add', 'cielo-license-server' ); ?></label>
				<select id="cls-bulk-term" name="cls_term">
					<?php foreach ( self::terms() as $term => $label ) : ?>
						<option value="<?php echo esc_attr( $term ); ?>"<?php selected( '+1 year', $term ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></p>
				<p class="description"><?php esc_html_e( 'Counted from the license\'s end date, or from today when it has already ended. Lifetime licenses are left as they are. Ended licenses whose new date is in the future become active again.', 'cielo-license-server' ); ?></p>
			<?php elseif ( 'cls_plan' === $action ) : ?>
				<p><label for="cls-bulk-plan"><?php esc_html_e( 'New plan', 'cielo-license-server' ); ?></label>
				<select id="cls-bulk-plan" name="cls_plan">
					<?php foreach ( $plans as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></p>
				<p class="description"><?php esc_html_e( 'Only licenses for that plan\'s plugin change. What the license includes then follows the plan; end dates stay.', 'cielo-license-server' ); ?></p>
			<?php elseif ( 'cls_revoke' === $action ) : ?>
				<p class="description"><?php esc_html_e( 'Revoked licenses keep their sites and dates but get no updates, and the plugin says the license was turned off. "Turn back on" undoes it.', 'cielo-license-server' ); ?></p>
			<?php elseif ( 'cls_send' === $action ) : ?>
				<p class="description"><?php esc_html_e( 'Each owner gets one email with their key, as from the license screen.', 'cielo-license-server' ); ?></p>
			<?php endif; ?>
			<table class="widefat striped" style="max-width:60em">
				<thead><tr><th><?php esc_html_e( 'License', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Owner email', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Plugin', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Plan', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Updates', 'cielo-license-server' ); ?></th></tr></thead>
				<tbody>
				<?php
				foreach ( $sel['ids'] as $id ) :
					$license = cls_license( $id );
					?>
					<tr><td><a href="<?php echo esc_url( get_edit_post_link( $id ) ); ?>"><?php echo esc_html( get_the_title( $id ) ); ?></a></td><td><?php echo esc_html( $license['email'] ); ?></td><td><?php echo esc_html( $license['plugin'] ); ?></td><td><?php echo esc_html( $license['plan'] ); ?></td><td><?php echo esc_html( 'revoked' === $license['status'] ? __( 'Revoked', 'cielo-license-server' ) : cls_expiry_text( $license['expires'] ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p><label><input type="checkbox" name="cls_confirm" value="1" required> <?php esc_html_e( 'Yes, change these licenses', 'cielo-license-server' ); ?></label></p>
			<p><?php submit_button( self::labels()[ $action ], 'primary', 'submit', false ); ?> <a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=cielo_license' ) ); ?>"><?php esc_html_e( 'Cancel', 'cielo-license-server' ); ?></a></p>
		</form>
		</div>
		<?php
	}

	/** Confirmed: change the licenses, log each one, and go back to the list. */
	public static function apply() {
		if ( ! current_user_can( cls_license_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change licenses.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_bulk_apply', 'cls_nonce' );
		$sel  = self::selection();
		$back = admin_url( 'edit.php?post_type=cielo_license' );
		if ( ! $sel || empty( $_POST['cls_confirm'] ) ) {
			wp_safe_redirect( $sel ? admin_url( 'edit.php?post_type=cielo_license&page=cls-bulk' ) : $back );
			exit;
		}
		$term = isset( $_POST['cls_term'] ) ? sanitize_text_field( wp_unslash( $_POST['cls_term'] ) ) : '';
		$plan = isset( $_POST['cls_plan'] ) ? sanitize_text_field( wp_unslash( $_POST['cls_plan'] ) ) : '';
		if ( 'cls_extend' === $sel['action'] && ! isset( self::terms()[ $term ] ) ) {
			wp_die( esc_html__( 'Choose a term.', 'cielo-license-server' ), 400 );
		}
		$changed = 0;
		$skipped = 0;
		foreach ( $sel['ids'] as $id ) {
			$done = self::change( $id, $sel['action'], $term, $plan );
			$done ? ++$changed : ++$skipped;
		}
		delete_transient( self::key() );
		wp_safe_redirect(
			add_query_arg(
				array(
					'cls_bulk'         => $sel['action'],
					'cls_bulk_changed' => $changed,
					'cls_bulk_skipped' => $skipped,
				),
				$back
			)
		);
		exit;
	}

	/**
	 * Changes one license. Returns whether anything changed.
	 *
	 * @param int    $id     License post id.
	 * @param string $action A key of labels().
	 * @param string $term   For cls_extend: a key of terms().
	 * @param string $plan   For cls_plan: "product:plan".
	 */
	public static function change( $id, $action, $term = '', $plan = '' ) {
		$license = cls_license( $id );
		if ( 'cls_send' === $action ) {
			if ( '' === $license['email'] || ! cls_send_license_email( $id ) ) {
				return false;
			}
			CLS_Audit::log( 'send', $id, array( 'bulk' => true ) );
			return true;
		}
		$before = CLS_Audit::snapshot( $id );
		if ( 'cls_revoke' === $action ) {
			if ( 'revoked' === $license['status'] ) {
				return false;
			}
			update_post_meta( $id, '_license_status', 'revoked' );
		} elseif ( 'cls_activate' === $action ) {
			if ( 'revoked' !== $license['status'] ) {
				return false;
			}
			update_post_meta( $id, '_license_status', cls_is_past( $license['expires'] ) ? 'expired' : 'active' );
		} elseif ( 'cls_extend' === $action ) {
			if ( '' === $license['expires'] ) {
				return false; // Lifetime.
			}
			$from    = cls_is_past( $license['expires'] ) ? time() : strtotime( $license['expires'] . ' 12:00:00 UTC' );
			$expires = cls_expiry_from_rule( $term, $from );
			if ( '' === $expires ) {
				return false;
			}
			update_post_meta( $id, '_license_expires', $expires );
			if ( 'expired' === $license['status'] && ! cls_is_past( $expires ) ) {
				update_post_meta( $id, '_license_status', 'active' );
			}
		} elseif ( 'cls_plan' === $action ) {
			$parts = explode( ':', $plan, 2 );
			if ( 2 !== count( $parts ) || $parts[0] !== $license['plugin'] || ! cls_plan( $parts[0], $parts[1] ) || $parts[1] === $license['plan'] ) {
				return false;
			}
			update_post_meta( $id, '_license_plan', sanitize_key( $parts[1] ) );
			delete_post_meta( $id, '_license_includes' );
		} else {
			return false;
		}
		CLS_Audit::edited( $id, $before, 'bulk' );
		return true;
	}

	public static function notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A message after a redirect.
		if ( empty( $_GET['cls_bulk'] ) || ! current_user_can( cls_license_capability() ) ) {
			return;
		}
		$action  = sanitize_key( wp_unslash( $_GET['cls_bulk'] ) );
		$changed = isset( $_GET['cls_bulk_changed'] ) ? absint( $_GET['cls_bulk_changed'] ) : 0;
		$skipped = isset( $_GET['cls_bulk_skipped'] ) ? absint( $_GET['cls_bulk_skipped'] ) : 0;
		// phpcs:enable
		if ( ! isset( self::labels()[ $action ] ) ) {
			return;
		}
		/* translators: 1: bulk action, 2: number changed */
		$text = sprintf( _n( '%1$s: %2$d license changed.', '%1$s: %2$d licenses changed.', $changed, 'cielo-license-server' ), self::labels()[ $action ], $changed );
		if ( $skipped ) {
			/* translators: %d: number of licenses */
			$text .= ' ' . sprintf( _n( '%d left as it was (nothing to change, lifetime, another plugin\'s plan, or no email).', '%d left as they were (nothing to change, lifetime, another plugin\'s plan, or no email).', $skipped, 'cielo-license-server' ), $skipped );
		}
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}
}
