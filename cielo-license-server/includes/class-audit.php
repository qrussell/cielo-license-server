<?php
/**
 * Audit log: what administrators did, and who.
 *
 * Every manual change to a license (made by hand, edited, sites freed, key
 * emailed, trashed, restored from the trash, deleted, restored from a backup)
 * and every store action on Setup and Settings (key and license backups, key
 * changes, settings saved, product set-ups, Integrate downloads) is kept with
 * the acting user's id and the time, for CLS_AUDIT_DAYS days (one year). The
 * per-license history on the license screen keeps its own cap; this log is
 * separate. No IP addresses are kept.
 *
 * Tools > Export Personal Data includes the entries about a person's licenses;
 * Erase Personal Data removes their details (what changed) but keeps who did
 * what and when.
 *
 * @package Cielo_License_Server
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'CLS_AUDIT_DAYS' ) ) {
	/** Days the audit log keeps an entry. */
	define( 'CLS_AUDIT_DAYS', 365 );
}

class CLS_Audit {

	/** Store actions logged when their nonce checks out: nonce action => label. */
	public static function store_actions() {
		return array(
			'cls_settings'           => __( 'Settings saved', 'cielo-license-server' ),
			'cls_backup_key'         => __( 'Signing key backup downloaded', 'cielo-license-server' ),
			'cls_backup_licenses'    => __( 'Licenses backup downloaded', 'cielo-license-server' ),
			'cls_export_csv'         => __( 'Licenses downloaded as CSV', 'cielo-license-server' ),
			'cls_drop_db_key'        => __( 'Database copy of the signing key removed', 'cielo-license-server' ),
			'cls_key_prepare'        => __( 'Next signing key prepared', 'cielo-license-server' ),
			'cls_key_switch'         => __( 'Switched to the next signing key', 'cielo-license-server' ),
			'cls_key_back'           => __( 'Switched back to the previous signing key', 'cielo-license-server' ),
			'cls_key_discard'        => __( 'Next signing key forgotten', 'cielo-license-server' ),
			'cls_backup_next_key'    => __( 'Next signing key backup downloaded', 'cielo-license-server' ),
			'cls_restore_check'      => __( 'Licenses backup checked for a restore', 'cielo-license-server' ),
			'cls_restore_apply'      => __( 'Licenses restored from a backup', 'cielo-license-server' ),
			'cls_check_address'      => __( 'License API address checked', 'cielo-license-server' ),
			'cls_test_email'         => __( 'Test email sent', 'cielo-license-server' ),
			'cls_import_product'     => __( 'Product set up from GitHub', 'cielo-license-server' ),
			'cls_integrate_download' => __( 'Integrate file downloaded', 'cielo-license-server' ),
			'cls_webhooks'           => __( 'Webhooks saved', 'cielo-license-server' ),
			'cls_webhook_test'       => __( 'Webhook test sent', 'cielo-license-server' ),
			// Logged once done, not by their nonce.
			'item_added'             => __( 'Library item added', 'cielo-license-server' ),
			'item_deleted'           => __( 'Library item deleted', 'cielo-license-server' ),
			'site_blocked'           => __( 'Site blocked', 'cielo-license-server' ),
			'site_unblocked'         => __( 'Site unblocked', 'cielo-license-server' ),
			'closing'                => __( 'Closing announced', 'cielo-license-server' ),
			'reopened'               => __( 'Closing cancelled', 'cielo-license-server' ),
			'move'                   => __( 'Move to another server announced', 'cielo-license-server' ),
			'node_added'             => __( 'Node added', 'cielo-license-server' ),
			'node_changed'           => __( 'Node changed', 'cielo-license-server' ),
			'node_code'              => __( 'New code made for a node', 'cielo-license-server' ),
			'node_joined'            => __( 'Node connected', 'cielo-license-server' ),
			'node_ended'             => __( 'Node\'s access ended', 'cielo-license-server' ),
			'node_removed'           => __( 'Node removed', 'cielo-license-server' ),
			'node_left'              => __( 'Disconnected from the license server', 'cielo-license-server' ),
			'node_promoted'          => __( 'Backup made the master', 'cielo-license-server' ),
			'stay'                   => __( 'Move to another server cancelled', 'cielo-license-server' ),
		);
	}

	/** License actions: action => label. */
	public static function license_actions() {
		return array(
			'create'  => __( 'Made by hand', 'cielo-license-server' ),
			'edit'    => __( 'Edited', 'cielo-license-server' ),
			'bulk'    => __( 'Changed in bulk', 'cielo-license-server' ),
			'send'    => __( 'Key emailed to the owner', 'cielo-license-server' ),
			'new_key' => __( 'New key issued (the old one was replaced)', 'cielo-license-server' ),
			'offline_key' => __( 'Offline key made', 'cielo-license-server' ),
			'trash'   => __( 'Moved to the trash', 'cielo-license-server' ),
			'untrash' => __( 'Taken out of the trash', 'cielo-license-server' ),
			'delete'  => __( 'Deleted', 'cielo-license-server' ),
			'restore' => __( 'Restored from a backup', 'cielo-license-server' ),
		);
	}

	public static function init() {
		add_action( 'check_admin_referer', array( __CLASS__, 'store_action' ), 10, 2 );
		add_action( 'wp_trash_post', array( __CLASS__, 'trashed' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'untrashed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'deleted' ) );
		add_action( 'cls_licenses_restored', array( __CLASS__, 'restored' ) );
		add_action( 'cls_audit_purge', array( __CLASS__, 'purge' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_audit';
	}

	/** The table's definition, for cls_create_tables(). */
	public static function schema( $charset ) {
		$table = self::table();
		return "CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
at bigint(20) unsigned NOT NULL DEFAULT 0,
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
license_id bigint(20) unsigned NOT NULL DEFAULT 0,
action varchar(40) NOT NULL DEFAULT '',
detail longtext NOT NULL,
PRIMARY KEY  (id),
KEY at (at),
KEY license_id (license_id)
) {$charset};";
	}

	/**
	 * Adds an entry for the current user.
	 *
	 * @param string $action     A license action (license_actions()) or a store nonce action.
	 * @param int    $license_id The license, or 0.
	 * @param array  $detail     What changed: field => [ before, after ], or other facts.
	 */
	public static function log( $action, $license_id = 0, $detail = array() ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
			self::table(),
			array(
				'at'         => time(),
				'user_id'    => get_current_user_id(),
				'license_id' => (int) $license_id,
				'action'     => substr( sanitize_key( $action ), 0, 40 ),
				'detail'     => (string) wp_json_encode( (array) $detail ),
			),
			array( '%d', '%d', '%d', '%s', '%s' )
		);
	}

	/**
	 * Entries, newest first.
	 *
	 * @param array $args { license_id, limit, offset }.
	 * @return array[] { id, at, user_id, license_id, action, detail (array) }
	 */
	public static function entries( $args = array() ) {
		global $wpdb;
		$args  = wp_parse_args(
			$args,
			array(
				'license_id'  => 0,
				'license_ids' => array(),
				'limit'       => 50,
				'offset'     => 0,
			)
		);
		$table = self::table();
		$where = $args['license_id'] ? $wpdb->prepare( 'WHERE license_id = %d', (int) $args['license_id'] ) : '';
		$ids   = array_filter( array_map( 'intval', (array) $args['license_ids'] ) );
		if ( $ids ) {
			$where = 'WHERE license_id IN (' . implode( ',', $ids ) . ')'; // Whole numbers only.
		}
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, at, user_id, license_id, action, detail FROM {$table} {$where} ORDER BY at DESC, id DESC LIMIT %d OFFSET %d", max( 1, (int) $args['limit'] ), max( 0, (int) $args['offset'] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; $where is prepared.
		foreach ( (array) $rows as $i => $row ) {
			$detail                = json_decode( (string) $row['detail'], true );
			$rows[ $i ]['detail']  = is_array( $detail ) ? $detail : array();
			$rows[ $i ]['at']      = (int) $row['at'];
			$rows[ $i ]['user_id'] = (int) $row['user_id'];
			$rows[ $i ]['license_id'] = (int) $row['license_id'];
		}
		return (array) $rows;
	}

	/** Deletes entries older than CLS_AUDIT_DAYS. Returns how many. */
	public static function purge() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE at < %d", time() - CLS_AUDIT_DAYS * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'cls_audit_purge' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cls_audit_purge' );
		}
	}

	/** A Setup or Settings action whose nonce checked out, by someone who may manage the store. */
	public static function store_action( $action, $result ) {
		if ( $result && isset( self::store_actions()[ $action ] ) && current_user_can( 'manage_options' ) ) {
			self::log( $action );
		}
	}

	/* ---------- License edits ---------- */

	/** What a license looks like now, for comparing before and after an edit. */
	public static function snapshot( $id ) {
		$license = cls_license( $id );
		$out     = array();
		foreach ( array( 'plugin', 'status', 'expires', 'domains', 'max_domains', 'email', 'kind', 'plan', 'owner' ) as $field ) {
			$out[ $field ] = $license[ $field ];
		}
		$out['notes'] = (string) get_post_meta( $id, '_license_notes', true );
		$includes          = get_post_meta( $id, '_license_includes', true );
		$out['includes']   = is_array( $includes ) ? $includes : null;
		return $out;
	}

	/** Logs an edit: only the fields that changed, as [ before, after ]. */
	public static function edited( $id, $before, $action = 'edit' ) {
		$after   = self::snapshot( $id );
		$changes = array();
		foreach ( $after as $field => $value ) {
			if ( ! array_key_exists( $field, $before ) || $before[ $field ] !== $value ) {
				$changes[ $field ] = array( isset( $before[ $field ] ) ? $before[ $field ] : null, $value );
			}
		}
		if ( $changes || 'edit' !== $action ) {
			self::log( $action, $id, $changes );
		}
		if ( $changes && 'create' !== $action ) {
			/**
			 * Fires after an administrator, a bulk action or the management API
			 * changed a license.
			 *
			 * @param int    $id      The license.
			 * @param array  $changes field => [ before, after ] (fields of CLS_Audit::snapshot()).
			 * @param string $action  edit, bulk, or what the caller logged.
			 */
			do_action( 'cls_license_changed', (int) $id, $changes, $action );
		}
	}

	private static function is_license( $post_id ) {
		return 'cielo_license' === get_post_type( $post_id ) && get_current_user_id();
	}

	public static function trashed( $post_id ) {
		if ( self::is_license( $post_id ) ) {
			self::log( 'trash', $post_id, array( 'key' => (string) get_post_meta( $post_id, '_license_key', true ) ) );
		}
	}

	public static function untrashed( $post_id ) {
		if ( self::is_license( $post_id ) ) {
			self::log( 'untrash', $post_id );
		}
	}

	public static function deleted( $post_id ) {
		if ( self::is_license( $post_id ) ) {
			self::log( 'delete', $post_id, array( 'key' => (string) get_post_meta( $post_id, '_license_key', true ), 'email' => (string) get_post_meta( $post_id, '_license_email', true ) ) );
		}
	}

	public static function restored( $ids ) {
		foreach ( (array) $ids as $id ) {
			self::log( 'restore', $id );
		}
	}

	/* ---------- Privacy ---------- */

	/** Export items for licenses (Tools > Export Personal Data). */
	public static function export_items( $license_ids ) {
		$items = array();
		foreach ( (array) $license_ids as $id ) {
			foreach ( self::entries( array( 'license_id' => $id, 'limit' => 500 ) ) as $row ) {
				$items[] = array(
					'group_id'    => 'cielo-license-audit',
					'group_label' => __( 'Changes made by the store', 'cielo-license-server' ),
					'item_id'     => 'cielo-license-audit-' . $row['id'],
					'data'        => array(
						array( 'name' => __( 'When', 'cielo-license-server' ), 'value' => gmdate( 'Y-m-d H:i', $row['at'] ) . ' UTC' ),
						array( 'name' => __( 'What', 'cielo-license-server' ), 'value' => self::label( $row['action'] ) ),
						array( 'name' => __( 'Details', 'cielo-license-server' ), 'value' => wp_json_encode( $row['detail'] ) ),
					),
				);
			}
		}
		return $items;
	}

	/** Erases the details (what changed) of the entries about licenses; keeps who and when. */
	public static function erase_details( $license_ids ) {
		global $wpdb;
		$table = self::table();
		$n     = 0;
		foreach ( (array) $license_ids as $id ) {
			$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET detail = %s WHERE license_id = %d AND detail <> %s", '{"erased":true}', (int) $id, '{"erased":true}' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		}
		return $n;
	}

	/* ---------- Screens ---------- */

	public static function label( $action ) {
		$labels = array_merge( self::license_actions(), self::store_actions() );
		return isset( $labels[ $action ] ) ? $labels[ $action ] : $action;
	}

	private static function who( $user_id ) {
		$user = $user_id ? get_userdata( $user_id ) : null;
		return $user ? $user->display_name . ' (#' . $user_id . ')' : ( $user_id ? '#' . $user_id : __( 'System', 'cielo-license-server' ) );
	}

	/** Field changes as short text. */
	public static function describe( $detail ) {
		$parts = array();
		foreach ( (array) $detail as $field => $change ) {
			if ( is_array( $change ) && 2 === count( $change ) && array_key_exists( 0, $change ) && array_key_exists( 1, $change ) ) {
				$show    = function ( $v ) {
					return is_array( $v ) ? ( $v ? implode( ', ', array_map( 'strval', $v ) ) : '-' ) : ( '' === (string) $v || null === $v ? '-' : (string) $v );
				};
				$parts[] = $field . ': ' . $show( $change[0] ) . ' → ' . $show( $change[1] );
			} else {
				$parts[] = $field . ': ' . ( is_scalar( $change ) ? (string) $change : wp_json_encode( $change ) );
			}
		}
		return implode( '; ', $parts );
	}

	/** The rows of a table of entries. */
	public static function rows( $entries, $with_license = false ) {
		foreach ( $entries as $row ) {
			echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $row['at'] ) ) . '</td><td>' . esc_html( self::who( $row['user_id'] ) ) . '</td>';
			if ( $with_license ) {
				echo '<td>' . ( $row['license_id'] ? '<a href="' . esc_url( admin_url( 'edit.php?post_type=cielo_license&page=cls-audit&license=' . $row['license_id'] ) ) . '">#' . (int) $row['license_id'] . '</a>' : '' ) . '</td>';
			}
			echo '<td>' . esc_html( self::label( $row['action'] ) ) . '</td><td>' . esc_html( self::describe( $row['detail'] ) ) . '</td></tr>';
		}
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Audit log', 'cielo-license-server' ), __( 'Audit log', 'cielo-license-server' ), 'manage_options', 'cls-audit', array( __CLASS__, 'page' ) );
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$license = isset( $_GET['license'] ) ? absint( $_GET['license'] ) : 0;
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$entries = self::entries(
			array(
				'license_id' => $license,
				'limit'      => 100,
				'offset'     => ( $paged - 1 ) * 100,
			)
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Audit log', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'audit-log' ); ?></h1>
			<p>
			<?php
			/* translators: %d: days */
			echo esc_html( sprintf( __( 'What administrators did to licenses and the store, and who, for the last %d days. No IP addresses are kept.', 'cielo-license-server' ), CLS_AUDIT_DAYS ) );
			if ( $license ) {
				echo ' <a href="' . esc_url( get_edit_post_link( $license ) ) . '">' . esc_html( sprintf( /* translators: %d: license id */ __( 'Open license #%d', 'cielo-license-server' ), $license ) ) . '</a> · <a href="' . esc_url( admin_url( 'edit.php?post_type=cielo_license&page=cls-audit' ) ) . '">' . esc_html__( 'Show all', 'cielo-license-server' ) . '</a>';
			}
			?>
			</p>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'When', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Who', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'License', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'What', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Details', 'cielo-license-server' ); ?></th></tr></thead>
				<tbody>
				<?php if ( ! $entries ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'Nothing yet.', 'cielo-license-server' ); ?></td></tr>
				<?php endif; ?>
				<?php self::rows( $entries, true ); ?>
				</tbody>
			</table>
			<?php if ( 100 === count( $entries ) ) : ?>
				<p><a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $paged + 1 ) ); ?>"><?php esc_html_e( 'Older', 'cielo-license-server' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}
}
