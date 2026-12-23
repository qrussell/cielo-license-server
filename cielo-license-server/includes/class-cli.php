<?php
/**
 * WP-CLI commands: wp cielo-license <command>. The same actions as the
 * management API (find, get, create, update, revoke, new-key, send, stats) plus
 * backups (export, import) and a setup check, for scripts and for the store's
 * own server. Changes are audit-logged; pass --user=<admin> to log who.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages licenses on this Cielo License Server.
 */
class CLS_CLI {

	public static function register() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'cielo-license', __CLASS__ );
		}
	}

	/** Fields shown by default in tables. */
	const FIELDS = 'id,key,email,plugin,plan,kind,status,expires,max_sites,sites';

	/** Runs a management API handler and returns its data, or stops with its error. */
	private static function call( $handler, $params, $id = 0 ) {
		$request = new WP_REST_Request( 'POST', '/' );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		if ( $id ) {
			$request->set_param( 'id', (int) $id );
		}
		$response = call_user_func( array( 'CLS_Admin_API', $handler ), $request );
		if ( is_wp_error( $response ) ) {
			WP_CLI::error( $response->get_error_message() );
		}
		return $response instanceof WP_REST_Response ? $response : rest_ensure_response( $response );
	}

	/** Prints licenses in the format asked for. */
	private static function show( $licenses, $assoc ) {
		$format = isset( $assoc['format'] ) ? $assoc['format'] : 'table';
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', wp_list_pluck( $licenses, 'id' ) ) );
			return;
		}
		$rows = array_map(
			function ( $license ) use ( $format ) {
				if ( in_array( $format, array( 'table', 'csv' ), true ) ) {
					foreach ( array( 'sites', 'staging', 'old_keys' ) as $list ) {
						$license[ $list ] = implode( ' ', 'sites' === $list ? $license[ $list ] : array_keys( $license[ $list ] ) );
					}
				}
				return $license;
			},
			$licenses
		);
		$fields = isset( $assoc['fields'] ) ? $assoc['fields'] : self::FIELDS;
		WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/** Only these keys of $assoc. */
	private static function only( $assoc, $keys ) {
		$out = array();
		foreach ( $keys as $from => $to ) {
			$from = is_int( $from ) ? $to : $from;
			if ( array_key_exists( $from, $assoc ) ) {
				$out[ $to ] = $assoc[ $from ];
			}
		}
		return $out;
	}

	/**
	 * Finds licenses.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Key (also a replaced one), owner email, site or title.
	 *
	 * [--plugin=<id>]
	 * : Product id.
	 *
	 * [--plan=<id>]
	 * : Plan id.
	 *
	 * [--kind=<kind>]
	 * : free, paid or manual.
	 *
	 * [--email=<email>]
	 * : Owner email.
	 *
	 * [--status=<status>]
	 * : active, revoked or expired.
	 *
	 * [--per-page=<n>]
	 * : Up to 100. Default 20.
	 *
	 * [--page=<n>]
	 * : Page. Default 1.
	 *
	 * [--fields=<fields>]
	 * : Fields to show.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, count or ids. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cielo-license find --search=buyer@example.com
	 *     wp cielo-license find --plugin=acme-widgets --status=revoked --format=ids
	 */
	public function find( $args, $assoc ) {
		$response = self::call( 'find', self::only( $assoc, array( 'search', 'plugin', 'plan', 'kind', 'email', 'status', 'per-page' => 'per_page', 'page' ) ) );
		$headers  = $response->get_headers();
		if ( isset( $assoc['format'] ) && 'count' === $assoc['format'] ) {
			WP_CLI::line( (string) (int) $headers['X-WP-Total'] );
			return;
		}
		self::show( $response->get_data(), $assoc );
	}

	/**
	 * Shows a license.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : License id.
	 *
	 * [--format=<format>]
	 * : table, json or yaml. Default table.
	 */
	public function get( $args, $assoc ) {
		$license = self::call( 'read', array(), $args[0] )->get_data();
		$format  = isset( $assoc['format'] ) ? $assoc['format'] : 'table';
		if ( 'table' === $format ) {
			$rows = array();
			foreach ( $license as $field => $value ) {
				$rows[] = array(
					'field' => $field,
					'value' => is_array( $value ) ? implode( ' ', 'sites' === $field ? $value : array_keys( $value ) ) : ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) $value ),
				);
			}
			WP_CLI\Utils\format_items( 'table', $rows, 'field,value' );
			return;
		}
		WP_CLI::print_value( $license, array( 'format' => $format ) );
	}

	/**
	 * Makes a license.
	 *
	 * ## OPTIONS
	 *
	 * --plugin=<id>
	 * : Product id, or all-access.
	 *
	 * --email=<email>
	 * : Owner email.
	 *
	 * [--kind=<kind>]
	 * : free, paid or manual (default).
	 *
	 * [--plan=<id>]
	 * : Plan id.
	 *
	 * [--expires=<date>]
	 * : YYYY-MM-DD, a relative time such as "+1 year", or lifetime (default).
	 *
	 * [--max-sites=<n>]
	 * : Sites at a time; 0 = no limit. Default 1.
	 *
	 * [--notes=<text>]
	 * : Internal notes.
	 *
	 * [--send]
	 * : Email the key to the owner.
	 *
	 * [--porcelain]
	 * : Print only the new license id.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cielo-license create --plugin=acme-widgets --email=buyer@example.com --expires="+1 year" --send
	 */
	public function create( $args, $assoc ) {
		$params = self::only( $assoc, array( 'plugin', 'email', 'kind', 'plan', 'expires', 'max-sites' => 'max_sites', 'notes' ) );
		if ( ! empty( $assoc['send'] ) ) {
			$params['send'] = true;
		}
		$license = self::call( 'create', $params )->get_data();
		if ( ! empty( $assoc['porcelain'] ) ) {
			WP_CLI::line( (string) $license['id'] );
			return;
		}
		/* translators: 1: license id, 2: key */
		WP_CLI::success( sprintf( 'Made license %1$d: %2$s', $license['id'], $license['key'] ) );
	}

	/**
	 * Changes a license: only the options given.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : License id.
	 *
	 * [--status=<status>]
	 * : active, revoked or expired.
	 *
	 * [--expires=<date>]
	 * : YYYY-MM-DD, a relative time such as "+1 year", or lifetime.
	 *
	 * [--plan=<id>]
	 * : Plan id.
	 *
	 * [--max-sites=<n>]
	 * : Sites at a time; 0 = no limit.
	 *
	 * [--kind=<kind>]
	 * : free, paid or manual.
	 *
	 * [--email=<email>]
	 * : Owner email.
	 *
	 * [--notes=<text>]
	 * : Internal notes ("" removes them).
	 *
	 * [--free-site=<domain>]
	 * : Frees a site (comma-separated for several).
	 */
	public function update( $args, $assoc ) {
		$params = self::only( $assoc, array( 'status', 'expires', 'plan', 'max-sites' => 'max_sites', 'kind', 'email', 'notes' ) );
		if ( isset( $assoc['free-site'] ) ) {
			$params['free_sites'] = array_filter( array_map( 'trim', explode( ',', $assoc['free-site'] ) ) );
		}
		if ( ! $params ) {
			WP_CLI::error( 'Nothing to change: give at least one option.' );
		}
		self::call( 'update', $params, $args[0] );
		WP_CLI::success( sprintf( 'Changed license %d.', $args[0] ) );
	}

	/**
	 * Revokes licenses.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : License ids.
	 */
	public function revoke( $args ) {
		foreach ( $args as $id ) {
			self::call( 'revoke', array(), $id );
			WP_CLI::log( sprintf( 'Revoked license %d.', $id ) );
		}
		WP_CLI::success( sprintf( 'Revoked %d license(s).', count( $args ) ) );
	}

	/**
	 * Issues a new key; the old one answers "replaced" for 30 days.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : License id.
	 *
	 * [--send]
	 * : Email the new key to the owner.
	 *
	 * @subcommand new-key
	 */
	public function new_key( $args, $assoc ) {
		$license = self::call( 'new_key', empty( $assoc['send'] ) ? array() : array( 'send' => true ), $args[0] )->get_data();
		WP_CLI::success( sprintf( 'New key for license %1$d: %2$s', $license['id'], $license['key'] ) );
	}

	/**
	 * Makes an offline key: a license an app checks without internet. It can't be taken back.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : License id.
	 *
	 * [--site=<computer-id>]
	 * : Only for this computer (the ID the app shows) or web address. Uses one of the license's sites. Default: any computer.
	 *
	 * [--until=<date>]
	 * : Last day it works: YYYY-MM-DD or a relative time such as "+1 year". Default: no last day of its own.
	 *
	 * [--send]
	 * : Email the license key and the offline key to the owner.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cielo-license offline-key 123 --site=4f1c0a9be27d.device --until="+1 year" > acme.license
	 *
	 * @subcommand offline-key
	 */
	public function offline_key( $args, $assoc ) {
		$params = self::only( $assoc, array( 'site', 'until' ) );
		if ( ! empty( $assoc['send'] ) ) {
			$params['send'] = true;
		}
		WP_CLI::line( self::call( 'offline_key', $params, $args[0] )->get_data()['offline_key'] );
	}

	/**
	 * Emails a license key to its owner.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : License id.
	 */
	public function send( $args ) {
		$sent = self::call( 'send', array(), $args[0] )->get_data();
		if ( empty( $sent['sent'] ) ) {
			WP_CLI::error( 'The mail server did not take the email.' );
		}
		WP_CLI::success( sprintf( 'Emailed the key of license %d.', $args[0] ) );
	}

	/**
	 * Counts licenses per plugin and status, and active installations.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or yaml. Default table.
	 */
	public function stats( $args, $assoc ) {
		$stats  = self::call( 'stats', array() )->get_data();
		$format = isset( $assoc['format'] ) ? $assoc['format'] : 'table';
		if ( 'table' !== $format ) {
			WP_CLI::print_value( $stats, array( 'format' => $format ) );
			return;
		}
		$rows  = array();
		$slugs = array_unique( array_merge( array_keys( $stats['licenses'] ), array_keys( $stats['installations'] ) ) );
		sort( $slugs );
		foreach ( $slugs as $slug ) {
			$licenses = isset( $stats['licenses'][ $slug ] ) ? $stats['licenses'][ $slug ] : array();
			$installs = isset( $stats['installations'][ $slug ] ) ? $stats['installations'][ $slug ] : array();
			$rows[]   = array(
				'plugin'   => $slug,
				'active'   => isset( $licenses['active'] ) ? $licenses['active'] : 0,
				'revoked'  => isset( $licenses['revoked'] ) ? $licenses['revoked'] : 0,
				'expired'  => isset( $licenses['expired'] ) ? $licenses['expired'] : 0,
				'sites_7d' => isset( $installs['d7'] ) ? $installs['d7'] : 0,
				'sites_30d' => isset( $installs['d30'] ) ? $installs['d30'] : 0,
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, 'plugin,active,revoked,expired,sites_7d,sites_30d' );
	}

	/**
	 * Writes the licenses backup (JSON, as Setup > Download all licenses) or CSV.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : json (default; can be restored) or csv.
	 *
	 * [--file=<path>]
	 * : Write to this file instead of the screen.
	 */
	public function export( $args, $assoc ) {
		$format = isset( $assoc['format'] ) ? $assoc['format'] : 'json';
		if ( 'csv' === $format ) {
			$out = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory CSV.
			foreach ( CLS_Csv::rows() as $row ) {
				fputcsv( $out, array_map( array( 'CLS_Csv', 'cell' ), $row ), ',', '"', '\\' );
			}
			rewind( $out );
			$text = stream_get_contents( $out );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory CSV.
		} elseif ( 'json' === $format ) {
			$text = (string) wp_json_encode( CLS_Restore::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		} else {
			WP_CLI::error( 'Use --format=json or --format=csv.' );
		}
		CLS_Audit::log( 'json' === $format ? 'cls_backup_licenses' : 'cls_export_csv' );
		if ( empty( $assoc['file'] ) ) {
			WP_CLI::line( $text );
			return;
		}
		if ( false === file_put_contents( $assoc['file'], $text ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A file the admin named.
			WP_CLI::error( 'Could not write ' . $assoc['file'] );
		}
		WP_CLI::success( 'Wrote ' . $assoc['file'] );
	}

	/**
	 * Restores licenses from a backup (JSON) or a CSV file. Adds only licenses
	 * whose key is not on this site; never changes existing ones.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The backup or CSV file.
	 *
	 * [--dry-run]
	 * : Only show what would happen.
	 *
	 * [--plugin=<id>]
	 * : CSV: product for rows whose plugin is not set up here.
	 *
	 * [--plan=<id>]
	 * : CSV: plan for those rows.
	 */
	public function import( $args, $assoc ) {
		if ( ! is_readable( $args[0] ) ) {
			WP_CLI::error( 'Cannot read ' . $args[0] );
		}
		$text = (string) file_get_contents( $args[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file the admin named.
		$data = CLS_Csv::looks_like_csv( $text )
			? CLS_Csv::to_backup(
				$text,
				array(
					'plugin' => isset( $assoc['plugin'] ) ? sanitize_key( $assoc['plugin'] ) : '',
					'plan'   => isset( $assoc['plan'] ) ? sanitize_key( $assoc['plan'] ) : '',
				)
			)
			: CLS_Restore::read( $text );
		if ( is_wp_error( $data ) ) {
			WP_CLI::error( $data->get_error_message() );
		}
		$plan = CLS_Restore::plan( $data );
		WP_CLI::log( sprintf( 'New: %1$d. Already here: %2$d. Different here (kept as is): %3$d. Unreadable: %4$d.', count( $plan['new'] ), count( $plan['same'] ), count( $plan['conflict'] ), count( $plan['invalid'] ) ) );
		if ( ! empty( $assoc['dry-run'] ) ) {
			WP_CLI::success( 'Dry run: nothing was added.' );
			return;
		}
		$result = CLS_Restore::apply( $data );
		CLS_Audit::log( 'cls_restore_apply', 0, array( 'added' => $result['added'] ) );
		WP_CLI::success( sprintf( 'Added %d license(s).', $result['added'] ) );
	}

	/**
	 * Checks the setup: the Setup page's steps and the license server's Site
	 * Health tests. Exits with 1 when a step is not done or a test is critical.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or yaml. Default table.
	 *
	 * @subcommand check-setup
	 */
	public function check_setup( $args, $assoc ) {
		$rows = array();
		$bad  = 0;
		foreach ( CLS_Setup::steps() as $step ) {
			$state  = null === $step[0] ? 'check' : ( $step[0] ? 'done' : 'to do' );
			$bad   += 'to do' === $state ? 1 : 0;
			$rows[] = array(
				'check'  => wp_strip_all_tags( $step[1] ),
				'result' => $state,
				'detail' => html_entity_decode( wp_strip_all_tags( $step[2] ), ENT_QUOTES, 'UTF-8' ),
			);
		}
		foreach ( CLS_Health::tests( array( 'direct' => array() ) )['direct'] as $test ) {
			$result = call_user_func( $test['test'] );
			$bad   += 'critical' === $result['status'] ? 1 : 0;
			$rows[] = array(
				'check'  => $test['label'],
				'result' => 'good' === $result['status'] ? 'done' : $result['status'],
				'detail' => html_entity_decode( wp_strip_all_tags( $result['label'] . '. ' . $result['description'] ), ENT_QUOTES, 'UTF-8' ),
			);
		}
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, 'check,result,detail' );
		if ( $bad ) {
			WP_CLI::error( sprintf( '%d check(s) need work.', $bad ) );
		}
		WP_CLI::success( 'Everything that can be checked here is done.' );
	}

	/**
	 * Copies licenses into the license tables now, or shows how far the copy is.
	 *
	 * ## OPTIONS
	 *
	 * [--status]
	 * : Only show how far the copy is.
	 *
	 * [--verify]
	 * : Compare every license with its rows and list the ones that differ.
	 *
	 * [--again]
	 * : Copy every license again, from the start.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cielo-license migrate
	 *     wp cielo-license migrate --verify
	 */
	public function migrate( $args, $assoc ) {
		if ( ! CLS_Store::ready() ) {
			WP_CLI::error( 'The license tables are not made yet. Open any admin page once, then try again.' );
		}
		if ( ! empty( $assoc['status'] ) ) {
			$p = CLS_Store::progress();
			WP_CLI::log( CLS_Store::status_line()[1] );
			WP_CLI::log( sprintf( 'State: %s. Copied: %d. Last id: %d.', $p['state'], $p['copied'], $p['last_id'] ) );
			return;
		}
		if ( ! empty( $assoc['verify'] ) ) {
			$bad = CLS_Store::verify();
			if ( $bad ) {
				WP_CLI::error( sprintf( '%d license(s) differ from their rows: %s. Run: wp cielo-license migrate --again', count( $bad ), implode( ', ', $bad ) ) );
			}
			WP_CLI::success( 'Every license matches its rows.' );
			return;
		}
		if ( ! empty( $assoc['again'] ) || 'done' !== CLS_Store::progress()['state'] ) {
			if ( ! empty( $assoc['again'] ) || 'pending' === CLS_Store::progress()['state'] ) {
				CLS_Store::start();
			}
			do {
				$n = CLS_Store::migrate();
				if ( $n ) {
					WP_CLI::log( sprintf( 'Copied %d.', $n ) );
				}
			} while ( $n );
			wp_clear_scheduled_hook( 'cls_store_migrate' );
		}
		WP_CLI::success( CLS_Store::status_line()[1] );
	}
}
