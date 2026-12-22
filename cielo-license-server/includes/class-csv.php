<?php
/**
 * Licenses as CSV: a download for spreadsheets, and an import from CSV files made
 * by this plugin or by other license plugins (Easy Digital Downloads Software
 * Licensing, License Manager for WooCommerce, or any file with similar columns).
 * An import is turned into a licenses backup and goes through Restore's dry run,
 * so nothing changes before the admin confirms, and keys already here are never
 * changed.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Csv {

	/** Columns of the CSV download, in order. */
	const COLUMNS = array( 'key', 'email', 'plugin', 'plan', 'kind', 'status', 'expires', 'max_sites', 'sites', 'created' );

	public static function init() {
		add_action( 'admin_post_cls_export_csv', array( __CLASS__, 'download' ) );
	}

	/**
	 * Header names other plugins use, for each of our columns (lower case, with
	 * spaces and dashes read as underscores).
	 */
	public static function aliases() {
		return array(
			'key'       => array( 'key', 'license_key', 'licence_key', 'license', 'license_code', 'serial', 'serial_key' ),
			'email'     => array( 'email', 'customer_email', 'user_email', 'owner_email', 'purchaser_email', 'billing_email', 'customer' ),
			'plugin'    => array( 'plugin', 'product', 'product_slug', 'slug', 'download', 'download_slug' ),
			'plan'      => array( 'plan', 'price_name', 'variation' ),
			'kind'      => array( 'kind', 'type' ),
			'status'    => array( 'status', 'license_status', 'state' ),
			'expires'   => array( 'expires', 'expiration', 'expires_at', 'expiration_date', 'expiry', 'valid_until', 'end_date' ),
			'max_sites' => array( 'max_sites', 'activation_limit', 'times_activated_max', 'site_limit', 'limit', 'max_activations', 'sites_allowed' ),
			'sites'     => array( 'sites', 'domains', 'activated_sites', 'activations', 'urls', 'site_urls' ),
			'created'   => array( 'created', 'date_created', 'created_at', 'date', 'purchase_date' ),
			'user_id'   => array( 'user_id', 'customer_id' ),
		);
	}

	/* ---------- Download ---------- */

	/** One row per license, trash included (status "trash"). */
	public static function rows() {
		$data = CLS_Restore::export();
		$rows = array( self::COLUMNS );
		foreach ( $data['licenses'] as $license ) {
			$meta    = $license['meta'];
			$get     = function ( $key ) use ( $meta ) {
				return isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) ? (string) $meta[ $key ] : '';
			};
			$domains = isset( $meta['_license_domains'] ) && is_array( $meta['_license_domains'] ) ? $meta['_license_domains'] : array();
			$rows[]  = array(
				$get( '_license_key' ),
				$get( '_license_email' ),
				$get( '_license_plugin' ),
				$get( '_license_plan' ),
				$get( '_license_kind' ),
				'trash' === $license['status'] ? 'trash' : ( '' !== $get( '_license_status' ) ? $get( '_license_status' ) : 'active' ),
				$get( '_license_expires' ),
				$get( '_license_max_domains' ),
				implode( ' ', $domains ),
				(string) $license['date'],
			);
		}
		return $rows;
	}

	/** A cell made safe for spreadsheets: no formula can start it. */
	public static function cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	public static function download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_export_csv', 'cls_nonce' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cielo-licenses-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the download.
		foreach ( self::rows() as $row ) {
			fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $row ), ',', '"', '\\' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streams the download.
		exit;
	}

	/* ---------- Import ---------- */

	/** Whether an uploaded file's text looks like CSV rather than a JSON backup. */
	public static function looks_like_csv( $text ) {
		$text = ltrim( (string) $text, "\xEF\xBB\xBF \t\r\n" );
		return '' !== $text && '{' !== $text[0];
	}

	/**
	 * Turns CSV text into a licenses backup that CLS_Restore can check and apply.
	 *
	 * @param string $text     The file.
	 * @param array  $defaults { plugin, plan }: for rows that name none.
	 * @return array|WP_Error
	 */
	public static function to_backup( $text, $defaults = array() ) {
		$text  = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
		$lines = preg_split( '/\r\n|\n|\r/', $text );
		$first = '';
		foreach ( $lines as $line ) {
			if ( '' !== trim( $line ) ) {
				$first = $line;
				break;
			}
		}
		$delimiter = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ( substr_count( $first, "\t" ) > substr_count( $first, ',' ) ? "\t" : ',' );
		$handle    = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Parses text in memory.
		fwrite( $handle, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In memory.
		rewind( $handle );
		$header = null;
		$map    = array();
		$rows   = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter, '"', '\\' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reads rows.
			if ( null === $header ) {
				if ( array( null ) === $row ) {
					continue;
				}
				$header = $row;
				foreach ( $row as $i => $name ) {
					$name = strtolower( trim( preg_replace( '/[\s\-]+/', '_', (string) $name ), '_' ) );
					foreach ( self::aliases() as $column => $names ) {
						if ( ! isset( $map[ $column ] ) && in_array( $name, $names, true ) ) {
							$map[ $column ] = $i;
						}
					}
				}
				continue;
			}
			if ( array( null ) !== $row ) {
				$rows[] = $row;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In memory.
		if ( ! isset( $map['key'] ) ) {
			return new WP_Error( 'cls_csv_no_key', __( 'This CSV file has no license key column (for example "key" or "license_key").', 'cielo-license-server' ) );
		}
		$plugin_default = isset( $defaults['plugin'] ) ? sanitize_key( $defaults['plugin'] ) : '';
		$plan_default   = isset( $defaults['plan'] ) ? sanitize_key( $defaults['plan'] ) : '';
		$licenses       = array();
		foreach ( $rows as $row ) {
			$get    = function ( $column ) use ( $row, $map ) {
				return isset( $map[ $column ], $row[ $map[ $column ] ] ) ? trim( (string) $row[ $map[ $column ] ] ) : '';
			};
			$key    = ltrim( $get( 'key' ), "'" );
			$email  = strtolower( sanitize_email( $get( 'email' ) ) );
			$user   = $get( 'user_id' );
			if ( '' === $email && ctype_digit( $user ) ) {
				$account = get_userdata( (int) $user );
				$email   = $account ? strtolower( (string) $account->user_email ) : '';
			}
			$plugin  = sanitize_key( $get( 'plugin' ) );
			$chosen  = '' === $plugin || ctype_digit( $plugin ) || ( ! cls_product( $plugin ) && 'all-access' !== $plugin );
			$plugin  = $chosen ? $plugin_default : $plugin; // Other plugins name products by id: use the chosen one.
			$plan    = sanitize_key( $get( 'plan' ) );
			$plan    = '' === $plan && $chosen ? $plan_default : $plan; // The chosen plan goes with the chosen plugin only.
			$kind    = sanitize_key( $get( 'kind' ) );
			$status  = self::status( $get( 'status' ) );
			$expires = self::date( $get( 'expires' ) );
			$max     = $get( 'max_sites' );
			$sites   = array();
			foreach ( preg_split( '/[\s,;|]+/', $get( 'sites' ) ) as $site ) {
				$domain = '' !== $site ? cls_normalize_domain( $site ) : '';
				if ( '' !== $domain && ! in_array( $domain, $sites, true ) ) {
					$sites[] = $domain;
				}
			}
			$created = $get( 'created' );
			$time    = '' !== $created ? strtotime( $created . ( preg_match( '/[a-z]|[+\-]\d\d:?\d\d$/i', $created ) ? '' : ' UTC' ) ) : false;
			$meta    = array(
				'_license_key'     => $key,
				'_license_email'   => $email,
				'_license_plugin'  => $plugin,
				'_license_plan'    => $plan,
				'_license_kind'    => in_array( $kind, array( 'free', 'paid', 'manual' ), true ) ? $kind : 'manual',
				'_license_status'  => 'trash' === $status ? 'active' : $status,
				'_license_domains' => $sites,
			);
			if ( '' !== $expires ) {
				$meta['_license_expires'] = $expires;
			}
			if ( '' !== $max && is_numeric( $max ) ) {
				$meta['_license_max_domains'] = max( 0, (int) $max );
			}
			if ( '' === $plan ) {
				unset( $meta['_license_plan'] );
			}
			$licenses[] = array(
				'title'       => $email ? $email : $key,
				'status'      => 'trash' === $status ? 'trash' : 'publish',
				'date'        => $time ? gmdate( 'Y-m-d H:i:s', $time ) : '',
				'owner_email' => $email,
				'meta'        => '' === $plugin ? array( '_license_key' => '' ) : $meta, // No plugin: unreadable.
			);
		}
		return array(
			'plugin'   => 'cielo-license-server',
			'format'   => 0,
			'source'   => 'csv',
			'version'  => '',
			'site'     => '',
			'made'     => gmdate( 'c' ),
			'settings' => array(),
			'licenses' => $licenses,
		);
	}

	/** A status from any license plugin, as active, revoked, expired or trash. */
	public static function status( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( in_array( $value, array( 'revoked', 'disabled', 'blocked', 'suspended', '5' ), true ) ) {
			return 'revoked';
		}
		if ( in_array( $value, array( 'expired', 'ended' ), true ) ) {
			return 'expired';
		}
		if ( 'trash' === $value ) {
			return 'trash';
		}
		return 'active'; // active, inactive, sold, delivered, valid, 1-4, empty.
	}

	/** An end date as Y-m-d, or '' for lifetime or none. */
	public static function date( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || in_array( strtolower( $value ), array( 'lifetime', 'never', 'unlimited', 'none', '0', 'null' ), true ) || 0 === strpos( $value, '0000-00-00' ) ) {
			return '';
		}
		$time = strtotime( $value );
		return $time ? gmdate( 'Y-m-d', $time ) : '';
	}
}
