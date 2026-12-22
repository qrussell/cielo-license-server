<?php
/**
 * Licenses > Library: templates, content and add-ons that only licensed sites get.
 *
 * An item belongs to a product and has a kind, a slug, a title and versions, each
 * with its file. Kinds:
 *   template, content  data for the plugin to use: a JSON file, never PHP. For
 *                      plans that include "templates".
 *   addon              a plugin of its own as a zip. For plans that include "addons".
 *
 * Files are kept in a private folder (dir()) under names that say nothing and are
 * only sent by this class, through a link signed for one site and one hour. The
 * License API's `catalog` lists what a site may have and `fetch` gives the link
 * (docs/API.md). Once a license ends both refuse; what a site has stays there.
 *
 * Tables: cls_items (one row per version) and cls_item_downloads (which site
 * downloaded which version, how often, without IP addresses).
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Library {

	const PAGE = 'cls-library';

	/** Largest template or content file, in bytes: sites keep them in their database. */
	const MAX_DATA = 2 * MB_IN_BYTES;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_cls_library_add', array( __CLASS__, 'post_add' ) );
		add_action( 'admin_post_cls_library_delete', array( __CLASS__, 'post_delete' ) );
	}

	/** Kind => [ name, what a plan must include, what it is ]. */
	public static function kinds() {
		return array(
			'template' => array( __( 'Template', 'cielo-license-server' ), 'templates', __( 'a design or template pack the plugin can use: a JSON file.', 'cielo-license-server' ) ),
			'content'  => array( __( 'Content', 'cielo-license-server' ), 'templates', __( 'presets, blocks or texts that keep arriving: a JSON file.', 'cielo-license-server' ) ),
			'addon'    => array( __( 'Add-on', 'cielo-license-server' ), 'addons', __( 'a plugin of its own that adds to this one: a zip file.', 'cielo-license-server' ) ),
		);
	}

	/* ---------- Tables ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_items';
	}

	private static function downloads_table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_item_downloads';
	}

	/** @return string[] For dbDelta(). */
	public static function schema( $charset ) {
		$items     = self::table();
		$downloads = self::downloads_table();
		return array(
			"CREATE TABLE {$items} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
plugin varchar(64) NOT NULL,
slug varchar(64) NOT NULL,
version varchar(40) NOT NULL,
kind varchar(10) NOT NULL,
title varchar(190) NOT NULL DEFAULT '',
needs varchar(40) NOT NULL DEFAULT '',
file varchar(64) NOT NULL,
size bigint(20) unsigned NOT NULL DEFAULT 0,
sha256 char(64) NOT NULL,
added bigint(20) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY item (plugin,slug,version)
) {$charset};",
			"CREATE TABLE {$downloads} (
item_id bigint(20) unsigned NOT NULL,
domain varchar(190) NOT NULL,
times int(10) unsigned NOT NULL DEFAULT 0,
last bigint(20) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (item_id,domain),
KEY domain (domain)
) {$charset};",
		);
	}

	/* ---------- Files ---------- */

	/**
	 * The private folder. By default cls-library in uploads, closed to the web by
	 * the rules in it where the web server reads them; CLS_LIBRARY_DIR in
	 * wp-config.php can name a folder outside the web root instead.
	 */
	public static function dir() {
		$dir = defined( 'CLS_LIBRARY_DIR' ) && CLS_LIBRARY_DIR ? CLS_LIBRARY_DIR : wp_upload_dir( null, false )['basedir'] . '/cls-library';
		return untrailingslashit( $dir );
	}

	/** Makes the folder with its deny rules. */
	private static function make_dir() {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$files = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\" /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Nothing to see here.\n",
			'probe.txt'  => "cls-library\n",
		);
		foreach ( $files as $name => $text ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The plugin's own folder.
			}
		}
		return wp_is_writable( $dir );
	}

	/** Whether the web server hands out files from the folder although it should not. Asked at most once a day. */
	public static function exposed() {
		$uploads = wp_upload_dir( null, false );
		if ( 0 !== strpos( self::dir(), $uploads['basedir'] . '/' ) || ! file_exists( self::dir() . '/probe.txt' ) ) {
			return false;
		}
		$known = get_transient( 'cls_library_probe' );
		if ( false === $known ) {
			$answer = wp_remote_get( $uploads['baseurl'] . substr( self::dir(), strlen( $uploads['basedir'] ) ) . '/probe.txt', array( 'timeout' => 5 ) );
			$known  = ! is_wp_error( $answer ) && 200 === (int) wp_remote_retrieve_response_code( $answer ) && 0 === strpos( wp_remote_retrieve_body( $answer ), 'cls-library' ) ? 'open' : 'closed';
			set_transient( 'cls_library_probe', $known, DAY_IN_SECONDS );
		}
		return 'open' === $known;
	}

	/** Checks a file for its kind. @return true|WP_Error */
	public static function check_file( $path, $kind ) {
		if ( 'addon' !== $kind ) {
			if ( filesize( $path ) > self::MAX_DATA ) {
				/* translators: %s: size */
				return new WP_Error( 'cls_item_big', sprintf( __( 'The file is larger than %s.', 'cielo-license-server' ), size_format( self::MAX_DATA ) ) );
			}
			$text = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- An uploaded file.
			$data = json_decode( $text, true );
			if ( ! is_array( $data ) || false !== stripos( $text, '<?php' ) || false !== strpos( $text, '<?=' ) ) {
				return new WP_Error( 'cls_item_json', __( 'A template or content item must be a JSON file, without PHP in it.', 'cielo-license-server' ) );
			}
			return true;
		}
		$files = self::zip_files( $path );
		$tops  = array();
		foreach ( $files as $name => $text ) {
			$tops[ strtok( $name, '/' ) ] = true;
			if ( false !== strpos( $name, '../' ) || false !== strpos( $name, '\\' ) || '/' === $name[0] ) {
				$tops = array();
				break;
			}
		}
		foreach ( 1 === count( $tops ) ? $files : array() as $text ) {
			if ( is_string( $text ) && preg_match( '/^[ \t\/*#@]*Plugin Name:\s*\S/mi', $text ) ) {
				return true;
			}
		}
		return new WP_Error( 'cls_item_zip', __( 'An add-on must be a plugin\'s zip: one folder with the plugin in it.', 'cielo-license-server' ) );
	}

	/** Names in a zip; the start of each PHP file directly in the top folder as its value, null for the rest. */
	private static function zip_files( $path ) {
		$out  = array();
		$main = function ( $name ) {
			return 1 === preg_match( '#^[^/]+/[^/]+\.php$#', $name );
		};
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return array();
			}
			for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's name.
				$name         = (string) $zip->getNameIndex( $i );
				$out[ $name ] = $main( $name ) ? (string) $zip->getFromIndex( $i, 8192 ) : null;
			}
			$zip->close();
			unset( $out[''] );
			return $out;
		}
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$zip = new PclZip( $path );
		foreach ( (array) $zip->listContent() as $entry ) {
			$name = isset( $entry['filename'] ) ? (string) $entry['filename'] : '';
			if ( '' !== $name ) {
				$got          = $main( $name ) ? $zip->extract( PCLZIP_OPT_BY_INDEX, (string) $entry['index'], PCLZIP_OPT_EXTRACT_AS_STRING ) : 0;
				$out[ $name ] = is_array( $got ) && isset( $got[0]['content'] ) ? substr( $got[0]['content'], 0, 8192 ) : null;
			}
		}
		return $out;
	}

	/* ---------- Items ---------- */

	private static function clean( $row ) {
		foreach ( array( 'id', 'size', 'added', 'times', 'sites' ) as $key ) {
			if ( isset( $row[ $key ] ) ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}
		return $row;
	}

	/** Every version as it is kept, for a backup's copy. */
	public static function rows() {
		global $wpdb;
		$table = self::table();
		return array_map( array( __CLASS__, 'clean' ), (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/** On a backup: the list is the master's. The files are not copied, so only the list is answered. */
	public static function set_rows( array $rows ) {
		global $wpdb;
		if ( self::rows() === $rows ) {
			return;
		}
		$table = self::table();
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$columns = array_flip( array( 'id', 'plugin', 'slug', 'version', 'kind', 'title', 'needs', 'file', 'size', 'sha256', 'added' ) );
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$wpdb->insert( $table, array_intersect_key( $row, $columns ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			}
		}
	}

	/** Every version with its downloads: product, item and newest version first. */
	public static function all( $plugin = '' ) {
		global $wpdb;
		$items     = self::table();
		$downloads = self::downloads_table();
		$where     = '' === $plugin ? '' : $wpdb->prepare( 'WHERE i.plugin = %s', $plugin );
		$rows      = array_map( array( __CLASS__, 'clean' ), (array) $wpdb->get_results( "SELECT i.*, COALESCE( SUM( d.times ), 0 ) times, COUNT( d.domain ) sites FROM {$items} i LEFT JOIN {$downloads} d ON d.item_id = i.id {$where} GROUP BY i.id", ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- The plugin's own tables; prepared above.
		usort(
			$rows,
			function ( $a, $b ) {
				$order = strcmp( $a['plugin'] . ' ' . $a['slug'], $b['plugin'] . ' ' . $b['slug'] );
				return $order ? $order : version_compare( $b['version'], $a['version'] );
			}
		);
		return $rows;
	}

	/** The newest version of each item of a product: slug => row. */
	public static function newest( $plugin ) {
		$out = array();
		foreach ( self::all( $plugin ) as $row ) {
			if ( ! isset( $out[ $row['slug'] ] ) ) {
				$out[ $row['slug'] ] = $row;
			}
		}
		return $out;
	}

	private static function get( $id ) {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		return $row ? self::clean( $row ) : null;
	}

	/**
	 * Adds an item, or a new version of one.
	 *
	 * @param array  $item plugin, kind, slug, version, title, needs.
	 * @param string $path The file; it is copied.
	 * @return int|WP_Error Its id.
	 */
	public static function add( array $item, $path ) {
		global $wpdb;
		$item = array_merge( array_fill_keys( array( 'plugin', 'kind', 'slug', 'version', 'title', 'needs' ), '' ), $item );
		$slug = substr( sanitize_key( $item['slug'] ), 0, 64 );
		$old  = self::newest( $item['plugin'] );
		if ( ! cls_product( $item['plugin'] ) || ! isset( self::kinds()[ $item['kind'] ] ) || '' === $slug ) {
			return new WP_Error( 'cls_item_fields', __( 'Choose a product and a kind, and give the item an ID.', 'cielo-license-server' ) );
		}
		foreach ( array( 'version', 'needs' ) as $field ) {
			if ( ( 'version' === $field || '' !== $item[ $field ] ) && ! preg_match( '/^\d[0-9A-Za-z.+\-]{0,38}$/', $item[ $field ] ) ) {
				return new WP_Error( 'cls_item_version', __( 'Write versions like 1.0 or 1.2.3.', 'cielo-license-server' ) );
			}
		}
		if ( isset( $old[ $slug ] ) && $old[ $slug ]['kind'] !== $item['kind'] ) {
			return new WP_Error( 'cls_item_kind', __( 'This item has another kind. Pick another ID.', 'cielo-license-server' ) );
		}
		foreach ( self::all( $item['plugin'] ) as $row ) {
			if ( $row['slug'] === $slug && 0 === version_compare( $row['version'], $item['version'] ) ) {
				return new WP_Error( 'cls_item_same', __( 'This version is there already. Sites only notice a higher version number.', 'cielo-license-server' ) );
			}
		}
		$good = is_readable( $path ) ? self::check_file( $path, $item['kind'] ) : new WP_Error( 'cls_item_file', __( 'Choose a file.', 'cielo-license-server' ) );
		if ( is_wp_error( $good ) ) {
			return $good;
		}
		$file = bin2hex( random_bytes( 20 ) ) . '.bin';
		if ( ! self::make_dir() || ! copy( $path, self::dir() . '/' . $file ) ) {
			return new WP_Error( 'cls_item_dir', __( 'The file could not be saved: the uploads folder is not writable.', 'cielo-license-server' ) );
		}
		$title = trim( mb_substr( sanitize_text_field( $item['title'] ), 0, 190 ) );
		$saved = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			self::table(),
			array(
				'plugin'  => $item['plugin'],
				'slug'    => $slug,
				'version' => $item['version'],
				'kind'    => $item['kind'],
				'title'   => '' !== $title ? $title : ( isset( $old[ $slug ] ) ? $old[ $slug ]['title'] : $slug ),
				'needs'   => $item['needs'],
				'file'    => $file,
				'size'    => (int) filesize( $path ),
				'sha256'  => (string) hash_file( 'sha256', $path ),
				'added'   => time(),
			)
		);
		if ( ! $saved ) {
			wp_delete_file( self::dir() . '/' . $file );
			return new WP_Error( 'cls_item_dir', __( 'The item could not be saved.', 'cielo-license-server' ) );
		}
		$id = (int) $wpdb->insert_id;
		CLS_Audit::log( 'item_added', 0, array( 'product' => $item['plugin'], 'item' => $slug . ' ' . $item['version'] ) );
		return $id;
	}

	public static function delete( $id ) {
		global $wpdb;
		$item = self::get( $id );
		if ( ! $item ) {
			return false;
		}
		wp_delete_file( self::dir() . '/' . $item['file'] );
		$wpdb->delete( self::table(), array( 'id' => $item['id'] ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		$wpdb->delete( self::downloads_table(), array( 'item_id' => $item['id'] ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		CLS_Audit::log( 'item_deleted', 0, array( 'product' => $item['plugin'], 'item' => $item['slug'] . ' ' . $item['version'] ) );
		return true;
	}

	/* ---------- For the License API ---------- */

	/** In the signed terms: a mark that changes when a product's library does, so sites only ask then. "" without items. */
	public static function mark( $plugin ) {
		$items = self::newest( $plugin );
		return $items ? substr( md5( implode( '|', wp_list_pluck( $items, 'sha256' ) ) . implode( '|', wp_list_pluck( $items, 'version' ) ) ), 0, 12 ) : '';
	}

	/** The newest items a license with these includes may have: slug => row. */
	private static function allowed( $plugin, array $includes ) {
		$kinds = self::kinds();
		return array_filter(
			self::newest( $plugin ),
			function ( $item ) use ( $kinds, $includes ) {
				return isset( $kinds[ $item['kind'] ] ) && in_array( $kinds[ $item['kind'] ][1], $includes, true );
			}
		);
	}

	/** The `catalog` answer's items: a JSON text, whose SHA-256 is signed as package_sha256. */
	public static function catalog( $plugin, array $includes ) {
		$out = array();
		foreach ( self::allowed( $plugin, $includes ) as $item ) {
			$out[] = array_intersect_key( $item, array_flip( array( 'slug', 'kind', 'version', 'title', 'size', 'sha256', 'needs' ) ) );
		}
		$json = (string) wp_json_encode( $out );
		return array(
			'items'          => $json,
			'package_sha256' => hash( 'sha256', $json ),
		);
	}

	/** The `fetch` answer's link for one item, or null when this license may not have it. */
	public static function fetch( $plugin, array $includes, $slug, $license_id, $domain ) {
		$items = self::allowed( $plugin, $includes );
		if ( ! isset( $items[ $slug ] ) ) {
			return null;
		}
		$args      = array(
			'i' => $items[ $slug ]['id'],
			'l' => (int) $license_id,
			'd' => $domain,
			'e' => time() + HOUR_IN_SECONDS,
		);
		$args['s'] = self::sign( $args );
		return array(
			'new_version'    => $items[ $slug ]['version'],
			'package'        => add_query_arg( array_map( 'rawurlencode', $args ), cls_api_url() . 'item' ),
			'package_sha256' => $items[ $slug ]['sha256'],
		);
	}

	private static function sign( array $args ) {
		return hash_hmac( 'sha256', $args['i'] . '|' . $args['l'] . '|' . $args['d'] . '|' . $args['e'], wp_salt( 'auth' ) . 'cls-item' );
	}

	/** What a license (0 = a site on the allow list) may have for a product now, or null when it is not valid there. */
	private static function includes_now( $license_id, $plugin, $domain ) {
		if ( CLS_Sites::blocked( $domain ) ) {
			return null;
		}
		if ( ! $license_id ) {
			return cls_has_full_access( $domain, $plugin ) ? array_keys( cls_include_types() ) : null;
		}
		$license = 'cielo_license' === get_post_type( $license_id ) ? cls_license( $license_id ) : null;
		return $license && 'active' === $license['status'] && ! cls_is_past( $license['expires'] ) && cls_license_has_site( $license, $domain ) && cls_license_covers( $license, $plugin ) ? cls_license_includes( $license ) : null;
	}

	/** The file behind a link from fetch(): checked again, counted and sent. Answers with a status when it may not. */
	public static function send( WP_REST_Request $request ) {
		$args   = array(
			'i' => (int) $request->get_param( 'i' ),
			'l' => (int) $request->get_param( 'l' ),
			'd' => cls_normalize_domain( (string) $request->get_param( 'd' ) ),
			'e' => (int) $request->get_param( 'e' ),
		);
		$refuse = function ( $status, $code ) {
			return new WP_REST_Response( array( 'status' => $status ), $code );
		};
		if ( $args['e'] < time() || ! hash_equals( self::sign( $args ), (string) $request->get_param( 's' ) ) ) {
			return $refuse( 'link_expired', 403 );
		}
		$item     = self::get( $args['i'] );
		$includes = $item ? self::includes_now( $args['l'], $item['plugin'], $args['d'] ) : null;
		if ( null === $includes || ! in_array( self::kinds()[ $item['kind'] ][1], $includes, true ) ) {
			return $refuse( 'invalid', 403 );
		}
		$path = self::dir() . '/' . $item['file'];
		if ( ! is_readable( $path ) ) {
			return $refuse( 'unavailable', 503 );
		}
		self::count( $item['id'], $args['d'] );
		nocache_headers();
		header( 'Content-Type: ' . ( 'addon' === $item['kind'] ? 'application/zip' : 'application/json' ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . $item['slug'] . '-' . $item['version'] . ( 'addon' === $item['kind'] ? '.zip' : '.json' ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Sends a file of the plugin's own.
		exit;
	}

	/* ---------- Downloads ---------- */

	private static function count( $id, $domain ) {
		global $wpdb;
		$table = self::downloads_table();
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (item_id, domain, times, last) VALUES (%d, %s, 1, %d) ON DUPLICATE KEY UPDATE times = times + 1, last = VALUES(last)", $id, substr( $domain, 0, 190 ), time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/** What a site downloaded: [ { plugin, slug, version, title, times, last } ], the last one first. */
	public static function downloads_of( $domain ) {
		global $wpdb;
		$items     = self::table();
		$downloads = self::downloads_table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT i.plugin, i.slug, i.version, i.title, d.times, d.last FROM {$downloads} d JOIN {$items} i ON i.id = d.item_id WHERE d.domain = %s ORDER BY d.last DESC", $domain ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own tables.
	}

	/** Forgets which site it was (privacy erasure). */
	public static function forget( $domain ) {
		global $wpdb;
		$wpdb->delete( self::downloads_table(), array( 'domain' => (string) $domain ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/* ---------- Licenses > Library ---------- */

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Library', 'cielo-license-server' ), __( 'Library', 'cielo-license-server' ), 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
	}

	private static function url( array $args = array() ) {
		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'edit.php?post_type=cielo_license&page=' . self::PAGE ) );
	}

	private static function guard( $nonce = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		if ( '' !== $nonce ) {
			check_admin_referer( $nonce, 'cls_nonce' );
		}
	}

	public static function page() {
		self::guard();
		$products = cls_products();
		$items    = self::all();
		$kinds    = self::kinds();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only picks a message and fills in the form after a redirect.
		$done  = isset( $_GET['cls_done'] ) ? sanitize_key( wp_unslash( $_GET['cls_done'] ) ) : '';
		$error = 'error' === $done ? (string) get_transient( 'cls_library_error_' . get_current_user_id() ) : '';
		$fill  = isset( $_GET['item'] ) ? self::get( absint( $_GET['item'] ) ) : null;
		// phpcs:enable
		$seen = array();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Library', 'cielo-license-server' ); ?></h1> <?php CLS_Help::the_link( 'library-templates-content-and-add-ons', __( 'Help guide', 'cielo-license-server' ) ); ?>
			<p><?php esc_html_e( 'Templates, content and add-ons that only licensed sites can download. A plan must include Templates and content, or Add-ons. When a license ends, a site keeps what it has and gets nothing new.', 'cielo-license-server' ); ?></p>
			<?php if ( 'added' === $done || 'deleted' === $done ) : ?>
				<div class="notice notice-success inline"><p><?php echo esc_html( 'added' === $done ? __( 'Added. Sites notice it at their next check, within about 12 hours.', 'cielo-license-server' ) : __( 'Deleted here. Sites that have it keep it.', 'cielo-license-server' ) ); ?></p></div>
			<?php elseif ( '' !== $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>
			<?php if ( self::exposed() ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( sprintf( /* translators: 1: folder, 2: constant */ __( 'Your web server ignores the rules that close the folder %1$s. The file names can\'t be guessed, but to be safe, deny access to it in the web server\'s settings, or name a folder outside the website with %2$s in wp-config.php.', 'cielo-license-server' ), self::dir(), 'CLS_LIBRARY_DIR' ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $items ) : ?>
				<p><em><?php esc_html_e( 'Nothing here yet.', 'cielo-license-server' ); ?></em></p>
			<?php else : ?>
			<table class="widefat striped cls-library">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Item', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Product', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Kind', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Version', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Needs', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Size', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Downloads', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Added', 'cielo-license-server' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'cielo-license-server' ); ?></span></th>
				</tr></thead>
				<tbody>
				<?php
				foreach ( $items as $item ) :
					$name  = isset( $products[ $item['plugin'] ] ) ? $products[ $item['plugin'] ]['name'] : $item['plugin'];
					$first = ! isset( $seen[ $item['plugin'] . '|' . $item['slug'] ] );
					$seen[ $item['plugin'] . '|' . $item['slug'] ] = true;
					?>
					<tr>
						<td><strong><?php echo esc_html( $item['title'] ); ?></strong><br><code><?php echo esc_html( $item['slug'] ); ?></code></td>
						<td><?php echo esc_html( $name ); ?></td>
						<td><?php echo esc_html( isset( $kinds[ $item['kind'] ] ) ? $kinds[ $item['kind'] ][0] : $item['kind'] ); ?></td>
						<td><?php echo esc_html( $item['version'] ); ?><?php echo $first ? '' : ' <em>' . esc_html__( '(older)', 'cielo-license-server' ) . '</em>'; ?></td>
						<td><?php echo esc_html( '' !== $item['needs'] ? $name . ' ' . $item['needs'] : '' ); ?></td>
						<td><?php echo esc_html( size_format( $item['size'] ) ); ?></td>
						<td><?php echo esc_html( sprintf( /* translators: 1: downloads, 2: sites */ __( '%1$s on %2$s sites', 'cielo-license-server' ), number_format_i18n( $item['times'] ), number_format_i18n( $item['sites'] ) ) ); ?></td>
						<td><?php echo esc_html( wp_date( 'Y-m-d', $item['added'] ) ); ?></td>
						<td>
							<?php if ( $first ) : ?>
								<a href="<?php echo esc_url( self::url( array( 'item' => $item['id'] ) ) . '#cls-library-add' ); ?>"><?php esc_html_e( 'New version', 'cielo-license-server' ); ?></a> |
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
								<input type="hidden" name="action" value="cls_library_delete"><input type="hidden" name="item" value="<?php echo esc_attr( $item['id'] ); ?>">
								<?php wp_nonce_field( 'cls_library_delete_' . $item['id'], 'cls_nonce' ); ?>
								<button type="submit" class="button-link button-link-delete" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: item, 2: version */ __( 'Delete %1$s %2$s', 'cielo-license-server' ), $item['title'], $item['version'] ) ); ?>"><?php esc_html_e( 'Delete', 'cielo-license-server' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>

			<h2 id="cls-library-add"><?php echo esc_html( $fill ? sprintf( /* translators: %s: item */ __( 'New version of %s', 'cielo-license-server' ), $fill['title'] ) : __( 'Add an item', 'cielo-license-server' ) ); ?></h2>
			<?php if ( ! $products ) : ?>
				<p><?php esc_html_e( 'Add a product first, under Licenses > Settings.', 'cielo-license-server' ); ?></p>
			<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="cls_library_add">
				<?php wp_nonce_field( 'cls_library_add', 'cls_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr><th><label for="cls-lib-plugin"><?php esc_html_e( 'Product', 'cielo-license-server' ); ?></label></th><td><select id="cls-lib-plugin" name="plugin">
						<?php foreach ( $products as $slug => $product ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $fill && $fill['plugin'] === $slug ); ?>><?php echo esc_html( $product['name'] ); ?></option>
						<?php endforeach; ?>
					</select></td></tr>
					<tr><th><label for="cls-lib-kind"><?php esc_html_e( 'Kind', 'cielo-license-server' ); ?></label></th><td><select id="cls-lib-kind" name="kind">
						<?php foreach ( $kinds as $key => $kind ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $fill && $fill['kind'] === $key ); ?>><?php echo esc_html( $kind[0] ); ?></option>
						<?php endforeach; ?>
					</select>
					<ul class="cls-choices">
						<?php foreach ( $kinds as $kind ) : ?>
							<li><strong><?php echo esc_html( $kind[0] ); ?></strong>: <?php echo esc_html( $kind[2] ); ?></li>
						<?php endforeach; ?>
					</ul></td></tr>
					<tr><th><label for="cls-lib-title"><?php esc_html_e( 'Title', 'cielo-license-server' ); ?></label></th><td><input type="text" id="cls-lib-title" name="title" class="regular-text" maxlength="190" value="<?php echo esc_attr( $fill ? $fill['title'] : '' ); ?>" required></td></tr>
					<tr><th><label for="cls-lib-slug"><?php esc_html_e( 'ID', 'cielo-license-server' ); ?></label></th><td><input type="text" id="cls-lib-slug" name="slug" class="regular-text" maxlength="64" pattern="[a-z0-9_\-]+" value="<?php echo esc_attr( $fill ? $fill['slug'] : '' ); ?>" required><p class="description"><?php esc_html_e( 'Lower case letters, digits, - or _, such as meeting-pack. The same ID with a higher version is an update.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><label for="cls-lib-version"><?php esc_html_e( 'Version', 'cielo-license-server' ); ?></label></th><td><input type="text" id="cls-lib-version" name="version" class="small-text" value="<?php echo esc_attr( $fill ? '' : '1.0' ); ?>" required></td></tr>
					<tr><th><label for="cls-lib-needs"><?php esc_html_e( 'Needs plugin version', 'cielo-license-server' ); ?></label></th><td><input type="text" id="cls-lib-needs" name="needs" class="small-text" value="<?php echo esc_attr( $fill ? $fill['needs'] : '' ); ?>"><p class="description"><?php esc_html_e( 'The lowest version of the product it works with. Empty: any.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><label for="cls-lib-file"><?php esc_html_e( 'File', 'cielo-license-server' ); ?></label></th><td><input type="file" id="cls-lib-file" name="file" accept=".json,.zip" required></td></tr>
				</table>
				<?php submit_button( __( 'Add to the library', 'cielo-license-server' ) ); ?>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function post_add() {
		self::guard( 'cls_library_add' );
		$item = array();
		foreach ( array( 'plugin', 'kind', 'slug', 'version', 'title', 'needs' ) as $field ) {
			$item[ $field ] = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- Checked in guard(); PHP's own temporary name, checked with is_uploaded_file().
		$path  = isset( $_FILES['file']['tmp_name'] ) && is_string( $_FILES['file']['tmp_name'] ) && is_uploaded_file( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : '';
		$added = self::add( $item, $path );
		if ( is_wp_error( $added ) ) {
			set_transient( 'cls_library_error_' . get_current_user_id(), $added->get_error_message(), 5 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::url( array( 'cls_done' => is_wp_error( $added ) ? 'error' : 'added' ) ) );
		exit;
	}

	public static function post_delete() {
		$id = isset( $_POST['item'] ) ? absint( $_POST['item'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		self::guard( 'cls_library_delete_' . $id );
		self::delete( $id );
		wp_safe_redirect( self::url( array( 'cls_done' => 'deleted' ) ) );
		exit;
	}
}
