<?php
/**
 * WordPress privacy tools (Tools > Export / Erase Personal Data) for licenses
 * and news consent.
 *
 * Export: every license with the person's email or owned by their account, with
 * its key, plugin, kind, status, end date, sites and history, plus news consent.
 * Erase: frees the sites, removes the email, owner, history and last checks from
 * those licenses (the license record stays, for orders and accounting, and can no
 * longer be activated) and deletes news consent.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Privacy {

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['cielo-license-server'] = array(
			'exporter_friendly_name' => __( 'Licenses', 'cielo-license-server' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['cielo-license-server'] = array(
			'eraser_friendly_name' => __( 'Licenses', 'cielo-license-server' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/** Licenses for an email (by license email or by the account with it). */
	private static function licenses_for( $email ) {
		$email = strtolower( (string) $email );
		$user  = get_user_by( 'email', $email );
		if ( $user ) {
			return cls_user_licenses( $user );
		}
		$ids = get_posts(
			array(
				'post_type'      => 'cielo_license',
				'post_status'    => 'any',
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'meta_key'       => '_license_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Privacy requests are rare.
				'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Privacy requests are rare.
			)
		);
		return array_map( 'cls_license', $ids );
	}

	public static function export( $email, $page = 1 ) {
		$items = array();
		foreach ( self::licenses_for( $email ) as $license ) {
			$history = array();
			foreach ( cls_license_log( $license['id'] ) as $entry ) {
				$history[] = gmdate( 'Y-m-d H:i', (int) $entry['t'] ) . ' UTC ' . $entry['event'] . ( $entry['domain'] ? ' ' . $entry['domain'] : '' );
			}
			$checks = array();
			foreach ( cls_license_seen( $license['id'] ) as $domain => $entry ) {
				$checks[] = $domain . ': ' . gmdate( 'Y-m-d H:i', $entry['t'] ) . ' UTC' . ( $entry['version'] ? ' ' . $entry['plugin'] . ' ' . $entry['version'] : '' ) . ( $entry['host'] ? ' via ' . $entry['host'] : '' );
			}
			$items[] = array(
				'group_id'    => 'cielo-licenses',
				'group_label' => __( 'Licenses', 'cielo-license-server' ),
				'item_id'     => 'cielo-license-' . $license['id'],
				'data'        => array(
					array( 'name' => __( 'License key', 'cielo-license-server' ), 'value' => $license['key'] ),
					array( 'name' => __( 'Email', 'cielo-license-server' ), 'value' => $license['email'] ),
					array( 'name' => __( 'Plugin', 'cielo-license-server' ), 'value' => $license['plugin'] ),
					array( 'name' => __( 'Kind', 'cielo-license-server' ), 'value' => $license['kind'] ),
					array( 'name' => __( 'Status', 'cielo-license-server' ), 'value' => $license['status'] ),
					array( 'name' => __( 'Updates', 'cielo-license-server' ), 'value' => cls_expiry_text( $license['expires'] ) ),
					array( 'name' => __( 'Active on', 'cielo-license-server' ), 'value' => implode( ', ', $license['domains'] ) ),
					array( 'name' => __( 'Last check per site', 'cielo-license-server' ), 'value' => implode( "\n", $checks ) ),
					array( 'name' => __( 'History', 'cielo-license-server' ), 'value' => implode( "\n", $history ) ),
					array( 'name' => __( 'Offline keys', 'cielo-license-server' ), 'value' => implode( "\n", array_column( CLS_Offline::all( $license['id'] ), 'offline_key' ) ) ),
					array( 'name' => __( 'Internal notes', 'cielo-license-server' ), 'value' => (string) get_post_meta( $license['id'], '_license_notes', true ) ),
				),
			);
		}
		// The last system report of each site where one of these licenses is active.
		foreach ( self::licenses_for( $email ) as $license ) {
			foreach ( $license['domains'] as $domain ) {
				foreach ( cls_reports( 1, $domain ) as $r ) {
					$items[] = array(
						'group_id'    => 'cielo-license-reports',
						'group_label' => __( 'System reports', 'cielo-license-server' ),
						'item_id'     => 'cielo-license-report-' . md5( $domain ),
						'data'        => array(
							array( 'name' => __( 'Site', 'cielo-license-server' ), 'value' => $domain ),
							array( 'name' => __( 'When', 'cielo-license-server' ), 'value' => gmdate( 'Y-m-d H:i', $r['seen'] ) . ' UTC' ),
							array( 'name' => __( 'Report', 'cielo-license-server' ), 'value' => wp_json_encode( array( 'level' => $r['level'], 'wp' => $r['wp'], 'php' => $r['php'], 'env' => $r['env'], 'products' => $r['products'] ) ) ),
						),
					);
				}
			}
		}
		// What those sites downloaded from the library.
		foreach ( self::licenses_for( $email ) as $license ) {
			foreach ( $license['domains'] as $domain ) {
				foreach ( CLS_Library::downloads_of( $domain ) as $d ) {
					$items[] = array(
						'group_id'    => 'cielo-license-library',
						'group_label' => __( 'Library downloads', 'cielo-license-server' ),
						'item_id'     => 'cielo-license-library-' . md5( $domain . $d['plugin'] . $d['slug'] . $d['version'] ),
						'data'        => array(
							array( 'name' => __( 'Site', 'cielo-license-server' ), 'value' => $domain ),
							array( 'name' => __( 'Item', 'cielo-license-server' ), 'value' => $d['title'] . ' ' . $d['version'] ),
							array( 'name' => __( 'Downloads', 'cielo-license-server' ), 'value' => $d['times'] ),
							array( 'name' => __( 'Last download', 'cielo-license-server' ), 'value' => gmdate( 'Y-m-d H:i', (int) $d['last'] ) . ' UTC' ),
						),
					);
				}
			}
		}
		// Emails sent to this address (the email log; no text is kept).
		foreach ( CLS_Emails::entries_for( $email ) as $n => $entry ) {
			$items[] = array(
				'group_id'    => 'cielo-license-emails',
				'group_label' => __( 'Emails sent', 'cielo-license-server' ),
				'item_id'     => 'cielo-license-email-' . $n,
				'data'        => array(
					array( 'name' => __( 'When', 'cielo-license-server' ), 'value' => gmdate( 'Y-m-d H:i', (int) $entry['at'] ) . ' UTC' ),
					array( 'name' => __( 'Email', 'cielo-license-server' ), 'value' => $entry['template'] ),
				),
			);
		}
		// What administrators changed on these licenses (the audit log).
		$items = array_merge( $items, CLS_Audit::export_items( wp_list_pluck( self::licenses_for( $email ), 'id' ) ) );
		// News consent: on the license since 1.4.2 (free licenses have no account), on the account before.
		$user      = get_user_by( 'email', $email );
		$consents  = array();
		$from_user = $user ? get_user_meta( $user->ID, 'cls_news_consent', true ) : '';
		if ( is_array( $from_user ) && ! empty( $from_user['granted'] ) ) {
			$consents[ 'user-' . $user->ID ] = $from_user;
		}
		foreach ( self::licenses_for( $email ) as $license ) {
			$on_license = get_post_meta( $license['id'], '_license_news_consent', true );
			if ( is_array( $on_license ) && ! empty( $on_license['granted'] ) ) {
				$consents[ 'license-' . $license['id'] ] = $on_license;
			}
		}
		// Credit from plan changes, and its history.
		$credit = $user ? get_user_meta( $user->ID, 'cls_credit_log', true ) : '';
		if ( is_array( $credit ) && $credit ) {
			$lines = array();
			foreach ( $credit as $entry ) {
				$lines[] = gmdate( 'Y-m-d H:i', $entry['at'] ) . ' UTC: ' . $entry['amount'] . ' (' . $entry['why'] . ')';
			}
			$items[] = array(
				'group_id'    => 'cielo-license-credit',
				'group_label' => __( 'License credit', 'cielo-license-server' ),
				'item_id'     => 'cielo-license-credit-' . $user->ID,
				'data'        => array(
					array( 'name' => __( 'Credit', 'cielo-license-server' ), 'value' => (string) CLS_Switch::balance( $user->ID ) ),
					array( 'name' => __( 'History', 'cielo-license-server' ), 'value' => implode( "\n", $lines ) ),
				),
			);
		}
		foreach ( $consents as $key => $consent ) {
			$items[] = array(
				'group_id'    => 'cielo-license-consent',
				'group_label' => __( 'News by email', 'cielo-license-server' ),
				'item_id'     => 'cielo-license-consent-' . $key,
				'data'        => array(
					array( 'name' => __( 'Agreed to', 'cielo-license-server' ), 'value' => isset( $consent['text'] ) ? $consent['text'] : '' ),
					array( 'name' => __( 'When', 'cielo-license-server' ), 'value' => isset( $consent['at'] ) ? $consent['at'] : '' ),
				),
			);
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	public static function erase( $email, $page = 1 ) {
		$removed = false;
		foreach ( self::licenses_for( $email ) as $license ) {
			foreach ( $license['domains'] as $domain ) {
				cls_remove_domain( $license['id'], $domain, 'erased' );
				cls_forget_report( $domain );
				CLS_Trends::forget( $domain );
				CLS_Product_Terms::forget( $domain );
				CLS_Library::forget( $domain );
			}
			update_post_meta( $license['id'], '_license_email', '' );
			delete_post_meta( $license['id'], '_license_log' );
			delete_post_meta( $license['id'], '_license_seen' );
			delete_post_meta( $license['id'], '_license_news_consent' );
			delete_post_meta( $license['id'], '_license_notes' );
			delete_post_meta( $license['id'], '_license_offline' );
			CLS_Audit::erase_details( array( $license['id'] ) );
			CLS_Webhooks::erase( array( $license['id'] ) );
			cls_log( $license['id'], 'erased' );
			wp_update_post(
				array(
					'ID'          => $license['id'],
					'post_author' => 0,
					/* translators: %d: license id */
					'post_title'  => sprintf( __( 'Erased license #%d', 'cielo-license-server' ), $license['id'] ),
				)
			);
			$removed = true;
		}
		if ( CLS_Emails::erase( $email ) ) {
			$removed = true;
		}
		$user = get_user_by( 'email', $email );
		if ( $user && get_user_meta( $user->ID, 'cls_news_consent', true ) ) {
			delete_user_meta( $user->ID, 'cls_news_consent' );
			$removed = true;
		}
		if ( $user && get_user_meta( $user->ID, 'cls_credit_log', true ) ) {
			foreach ( array( 'cls_credit', 'cls_credit_log', 'cls_credit_order' ) as $key ) {
				delete_user_meta( $user->ID, $key );
			}
			$removed = true;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/** For a shop that sells another server's licenses: what goes there. */
	private static function shop_text() {
		if ( 'shop' !== CLS_Node::role() ) {
			return '';
		}
		/* translators: %s: address */
		return ' ' . sprintf( __( 'When you buy a license here, we send your email address, the order number, the plan and the amount to the license server at %s, which makes your license and keeps it.', 'cielo-license-server' ), CLS_Node::master()['home'] );
	}

	/** Suggested text for the site's privacy policy (Settings > Privacy). */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Cielo License Server', 'cielo-license-server' ),
			wp_kses_post( wpautop( sprintf( /* translators: 1: days, 2: days, 3: days, 4: days */ __( 'When you get a license we keep your email address, your license key, the plugin it is for, its end date, and the web addresses (domains) of the sites where you activate it, with the time of each activation and the last time each site checked its license. We do not keep IP addresses. Sites that use a license send us its key, your email, the site\'s domain, the plugin and its version, about twice a day. Sites that run one of our plugins without a license send only the site\'s domain, the plugin and its version when they check for updates, about twice a day; we keep these, with the time of the last check, to count how many sites use each plugin. A plugin also tells us when it is turned off or deleted on a site. With the same check, our plugins send a system report so we can reproduce problems: whether the plugin is active and licensed, and the WordPress and PHP versions, always; and, unless the site\'s administrator chose "Send only the minimum" in the plugin\'s License box, the web server and database versions, memory limits, language, whether it is a multisite, the theme and parent theme, and the other active plugins with their versions. The report holds no names, email addresses, users or content. We keep the last report per site and delete these records %1$d days after a site\'s last check. The site\'s domain and the day it first used the plugin are kept for %4$d days after its last check, so that a free trial does not start again and the site keeps the terms it started with. We note which templates and add-ons a site downloaded, and when. If you change plans we keep the credit for your unused time on your account, with when and why it changed. If you tick the news box we keep the text you agreed to and when. We log the emails we send you (when, and which kind of email, not the text) for %2$d days. If we pass license changes on to our other systems (webhooks), we keep a copy of what was sent for %3$d days. You can ask us to export or erase this data.', 'cielo-license-server' ), CLS_UNLICENSED_KEEP_DAYS, CLS_MAIL_LOG_DAYS, CLS_WEBHOOK_LOG_DAYS, CLS_Product_Terms::KEEP_DAYS ) . self::shop_text() ) )
		);
	}
}
