<?php
/**
 * A product's terms over time: what sites get without a license, the free
 * trial, what happens when a license or trial ends, and since when.
 *
 * Settings > Products holds the newest terms of each product (the FIELDS below,
 * in cls_products). A change normally applies to every site at once. When the
 * administrator saves it for new installs only, or from a later day, the
 * option cls_product_terms also keeps the earlier terms, and each site gets the
 * ones that apply to it:
 *
 *   [slug] => {
 *     trial_from: since when the product has a trial (Unix time, 0 = always),
 *     versions:   [ { from, scope: all|new, trial_from, values: {FIELDS} }, … ]
 *   }
 *
 * oldest first. A version applies once `from` has come, to every site ("all")
 * or to sites first seen on or after `from` ("new"); the last one that applies
 * wins. No versions means the product's own fields apply to every site.
 *
 * When a site was first seen is kept in the table cls_installs, for sites with
 * and without a license. A license made earlier counts from the day it was
 * made, so moving it to a new site keeps the terms it came with.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Product_Terms {

	const OPTION = 'cls_product_terms';

	/** The product fields that are its terms. */
	const FIELDS = array( 'features', 'unlicensed', 'free_features', 'trial_days', 'grace_days', 'ended', 'usage_terms' );

	/** An install not heard from for this many days is forgotten. */
	const KEEP_DAYS = 400;

	/** @var array How the next save of a product applies: slug => { scope, from }. */
	private static $plans = array();

	public static function init() {
		add_action( 'update_option_cls_products', array( __CLASS__, 'products_saved' ), 10, 2 );
		add_action( 'cls_trends_snapshot', array( __CLASS__, 'purge' ), 20 );
	}

	/* ---------- Choices ---------- */

	/** What the plugin does once a license or trial has ended. */
	public static function ended_choices() {
		return array(
			'same' => __( 'The same as without a license', 'cielo-license-server' ),
			'full' => __( 'Keep working fully', 'cielo-license-server' ),
			'stop' => __( 'Stop working', 'cielo-license-server' ),
		);
	}

	public static function clean_ended( $value ) {
		return is_string( $value ) && isset( self::ended_choices()[ $value ] ) ? $value : 'same';
	}

	/** Trial length in days, 0 to 365. */
	public static function clean_days( $value ) {
		return is_scalar( $value ) ? min( 365, max( 0, (int) $value ) ) : 0;
	}

	/** The usage terms shown in the plugin: plain text, up to 1000 characters. */
	public static function clean_text( $value ) {
		return is_scalar( $value ) ? trim( mb_substr( sanitize_textarea_field( (string) $value ), 0, 1000 ) ) : '';
	}

	/**
	 * The license types offered as a shortcut on the product card: each only
	 * fills in the fields named here.
	 *
	 * @return array<string, array{0: string, 1: string, 2: array}>
	 */
	public static function presets() {
		return array(
			'optional' => array( __( 'License optional', 'cielo-license-server' ), __( 'everything works and updates without a license.', 'cielo-license-server' ), array( 'features' => 'full', 'unlicensed' => 'update', 'trial_days' => 0, 'ended' => 'same' ) ),
			'updates'  => array( __( 'License for updates', 'cielo-license-server' ), __( 'everything works; new versions need a license.', 'cielo-license-server' ), array( 'features' => 'full', 'unlicensed' => 'notify', 'trial_days' => 0, 'ended' => 'same' ) ),
			'premium'  => array( __( 'Free plugin, paid features', 'cielo-license-server' ), __( 'the plugin works and updates; its premium features need a license.', 'cielo-license-server' ), array( 'features' => 'licensed', 'unlicensed' => 'update', 'trial_days' => 0, 'ended' => 'same' ) ),
			'trial'    => array( __( 'Free trial, then a license', 'cielo-license-server' ), __( 'premium features work for the trial, then need a license.', 'cielo-license-server' ), array( 'features' => 'licensed', 'unlicensed' => 'update', 'trial_days' => 14, 'ended' => 'same' ) ),
		);
	}

	/** Which license type a product's fields amount to, or 'custom'. */
	public static function preset_of( $product ) {
		$now = self::pick( $product );
		foreach ( self::presets() as $key => $preset ) {
			$want = $preset[2];
			if ( 'trial' === $key && $now['trial_days'] > 0 ) {
				$want['trial_days'] = $now['trial_days']; // Any length.
			}
			if ( array_intersect_key( $now, $want ) == $want ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- The order of keys does not matter.
				return $key;
			}
		}
		return 'custom';
	}

	/** A product's terms fields, cleaned. */
	public static function pick( $product ) {
		$product = is_array( $product ) ? $product : array();
		$get     = function ( $key ) use ( $product ) {
			return isset( $product[ $key ] ) ? $product[ $key ] : '';
		};
		return array(
			'features'      => cls_clean_features( $get( 'features' ) ),
			'unlicensed'    => cls_clean_unlicensed( $get( 'unlicensed' ) ),
			'free_features' => implode( ', ', cls_clean_feature_keys( $get( 'free_features' ) ) ),
			'trial_days'    => self::clean_days( $get( 'trial_days' ) ),
			'grace_days'    => self::clean_days( $get( 'grace_days' ) ),
			'ended'         => self::clean_ended( $get( 'ended' ) ),
			'usage_terms'   => self::clean_text( $get( 'usage_terms' ) ),
		);
	}

	/* ---------- Saving a change ---------- */

	/**
	 * Says how the next save of a product's terms applies. Without this call a
	 * change applies to every site at once.
	 *
	 * @param string $slug  Product slug.
	 * @param string $scope "all" or "new" (sites first seen from then on).
	 * @param int    $from  Unix time it starts, 0 or past for now.
	 */
	public static function plan( $slug, $scope, $from = 0 ) {
		self::$plans[ $slug ] = array(
			'scope' => 'new' === $scope ? 'new' : 'all',
			'from'  => (int) $from,
		);
	}

	/** After cls_products was saved: records what changed in each product's terms. */
	public static function products_saved( $old, $new ) {
		$old    = is_array( $old ) ? $old : array();
		$new    = is_array( $new ) ? $new : array();
		$all    = self::all();
		$before = $all;
		foreach ( array_diff_key( $all, $new ) as $slug => $gone ) {
			unset( $all[ $slug ] );
		}
		foreach ( $new as $slug => $product ) {
			if ( ! isset( $old[ $slug ] ) ) {
				continue; // A new product has no earlier terms.
			}
			$was  = self::pick( $old[ $slug ] );
			$is   = self::pick( $product );
			$plan = isset( self::$plans[ $slug ] ) ? self::$plans[ $slug ] : array( 'scope' => 'all', 'from' => 0 );
			if ( $was !== $is ) {
				$all[ $slug ] = self::changed( isset( $all[ $slug ] ) ? $all[ $slug ] : array(), $was, $is, $plan['scope'], $plan['from'] );
			}
		}
		self::$plans = array();
		if ( $all !== $before ) {
			update_option( self::OPTION, $all );
		}
	}

	/** Gives every site the product's own terms from now on. */
	public static function same_for_all( $slug ) {
		$all = self::all();
		if ( ! empty( $all[ $slug ]['versions'] ) ) {
			$product                   = cls_product( $slug );
			$old                       = $all[ $slug ]['versions'][0]['values'];
			$had                       = 'licensed' === $old['features'] && $old['trial_days'] > 0;
			$has                       = $product && 'licensed' === $product['features'] && $product['trial_days'] > 0;
			$all[ $slug ]['versions']  = array();
			$all[ $slug ]['trial_from'] = $has && ! $had ? time() : (int) $all[ $slug ]['trial_from'];
			update_option( self::OPTION, $all );
		}
	}

	/** A product's entry after its terms changed from $was to $is. */
	private static function changed( array $entry, array $was, array $is, $scope, $from ) {
		$now        = time();
		$from       = $from > $now ? $from : $now;
		$trial_from = isset( $entry['trial_from'] ) ? (int) $entry['trial_from'] : 0;
		// A trial starts for sites already there when the product gets one, not
		// before; changing its length later keeps the day each trial started.
		$had  = 'licensed' === $was['features'] && $was['trial_days'] > 0;
		$has  = 'licensed' === $is['features'] && $is['trial_days'] > 0;
		$next = $has && ! $had ? $from : $trial_from;
		if ( 'all' === $scope && $from === $now ) {
			return array( 'trial_from' => $next, 'versions' => array() ); // One set of terms for everyone.
		}
		// A change that has not started yet is replaced by this one, which was made on top of it.
		$versions = array_values(
			array_filter(
				isset( $entry['versions'] ) ? $entry['versions'] : array(),
				function ( $version ) use ( $now ) {
					return $version['from'] <= $now;
				}
			)
		);
		foreach ( $versions as $i => $version ) {
			if ( 'all' === $version['scope'] ) {
				$start = $i; // In force for everyone: nothing before it applies any more.
			}
		}
		$versions = array_slice( $versions, isset( $start ) ? $start : 0 );
		if ( ! $versions ) {
			$versions[] = array( 'from' => 0, 'scope' => 'all', 'trial_from' => $trial_from, 'values' => $was );
		}
		$versions[] = array( 'from' => $from, 'scope' => $scope, 'trial_from' => $next, 'values' => $is );
		return array( 'trial_from' => $next, 'versions' => $versions );
	}

	/** @return array<string, array> Every product's entry. */
	public static function all() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/** A product's earlier and coming terms, oldest first; empty when one set applies to everyone. */
	public static function versions( $slug ) {
		$all = self::all();
		return isset( $all[ $slug ]['versions'] ) ? (array) $all[ $slug ]['versions'] : array();
	}

	/* ---------- What applies to one site ---------- */

	/**
	 * A product with the terms that apply to a site first seen at $since, and
	 * trial_from.
	 */
	public static function apply( $slug, array $product, $since ) {
		$all                   = self::all();
		$entry                 = isset( $all[ $slug ] ) ? $all[ $slug ] : array();
		$product               = array_merge( $product, self::pick( $product ) ); // A product added by the cls_products filter may leave fields out.
		$product['trial_from'] = isset( $entry['trial_from'] ) ? (int) $entry['trial_from'] : 0;
		$now                   = time();
		foreach ( isset( $entry['versions'] ) ? $entry['versions'] : array() as $version ) {
			if ( $version['from'] > $now || ( 'new' === $version['scope'] && $since < $version['from'] ) ) {
				continue;
			}
			$product               = array_merge( $product, self::pick( $version['values'] ) );
			$product['trial_from'] = (int) $version['trial_from'];
		}
		return $product;
	}

	/** When a site's trial ends (Unix time), or 0 when the product has none. */
	public static function trial_end( array $product, $since ) {
		if ( 'licensed' !== $product['features'] || $product['trial_days'] < 1 ) {
			return 0;
		}
		$from = isset( $product['trial_from'] ) ? (int) $product['trial_from'] : 0;
		return max( $since, $from ) + $product['trial_days'] * DAY_IN_SECONDS;
	}

	/**
	 * The signed answer's "terms": a JSON text the client follows (docs/API.md).
	 *
	 * @param array  $product The product as this site sees it (cls_product_for_site()).
	 * @param int    $since   When the site was first seen.
	 * @param string $slug    Product slug.
	 * @param string $domain  The site.
	 */
	public static function signed_text( array $product, $since, $slug, $domain ) {
		$terms = array(
			'features' => $product['features'],
			'ended'    => $product['ended'],
		);
		$free  = cls_clean_feature_keys( $product['free_features'] );
		if ( $free ) {
			$terms['free'] = $free;
		}
		$trial = self::trial_end( $product, $since );
		if ( $trial ) {
			$terms['trial_ends'] = $trial;
		}
		if ( $product['grace_days'] > 0 ) {
			$terms['grace'] = $product['grace_days'];
		}
		if ( '' !== $product['usage_terms'] ) {
			$terms['text'] = $product['usage_terms'];
		}
		if ( ! CLS_Closing::closed( $slug ) ) {
			$plans = CLS_Prices::signed( $slug );
			if ( $plans ) {
				$terms['plans'] = $plans;
			}
			$addons = CLS_Prices::addons( $slug );
			if ( $addons ) {
				$terms['addons'] = $addons;
			}
			$library = CLS_Library::mark( $slug );
			if ( '' !== $library ) {
				$terms['library'] = $library;
			}
		}
		$account = (string) get_option( 'cls_account_url', '' );
		if ( 0 === strpos( $account, 'https://' ) ) {
			$terms['account'] = $account; // The License box's "Manage my subscription".
		}
		$terms += CLS_Closing::signed( $slug ); // closing, successor.
		/**
		 * Filters a product's terms in a signed answer.
		 *
		 * @param array  $terms  features, ended, free, trial_ends, grace, text, plans, addons, library, account, closing, successor, servers (see docs/API.md).
		 * @param string $slug   Product slug.
		 * @param string $domain The site asking.
		 */
		return (string) wp_json_encode( (array) apply_filters( 'cls_signed_terms', $terms, $slug, $domain ) );
	}

	/* ---------- When a site was first seen ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_installs';
	}

	public static function schema( $charset ) {
		$table = self::table();
		return "CREATE TABLE {$table} (
plugin varchar(64) NOT NULL,
domain varchar(190) NOT NULL,
first_seen bigint(20) unsigned NOT NULL DEFAULT 0,
last_seen bigint(20) unsigned NOT NULL DEFAULT 0,
version varchar(40) NOT NULL DEFAULT '',
host varchar(190) NOT NULL DEFAULT '',
license_id bigint(20) unsigned NOT NULL DEFAULT 0,
kind varchar(10) NOT NULL DEFAULT '',
state varchar(12) NOT NULL DEFAULT '',
state_at bigint(20) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (plugin,domain),
KEY domain (domain),
KEY last_seen (last_seen)
) {$charset};";
	}

	/**
	 * A site checked in: keeps the first time, the last to the hour, the version and
	 * server address of the call, and the license it used (0 without one). A check
	 * also means the plugin is turned on there.
	 */
	public static function saw( $plugin, $domain, $license_id = 0 ) {
		global $wpdb;
		$plugin = (string) $plugin;
		$domain = substr( (string) $domain, 0, 190 );
		if ( '' === $plugin || '' === $domain || ! cls_product( $plugin ) ) {
			return;
		}
		$table   = self::table();
		$context = cls_request_context();
		$now     = array(
			'version'    => substr( (string) $context['version'], 0, 40 ),
			'host'       => substr( cls_request_host(), 0, 190 ),
			'license_id' => (string) (int) $license_id,
			'kind'       => self::kind( $domain, $license_id ),
			'state'      => '',
		);
		$old     = $wpdb->get_row( $wpdb->prepare( "SELECT last_seen, version, host, license_id, kind, state FROM {$table} WHERE plugin = %s AND domain = %s", $plugin, $domain ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		if ( ! $old ) {
			$shown = $wpdb->suppress_errors(); // Two calls at once: the first one's row stays.
			$wpdb->insert( $table, array( 'plugin' => $plugin, 'domain' => $domain, 'first_seen' => time(), 'last_seen' => time() ) + $now ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			$wpdb->suppress_errors( $shown );
		} elseif ( (int) $old['last_seen'] < time() - HOUR_IN_SECONDS || array_intersect_key( $old, $now ) != $now ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- The same keys and values, in any order.
			$wpdb->update( $table, array( 'last_seen' => time() ) + $now, array( 'plugin' => $plugin, 'domain' => $domain ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		}
	}

	/** What kind of site: test (local or test address), staging (a license's staging copy) or '' (live). */
	private static function kind( $domain, $license_id ) {
		if ( cls_is_dev_domain( $domain ) ) {
			return 'test';
		}
		return $license_id && isset( cls_license( $license_id )['staging'][ $domain ] ) ? 'staging' : '';
	}

	/**
	 * A plugin says it was turned off or removed on a site. Only for a site known
	 * here, and only a note: licenses stay as they are, and its next check says it
	 * is on again.
	 */
	public static function turned( $plugin, $domain, $state ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'state' => $state, 'state_at' => time() ), array( 'plugin' => (string) $plugin, 'domain' => (string) $domain ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/** Installs turned off or removed, as "plugin|domain" => true: not counted as active. */
	public static function off() {
		global $wpdb;
		$table = self::table();
		return array_fill_keys( (array) $wpdb->get_col( "SELECT CONCAT( plugin, '|', domain ) FROM {$table} WHERE state <> ''" ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; a report.
	}

	/** When a site was first seen with a product (Unix time); now for one never seen. */
	public static function first_seen( $plugin, $domain ) {
		global $wpdb;
		$table = self::table();
		$first = $wpdb->get_var( $wpdb->prepare( "SELECT first_seen FROM {$table} WHERE plugin = %s AND domain = %s", (string) $plugin, substr( (string) $domain, 0, 190 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		return null === $first ? time() : (int) $first;
	}

	/** Upgrade: every site known today is an earlier install, first seen when its oldest record says. */
	public static function backfill() {
		global $wpdb;
		$table = self::table();
		$first = array();
		$last  = array();
		$sites = cls_sites_table();
		$known = function ( $plugin, $domain, $time, $version, $host, $license_id ) use ( &$last ) {
			if ( ! isset( $last[ $plugin ][ $domain ] ) || $last[ $plugin ][ $domain ]['last_seen'] < $time ) {
				$last[ $plugin ][ $domain ] = array(
					'last_seen'  => $time,
					'version'    => (string) $version,
					'host'       => (string) $host,
					'license_id' => $license_id,
				);
			}
		};
		foreach ( (array) $wpdb->get_results( "SELECT plugin, domain, seen, version, host FROM {$sites}", ARRAY_A ) as $site ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; once, on upgrade.
			$first[ $site['plugin'] ][ $site['domain'] ] = (int) $site['seen'];
			$known( $site['plugin'], $site['domain'], (int) $site['seen'], $site['version'], $site['host'], 0 );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_date_gmt, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s", '_license_seen', 'cielo_license' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Once, on upgrade.
		foreach ( (array) $rows as $row ) {
			$made = (int) strtotime( $row->post_date_gmt . ' UTC' );
			$seen = maybe_unserialize( $row->meta_value );
			foreach ( is_array( $seen ) ? $seen : array() as $domain => $entry ) {
				if ( ! empty( $entry['plugin'] ) && ! empty( $entry['t'] ) ) {
					$have = isset( $first[ $entry['plugin'] ][ $domain ] ) ? $first[ $entry['plugin'] ][ $domain ] : time();
					$first[ $entry['plugin'] ][ $domain ] = min( $have, $made > 0 ? $made : $have, (int) $entry['t'] );
					$known( $entry['plugin'], $domain, (int) $entry['t'], isset( $entry['version'] ) ? $entry['version'] : '', isset( $entry['host'] ) ? $entry['host'] : '', (int) $row->ID );
				}
			}
		}
		foreach ( $first as $plugin => $domains ) {
			foreach ( $domains as $domain => $time ) {
				$more = $last[ $plugin ][ $domain ];
				$wpdb->replace( $table, array( 'plugin' => $plugin, 'domain' => substr( (string) $domain, 0, 190 ), 'first_seen' => $time, 'kind' => self::kind( $domain, $more['license_id'] ) ) + $more ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			}
		}
	}

	/** Every install as [plugin, domain, first seen, last seen, version], for the licenses backup. */
	public static function export() {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT plugin, domain, first_seen, last_seen, version FROM {$table}", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; a backup.
		return array_map(
			function ( $row ) {
				return array( $row[0], $row[1], (int) $row[2], (int) $row[3], $row[4] );
			},
			(array) $rows
		);
	}

	/** Adds installs from a backup; one already here keeps the earlier first day. */
	public static function import( $rows ) {
		global $wpdb;
		$table = self::table();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) || count( $row ) < 4 || ! is_string( $row[0] ) || ! is_string( $row[1] ) || (int) $row[2] < 1 || ! cls_product( sanitize_key( $row[0] ) ) ) {
				continue;
			}
			$site  = array( 'plugin' => sanitize_key( $row[0] ), 'domain' => substr( cls_normalize_domain( $row[1] ), 0, 190 ) );
			$first = min( time(), (int) $row[2] );
			$here  = $wpdb->get_var( $wpdb->prepare( "SELECT first_seen FROM {$table} WHERE plugin = %s AND domain = %s", $site['plugin'], $site['domain'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
			if ( null === $here ) {
				$wpdb->insert( $table, $site + array( 'first_seen' => $first, 'last_seen' => min( time(), max( $first, (int) $row[3] ) ), 'version' => isset( $row[4] ) && is_string( $row[4] ) ? substr( sanitize_text_field( $row[4] ), 0, 40 ) : '', 'kind' => self::kind( $site['domain'], 0 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			} elseif ( $first < (int) $here ) {
				$wpdb->update( $table, array( 'first_seen' => $first ), $site, array( '%d' ), array( '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			}
		}
	}

	/** A product's entry from a backup, cleaned. */
	public static function clean_entry( array $entry ) {
		$versions = array();
		foreach ( isset( $entry['versions'] ) && is_array( $entry['versions'] ) ? $entry['versions'] : array() as $version ) {
			if ( is_array( $version ) && isset( $version['from'], $version['values'] ) ) {
				$versions[] = array(
					'from'       => (int) $version['from'],
					'scope'      => isset( $version['scope'] ) && 'new' === $version['scope'] ? 'new' : 'all',
					'trial_from' => isset( $version['trial_from'] ) ? (int) $version['trial_from'] : 0,
					'values'     => self::pick( $version['values'] ),
				);
			}
		}
		return array(
			'trial_from' => isset( $entry['trial_from'] ) ? (int) $entry['trial_from'] : 0,
			'versions'   => $versions,
		);
	}

	/** Daily: forgets installs not heard from for KEEP_DAYS. */
	public static function purge() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE last_seen < %d", time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/** Personal data eraser: forgets a site. */
	public static function forget( $domain ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'domain' => (string) $domain ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/* ---------- On the product card ---------- */

	/** Words for one version on the product card. */
	public static function describe( array $version ) {
		$v     = self::pick( $version['values'] );
		$parts = array(
			/* translators: %s: work fully / need a license */
			sprintf( __( 'features without a license: %s', 'cielo-license-server' ), cls_features_choices()[ $v['features'] ] ),
			/* translators: %s: what sites without a license get */
			sprintf( __( 'updates without a license: %s', 'cielo-license-server' ), cls_unlicensed_choices()[ $v['unlicensed'] ] ),
		);
		if ( $v['trial_days'] && 'licensed' === $v['features'] ) {
			/* translators: %d: days */
			$parts[] = sprintf( _n( '%d day of free trial', '%d days of free trial', $v['trial_days'], 'cielo-license-server' ), $v['trial_days'] );
		}
		if ( 'same' !== $v['ended'] ) {
			/* translators: %s: what happens then */
			$parts[] = sprintf( __( 'after the end: %s', 'cielo-license-server' ), self::ended_choices()[ $v['ended'] ] );
		}
		return implode( '; ', $parts );
	}
}
