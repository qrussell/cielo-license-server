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

	/** Posts changed in this request: id => true when their sites must be copied from the post too. */
	private static $dirty = array();

	/** True while this class writes the post's site meta itself (the tables already have it). */
	private static $mirroring = false;

	/** Site meta whose change (from outside this class) replaces the license's activation rows. */
	const SITE_META = array( '_license_domains', '_license_networks' );

	public static function init() {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'meta_changed' ), 10, 3 );
		}
		add_action(
			'save_post_cielo_license',
			function ( $post_id ) {
				self::mark( $post_id );
			}
		);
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
added bigint(20) unsigned NOT NULL DEFAULT 0,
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

	public static function mark( $post_id, $sites = null ) {
		$post_id = (int) $post_id;
		if ( null === $sites ) {
			$sites = ! self::live();
		}
		self::$dirty[ $post_id ] = ! empty( self::$dirty[ $post_id ] ) || $sites;
	}

	public static function meta_changed( $meta_ids, $post_id, $meta_key ) {
		if ( ( 0 === strpos( (string) $meta_key, '_license_' ) || 0 === strpos( (string) $meta_key, '_cls_' ) ) && 'cielo_license' === get_post_type( $post_id ) ) {
			// Once the tables are the source, a site list written by other code
			// (an import, the edit screen) still replaces the rows; the class's own
			// copies to the post do not.
			self::mark( $post_id, ! self::live() || ( ! self::$mirroring && in_array( $meta_key, self::SITE_META, true ) ) );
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

	/** Copies the licenses that changed (at the end of a request, and before any read from the tables). */
	public static function flush() {
		$dirty       = self::$dirty;
		self::$dirty = array();
		foreach ( $dirty as $id => $sites ) {
			self::sync( $id, $sites );
		}
	}

	/**
	 * Whether licenses are read from the tables: the tables exist and every
	 * license has been copied. Until then the posts are read.
	 */
	public static function live() {
		static $live = null;
		if ( true === $live ) {
			return true;
		}
		$now = self::ready() && 'done' === self::progress()['state'];
		if ( $now ) {
			$live = true;
		}
		return $now;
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
		foreach ( array_values( array_unique( array_map( 'strval', $domains ) ) ) as $position => $site ) {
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
				'added'      => $position,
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

	/**
	 * Copies one license post into the tables (or removes its rows if it is gone).
	 *
	 * @param bool $sites Also replace its activation rows with the post's sites. Once
	 *                    the tables are the source, only a site list written by other
	 *                    code does; the sites' last check-ins are always copied.
	 */
	public static function sync( $id, $sites = true ) {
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
		if ( $sites ) {
			$wpdb->delete( self::table( 'activations' ), array( 'license_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			foreach ( $activations as $row ) {
				$wpdb->insert( self::table( 'activations' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			}
		} else {
			foreach ( cls_license_seen( $id ) as $site => $entry ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
					self::table( 'activations' ),
					array(
						'last_seen' => (int) $entry['t'],
						'plugin'    => substr( $entry['plugin'], 0, 64 ),
						'version'   => substr( $entry['version'], 0, 40 ),
						'host'      => substr( $entry['host'], 0, 190 ),
					),
					array(
						'license_id' => (int) $id,
						'site'       => substr( $site, 0, 190 ),
					)
				);
			}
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

	/* ---------- Reading and writing (once live) ---------- */

	/** A license's row, or null. */
	public static function row( $id ) {
		global $wpdb;
		self::flush();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
		if ( ! $row ) {
			return null;
		}
		$data        = json_decode( (string) $row['data'], true );
		$row['data'] = is_array( $data ) ? $data : array();
		return $row;
	}

	/** A license's activation rows, oldest first: site => row. */
	public static function sites( $id ) {
		global $wpdb;
		self::flush();
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'activations' ) . ' WHERE license_id = %d ORDER BY added, site', $id ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
			$out[ $row['site'] ] = $row;
		}
		return $out;
	}

	/** License id for a key (exact, case-sensitive; not trashed), or 0. */
	public static function find_key( $key ) {
		global $wpdb;
		self::flush();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, license_key FROM ' . self::table() . " WHERE license_key = %s AND post_status NOT IN ('trash', 'auto-draft') ORDER BY id LIMIT 5", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
		foreach ( $rows as $row ) {
			if ( $row['license_key'] === $key ) { // The column may compare without case.
				return (int) $row['id'];
			}
		}
		return 0;
	}

	/**
	 * License ids matching a search: key (also a replaced one), owner email, a
	 * site or staging copy, or the title. At most 500 per field.
	 *
	 * @return int[]
	 */
	public static function search( $search ) {
		global $wpdb;
		self::flush();
		$search = trim( (string) $search );
		if ( '' === $search ) {
			return array();
		}
		$like  = '%' . $wpdb->esc_like( $search ) . '%';
		$lower = '%' . $wpdb->esc_like( strtolower( $search ) ) . '%';
		$l     = self::table();
		$o     = self::table( 'old_keys' );
		$a     = self::table( 'activations' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own tables.
		$ids = array_merge(
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$l} WHERE license_key LIKE %s OR email LIKE %s OR title LIKE %s LIMIT 500", $like, $lower, $like ) ),
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT license_id FROM {$o} WHERE license_key LIKE %s LIMIT 500", $like ) ),
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT license_id FROM {$a} WHERE site LIKE %s LIMIT 500", $lower ) )
		);
		// Staging copies are in data: find candidates, then check the domains.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, data FROM {$l} WHERE data LIKE %s LIMIT 500", '%' . $wpdb->esc_like( '"_license_staging"' ) . '%' ), ARRAY_A ) as $row ) {
			$data = json_decode( (string) $row['data'], true );
			foreach ( isset( $data['_license_staging'] ) && is_array( $data['_license_staging'] ) ? array_keys( $data['_license_staging'] ) : array() as $site ) {
				if ( false !== strpos( (string) $site, strtolower( $search ) ) ) {
					$ids[] = $row['id'];
				}
			}
		}
		// phpcs:enable
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/** License ids active on a site (any plugin). */
	public static function ids_on_site( $site ) {
		global $wpdb;
		self::flush();
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT license_id FROM ' . self::table( 'activations' ) . ' WHERE site = %s ORDER BY license_id', $site ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
	}

	/**
	 * Activates a license on a site as one row insert. The row's key (license,
	 * site) is unique, so two requests for the same site can't both add it, and
	 * the limit is checked after the insert, against every row then present: of
	 * two requests racing for the last free site, at most one keeps it.
	 *
	 * @param int      $id      License id.
	 * @param string   $site    Normalized domain.
	 * @param string   $network The network's main site, or ''.
	 * @param callable $fits    Gets ( sites, networks ) as they are with the new row; false undoes it.
	 * @return string added, exists or full.
	 */
	public static function add_site( $id, $site, $network, $fits ) {
		global $wpdb;
		self::flush();
		$added = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(added) FROM ' . self::table( 'activations' ) . ' WHERE license_id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table.
		$wpdb->suppress_errors( true );
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			self::table( 'activations' ),
			array(
				'license_id' => (int) $id,
				'site'       => substr( $site, 0, 190 ),
				'network'    => substr( (string) $network, 0, 190 ),
				'added'      => max( $added + 1, time() ),
			)
		);
		$wpdb->suppress_errors( false );
		if ( ! $ok ) {
			return 'exists';
		}
		$rows     = self::sites( $id );
		$networks = array();
		foreach ( $rows as $s => $row ) {
			if ( '' !== $row['network'] ) {
				$networks[ $s ] = $row['network'];
			}
		}
		if ( ! call_user_func( $fits, array_keys( $rows ), $networks ) ) {
			$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
				self::table( 'activations' ),
				array(
					'license_id' => (int) $id,
					'site'       => substr( $site, 0, 190 ),
				)
			);
			return 'full';
		}
		self::mirror( $id );
		return 'added';
	}

	/** Deactivates a license on a site. */
	public static function remove_site( $id, $site ) {
		global $wpdb;
		self::flush();
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			self::table( 'activations' ),
			array(
				'license_id' => (int) $id,
				'site'       => substr( $site, 0, 190 ),
			)
		);
		self::mirror( $id );
	}

	/** Writes a license's sites from the tables back to its post (kept as the backup). */
	private static function mirror( $id ) {
		$rows     = self::sites( $id );
		$networks = array();
		foreach ( $rows as $site => $row ) {
			if ( '' !== $row['network'] ) {
				$networks[ $site ] = $row['network'];
			}
		}
		self::$mirroring = true;
		update_post_meta( $id, '_license_domains', array_keys( $rows ) );
		if ( $networks || get_post_meta( $id, '_license_networks', true ) ) {
			update_post_meta( $id, '_license_networks', $networks );
		}
		self::$mirroring = false;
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
		if ( 0 === $total ) {
			// Nothing to copy (a new install): the tables are the source at once.
			update_option(
				'cls_store_migration',
				array(
					'state'    => 'done',
					'started'  => time(),
					'finished' => time(),
				),
				false
			);
			return;
		}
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
					unset( $a['added'] ); // Order only.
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
