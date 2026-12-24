<?php
/**
 * Outgoing webhooks: tells the store's other systems (a CRM, a help desk, a
 * spreadsheet) when a license is made, changed, revoked or given a new key, and
 * when a site is activated or freed. Set up in Licenses > Settings > Webhooks.
 *
 * Each address has its own secret. Every delivery is a JSON POST signed with
 * HMAC-SHA256 over "<timestamp>.<body>" in the header
 * X-Cielo-Signature: t=<timestamp>,v1=<hex>, like the payment providers do, so
 * the receiver can check it came from this store and is fresh. Deliveries go out
 * in the background (Action Scheduler when WooCommerce is there, WP-Cron
 * otherwise) and are retried after 1 minute, 5 minutes, 30 minutes, 2 hours and
 * 12 hours. The delivery log (table cls_webhooks) keeps the last result of each
 * for CLS_WEBHOOK_LOG_DAYS days.
 *
 * License keys are left out of deliveries unless the address is set to include
 * them. Only https addresses on the public internet are called (http and local
 * addresses too on a site whose environment type is local or development).
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'CLS_WEBHOOK_LOG_DAYS' ) ) {
	define( 'CLS_WEBHOOK_LOG_DAYS', 30 );
}

class CLS_Webhooks {

	/** Seconds to wait before each retry. */
	const RETRIES = array( 60, 300, 1800, 7200, 43200 );

	/** Events raised during this request, sent to the queue once it ends. */
	private static $pending = array();

	public static function init() {
		add_action( 'cls_license_created', array( __CLASS__, 'on_created' ) );
		add_action( 'cls_license_changed', array( __CLASS__, 'on_changed' ), 10, 3 );
		add_action( 'cls_key_replaced', array( __CLASS__, 'on_key_replaced' ) );
		add_action( 'cls_license_activated', array( __CLASS__, 'on_activated' ), 10, 2 );
		add_action( 'cls_license_deactivated', array( __CLASS__, 'on_deactivated' ), 10, 2 );
		add_action( 'cls_license_ended', array( __CLASS__, 'on_ended' ) );
		add_action( 'cls_license_refunded', array( __CLASS__, 'on_refunded' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 1 );
		add_action( 'cls_webhooks_send', array( __CLASS__, 'process' ) );
		add_action( 'cls_webhooks_purge', array( __CLASS__, 'purge' ) );
		add_action( 'admin_post_cls_webhooks', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_cls_webhook_test', array( __CLASS__, 'test' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/** The events an address can listen to. */
	public static function events() {
		return array(
			'license.created'      => __( 'License made', 'cielo-license-server' ),
			'license.updated'      => __( 'License changed (dates, plan, sites allowed, status, owner)', 'cielo-license-server' ),
			'license.revoked'      => __( 'License revoked', 'cielo-license-server' ),
			'license.key_replaced' => __( 'New key issued', 'cielo-license-server' ),
			'license.ended'        => __( 'License ended (end date passed)', 'cielo-license-server' ),
			'license.refunded'     => __( 'Order refunded or cancelled', 'cielo-license-server' ),
			'site.activated'       => __( 'Site activated', 'cielo-license-server' ),
			'site.deactivated'     => __( 'Site freed', 'cielo-license-server' ),
		);
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_webhooks';
	}

	/** The table's definition, for cls_create_tables(). */
	public static function schema( $charset ) {
		$table = self::table();
		return "CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
hook varchar(20) NOT NULL DEFAULT '',
event varchar(40) NOT NULL DEFAULT '',
license_id bigint(20) unsigned NOT NULL DEFAULT 0,
body longtext NOT NULL,
created bigint(20) unsigned NOT NULL DEFAULT 0,
attempts smallint(5) unsigned NOT NULL DEFAULT 0,
next_at bigint(20) unsigned NOT NULL DEFAULT 0,
status varchar(10) NOT NULL DEFAULT 'pending',
code smallint(5) NOT NULL DEFAULT 0,
message varchar(190) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
KEY next_at (status,next_at),
KEY created (created)
) {$charset};";
	}

	/** The saved addresses: id => { url, secret, events[], keys, active }. */
	public static function hooks() {
		$hooks = get_option( 'cls_webhooks', array() );
		return is_array( $hooks ) ? $hooks : array();
	}

	/** Whether this site may call http and local addresses (test and local sites). */
	public static function local_allowed() {
		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/** Whether an address may be saved ($local: whether this is a local or development site). */
	public static function valid_url( $url, $local = null ) {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( null === $local ? self::local_allowed() : $local ) {
			return in_array( $scheme, array( 'http', 'https' ), true ) && (bool) wp_parse_url( $url, PHP_URL_HOST );
		}
		return 'https' === $scheme && (bool) wp_http_validate_url( $url );
	}

	/*
	 * Events. Each is kept until the request ends, so a license made and then
	 * filled in by the same request is sent once, as it ends up.
	 */

	public static function on_created( $id ) {
		self::raise( 'license.created', $id );
	}

	public static function on_changed( $id, $changes, $action ) {
		unset( $changes['notes'] );
		if ( ! $changes ) {
			return;
		}
		if ( isset( $changes['status'] ) && 'revoked' === $changes['status'][1] ) {
			self::raise( 'license.revoked', $id );
		}
		self::raise( 'license.updated', $id, array( 'changes' => $changes, 'by' => $action ) );
	}

	public static function on_key_replaced( $id ) {
		self::raise( 'license.key_replaced', $id );
	}

	public static function on_ended( $id ) {
		self::raise( 'license.ended', $id );
	}

	public static function on_refunded( $id, $order ) {
		self::raise( 'license.refunded', $id, array( 'order' => is_object( $order ) && method_exists( $order, 'get_order_number' ) ? (string) $order->get_order_number() : '' ) );
	}

	public static function on_activated( $license, $domain ) {
		self::raise( 'site.activated', $license['id'], array( 'site' => $domain ) );
	}

	public static function on_deactivated( $license, $domain ) {
		self::raise( 'site.deactivated', $license['id'], array( 'site' => $domain ) );
	}

	/** Notes an event for the addresses that listen to it. */
	public static function raise( $event, $license_id, $extra = array() ) {
		if ( CLS_Backup::on() ) {
			return; // The master tells them.
		}
		foreach ( self::hooks() as $hook_id => $hook ) {
			if ( ! empty( $hook['active'] ) && in_array( $event, (array) $hook['events'], true ) ) {
				$key = $hook_id . '|' . $event . '|' . $license_id;
				if ( 'license.updated' === $event && isset( self::$pending[ $key ] ) ) {
					// Two edits in one request: one delivery with every change.
					$extra['changes'] = array_merge( self::$pending[ $key ][3]['changes'], $extra['changes'] );
				}
				if ( 'license.updated' === $event && isset( self::$pending[ $hook_id . '|license.created|' . $license_id ] ) ) {
					continue; // Filled in right after it was made: "created" says it all.
				}
				self::$pending[ $key ] = array( $hook_id, $event, (int) $license_id, $extra );
			}
		}
	}

	/** At the end of the request: queues the events, with the license as it is now. */
	public static function flush() {
		if ( ! self::$pending ) {
			return;
		}
		global $wpdb;
		$hooks = self::hooks();
		foreach ( self::$pending as $item ) {
			list( $hook_id, $event, $license_id, $extra ) = $item;
			if ( ! isset( $hooks[ $hook_id ] ) ) {
				continue;
			}
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
				self::table(),
				array(
					'hook'       => $hook_id,
					'event'      => $event,
					'license_id' => $license_id,
					'body'       => '',
					'created'    => time(),
					'next_at'    => time(),
					'status'     => 'pending',
				)
			);
			$delivery = (int) $wpdb->insert_id;
			if ( $delivery ) {
				$body = self::body( $delivery, $event, $license_id, $extra, ! empty( $hooks[ $hook_id ]['keys'] ) );
				$wpdb->update( self::table(), array( 'body' => $body ), array( 'id' => $delivery ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			}
		}
		self::$pending = array();
		self::schedule_send( time() );
	}

	/** Whether a send is scheduled (Action Scheduler or WP-Cron). */
	public static function scheduled() {
		if ( function_exists( 'as_has_scheduled_action' ) && did_action( 'action_scheduler_init' ) && as_has_scheduled_action( 'cls_webhooks_send', array(), 'cielo-license-server' ) ) {
			return true;
		}
		return (bool) wp_next_scheduled( 'cls_webhooks_send' );
	}

	/**
	 * Runs process() at a time: with WooCommerce's Action Scheduler when it is
	 * there (more reliable on busy stores), otherwise with WP-Cron.
	 */
	public static function schedule_send( $at ) {
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) && did_action( 'action_scheduler_init' ) ) {
			if ( ! as_has_scheduled_action( 'cls_webhooks_send', array(), 'cielo-license-server' ) ) {
				as_schedule_single_action( $at, 'cls_webhooks_send', array(), 'cielo-license-server' );
			}
			return;
		}
		if ( ! wp_next_scheduled( 'cls_webhooks_send' ) ) {
			wp_schedule_single_event( $at, 'cls_webhooks_send' );
		}
	}

	/** A delivery's JSON body. */
	public static function body( $delivery, $event, $license_id, $extra, $with_key ) {
		$data = array();
		if ( $license_id && 'cielo_license' === get_post_type( $license_id ) ) {
			$license = CLS_Admin_API::shape( $license_id );
			unset( $license['notes'] );
			if ( ! $with_key ) {
				unset( $license['key'], $license['old_keys'] );
			}
			$data['license'] = $license;
		}
		$payload = array(
			'id'      => 'whd_' . $delivery,
			'event'   => $event,
			'created' => gmdate( 'c' ),
			'store'   => home_url( '/' ),
			'data'    => array_merge( $data, (array) $extra ),
		);
		/**
		 * Filters a webhook delivery's body before it is queued.
		 *
		 * @param array  $payload    { id, event, created, store, data }.
		 * @param string $event      The event.
		 * @param int    $license_id The license, or 0.
		 */
		$payload = apply_filters( 'cls_webhook_payload', $payload, $event, $license_id );
		return (string) wp_json_encode( $payload );
	}

	/** The signature header for a body. */
	public static function signature( $secret, $timestamp, $body ) {
		return 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	/** WP-Cron: sends the deliveries that are due (up to 25 at a time). */
	public static function process() {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' AND next_at <= %d ORDER BY id LIMIT 25", time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$hooks = self::hooks();
		foreach ( (array) $rows as $row ) {
			self::deliver( $row, isset( $hooks[ $row->hook ] ) ? $hooks[ $row->hook ] : null );
		}
		$next = $wpdb->get_var( "SELECT MIN(next_at) FROM {$table} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		if ( $next ) {
			self::schedule_send( max( time(), (int) $next ) );
		}
		return count( (array) $rows );
	}

	/** Sends one delivery and records the result. */
	public static function deliver( $row, $hook ) {
		global $wpdb;
		if ( ! $hook || empty( $hook['active'] ) ) {
			$wpdb->update( self::table(), array( 'status' => 'dropped', 'message' => 'The address was removed or turned off.' ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			return false;
		}
		$now  = time();
		$args = array(
			'timeout'     => 10,
			'redirection' => 0,
			'headers'     => array(
				'Content-Type'      => 'application/json',
				'User-Agent'        => 'CieloLicenseServer/' . CLS_VERSION . '; ' . home_url( '/' ),
				'X-Cielo-Event'     => $row->event,
				'X-Cielo-Delivery'  => 'whd_' . $row->id,
				'X-Cielo-Signature' => self::signature( $hook['secret'], $now, $row->body ),
			),
			'body'        => $row->body,
		);
		$response = self::local_allowed() ? wp_remote_post( $hook['url'], $args ) : wp_safe_remote_post( $hook['url'], $args );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$ok       = $code >= 200 && $code < 300;
		$attempts = (int) $row->attempts + 1;
		$retries  = self::RETRIES;
		$status   = $ok ? 'sent' : ( $attempts > count( $retries ) ? 'failed' : 'pending' );
		$message  = is_wp_error( $response ) ? $response->get_error_message() : ( $ok ? '' : 'HTTP ' . $code );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			self::table(),
			array(
				'attempts' => $attempts,
				'status'   => $status,
				'code'     => $code,
				'message'  => substr( $message, 0, 190 ),
				'next_at'  => 'pending' === $status ? $now + $retries[ $attempts - 1 ] : 0,
			),
			array( 'id' => $row->id )
		);
		/**
		 * Fires after a webhook delivery attempt.
		 *
		 * @param object $row    The delivery (before this attempt).
		 * @param bool   $ok     Whether the address answered 2xx.
		 * @param string $status pending (will retry), sent or failed.
		 */
		do_action( 'cls_webhook_delivered', $row, $ok, $status );
		return $ok;
	}

	/** Daily: removes old deliveries. */
	public static function purge() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %d AND status <> 'pending'", time() - CLS_WEBHOOK_LOG_DAYS * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	public static function schedule() {
		if ( self::hooks() && ! wp_next_scheduled( 'cls_webhooks_purge' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cls_webhooks_purge' );
		}
	}

	/** The latest deliveries, newest first. */
	public static function log( $limit = 50 ) {
		global $wpdb;
		$table = self::table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, hook, event, license_id, created, attempts, next_at, status, code, message FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/** Personal data eraser: removes the deliveries about these licenses. */
	public static function erase( $license_ids ) {
		global $wpdb;
		$license_ids = array_filter( array_map( 'intval', (array) $license_ids ) );
		if ( ! $license_ids ) {
			return 0;
		}
		$table = self::table();
		return (int) $wpdb->query( "DELETE FROM {$table} WHERE license_id IN (" . implode( ',', $license_ids ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table; integers only.
	}

	/** Licenses > Settings > Webhooks. */
	public static function section() {
		$hooks  = self::hooks();
		$events = self::events();
		$rows   = $hooks;
		$rows[''] = array(
			'url'    => '',
			'secret' => '',
			'events' => array_keys( $events ),
			'keys'   => false,
			'active' => true,
		);
		?>
		<h2 id="cls-webhooks"><?php esc_html_e( 'Webhooks', 'cielo-license-server' ); ?></h2>
		<?php
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only shows the result of a checked form.
		if ( isset( $_GET['cls_webhooks_saved'] ) ) {
			$bad = 'bad' === $_GET['cls_webhooks_saved'];
			echo '<div class="notice ' . ( $bad ? 'notice-warning' : 'notice-success' ) . ' inline"><p>' . esc_html( $bad ? __( 'Saved, but an address was not taken: use an https address on the public internet.', 'cielo-license-server' ) : __( 'Webhooks saved.', 'cielo-license-server' ) ) . '</p></div>';
		}
		if ( isset( $_GET['cls_webhook_test'] ) ) {
			$sent = '1' === $_GET['cls_webhook_test'];
			echo '<div class="notice ' . ( $sent ? 'notice-success' : 'notice-error' ) . ' inline"><p>' . esc_html( $sent ? __( 'The test was delivered.', 'cielo-license-server' ) : __( 'The test was not delivered; see Deliveries below.', 'cielo-license-server' ) ) . '</p></div>';
		}
		// phpcs:enable
		?>
		<p><?php esc_html_e( 'Tell your other systems (a CRM, help desk or spreadsheet) when licenses change. Each address gets a JSON POST, signed with its own secret in the X-Cielo-Signature header (see docs/API.md), and is retried for about 15 hours if it does not answer with 2xx. License keys are left out unless you tick Include license keys.', 'cielo-license-server' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-cls-watch>
			<input type="hidden" name="action" value="cls_webhooks">
			<?php wp_nonce_field( 'cls_webhooks', 'cls_nonce' ); ?>
			<?php foreach ( $rows as $hook_id => $hook ) : ?>
				<?php $name = '' === $hook_id ? 'new' : $hook_id; ?>
				<details class="cls-card cls-cards"<?php echo '' !== $hook_id ? ' open' : ''; ?>>
					<summary><strong><?php echo '' === $hook_id ? esc_html__( 'Add an address', 'cielo-license-server' ) : esc_html( $hook['url'] ); ?></strong>
					<?php echo '' !== $hook_id && empty( $hook['active'] ) ? esc_html__( '(off)', 'cielo-license-server' ) : ''; ?></summary>
					<p><label><?php esc_html_e( 'Address (https)', 'cielo-license-server' ); ?><br>
						<input type="url" name="cls_webhooks[<?php echo esc_attr( $name ); ?>][url]" value="<?php echo esc_attr( $hook['url'] ); ?>" class="large-text" placeholder="https://"></label></p>
					<fieldset><legend><?php esc_html_e( 'Events', 'cielo-license-server' ); ?></legend>
					<?php foreach ( $events as $event => $label ) : ?>
						<label style="display:block"><input type="checkbox" name="cls_webhooks[<?php echo esc_attr( $name ); ?>][events][]" value="<?php echo esc_attr( $event ); ?>" <?php checked( in_array( $event, (array) $hook['events'], true ) ); ?>> <?php echo esc_html( $label ); ?> <code><?php echo esc_html( $event ); ?></code></label>
					<?php endforeach; ?>
					</fieldset>
					<p><label><input type="checkbox" name="cls_webhooks[<?php echo esc_attr( $name ); ?>][keys]" value="1" <?php checked( ! empty( $hook['keys'] ) ); ?>> <?php esc_html_e( 'Include license keys', 'cielo-license-server' ); ?></label>
					<label style="margin-left:1em"><input type="checkbox" name="cls_webhooks[<?php echo esc_attr( $name ); ?>][active]" value="1" <?php checked( ! empty( $hook['active'] ) ); ?>> <?php esc_html_e( 'On', 'cielo-license-server' ); ?></label></p>
					<?php if ( '' !== $hook_id ) : ?>
						<p><?php esc_html_e( 'Secret', 'cielo-license-server' ); ?>: <code class="cls-secret"><?php echo esc_html( $hook['secret'] ); ?></code>
						<label style="margin-left:1em"><input type="checkbox" name="cls_webhooks[<?php echo esc_attr( $name ); ?>][new_secret]" value="1"> <?php esc_html_e( 'Make a new secret', 'cielo-license-server' ); ?></label>
						<label style="margin-left:1em"><input type="checkbox" name="cls_webhooks[<?php echo esc_attr( $name ); ?>][remove]" value="1"> <?php esc_html_e( 'Remove this address', 'cielo-license-server' ); ?></label></p>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'A secret is made when you save. Copy it into the receiving system to check signatures.', 'cielo-license-server' ); ?></p>
					<?php endif; ?>
				</details>
			<?php endforeach; ?>
			<div class="cls-savebar"><?php submit_button( __( 'Save webhooks', 'cielo-license-server' ), 'primary', 'submit', false ); ?> <span class="cls-unsaved" role="status"></span></div>
		</form>
		<?php foreach ( $hooks as $hook_id => $hook ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:1em">
				<input type="hidden" name="action" value="cls_webhook_test">
				<input type="hidden" name="hook" value="<?php echo esc_attr( $hook_id ); ?>">
				<?php wp_nonce_field( 'cls_webhook_test', 'cls_nonce' ); ?>
				<?php /* translators: %s: webhook address */ submit_button( sprintf( __( 'Send a test to %s', 'cielo-license-server' ), wp_parse_url( $hook['url'], PHP_URL_HOST ) ), 'secondary', 'submit', false ); ?>
			</form>
		<?php endforeach; ?>
		<h2><?php esc_html_e( 'Deliveries', 'cielo-license-server' ); ?></h2>
		<p class="description">
		<?php
		/* translators: %d: days */
		echo esc_html( sprintf( __( 'The last 50 deliveries and their result. Kept for %d days.', 'cielo-license-server' ), CLS_WEBHOOK_LOG_DAYS ) );
		?>
		</p>
		<table class="widefat striped" style="max-width:70em">
			<thead><tr><th><?php esc_html_e( 'When', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Address', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Event', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'License', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Result', 'cielo-license-server' ); ?></th></tr></thead>
			<tbody>
			<?php
			$log = self::log();
			if ( ! $log ) {
				echo '<tr><td colspan="5">' . esc_html__( 'None yet.', 'cielo-license-server' ) . '</td></tr>';
			}
			foreach ( $log as $row ) {
				$where = isset( $hooks[ $row->hook ] ) ? wp_parse_url( $hooks[ $row->hook ]['url'], PHP_URL_HOST ) : __( '(removed)', 'cielo-license-server' );
				if ( 'sent' === $row->status ) {
					/* translators: 1: HTTP code, 2: attempts */
					$result = sprintf( __( 'Sent (HTTP %1$d, attempt %2$d)', 'cielo-license-server' ), $row->code, $row->attempts );
				} elseif ( 'pending' === $row->status ) {
					/* translators: 1: last error, 2: time of the next try */
					$result = $row->attempts ? sprintf( __( 'Failed (%1$s); next try %2$s', 'cielo-license-server' ), $row->message, wp_date( get_option( 'time_format' ), (int) $row->next_at ) ) : __( 'Waiting to be sent', 'cielo-license-server' );
				} else {
					/* translators: %s: last error */
					$result = sprintf( __( 'Gave up: %s', 'cielo-license-server' ), $row->message );
				}
				echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $row->created ) ) . '</td><td>' . esc_html( (string) $where ) . '</td><td><code>' . esc_html( $row->event ) . '</code></td><td>' . ( $row->license_id ? '<a href="' . esc_url( (string) get_edit_post_link( (int) $row->license_id ) ) . '">#' . (int) $row->license_id . '</a>' : '' ) . '</td><td>' . esc_html( $result ) . '</td></tr>';
			}
			?>
			</tbody>
		</table>
		<?php
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_webhooks', 'cls_nonce' );
		$posted = isset( $_POST['cls_webhooks'] ) && is_array( $_POST['cls_webhooks'] ) ? wp_unslash( $_POST['cls_webhooks'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned field by field below.
		$hooks  = self::hooks();
		$out    = array();
		$bad    = 0;
		foreach ( $posted as $hook_id => $row ) {
			$hook_id = (string) $hook_id;
			if ( ! is_array( $row ) || ( 'new' !== $hook_id && ! isset( $hooks[ $hook_id ] ) ) || ! empty( $row['remove'] ) ) {
				continue;
			}
			$url = esc_url_raw( trim( isset( $row['url'] ) ? (string) $row['url'] : '' ) );
			if ( '' === $url && 'new' === $hook_id ) {
				continue;
			}
			if ( ! self::valid_url( $url ) ) {
				++$bad;
				if ( 'new' === $hook_id ) {
					continue;
				}
				$url = $hooks[ $hook_id ]['url'];
			}
			$id          = 'new' === $hook_id ? 'wh_' . strtolower( wp_generate_password( 8, false ) ) : $hook_id;
			$out[ $id ] = array(
				'url'    => $url,
				'secret' => 'new' === $hook_id || ! empty( $row['new_secret'] ) ? 'whsec_' . wp_generate_password( 32, false ) : $hooks[ $hook_id ]['secret'],
				'events' => array_values( array_intersect( array_keys( self::events() ), isset( $row['events'] ) ? (array) $row['events'] : array() ) ),
				'keys'   => ! empty( $row['keys'] ),
				'active' => ! empty( $row['active'] ),
			);
		}
		update_option( 'cls_webhooks', $out, false );
		wp_safe_redirect( admin_url( 'edit.php?post_type=cielo_license&page=cls-settings&tab=webhooks&cls_webhooks_saved=' . ( $bad ? 'bad' : '1' ) . '#cls-webhooks' ) );
		exit;
	}

	/** Sends a test delivery (event "ping") at once, and shows the result. */
	public static function test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_webhook_test', 'cls_nonce' );
		$hook_id = isset( $_POST['hook'] ) ? sanitize_key( wp_unslash( $_POST['hook'] ) ) : '';
		$hooks   = self::hooks();
		$ok      = false;
		if ( isset( $hooks[ $hook_id ] ) ) {
			global $wpdb;
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
				self::table(),
				array(
					'hook'    => $hook_id,
					'event'   => 'ping',
					'body'    => '',
					'created' => time(),
					'status'  => 'pending',
				)
			);
			$id   = (int) $wpdb->insert_id;
			$body = self::body( $id, 'ping', 0, array( 'message' => 'Test from Licenses > Settings > Webhooks.' ), false );
			$wpdb->update( self::table(), array( 'body' => $body ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
			$hook           = $hooks[ $hook_id ];
			$hook['active'] = true;
			$ok             = self::deliver( $row, $hook );
			if ( ! $ok ) {
				// A test is not retried.
				$wpdb->update( self::table(), array( 'status' => 'failed' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			}
		}
		wp_safe_redirect( admin_url( 'edit.php?post_type=cielo_license&page=cls-settings&tab=webhooks&cls_webhook_test=' . ( $ok ? '1' : '0' ) . '#cls-webhooks' ) );
		exit;
	}
}
