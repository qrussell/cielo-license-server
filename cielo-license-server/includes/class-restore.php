<?php
/**
 * Licenses backup and restore (Licenses > Setup).
 *
 * The backup is a JSON file with every license, its meta (sites, staging
 * copies, dates, plan, log) and the store's settings, without the signing key.
 * Restore reads such a file, shows a dry run (new, already here, conflicting,
 * unreadable), and on confirmation adds only the licenses whose key is not on
 * this site yet. An existing license is never changed. Settings are shown, not
 * restored.
 *
 * @package Cielo_License_Server
 */

defined( 'ABSPATH' ) || exit;

class CLS_Restore {

	/** Backup format written by this version. Files without one (before 1.4.3) read as 0. */
	const FORMAT = 1;

	/** Largest backup file read. */
	const MAX_BYTES = 52428800;

	/** Post statuses a restored license may have; any other becomes publish. */
	const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'trash' );

	public static function init() {
		add_action( 'admin_post_cls_restore_check', array( __CLASS__, 'check' ) );
		add_action( 'admin_post_cls_restore_apply', array( __CLASS__, 'apply_upload' ) );
		add_action( 'admin_post_cls_restore_cancel', array( __CLASS__, 'cancel' ) );
	}

	/**
	 * Everything the backup holds.
	 *
	 * @return array { plugin, format, version, site, made, key_id, settings, licenses, checksum }
	 */
	public static function export() {
		$ids      = get_posts(
			array(
				'post_type'      => 'cielo_license',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$trashed  = get_posts(
			array(
				'post_type'      => 'cielo_license',
				'post_status'    => 'trash',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$ids      = array_values( array_unique( array_merge( $ids, $trashed ) ) );
		sort( $ids );
		$licenses = array();
		foreach ( $ids as $id ) {
			$meta = array();
			foreach ( get_post_meta( $id ) as $key => $values ) {
				if ( self::meta_key_ok( $key ) ) {
					$meta[ $key ] = maybe_unserialize( $values[0] );
				}
			}
			ksort( $meta );
			$owner      = (int) get_post_field( 'post_author', $id );
			$user       = $owner ? get_userdata( $owner ) : null;
			$licenses[] = array(
				'id'          => (int) $id,
				'title'       => get_the_title( $id ),
				'status'      => get_post_status( $id ),
				'date'        => get_post_field( 'post_date_gmt', $id ),
				'owner'       => $owner,
				'owner_email' => $user ? (string) $user->user_email : '',
				'meta'        => $meta,
			);
		}
		$settings = array();
		foreach ( array( 'cls_products', 'cls_product_terms', 'cls_plans', 'cls_closing', 'cls_blocked', 'cls_store_name', 'cls_account_url', 'cls_terms_text', 'cls_terms', 'cls_news_text', 'cls_look', 'cls_legacy_product', 'cls_ip_header', 'cls_trusted_proxies', 'cls_api_url', 'cls_data_version' ) as $option ) {
			$settings[ $option ] = get_option( $option );
		}
		return array(
			'plugin'   => 'cielo-license-server',
			'format'   => self::FORMAT,
			'version'  => CLS_VERSION,
			'site'     => home_url( '/' ),
			'made'     => gmdate( 'c' ),
			'key_id'   => CLS_Signing::key_id(),
			'settings' => $settings,
			// When each site was first and last seen, so trials and terms carry on after a move.
			'installs' => CLS_Product_Terms::export(),
			'licenses' => $licenses,
			'checksum' => self::checksum( $licenses ),
		);
	}

	/** SHA-256 of the licenses as JSON: shows a file was not cut short or edited. */
	public static function checksum( $licenses ) {
		return hash( 'sha256', (string) wp_json_encode( $licenses ) );
	}

	/** Meta keys a backup carries and a restore writes. */
	private static function meta_key_ok( $key ) {
		return (bool) preg_match( '/^_(license|cls)_[a-z0-9_]+$/', (string) $key );
	}

	/**
	 * Reads a backup file's text.
	 *
	 * @param string $json The file's contents.
	 * @return array|WP_Error The backup, or why it can't be used.
	 */
	public static function read( $json ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) || ! isset( $data['plugin'], $data['licenses'] ) || 'cielo-license-server' !== $data['plugin'] || ! is_array( $data['licenses'] ) ) {
			return new WP_Error( 'cls_restore_not_backup', __( 'This file is not a licenses backup from Cielo License Server.', 'cielo-license-server' ) );
		}
		$format = isset( $data['format'] ) ? (int) $data['format'] : 0;
		if ( $format > self::FORMAT ) {
			return new WP_Error( 'cls_restore_newer', __( 'This backup was made by a newer version of Cielo License Server. Update this site first.', 'cielo-license-server' ) );
		}
		if ( $format >= 1 && ( ! isset( $data['checksum'] ) || ! hash_equals( self::checksum( $data['licenses'] ), (string) $data['checksum'] ) ) ) {
			return new WP_Error( 'cls_restore_checksum', __( 'This backup has been changed or cut short since it was made (its checksum does not match), so nothing was restored.', 'cielo-license-server' ) );
		}
		$data['format'] = $format;
		return $data;
	}

	/**
	 * The dry run: what a restore would do with each license in the backup.
	 *
	 * @param array $data From read().
	 * @return array { new: int[], same: int[], conflict: int[], invalid: int[] } of indexes into $data['licenses'].
	 */
	public static function plan( array $data ) {
		$out  = array(
			'new'      => array(),
			'same'     => array(),
			'conflict' => array(),
			'invalid'  => array(),
		);
		$seen = array();
		foreach ( $data['licenses'] as $i => $license ) {
			$key = is_array( $license ) && isset( $license['meta']['_license_key'] ) && is_string( $license['meta']['_license_key'] ) ? $license['meta']['_license_key'] : '';
			if ( ! preg_match( '/^[A-Za-z0-9\-]{8,64}$/', $key ) || isset( $seen[ $key ] ) || ! is_array( $license['meta'] ) ) {
				$out['invalid'][] = $i;
				continue;
			}
			$seen[ $key ] = true;
			$id           = self::find( $key );
			if ( ! $id ) {
				$out['new'][] = $i;
			} elseif ( self::same( $id, $license ) ) {
				$out['same'][] = $i;
			} else {
				$out['conflict'][] = $i;
			}
		}
		return $out;
	}

	/** Whether the license here holds what the backup's says (sites, dates, plan, owner email). */
	private static function same( $id, array $license ) {
		foreach ( array( '_license_plugin', '_license_email', '_license_expires', '_license_domains', '_license_status', '_license_plan', '_license_max_domains' ) as $key ) {
			$here  = self::plain( $key, get_post_meta( $id, $key, true ) );
			$there = self::plain( $key, isset( $license['meta'][ $key ] ) ? $license['meta'][ $key ] : '' );
			if ( wp_json_encode( $here ) !== wp_json_encode( $there ) && ! ( '' === $here && ( '' === $there || null === $there ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** A value as compared by same(): no status is "active", no sites is an empty list, numbers as numbers. */
	private static function plain( $key, $value ) {
		if ( '_license_status' === $key && ( '' === $value || null === $value ) ) {
			return 'active';
		}
		if ( '_license_domains' === $key && ! is_array( $value ) ) {
			return array();
		}
		if ( '_license_max_domains' === $key && is_numeric( $value ) ) {
			return (int) $value;
		}
		return $value;
	}

	/**
	 * Adds the backup's licenses whose key is not on this site. Never changes an
	 * existing license.
	 *
	 * @param array $data From read().
	 * @return array { added: int, skipped: int, invalid: int, ids: int[] }
	 */
	public static function apply( array $data ) {
		$plan  = self::plan( $data );
		$from  = isset( $data['site'] ) ? (string) wp_parse_url( (string) $data['site'], PHP_URL_HOST ) : '';
		$ids   = array();
		foreach ( $plan['new'] as $i ) {
			$license = $data['licenses'][ $i ];
			if ( self::find( $license['meta']['_license_key'] ) ) {
				continue; // Added meanwhile.
			}
			$owner  = 0;
			$email  = isset( $license['owner_email'] ) ? sanitize_email( (string) $license['owner_email'] ) : '';
			$user   = $email ? get_user_by( 'email', $email ) : null;
			$owner  = $user ? (int) $user->ID : 0;
			$status = isset( $license['status'] ) && in_array( $license['status'], self::STATUSES, true ) ? $license['status'] : 'publish';
			$date   = isset( $license['date'] ) && preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $license['date'] ) ? (string) $license['date'] : '';
			$post   = array(
				'post_type'   => 'cielo_license',
				'post_status' => 'trash' === $status ? 'draft' : $status,
				'post_title'  => isset( $license['title'] ) ? sanitize_text_field( (string) $license['title'] ) : '',
				'post_author' => $owner,
			);
			if ( '' !== $date && '0000-00-00 00:00:00' !== $date ) {
				$post['post_date_gmt'] = $date;
				$post['post_date']     = get_date_from_gmt( $date );
			}
			$id = wp_insert_post( wp_slash( $post ), true );
			if ( is_wp_error( $id ) || ! $id ) {
				continue;
			}
			foreach ( $license['meta'] as $key => $value ) {
				if ( self::meta_key_ok( $key ) ) {
					update_post_meta( $id, $key, wp_slash( $value ) );
				}
			}
			if ( 'trash' === $status ) {
				wp_trash_post( $id );
			}
			cls_log( $id, 'restored', $from );
			$ids[] = (int) $id;
		}
		/**
		 * Fires after licenses are restored from a backup.
		 *
		 * @param int[] $ids  The new license ids.
		 * @param array $data The backup.
		 */
		do_action( 'cls_licenses_restored', $ids, $data );
		return array(
			'added'   => count( $ids ),
			'skipped' => count( $plan['same'] ) + count( $plan['conflict'] ),
			'invalid' => count( $plan['invalid'] ),
			'ids'     => $ids,
		);
	}

	/** Slugs in the backup's settings that are not products here. */
	public static function new_products( array $data ) {
		$there = isset( $data['settings']['cls_products'] ) && is_array( $data['settings']['cls_products'] ) ? $data['settings']['cls_products'] : array();
		$slugs = array_map( 'strval', array_keys( array_filter( $there, 'is_array' ) ) );
		return array_values(
			array_diff(
				array_filter(
					$slugs,
					function ( $slug ) {
						return '' !== $slug && sanitize_key( $slug ) === $slug;
					}
				),
				array_keys( cls_products() )
			)
		);
	}

	/**
	 * Adds the backup's products that are not here, with their plans and terms, and
	 * when its sites were first seen. Nothing here is changed. WooCommerce product
	 * ids are left out: they belong to the other site.
	 *
	 * @return int Products added.
	 */
	public static function apply_products( array $data ) {
		$slugs    = self::new_products( $data );
		$products = get_option( 'cls_products', array() );
		$plans    = get_option( 'cls_plans', array() );
		$terms    = CLS_Product_Terms::all();
		$from     = $data['settings'];
		foreach ( $slugs as $slug ) {
			$products[ $slug ] = array_merge( map_deep( $from['cls_products'][ $slug ], array( __CLASS__, 'clean' ) ), array( 'woo_product_id' => 0 ) );
			foreach ( isset( $from['cls_plans'][ $slug ] ) && is_array( $from['cls_plans'][ $slug ] ) ? $from['cls_plans'][ $slug ] : array() as $key => $plan ) {
				$plans[ $slug ][ sanitize_key( $key ) ] = array_merge( map_deep( (array) $plan, array( __CLASS__, 'clean' ) ), array( 'woo_product_id' => 0 ) );
			}
			if ( isset( $from['cls_product_terms'][ $slug ] ) && is_array( $from['cls_product_terms'][ $slug ] ) ) {
				$terms[ $slug ] = CLS_Product_Terms::clean_entry( $from['cls_product_terms'][ $slug ] );
			}
		}
		if ( $slugs ) {
			update_option( 'cls_products', $products );
			update_option( 'cls_plans', $plans );
			update_option( CLS_Product_Terms::OPTION, $terms );
		}
		CLS_Product_Terms::import( isset( $data['installs'] ) ? $data['installs'] : array() );
		return count( $slugs );
	}

	/** One setting from a backup: text without tags; numbers and switches as they are. */
	public static function clean( $value ) {
		return is_string( $value ) ? sanitize_textarea_field( $value ) : ( is_scalar( $value ) ? $value : '' );
	}

	/** The license with this key, also in the trash (cls_find_license() skips trashed ones). */
	private static function find( $key ) {
		$id = cls_find_license( $key );
		if ( $id ) {
			return $id;
		}
		$ids = get_posts(
			array(
				'post_type'        => 'cielo_license',
				'post_status'      => 'trash',
				'posts_per_page'   => 5,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- License lookups must not be changed by other plugins' query filters (or the license list's own search).
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One key at a time.
					array(
						'key'   => '_license_key',
						'value' => (string) $key,
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			if ( get_post_meta( $id, '_license_key', true ) === $key ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/** Where a checked upload waits for confirmation (one per admin, one hour). */
	private static function pending_key() {
		return 'cls_restore_' . get_current_user_id();
	}

	/** The checked backup waiting for confirmation, or null. */
	public static function pending() {
		$data = get_transient( self::pending_key() );
		return is_array( $data ) ? $data : null;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( $action, 'cls_nonce' );
	}

	private static function back( $args ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php?post_type=cielo_license&page=cls-setup&tab=backups' ) ) . '#cls-restore' );
		exit;
	}

	/** Step 1: reads the uploaded file and keeps it for the dry run. */
	public static function check() {
		self::guard( 'cls_restore_check' );
		$file = isset( $_FILES['cls_backup'] ) && is_array( $_FILES['cls_backup'] ) ? $_FILES['cls_backup'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked below; only tmp_name is read.
		if ( ! $file || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) || (int) $file['size'] > self::MAX_BYTES ) {
			self::back( array( 'cls_done' => 'restore_no_file' ) );
		}
		$text = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- An uploaded file.
		if ( CLS_Csv::looks_like_csv( $text ) ) {
			$data = CLS_Csv::to_backup(
				$text,
				array(
					'plugin' => isset( $_POST['cls_csv_plugin'] ) ? sanitize_key( wp_unslash( $_POST['cls_csv_plugin'] ) ) : '',
					'plan'   => isset( $_POST['cls_csv_plan'] ) ? sanitize_key( wp_unslash( $_POST['cls_csv_plan'] ) ) : '',
				)
			);
		} else {
			$data = self::read( $text );
		}
		if ( is_wp_error( $data ) ) {
			set_transient( self::pending_key() . '_error', $data->get_error_message(), 5 * MINUTE_IN_SECONDS );
			self::back( array( 'cls_done' => 'restore_error' ) );
		}
		set_transient( self::pending_key(), $data, HOUR_IN_SECONDS );
		self::back( array( 'cls_done' => 'restore_checked' ) );
	}

	/** Step 2: restores the checked backup. */
	public static function apply_upload() {
		self::guard( 'cls_restore_apply' );
		$data = self::pending();
		delete_transient( self::pending_key() );
		if ( ! $data ) {
			self::back( array( 'cls_done' => 'restore_no_file' ) );
		}
		if ( ! empty( $_POST['cls_products'] ) && isset( $data['settings'] ) && is_array( $data['settings'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by guard().
			self::apply_products( $data ); // First, so the licenses find their products.
		}
		$result = self::apply( $data );
		self::back(
			array(
				'cls_done'     => 'restored',
				'cls_restored' => $result['added'],
				'cls_skipped'  => $result['skipped'] + $result['invalid'],
			)
		);
	}

	public static function cancel() {
		self::guard( 'cls_restore_cancel' );
		delete_transient( self::pending_key() );
		self::back( array( 'cls_done' => 'restore_cancelled' ) );
	}

	/** The Restore section of Setup: upload form, or the dry run with Restore and Cancel. */
	public static function section() {
		?>
		<h2 id="cls-restore"><?php esc_html_e( 'Restore licenses', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'back-up-and-restore-licenses' ); ?></h2>
		<?php
		$error = get_transient( self::pending_key() . '_error' );
		if ( $error ) {
			delete_transient( self::pending_key() . '_error' );
			echo '<div class="notice notice-error inline"><p>' . esc_html( $error ) . '</p></div>';
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only shows the result after a redirect.
		if ( isset( $_GET['cls_done'] ) && 'restored' === $_GET['cls_done'] ) {
			$added   = isset( $_GET['cls_restored'] ) ? absint( $_GET['cls_restored'] ) : 0;
			$skipped = isset( $_GET['cls_skipped'] ) ? absint( $_GET['cls_skipped'] ) : 0;
			/* translators: 1: licenses added, 2: licenses left out */
			echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( __( 'Restored %1$d licenses. %2$d were left out (already here, different here, or unreadable).', 'cielo-license-server' ), $added, $skipped ) ) . '</p></div>';
		}
		// phpcs:enable
		$data = self::pending();
		if ( ! $data ) {
			?>
			<p><?php esc_html_e( 'Adds licenses from a licenses backup (the JSON file above) to this site, for example after a site was rebuilt or when moving the store. You see what would happen before anything changes. Licenses whose key is already here are never changed.', 'cielo-license-server' ); ?></p>
			<p><?php esc_html_e( 'A CSV file works too: the CSV download above, or an export from another license plugin (Easy Digital Downloads Software Licensing, License Manager for WooCommerce, or any file with a key column). Columns are matched by name; choose the plugin and plan for rows that name none of this store\'s plugins.', 'cielo-license-server' ); ?></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cls_restore_check">
				<?php wp_nonce_field( 'cls_restore_check', 'cls_nonce' ); ?>
				<input type="file" name="cls_backup" accept=".json,application/json,.csv,text/csv" required>
				<label for="cls-csv-plugin"><?php esc_html_e( 'CSV rows without a plugin:', 'cielo-license-server' ); ?></label>
				<select id="cls-csv-plugin" name="cls_csv_plugin">
					<option value=""><?php esc_html_e( 'Leave them out', 'cielo-license-server' ); ?></option>
					<?php foreach ( cls_products() as $slug => $product ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $product['name'] ); ?></option>
					<?php endforeach; ?>
					<option value="all-access"><?php esc_html_e( 'All plugins (all-access)', 'cielo-license-server' ); ?></option>
				</select>
				<label for="cls-csv-plan"><?php esc_html_e( 'plan', 'cielo-license-server' ); ?></label>
				<input type="text" id="cls-csv-plan" name="cls_csv_plan" value="paid" class="small-text code">
				<button type="submit" class="button"><?php esc_html_e( 'Check the backup', 'cielo-license-server' ); ?></button>
			</form>
			<?php
			return;
		}
		$plan = self::plan( $data );
		$rows = array(
			'new'      => __( 'New: will be added', 'cielo-license-server' ),
			'same'     => __( 'Already here, the same: left as they are', 'cielo-license-server' ),
			'conflict' => __( 'Already here, but different here: left as they are (check them by hand)', 'cielo-license-server' ),
			'invalid'  => __( 'Unreadable (no key, a key twice in the file, or a CSV row without a plugin): left out', 'cielo-license-server' ),
		);
		?>
		<p>
		<?php
		if ( isset( $data['source'] ) && 'csv' === $data['source'] ) {
			/* translators: %d: number of rows */
			echo esc_html( sprintf( _n( 'CSV file with %d license.', 'CSV file with %d licenses.', count( $data['licenses'] ), 'cielo-license-server' ), count( $data['licenses'] ) ) );
		} else {
			/* translators: 1: site address, 2: date, 3: version */
			echo esc_html( sprintf( __( 'Backup of %1$s, made %2$s by version %3$s.', 'cielo-license-server' ), isset( $data['site'] ) ? (string) $data['site'] : '?', isset( $data['made'] ) ? (string) $data['made'] : '?', isset( $data['version'] ) ? (string) $data['version'] : '?' ) );
		}
		if ( empty( $data['format'] ) && empty( $data['source'] ) ) {
			echo ' ' . esc_html__( 'It is from before 1.4.3 and has no checksum, so it can\'t be shown to be complete.', 'cielo-license-server' );
		}
		if ( ! empty( $data['key_id'] ) && CLS_Signing::key_id() !== $data['key_id'] ) {
			/* translators: %s: key id */
			echo ' <strong>' . esc_html( sprintf( __( 'It was made on a server with another signing key (%s): restore that key too (wp-config.php), or client plugins will not trust this server\'s answers.', 'cielo-license-server' ), (string) $data['key_id'] ) ) . '</strong>';
		}
		?>
		</p>
		<table class="widefat striped" style="max-width:760px">
			<tbody>
			<?php foreach ( $rows as $what => $label ) : ?>
				<tr><td><?php echo esc_html( $label ); ?></td><td style="width:80px;text-align:right"><strong><?php echo (int) count( $plan[ $what ] ); ?></strong></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( $plan['conflict'] ) : ?>
			<p class="description">
			<?php
			$keys = array();
			foreach ( array_slice( $plan['conflict'], 0, 20 ) as $i ) {
				$keys[] = $data['licenses'][ $i ]['meta']['_license_key'];
			}
			/* translators: %s: license keys */
			echo esc_html( sprintf( __( 'Different here: %s', 'cielo-license-server' ), implode( ', ', $keys ) . ( count( $plan['conflict'] ) > 20 ? ', …' : '' ) ) );
			?>
			</p>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'Settings in the backup (products, plans, texts) are not restored; set them under Licenses > Settings.', 'cielo-license-server' ); ?></p>
		<p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<input type="hidden" name="action" value="cls_restore_apply">
				<?php wp_nonce_field( 'cls_restore_apply', 'cls_nonce' ); ?>
				<?php $products = isset( $data['settings'] ) && is_array( $data['settings'] ) ? self::new_products( $data ) : array(); ?>
				<?php if ( ! empty( $data['settings'] ) ) : ?>
					<p style="display:block"><label><input type="checkbox" name="cls_products" value="1" <?php checked( ! cls_products() ); ?>>
					<?php
					echo esc_html(
						$products
							/* translators: %s: product slugs */
							? sprintf( __( 'Also add the products that are not here (%s), with their plans and terms, and when each site was first seen. WooCommerce products are linked again by hand.', 'cielo-license-server' ), implode( ', ', $products ) )
							: __( 'Also add when each site was first seen (every product in the backup is here already).', 'cielo-license-server' )
					);
					?>
					</label></p>
				<?php endif; ?>
				<button type="submit" class="button button-primary" <?php disabled( ! $plan['new'] && empty( $data['settings'] ) ); ?>>
				<?php
				/* translators: %d: number of licenses */
				echo esc_html( sprintf( _n( 'Restore %d license', 'Restore %d licenses', count( $plan['new'] ), 'cielo-license-server' ), count( $plan['new'] ) ) );
				?>
				</button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<input type="hidden" name="action" value="cls_restore_cancel">
				<?php wp_nonce_field( 'cls_restore_cancel', 'cls_nonce' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Cancel', 'cielo-license-server' ); ?></button>
			</form>
		</p>
		<?php
	}
}
