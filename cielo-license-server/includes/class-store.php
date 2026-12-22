<?php
/**
 * License tables (1.4.5, phase 6c step 1): licenses in {prefix}cls_licenses,
 * their sites in {prefix}cls_activations (one row per license and site, with
 * when it last checked in) and replaced keys in {prefix}cls_old_keys.
 *
 * In this step the tables are a copy that is kept current: every change to a
 * license post (meta, status, trash, delete) is copied at the end of the
 * request, and a background task copies existing licenses in batches of 200.
 * Reads still come from the posts. The next steps switch reads to the tables,
 * rebuild the license screens on them, and keep the posts as a read-only
 * backup for one release.
 *
 * License ids stay the same: a row's id is its post's id.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Store {

	/** Licenses copied per background run. */
	const BATCH = 200;

	/** Meta kept in columns or in cls_activations / cls_old_keys; the rest goes in data. */
	const COLUMNS = array( '_license_key', '_license_email', '_license_plugin', '_license_plan', '_license_kind', '_license_status', '_license_expires', '_license_max_domains', '_license_domains', '_license_seen', '_license_networks', '_license_old_keys' );

	/** Posts changed in this request, copied at its end. */
	private static $dirty = array();

	public static function init() {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'meta_changed' ), 10, 3 );
		}
		add_action( 'save_post_cielo_license', array( __CLASS__, 'mark' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'status_changed' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'deleted' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 0 );
		add_action( 'cls_store_migrate', array( __CLASS__, 'migrate' ) );
		add_action( 'admin_init', array( __CLASS__, 'resume' ) );
	}

	/** A copy that stopped (its next run lost) starts again. */
	public static function resume() {
		$p = self::progress();
		if ( 'running' === $p['state'] && ! wp_next_scheduled( 'cls_store_migrate' ) ) {
			wp_schedule_single_event( time(), 'cls_store_migrate' );
		}
	}

	/** One line for Setup and WP-CLI: [ done (bool), text ]. */
	public static function status_line() {
		$p = self::progress();
		if ( ! self::ready() ) {
			return array( false, __( 'The license tables are made on the next page load.', 'cielo-license-server' ) );
		}
		if ( 'done' === $p['state'] ) {
			return array(
				true,
				sprintf(
					/* translators: %s: number of licenses */
					_n( 'All %s license is copied into the license tables and kept in step.', 'All %s licenses are copied into the license tables and kept in step.', max( 1, (int) $p['total'] ), 'cielo-license-server' ),
					number_format_i18n( (int) $p['copied'] )
				),
			);
		}
		return array(
			false,
			sprintf(
				/* translators: 1: licenses copied, 2: licenses in all */
				__( 'Copying licenses into the license tables in the background: %1$s of about %2$s so far. This runs with WordPress\'s scheduled tasks; nothing changes for customers while it runs.', 'cielo-license-server' ),
				number_format_i18n( (int) $p['copied'] ),
				number_format_i18n( max( (int) $p['total'], (int) $p['copied'] ) )
			),
		);
	}

	public static function table( $name = 'licenses' ) {
		global $wpdb;
		return $wpdb->prefix . 'cls_' . $name;
	}

	/** Table definitions, for cls_create_tables(). */
	public static function schema( $charset ) {
		$licenses    = self::table();
		$activations = self::table( 'activations' );
		$old         = self::table( 'old_keys' );
		return array(
			"CREATE TABLE {$licenses} (
id bigint(20) unsigned NOT NULL,
license_key varchar(64) NOT NULL DEFAULT '',
email varchar(190) NOT NULL DEFAULT '',
plugin varchar(64) NOT NULL DEFAULT '',
plan varchar(64) NOT NULL DEFAULT '',
kind varchar(20) NOT NULL DEFAULT '',
status varchar(20) NOT NULL DEFAULT '',
expires varchar(10) NOT NULL DEFAULT '',
max_sites int(10) NOT NULL DEFAULT 1,
owner bigint(20) unsigned NOT NULL DEFAULT 0,
title varchar(255) NOT NULL DEFAULT '',
post_status varchar(20) NOT NULL DEFAULT 'publish',
created datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
modified datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
data longtext NOT NULL,
PRIMARY KEY  (id),
KEY license_key (license_key),
KEY email (email),
KEY plugin (plugin),
KEY status (status),
KEY expires (expires),
KEY owner (owner)
) {$charset};",
			"CREATE TABLE {$activations} (
license_id bigint(20) unsigned NOT NULL,
site varchar(190) NOT NULL,
network varchar(190) NOT NULL DEFAULT '',
last_seen bigint(20) unsigned NOT NULL DEFAULT 0,
plugin varchar(64) NOT NULL DEFAULT '',
version varchar(40) NOT NULL DEFAULT '',
host varchar(190) NOT NULL DEFAULT '',
PRIMARY KEY  (license_id,site),
KEY site (site),
KEY last_seen (last_seen)
) {$charset};",
			"CREATE TABLE {$old} (
license_key varchar(64) NOT NULL,
license_id bigint(20) unsigned NOT NULL,
until bigint(20) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (license_key),
KEY license_id (license_id)
) {$charset};",
		);
	}

	/* ---------- Keeping the copy current ---------- */

	public static function mark( $post_id ) {
		self::$dirty[ (int) $post_id ] = true;
	}

	public static function meta_changed( $meta_ids, $post_id, $meta_key ) {
		if ( ( 0 === strpos( (string) $meta_key, '_license_' ) || 0 === strpos( (string) $meta_key, '_cls_' ) ) && 'cielo_license' === get_post_type( $post_id ) ) {
			self::mark( $post_id );
		}
	}

	public static function status_changed( $new, $old, $post ) {
		if ( $post && 'cielo_license' === $post->post_type ) {
			self::mark( $post->ID );
		}
	}

	public static function deleted( $post_id ) {
		unset( self::$dirty[ (int) $post_id ] );
		self::remove( $post_id );
	}

	/** End of request: copies the licenses that changed. */
	public static function flush() {
		$ids         = array_keys( self::$dirty );
		self::$dirty = array();
		foreach ( $ids as $id ) {
			self::sync( $id );
		}
	}

	/** Whether the tables exist (data version 10 or later). */
	public static function ready() {
		return (int) get_option( 'cls_data_version', 1 ) >= 10;
	}

	/**
	 * The row a license post makes: [ license row, activation rows, old key rows ].
	 * Null when the post is not a license.
	 */
	public static function project( $id ) {
		$post = get_post( $id );
		if ( ! $post || 'cielo_license' !== $post->post_type ) {
			return null;
		}
		$meta = array();
		foreach ( (array) get_post_meta( $id ) as $key => $values ) {
			if ( 0 === strpos( $key, '_license_' ) || 0 === strpos( $key, '_cls_' ) ) {
				$meta[ $key ] = maybe_unserialize( $values[0] );
			}
		}
		$get     = function ( $key ) use ( $meta ) {
			return isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) ? (string) $meta[ $key ] : '';
		};
		$data    = array_diff_key( $meta, array_flip( self::COLUMNS ) );
		ksort( $data );
		$license = array(
			'id'          => (int) $id,
			'license_key' => $get( '_license_key' ),
			'email'       => $get( '_license_email' ),
			'plugin'      => $get( '_license_plugin' ),
			'plan'        => $get( '_license_plan' ),
			'kind'        => $get( '_license_kind' ),
			'status'      => $get( '_license_status' ),
			'expires'     => $get( '_license_expires' ),
			'max_sites'   => '' === $get( '_license_max_domains' ) ? -1 : (int) $get( '_license_max_domains' ),
			'owner'       => (int) $post->post_author,
			'title'       => (string) $post->post_title,
			'post_status' => (string) $post->post_status,
			'created'     => (string) $post->post_date_gmt,
			'modified'    => (string) $post->post_modified_gmt,
			'data'        => (string) wp_json_encode( $data ),
		);
		$domains     = isset( $meta['_license_domains'] ) && is_array( $meta['_license_domains'] ) ? array_values( $meta['_license_domains'] ) : array();
		$seen        = cls_license_seen( $id );
		$networks    = isset( $meta['_license_networks'] ) && is_array( $meta['_license_networks'] ) ? $meta['_license_networks'] : array();
		$activations = array();
		foreach ( array_unique( array_map( 'strval', $domains ) ) as $site ) {
			if ( '' === $site ) {
				continue;
			}
			$entry         = isset( $seen[ $site ] ) ? $seen[ $site ] : array( 't' => 0, 'plugin' => '', 'version' => '', 'host' => '' );
			$activations[] = array(
				'license_id' => (int) $id,
				'site'       => substr( $site, 0, 190 ),
				'network'    => isset( $networks[ $site ] ) ? substr( (string) $networks[ $site ], 0, 190 ) : '',
				'last_seen'  => (int) $entry['t'],
				'plugin'     => substr( $entry['plugin'], 0, 64 ),
				'version'    => substr( $entry['version'], 0, 40 ),
				'host'       => substr( $entry['host'], 0, 190 ),
			);
		}
		$old = array();
		foreach ( isset( $meta['_license_old_keys'] ) && is_array( $meta['_license_old_keys'] ) ? $meta['_license_old_keys'] : array() as $key => $until ) {
			$old[] = array(
				'license_key' => substr( (string) $key, 0, 64 ),
				'license_id'  => (int) $id,
				'until'       => (int) $until,
			);
		}
		return array( $license, $activations, $old );
	}

	/** Copies one license post into the tables (or removes its rows if it is gone). */
	public static function sync( $id ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return false;
		}
		$rows = self::project( $id );
		if ( ! $rows ) {
			self::remove( $id );
			return false;
		}
		list( $license, $activations, $old ) = $rows;
		$wpdb->replace( self::table(), $license ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		$wpdb->delete( self::table( 'activations' ), array( 'license_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		foreach ( $activations as $row ) {
			$wpdb->insert( self::table( 'activations' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		}
		$wpdb->delete( self::table( 'old_keys' ), array( 'license_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		foreach ( $old as $row ) {
			$wpdb->replace( self::table( 'old_keys' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		}
		return true;
	}

	/** Removes a license's rows. */
	public static function remove( $id ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		foreach ( array( 'licenses' => 'id', 'activations' => 'license_id', 'old_keys' => 'license_id' ) as $name => $column ) {
			$wpdb->delete( self::table( $name ), array( $column => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		}
	}

	/* ---------- Copying existing licenses ---------- */

	/** The copy's progress: { state: pending|running|done, last_id, copied, total, started, finished }. */
	public static function progress() {
		$p = get_option( 'cls_store_migration', array() );
		return wp_parse_args(
			is_array( $p ) ? $p : array(),
			array(
				'state'    => 'pending',
				'last_id'  => 0,
				'copied'   => 0,
				'total'    => 0,
				'started'  => 0,
				'finished' => 0,
			)
		);
	}

	/** Starts copying in the background (on update to data version 10). */
	public static function start() {
		global $wpdb;
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", 'cielo_license' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Once, on update.
		update_option(
			'cls_store_migration',
			array(
				'state'   => 'running',
				'last_id' => 0,
				'copied'  => 0,
				'total'   => $total,
				'started' => time(),
			),
			false
		);
		if ( ! wp_next_scheduled( 'cls_store_migrate' ) ) {
			wp_schedule_single_event( time(), 'cls_store_migrate' );
		}
	}

	/**
	 * Copies the next batch; schedules the next run until every license is in.
	 *
	 * @return int Licenses copied in this run.
	 */
	public static function migrate( $batch = self::BATCH ) {
		global $wpdb;
		$p = self::progress();
		if ( 'done' === $p['state'] || ! self::ready() ) {
			return 0;
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID > %d ORDER BY ID LIMIT %d", 'cielo_license', (int) $p['last_id'], max( 1, (int) $batch ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Batches of the copy.
		foreach ( $ids as $id ) {
			self::sync( (int) $id );
			$p['last_id'] = (int) $id;
			++$p['copied'];
		}
		if ( ! $ids ) {
			$p['state']    = 'done';
			$p['finished'] = time();
		} else {
			$p['state'] = 'running';
			wp_schedule_single_event( time() + 5, 'cls_store_migrate' );
		}
		update_option( 'cls_store_migration', $p, false );
		return count( $ids );
	}

	/**
	 * Compares every license post with its rows. Returns the ids that differ (or
	 * are missing), at most $limit.
	 */
	public static function verify( $limit = 100 ) {
		global $wpdb;
		$bad = array();
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ORDER BY ID", 'cielo_license' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A full check, on request.
		foreach ( $ids as $id ) {
			$rows = self::project( (int) $id );
			$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
			$acts = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'activations' ) . ' WHERE license_id = %d ORDER BY site', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
			$norm = function ( $list ) {
				$out = array();
				foreach ( $list as $a ) {
					$a = array_map( 'strval', (array) $a );
					ksort( $a );
					$out[ $a['site'] ] = $a;
				}
				ksort( $out );
				return $out;
			};
			$want = $rows[0];
			ksort( $want );
			if ( $row ) {
				ksort( $row );
			}
			$same = $row && array_map( 'strval', $want ) === array_map( 'strval', $row ) && $norm( $rows[1] ) === $norm( $acts );
			if ( ! $same ) {
				$bad[] = (int) $id;
				if ( count( $bad ) >= $limit ) {
					break;
				}
			}
		}
		return $bad;
	}
}
