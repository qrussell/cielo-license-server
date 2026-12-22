<?php
/**
 * Renewal reminders: once a day, licenses whose updates end in 30 days or in 7
 * days get an email to their owner with a renew link. Licenses > Settings chooses
 * which: paid licenses only (default), every dated license, or none. Each
 * reminder goes once per end date, so a renewed license is reminded again before
 * its new end date.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Reminders {

	/** Days before the end date when a reminder goes out. */
	const DAYS = array( 7, 30 ); // Smallest first: the nearest due reminder wins.

	/** Most reminders sent in one run; the rest go on the next run. */
	const BATCH = 100;

	public static function init() {
		add_action( 'cls_renewal_reminders', array( __CLASS__, 'run' ) );
		add_action( 'cls_license_ends', array( __CLASS__, 'ended' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/** Days back that ended() looks, so a site's first run does not announce every old end. */
	const ENDED_DAYS = 7;

	/**
	 * Daily: fires cls_license_ended once for each license whose end date passed
	 * in the last ENDED_DAYS days (active, not revoked). Returns how many.
	 *
	 * @param int $now Unix time (for tests).
	 */
	public static function ended( $now = 0 ) {
		if ( CLS_Backup::on() ) {
			return 0; // The master says so.
		}
		$now   = $now ? (int) $now : time();
		$ids   = get_posts(
			array(
				'post_type'      => 'cielo_license',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 500,
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Once a day.
					array(
						'key'     => '_license_expires',
						'value'   => array( gmdate( 'Y-m-d', $now - self::ENDED_DAYS * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $now - DAY_IN_SECONDS ) ),
						'compare' => 'BETWEEN',
						'type'    => 'CHAR',
					),
				),
			)
		);
		$count = 0;
		foreach ( $ids as $id ) {
			$license = cls_license( $id );
			if ( 'revoked' === $license['status'] || ! cls_is_past( $license['expires'] ) || get_post_meta( $id, '_license_ended_on', true ) === $license['expires'] ) {
				continue;
			}
			update_post_meta( $id, '_license_ended_on', $license['expires'] );
			/**
			 * Fires once when a license's end date has passed (checked daily).
			 *
			 * @param int    $id      The license.
			 * @param string $expires Its end date (Y-m-d).
			 */
			do_action( 'cls_license_ended', (int) $id, $license['expires'] );
			++$count;
		}
		return $count;
	}

	/** Which licenses get reminders: paid (default), all, off. */
	public static function setting() {
		$value = (string) get_option( 'cls_reminders', 'paid' );
		return in_array( $value, array( 'paid', 'all', 'off' ), true ) ? $value : 'paid';
	}

	/** Choices for the setting. */
	public static function choices() {
		return array(
			'paid' => __( 'Paid licenses (default)', 'cielo-license-server' ),
			'all'  => __( 'Every license with an end date, free ones too', 'cielo-license-server' ),
			'off'  => __( 'Off', 'cielo-license-server' ),
		);
	}

	/** A daily run while reminders are on. */
	public static function schedule() {
		if ( ! wp_next_scheduled( 'cls_license_ends' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cls_license_ends' );
		}
		$next = wp_next_scheduled( 'cls_renewal_reminders' );
		if ( 'off' !== self::setting() && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cls_renewal_reminders' );
		} elseif ( 'off' === self::setting() && $next ) {
			wp_clear_scheduled_hook( 'cls_renewal_reminders' );
		}
	}

	/**
	 * Sends the reminders that are due. Returns how many were sent.
	 *
	 * @param int $now Unix time (for tests).
	 */
	public static function run( $now = 0 ) {
		$setting = self::setting();
		if ( 'off' === $setting || CLS_Backup::on() ) {
			return 0;
		}
		$now   = $now ? (int) $now : time();
		$today = gmdate( 'Y-m-d', $now );
		$last  = gmdate( 'Y-m-d', $now + max( self::DAYS ) * DAY_IN_SECONDS );
		$ids   = get_posts(
			array(
				'post_type'      => 'cielo_license',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 1000,
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Once a day.
					array(
						'key'     => '_license_expires',
						'value'   => array( $today, $last ),
						'compare' => 'BETWEEN',
						'type'    => 'CHAR',
					),
				),
			)
		);
		$sent = 0;
		foreach ( $ids as $id ) {
			if ( $sent >= self::BATCH ) {
				wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'cls_renewal_reminders' );
				break;
			}
			$license = cls_license( $id );
			if ( 'active' !== $license['status'] || '' === $license['email'] || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $license['expires'] ) ) {
				continue;
			}
			if ( 'paid' === $setting && 'paid' !== $license['kind'] ) {
				continue;
			}
			$days_left = (int) floor( ( strtotime( $license['expires'] . ' 23:59:59 UTC' ) - $now ) / DAY_IN_SECONDS );
			$done      = get_post_meta( $id, '_license_reminded', true );
			$done      = is_array( $done ) ? $done : array();
			foreach ( self::DAYS as $days ) {
				// The nearest reminder that is due and not sent yet for this end date.
				$mark = $license['expires'] . '|' . $days;
				if ( $days_left > $days || in_array( $mark, $done, true ) ) {
					continue;
				}
				// Mark both when the 30-day one is skipped (a license made 10 days before its end).
				foreach ( self::DAYS as $other ) {
					if ( $other >= $days ) {
						$done[] = $license['expires'] . '|' . $other;
					}
				}
				update_post_meta( $id, '_license_reminded', array_values( array_unique( array_slice( $done, -10 ) ) ) );
				if ( self::send( $license, max( 0, $days_left ) ) ) {
					cls_log( $id, 'reminded' );
					++$sent;
				}
				break;
			}
		}
		return $sent;
	}

	/**
	 * Where to renew: the shop that sold it, the plan's or product's Buy page, else My licenses.
	 *
	 * @param array $license From cls_license().
	 */
	public static function renew_url( $license ) {
		$shop = CLS_Nodes::shop_url( $license['id'] );
		if ( '' !== $shop ) {
			return $shop;
		}
		$product = cls_product( $license['plugin'] );
		return $product && '' !== $product['buy_url'] ? $product['buy_url'] : cls_account_url();
	}

	/**
	 * The reminder email.
	 *
	 * @param array $license   From cls_license().
	 * @param int   $days_left Whole days until the end date.
	 */
	public static function send( $license, $days_left ) {
		$product = cls_product( $license['plugin'] );
		$name    = $product ? $product['name'] : $license['plugin'];
		$store   = cls_store_name();
		$lines   = array(
			/* translators: 1: plugin name, 2: date, 3: days */
			sprintf( _n( 'Your %1$s license gets updates through %2$s, %3$d day from now.', 'Your %1$s license gets updates through %2$s, %3$d days from now.', $days_left, 'cielo-license-server' ), $name, $license['expires'], $days_left ),
			'',
			__( 'The plugin keeps working after that day; only updates stop.', 'cielo-license-server' ),
			/* translators: %s: renew address */
			sprintf( __( 'To keep getting updates, renew here (your key stays the same): %s', 'cielo-license-server' ), self::renew_url( $license ) ),
			__( 'If it renews automatically, there is nothing to do.', 'cielo-license-server' ),
			'',
			/* translators: %s: last characters of the key */
			sprintf( __( 'Key ending in: %s', 'cielo-license-server' ), substr( $license['key'], -4 ) ),
			/* translators: %s: My licenses address */
			sprintf( __( 'Your licenses: %s', 'cielo-license-server' ), cls_account_url() ),
		);
		/* translators: 1: plugin name, 2: store name */
		$subject = sprintf( __( 'Your %1$s license from %2$s: updates end soon', 'cielo-license-server' ), $name, $store );
		/**
		 * Filters a renewal reminder before it is sent.
		 *
		 * @param array $mail    { to, subject, lines }.
		 * @param array $license The license.
		 */
		$vars = array(
			'product'     => $name,
			'store'       => $store,
			'expires'     => $license['expires'],
			'days'        => $days_left,
			'renew_url'   => self::renew_url( $license ),
			'key_end'     => substr( $license['key'], -4 ),
			'account_url' => cls_account_url(),
		);
		$text = CLS_Emails::render( 'reminder', $subject, implode( "\n", $lines ), $vars );
		$mail = apply_filters(
			'cls_renewal_reminder',
			array(
				'to'      => $license['email'],
				'subject' => $text['subject'],
				'lines'   => explode( "\n", $text['body'] ),
			),
			$license
		);
		$ok = (bool) wp_mail( $mail['to'], $mail['subject'], implode( "\n", (array) $mail['lines'] ) );
		CLS_Emails::log( 'reminder', $mail['to'], $ok, $text['custom'] );
		return $ok;
	}
}
