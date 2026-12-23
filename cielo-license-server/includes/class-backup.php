<?php
/**
 * A backup of the license server on another site (Licenses > Nodes). It holds the
 * same signing key, which its owner puts in wp-config.php (it is never sent), and
 * copies the master's licenses, products and settings every 15 minutes. While the
 * master is down it answers products from that copy: verify, update, and activate
 * for a site already on its license. It changes nothing for a customer: what would
 * is answered with HTTP 503, so a plugin treats it as "try again later".
 *
 * "Make this the master" turns it into a license server of its own that carries on
 * with every license, key and shop. The shops find it by themselves: it is on the
 * address list the master gave them.
 *
 * On a copied license: _cls_copy_of (its id on the master) and _cls_copy_hash.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Backup {

	const EVERY = 900;

	/** Settings that are the same on both; the rest (addresses, proxies, tokens, webhooks) belong to each site. */
	const SETTINGS = array( 'cls_products', 'cls_plans', 'cls_product_terms', 'cls_closing', 'cls_blocked', 'cls_store_name', 'cls_account_url', 'cls_terms_text', 'cls_terms', 'cls_news_text', 'cls_look', 'cls_legacy_product', 'cls_allow_list', 'cls_test_domains', 'cls_grandfathered_ips', 'cls_nodes' );

	/** License API calls a backup answers itself. */
	const ANSWERS = array( 'verify', 'update', 'update-many', 'catalog', 'public-key', 'download' );

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'every' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 15 minutes.
		add_action( 'cls_backup_copy', array( __CLASS__, 'refresh' ) );
		if ( ! self::on() ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'dispatch' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/** Whether this site is a backup of another license server. */
	public static function on() {
		return 'backup' === CLS_Node::role();
	}

	public static function every( $schedules ) {
		$schedules['cls_backup'] = array(
			'interval' => self::EVERY,
			'display'  => __( 'License server backup, every 15 minutes', 'cielo-license-server' ),
		);
		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'cls_backup_copy' ) ) {
			wp_schedule_event( time() + self::EVERY, 'cls_backup', 'cls_backup_copy' );
		}
	}

	/** Whether this site can become a backup of the store with this key id. @return true|WP_Error */
	public static function ready( $kid ) {
		if ( CLS_Signing::key_id() !== $kid ) {
			return new WP_Error( 'cls_backup_key', __( 'A backup needs the license server\'s own signing key. On that server, download it under Licenses > Setup, and put its CLS_SIGNING_SECRET line in this site\'s wp-config.php. Then connect again.', 'cielo-license-server' ) );
		}
		$counts = array_map( 'intval', (array) wp_count_posts( 'cielo_license' ) );
		unset( $counts['auto-draft'] ); // An opened "Add license" screen is not a license.
		if ( array_sum( $counts ) > 0 ) {
			return new WP_Error( 'cls_backup_full', __( 'This site already has licenses of its own. A backup must start empty, also its Trash: use another site.', 'cielo-license-server' ) );
		}
		return true;
	}

	/** The address list the master signs, for the backup's own answers. */
	public static function servers() {
		$master = CLS_Node::master();
		return isset( $master['list'] ) && is_array( $master['list'] ) ? $master['list'] : array();
	}

	/**
	 * What the master's shop offers for a product, from the copy: this site's own
	 * WooCommerce doesn't have its products.
	 *
	 * @param string $what plans or addons.
	 * @return array|null Null on a site that is not a backup.
	 */
	public static function copied( $slug, $what ) {
		if ( ! self::on() ) {
			return null;
		}
		$sale = get_option( 'cls_backup_sale', array() );
		return isset( $sale[ $slug ][ $what ] ) && is_array( $sale[ $slug ][ $what ] ) ? $sale[ $slug ][ $what ] : array();
	}

	/* ---------- On the master: what a backup gets ---------- */

	public static function copy() {
		$data     = CLS_Restore::export();
		$settings = array();
		foreach ( self::SETTINGS as $option ) {
			$settings[ $option ] = get_option( $option );
		}
		$sale = array();
		foreach ( array_keys( cls_products() ) as $slug ) {
			$sale[ $slug ] = array(
				'plans'  => CLS_Prices::signed( $slug ),
				'addons' => CLS_Prices::addons( $slug ),
			);
		}
		return array(
			'settings' => $settings,
			'installs' => $data['installs'],
			'licenses' => $data['licenses'],
			'sale'     => $sale,
			'items'    => CLS_Library::rows(),
		);
	}

	/* ---------- On the backup: taking the copy ---------- */

	/**
	 * Gets the copy when something changed. Once a day everything is written again,
	 * which undoes changes made here by hand.
	 *
	 * @param bool $anyway Also when the copy would remove most licenses.
	 * @return true|WP_Error
	 */
	public static function refresh( $anyway = false ) {
		if ( ! self::on() ) {
			wp_clear_scheduled_hook( 'cls_backup_copy' );
			return new WP_Error( 'cls_backup_off', __( 'This site is not a backup.', 'cielo-license-server' ) );
		}
		$anyway = true === $anyway;
		$master = CLS_Node::master();
		$day    = gmdate( 'Y-m-d' );
		$full   = $anyway || ! isset( $master['full'] ) || $master['full'] !== $day;
		$out    = CLS_Node::ask( 'copy', array( 'have' => $full || ! isset( $master['hash'] ) ? '' : $master['hash'] ), array(), 60 );
		if ( ! is_wp_error( $out ) && 'ok' !== $out['status'] ) {
			$out = new WP_Error( 'cls_backup_refused', isset( $out['error'] ) ? sanitize_text_field( $out['error'] ) : $out['status'] );
		}
		if ( is_wp_error( $out ) ) {
			CLS_Node::change( array( 'error' => $out->get_error_message() ) );
			return $out;
		}
		CLS_Node::learned( $out );
		CLS_Node::change( array( 'list' => array_map( 'esc_url_raw', array_filter( (array) $out['servers'], 'is_string' ) ) ) );
		if ( isset( $out['copy'] ) && is_array( $out['copy'] ) ) {
			$done = self::take( $out['copy'], $full, $anyway );
			if ( is_wp_error( $done ) ) {
				CLS_Node::change( array( 'error' => $done->get_error_message(), 'held' => true ) );
				return $done;
			}
			CLS_Node::change( array( 'hash' => (string) $out['hash'], 'full' => $day ) );
		}
		CLS_Node::change( array( 'copied' => time(), 'held' => false ) );
		return true;
	}

	/** Makes this site's licenses, products and settings the same as in a copy. */
	private static function take( array $copy, $full, $anyway ) {
		global $wpdb;
		if ( ! isset( $copy['settings'], $copy['licenses'], $copy['installs'] ) || ! is_array( $copy['settings'] ) || ! is_array( $copy['licenses'] ) ) {
			return new WP_Error( 'cls_backup_bad', __( 'The copy was not complete.', 'cielo-license-server' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- A large store's copy; some hosts forbid it.
		}
		$here = array(); // Id on the master => id here.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", '_cls_copy_of' ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Every copied license at once.
			$here[ (int) $row->meta_value ] = (int) $row->post_id;
		}
		$gone = array_diff_key( $here, array_flip( array_map( 'intval', wp_list_pluck( $copy['licenses'], 'id' ) ) ) );
		if ( ! $anyway && count( $gone ) > max( 10, count( $here ) / 2 ) ) {
			/* translators: 1: licenses that would go, 2: licenses here */
			return new WP_Error( 'cls_backup_loss', sprintf( __( 'The license server\'s copy is missing %1$d of the %2$d licenses kept here, so this backup keeps what it has. If the license server lost its data, don\'t take the copy: make this site the master.', 'cielo-license-server' ), count( $gone ), count( $here ) ) );
		}

		foreach ( self::SETTINGS as $option ) {
			if ( ! array_key_exists( $option, $copy['settings'] ) ) {
				continue;
			}
			$value = $copy['settings'][ $option ];
			if ( 'cls_products' === $option || 'cls_plans' === $option ) {
				$value = self::without_woo( is_array( $value ) ? $value : array() );
			}
			if ( false === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
		update_option( 'cls_backup_sale', isset( $copy['sale'] ) && is_array( $copy['sale'] ) ? $copy['sale'] : array(), false );
		CLS_Library::set_rows( isset( $copy['items'] ) && is_array( $copy['items'] ) ? $copy['items'] : array() );

		foreach ( $copy['licenses'] as $license ) {
			if ( ! is_array( $license ) || empty( $license['id'] ) || empty( $license['meta']['_license_key'] ) ) {
				continue;
			}
			$id   = isset( $here[ (int) $license['id'] ] ) ? $here[ (int) $license['id'] ] : 0;
			$hash = md5( (string) wp_json_encode( $license ) );
			if ( ! $id || $full || get_post_meta( $id, '_cls_copy_hash', true ) !== $hash ) {
				self::write( $id, $license, $hash );
			}
		}
		foreach ( $gone as $id ) {
			wp_delete_post( $id, true );
		}
		// When each site was first seen: everything the first time, then what is new.
		$since = $full ? 0 : time() - 2 * DAY_IN_SECONDS;
		CLS_Product_Terms::import(
			array_filter(
				(array) $copy['installs'],
				function ( $row ) use ( $since ) {
					return is_array( $row ) && isset( $row[2] ) && (int) $row[2] >= $since;
				}
			)
		);
		return true;
	}

	/** Products or plans without WooCommerce ids, which mean something else on this site. */
	private static function without_woo( array $value ) {
		foreach ( $value as $key => $inner ) {
			if ( 'woo_product_id' === $key ) {
				$value[ $key ] = 0;
			} elseif ( is_array( $inner ) ) {
				$value[ $key ] = self::without_woo( $inner );
			}
		}
		return $value;
	}

	private static function write( $id, array $license, $hash ) {
		$user = empty( $license['owner_email'] ) ? null : get_user_by( 'email', $license['owner_email'] );
		$post = array(
			'post_type'     => 'cielo_license',
			'post_status'   => isset( $license['status'] ) && in_array( $license['status'], array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ), true ) ? $license['status'] : 'publish',
			'post_title'    => isset( $license['title'] ) ? (string) $license['title'] : '',
			'post_author'   => $user ? (int) $user->ID : 0,
			'post_date_gmt' => (string) $license['date'],
			'post_date'     => get_date_from_gmt( (string) $license['date'] ),
		);
		if ( $id ) {
			wp_update_post( wp_slash( $post + array( 'ID' => $id, 'edit_date' => true ) ) );
		} else {
			$id = wp_insert_post( wp_slash( $post ) );
		}
		if ( ! $id || is_wp_error( $id ) ) {
			return;
		}
		$meta = $license['meta'];
		foreach ( array_keys( get_post_meta( $id ) ) as $key ) {
			if ( ! array_key_exists( $key, $meta ) && preg_match( '/^_(license|cls)_/', $key ) ) {
				delete_post_meta( $id, $key );
			}
		}
		foreach ( $meta as $key => $value ) {
			if ( preg_match( '/^_(license|cls)_[a-z0-9_]+$/', $key ) && 0 !== strpos( $key, '_cls_copy_' ) ) {
				update_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
		CLS_Nodes::remember_sales( $id );
		update_post_meta( $id, '_cls_copy_of', (int) $license['id'] );
		update_post_meta( $id, '_cls_copy_hash', $hash ); // Last: a copy cut short is written again.
	}

	/* ---------- Answering products ---------- */

	/** Turns away what would change something; a client treats HTTP 503 as a server that is down. */
	public static function dispatch( $result, $server, $request ) {
		$start = '/' . CLS_API::NS . '/';
		if ( null !== $result || 0 !== strpos( $request->get_route(), $start ) ) {
			return $result;
		}
		$what = substr( $request->get_route(), strlen( $start ) );
		if ( in_array( $what, self::ANSWERS, true ) || 0 === strpos( $what, 'node/' ) || ( 0 === strpos( $what, 'admin/' ) && 'GET' === $request->get_method() ) ) {
			return $result;
		}
		if ( 'activate' === $what ) {
			$key    = $request->get_param( 'license_key' );
			$domain = $request->get_param( 'domain' );
			$id     = is_string( $key ) ? cls_find_license( $key ) : 0;
			if ( $id && is_string( $domain ) && in_array( cls_normalize_domain( $domain ), cls_license( $id )['domains'], true ) ) {
				return $result; // Active there already: the answer changes nothing.
			}
		}
		return new WP_REST_Response(
			array(
				'status' => 'read_only',
				'error'  => __( 'The store\'s main server is away for a moment. Please try again later.', 'cielo-license-server' ),
			),
			503
		);
	}

	/* ---------- Screens ---------- */

	/** On the plugin's screens: what is typed here does not last. */
	public static function notice() {
		$screen = get_current_screen();
		if ( ! current_user_can( cls_license_capability() ) || ! $screen || ( 'cielo_license' !== $screen->post_type && false === strpos( (string) $screen->id, 'cls-' ) ) || false !== strpos( (string) $screen->id, CLS_Nodes::PAGE ) ) {
			return;
		}
		$master = CLS_Node::master();
		echo '<div class="notice notice-warning"><p>' . esc_html(
			sprintf(
				/* translators: %s: address */
				__( 'This is a backup of the license server at %s. Change licenses and settings there: changes made here are overwritten by the next copy.', 'cielo-license-server' ),
				$master['home']
			)
		) . '</p></div>';
	}

	/** The buttons on Licenses > Nodes (see CLS_Node::post_here()). */
	public static function act( $what, $sure ) {
		if ( 'copy' === $what || ( 'anyway' === $what && $sure ) ) {
			$done = self::refresh( 'anyway' === $what );
			CLS_Nodes::back( is_wp_error( $done ) ? 'error' : 'success', is_wp_error( $done ) ? $done->get_error_message() : __( 'The copy is up to date.', 'cielo-license-server' ) );
		}
		if ( 'promote' === $what && $sure ) {
			self::promote();
			CLS_Nodes::back( 'success', __( 'This site is now the license server. It makes, changes and answers for every license, and the shops ask it from now on.', 'cielo-license-server' ) );
		}
		CLS_Nodes::back( 'error', __( 'Nothing was changed: tick the box first.', 'cielo-license-server' ) );
	}

	/** This site carries on as the master. */
	public static function promote() {
		$master = CLS_Node::master();
		$nodes  = CLS_Nodes::all();
		$mine   = CLS_Node::public_key();
		foreach ( $nodes as $id => $node ) {
			if ( $node['key'] === $mine ) {
				unset( $nodes[ $id ] ); // Not a backup of itself.
			}
		}
		update_option( CLS_Nodes::OPTION, $nodes, false );
		delete_option( 'cls_master' );
		delete_option( 'cls_backup_sale' );
		wp_clear_scheduled_hook( 'cls_backup_copy' );
		CLS_Audit::log( 'node_promoted', 0, array( 'node' => $master['home'] ) );
	}

	public static function section() {
		$master = CLS_Node::master();
		$copied = isset( $master['copied'] ) ? (int) $master['copied'] : 0;
		$count  = wp_count_posts( 'cielo_license' );
		?>
		<h2><?php echo esc_html( sprintf( /* translators: %s: store */ __( 'This site is a backup of %s', 'cielo-license-server' ), $master['store'] ) ); ?></h2>
		<p>
		<?php
		/* translators: 1: address, 2: number of licenses, 3: time, such as "5 minutes" */
		echo esc_html( $copied ? sprintf( __( 'License server: %1$s. This copy has %2$s licenses and is %3$s old.', 'cielo-license-server' ), $master['home'], number_format_i18n( (int) $count->publish ), human_time_diff( $copied ) ) : sprintf( /* translators: %s: address */ __( 'License server: %s. There is no copy yet.', 'cielo-license-server' ), $master['home'] ) );
		?>
		</p>
		<?php if ( '' !== $master['error'] ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $master['error'] ); ?></p></div>
		<?php endif; ?>
		<?php CLS_Node::open_form( 'copy' ); ?><p><button type="submit" class="button"><?php esc_html_e( 'Copy now', 'cielo-license-server' ); ?></button></p></form>
		<?php if ( ! empty( $master['held'] ) ) : ?>
			<?php CLS_Node::open_form( 'anyway' ); ?><p><label><input type="checkbox" name="sure" value="1"> <?php esc_html_e( 'The missing licenses were deleted on purpose.', 'cielo-license-server' ); ?></label> <button type="submit" class="button"><?php esc_html_e( 'Take the copy anyway', 'cielo-license-server' ); ?></button></p></form>
		<?php endif; ?>

		<h3><?php esc_html_e( 'The license server is lost?', 'cielo-license-server' ); ?></h3>
		<p><?php esc_html_e( 'While it is only down for a while, do nothing: your plugins ask this site, and shops keep their orders waiting. If it does not come back, make this site the master. Changes made there since the last copy are gone.', 'cielo-license-server' ); ?></p>
		<?php CLS_Node::open_form( 'promote' ); ?>
			<p><label><input type="checkbox" name="sure" value="1"> <?php esc_html_e( 'The old license server is off and stays off. Two masters would give different answers.', 'cielo-license-server' ); ?></label></p>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Make this site the master', 'cielo-license-server' ); ?></button></p>
		</form>
		<?php
		CLS_Node::leave_form( __( 'This site stops copying and answers on its own from the copy it has.', 'cielo-license-server' ) );
	}
}
