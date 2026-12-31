<?php
/**
 * WordPress admin: the Licenses list, the license screen, and Licenses > Settings.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Admin {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_license_caps' ), 10, 4 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_boxes' ) );
		add_action( 'save_post_cielo_license', array( __CLASS__, 'save' ), 10, 2 );
		add_filter( 'manage_cielo_license_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_cielo_license_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'list_filters' ), 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'list_query' ) );
		add_filter( 'posts_search', array( __CLASS__, 'list_search_sql' ), 10, 2 );
		add_filter( 'posts_clauses', array( __CLASS__, 'list_clauses' ), 10, 2 );
		add_filter( 'manage_edit-cielo_license_sortable_columns', array( __CLASS__, 'sortable_columns' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_cls_settings', array( __CLASS__, 'save_settings' ) );
	}

	public static function register_post_type() {
		register_post_type(
			'cielo_license',
			array(
				'labels'          => array(
					'name'          => __( 'Licenses', 'cielo-license-server' ),
					'singular_name' => __( 'License', 'cielo-license-server' ),
					'add_new_item'  => __( 'Add license', 'cielo-license-server' ),
					'edit_item'     => __( 'Edit license', 'cielo-license-server' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'show_in_rest'    => false,
				'menu_icon'       => 'dashicons-admin-network',
				'supports'        => array( 'title' ),
				// Licenses have capabilities of their own (edit_cielo_licenses and so on),
				// so authors and editors, who may edit posts, never see keys or emails.
				// Only users with cls_license_capability() get them (grant_license_caps()).
				'capability_type' => array( 'cielo_license', 'cielo_licenses' ),
				'capabilities'    => array( 'create_posts' => CLS_Self_License::locked() ? 'do_not_allow' : 'edit_cielo_licenses' ),
				'map_meta_cap'    => true,
			)
		);
	}

	/**
	 * Gives the license post type's capabilities (edit_cielo_licenses,
	 * delete_others_cielo_licenses and so on) to users who have
	 * cls_license_capability(), by default administrators (manage_options).
	 * Nothing is saved in user roles, so removing the plugin leaves no trace.
	 *
	 * @param array   $allcaps The user's capabilities.
	 * @param array   $caps    The capabilities being checked.
	 * @param array   $args    The check's arguments.
	 * @param WP_User $user    The user.
	 */
	public static function grant_license_caps( $allcaps, $caps, $args, $user ) {
		$needed = cls_license_capability();
		if ( empty( $allcaps[ $needed ] ) ) {
			return $allcaps;
		}
		foreach ( (array) $caps as $cap ) {
			if ( is_string( $cap ) && '_cielo_licenses' === substr( $cap, -15 ) ) {
				$allcaps[ $cap ] = true;
			}
		}
		return $allcaps;
	}

	/** Settings: the terms versions kept so far. */
	private static function terms_versions_list() {
		$list    = cls_terms_versions();
		$current = end( $list );
		?>
		<p class="description">
		<?php
		/* translators: 1: version number, 2: date */
		echo esc_html( sprintf( __( 'In force: version %1$d (%2$s). Changing the text and saving adds a version; each license keeps the version its holder accepted.', 'cielo-license-server' ), $current['version'], '' === $current['date'] ? __( 'the text before versions were kept', 'cielo-license-server' ) : $current['date'] . ' UTC' ) );
		?>
		</p>
		<?php if ( count( $list ) > 1 ) : ?>
			<details><summary><?php esc_html_e( 'Earlier versions', 'cielo-license-server' ); ?></summary>
			<?php foreach ( array_reverse( array_slice( $list, 0, -1 ) ) as $item ) : ?>
				<p><strong>
				<?php
				/* translators: %d: version number */
				echo esc_html( sprintf( __( 'Version %d', 'cielo-license-server' ), $item['version'] ) );
				?>
				</strong> <?php echo esc_html( '' === $item['date'] ? '' : $item['date'] . ' UTC' ); ?><br><?php echo esc_html( $item['text'] ); ?></p>
			<?php endforeach; ?>
			</details>
		<?php endif; ?>
		<?php
	}

	public static function add_meta_boxes() {
		add_meta_box( 'cielo_license_details', __( 'License', 'cielo-license-server' ), array( __CLASS__, 'render' ), 'cielo_license', 'normal', 'high' );
	}

	public static function render( $post ) {
		wp_nonce_field( 'cielo_save_license', 'cielo_license_nonce' );
		$license = cls_license( $post->ID );
		$key     = $license['key'] ? $license['key'] : cls_new_key();
		$new     = '' === $license['key'];
		$choices = array();
		foreach ( cls_products() as $slug => $product ) {
			$choices[ $slug ] = $product['name'];
		}
		if ( $license['plugin'] && ! isset( $choices[ $license['plugin'] ] ) && 'all-access' !== $license['plugin'] ) {
			$choices[ $license['plugin'] ] = $license['plugin'];
		}
		$choices['all-access'] = __( 'All plugins (all-access)', 'cielo-license-server' );
		?>
		<p><?php CLS_Help::the_link( 'by-hand', __( 'Help: every field on this screen', 'cielo-license-server' ) ); ?> &nbsp; <?php CLS_Help::the_link( '8-day-to-day', __( 'Help: moves, lost keys, renewals', 'cielo-license-server' ) ); ?></p>
		<table class="form-table" role="presentation">
			<tr><th><label for="cielo_license_key"><?php esc_html_e( 'License key', 'cielo-license-server' ); ?></label></th>
				<td><input type="text" id="cielo_license_key" name="cielo_license_key" value="<?php echo esc_attr( $key ); ?>" class="regular-text code" readonly>
				<p class="description"><?php esc_html_e( 'Made automatically. It stays the same when the license is renewed or upgraded.', 'cielo-license-server' ); ?></p>
				<?php if ( ! $new ) : ?>
					<p><label><input type="checkbox" name="cielo_license_new_key" value="1"> <?php esc_html_e( 'Issue a new key when I update (for a key that leaked or was shared)', 'cielo-license-server' ); ?></label></p>
					<p class="description">
					<?php
					/* translators: %d: number of days */
					echo esc_html( sprintf( __( 'The old key stops working at once. Sites, plan and dates stay with the license. For %d days, sites still using the old key are told to enter the new one, which they are never shown. Tick "Email the key to the owner" below to send the new key.', 'cielo-license-server' ), CLS_REPLACED_DAYS ) );
					?>
					</p>
					<?php
					$old_keys = cls_old_keys( $post->ID );
					if ( $old_keys ) :
						?>
						<p><strong><?php esc_html_e( 'Replaced keys', 'cielo-license-server' ); ?></strong></p>
						<ul>
						<?php foreach ( array_reverse( $old_keys, true ) as $old_key => $until ) : ?>
							<li><code><?php echo esc_html( $old_key ); ?></code> &ndash;
							<?php
							echo esc_html(
								$until > time()
									/* translators: %s: date */
									? sprintf( __( 'told to use the new key until %s', 'cielo-license-server' ), wp_date( get_option( 'date_format' ), $until ) )
									: __( 'unknown to the License API now', 'cielo-license-server' )
							);
							?>
							</li>
						<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				<?php endif; ?>
				</td></tr>
			<tr><th><label for="cielo_license_email"><?php esc_html_e( 'Owner email', 'cielo-license-server' ); ?></label></th>
				<td><input type="email" id="cielo_license_email" name="cielo_license_email" value="<?php echo esc_attr( $license['email'] ); ?>" class="regular-text">
				<p class="description"><?php esc_html_e( 'Sites activate with this email and the key. The account with this email sees the license under My licenses.', 'cielo-license-server' ); ?>
				<?php
				$owner = $license['owner'] ? get_userdata( $license['owner'] ) : null;
				if ( $owner ) {
					/* translators: %s: user name */
					echo ' ' . esc_html( sprintf( __( 'Account: %s.', 'cielo-license-server' ), $owner->user_login ) );
				}
				if ( '' !== $license['email'] ) {
					echo ' <a href="' . esc_url( CLS_Customer::url( $license['email'] ) ) . '">' . esc_html__( 'Everything for this email', 'cielo-license-server' ) . '</a>';
				}
				?>
				</p></td></tr>
			<tr><th><label for="cielo_license_plugin"><?php esc_html_e( 'Plugin', 'cielo-license-server' ); ?></label></th>
				<td><select id="cielo_license_plugin" name="cielo_license_plugin">
				<?php foreach ( $choices as $slug => $name ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $license['plugin'], $slug ); ?>><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
				</select></td></tr>
			<tr><th><label for="cielo_license_plan"><?php esc_html_e( 'Plan', 'cielo-license-server' ); ?></label></th>
				<td><select id="cielo_license_plan" name="cielo_license_plan">
				<?php
				$plan_choices = $license['plugin'] ? cls_plans( $license['plugin'] ) : array();
				if ( ! $plan_choices ) {
					$first        = current( array_keys( cls_products() ) );
					$plan_choices = $first ? cls_plans( $first ) : array();
				}
				foreach ( $plan_choices as $plan_slug => $plan ) :
					?>
					<option value="<?php echo esc_attr( $plan_slug ); ?>" <?php selected( $license['plan'], $plan_slug ); ?>><?php echo esc_html( $plan['name'] . ' (' . $plan_slug . ')' ); ?></option>
				<?php endforeach; ?>
				</select>
				<?php
				$own = get_post_meta( $post->ID, '_license_includes', true );
				$inc = $new ? array() : cls_license_includes( $license );
				?>
				<fieldset style="margin-top:6px">
					<label><input type="checkbox" name="cielo_license_own_includes" value="1" <?php checked( is_array( $own ) ); ?>> <?php esc_html_e( 'This license includes, instead of its plan:', 'cielo-license-server' ); ?></label>
					<?php foreach ( cls_include_types() as $type => $label ) : ?>
						<label style="margin-left:12px"><input type="checkbox" name="cielo_license_includes[]" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, $inc, true ) ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<p class="description"><?php esc_html_e( 'Plans come from Licenses > Settings. Save after changing the plugin to see its plans.', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'plans-several-license-types-per-plugin', __( 'Help: Plans', 'cielo-license-server' ) ); ?></p></td></tr>
			<tr><th><label for="cielo_license_kind"><?php esc_html_e( 'Kind', 'cielo-license-server' ); ?></label></th>
				<td><select id="cielo_license_kind" name="cielo_license_kind">
				<?php foreach ( array( 'free' => __( 'Free', 'cielo-license-server' ), 'paid' => __( 'Paid', 'cielo-license-server' ), 'manual' => __( 'Given by hand', 'cielo-license-server' ) ) as $kind => $label ) : ?>
					<option value="<?php echo esc_attr( $kind ); ?>" <?php selected( $license['kind'], $kind ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
				</select></td></tr>
			<?php $terms = $new ? null : cls_license_terms( $post->ID ); ?>
			<?php if ( $terms ) : ?>
				<?php $version = cls_terms_version( $terms['v'] ); ?>
			<tr><th><?php esc_html_e( 'Terms', 'cielo-license-server' ); ?></th>
				<td>
				<?php
				/* translators: 1: version number, 2: date */
				echo esc_html( sprintf( __( 'Version %1$d, accepted %2$s', 'cielo-license-server' ), $terms['v'], $terms['at'] ? wp_date( get_option( 'date_format' ), $terms['at'] ) : '?' ) );
				?>
				<?php if ( $version ) : ?>
					<details><summary><?php esc_html_e( 'Show the text', 'cielo-license-server' ); ?></summary><p><?php echo esc_html( $version['text'] ); ?></p></details>
				<?php endif; ?>
				</td></tr>
			<?php endif; ?>
			<tr><th><label for="cielo_license_status"><?php esc_html_e( 'Status', 'cielo-license-server' ); ?></label></th>
				<td><select id="cielo_license_status" name="cielo_license_status">
					<option value="active" <?php selected( $license['status'], 'active' ); ?>><?php esc_html_e( 'Active', 'cielo-license-server' ); ?></option>
					<option value="revoked" <?php selected( $license['status'], 'revoked' ); ?>><?php esc_html_e( 'Revoked (turned off)', 'cielo-license-server' ); ?></option>
					<option value="expired" <?php selected( $license['status'], 'expired' ); ?>><?php esc_html_e( 'Expired', 'cielo-license-server' ); ?></option>
				</select></td></tr>
			<tr><th><label for="cielo_license_expires"><?php esc_html_e( 'Updates through', 'cielo-license-server' ); ?></label></th>
				<td><input type="date" id="cielo_license_expires" name="cielo_license_expires" value="<?php echo esc_attr( $license['expires'] ); ?>">
				<p class="description"><?php esc_html_e( 'Leave blank for a lifetime license. Updates stop after this day (UTC); the plugin keeps working.', 'cielo-license-server' ); ?></p></td></tr>
			<tr><th><label for="cielo_license_max"><?php esc_html_e( 'Sites at a time', 'cielo-license-server' ); ?></label></th>
				<td><input type="number" min="0" id="cielo_license_max" name="cielo_license_max" value="<?php echo esc_attr( $new ? 1 : $license['max_domains'] ); ?>" class="small-text">
				<p class="description"><?php esc_html_e( '0 = no limit. For an app, each computer counts as a site.', 'cielo-license-server' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Active on', 'cielo-license-server' ); ?></th>
				<td>
				<?php if ( ! $license['domains'] ) : ?>
					<p><em><?php esc_html_e( 'Not active on any site.', 'cielo-license-server' ); ?></em></p>
				<?php else : ?>
					<?php $seen = cls_license_seen( $post->ID ); ?>
					<?php foreach ( $license['domains'] as $domain ) : ?>
						<label style="display:block"><input type="checkbox" name="cielo_license_free[]" value="<?php echo esc_attr( $domain ); ?>"> <?php echo esc_html( $domain ); ?>
						<span class="description">
						<?php
						if ( cls_is_dev_domain( $domain ) ) {
							echo ' ' . esc_html__( '(local or test site, not counted)', 'cielo-license-server' );
						}
						if ( isset( $seen[ $domain ] ) && $seen[ $domain ]['t'] ) {
							/* translators: %s: time ago, such as "3 hours" */
							echo ' ' . esc_html( sprintf( __( 'Last check: %s ago', 'cielo-license-server' ), human_time_diff( $seen[ $domain ]['t'] ) ) );
							if ( '' !== $seen[ $domain ]['version'] ) {
								/* translators: %s: plugin version */
								echo ' · ' . esc_html( sprintf( __( 'version %s', 'cielo-license-server' ), $seen[ $domain ]['version'] ) );
							}
							if ( '' !== $seen[ $domain ]['host'] ) {
								/* translators: %s: server address, such as licenses.example.com */
								echo ' · ' . esc_html( sprintf( __( 'via %s', 'cielo-license-server' ), $seen[ $domain ]['host'] ) );
							}
						}
						?>
						</span></label>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Tick a site and update to free it.', 'cielo-license-server' ); ?></p>
				<?php endif; ?>
				<?php if ( ! $new && $license['staging'] ) : ?>
					<p><strong><?php esc_html_e( 'Staging copies', 'cielo-license-server' ); ?></strong></p>
					<?php foreach ( $license['staging'] as $domain => $until ) : ?>
						<p><?php echo esc_html( $domain . ' · ' . ( $until > time() ? sprintf( /* translators: %s: date */ __( 'updates until %s', 'cielo-license-server' ), gmdate( 'Y-m-d', $until - 1 ) ) : __( 'ended', 'cielo-license-server' ) ) ); ?></p>
					<?php endforeach; ?>
				<?php endif; ?>
				</td></tr>
			<?php CLS_Offline::row( $license, $new ); ?>
			<tr><th><label for="cielo_license_notes"><?php esc_html_e( 'Internal notes', 'cielo-license-server' ); ?></label></th>
				<td><textarea id="cielo_license_notes" name="cielo_license_notes" rows="3" class="large-text"><?php echo esc_textarea( (string) get_post_meta( $post->ID, '_license_notes', true ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'For administrators only; never shown to the customer or sent to sites. Changes are kept in the audit log, and the notes are part of the customer\'s personal data export.', 'cielo-license-server' ); ?></p></td></tr>
			<?php $log = cls_license_log( $post->ID ); ?>
			<?php if ( $log ) : ?>
			<tr><th><?php esc_html_e( 'History', 'cielo-license-server' ); ?></th>
				<td><table class="widefat striped" style="max-width:640px"><tbody>
				<?php foreach ( array_slice( $log, 0, 20 ) as $entry ) : ?>
					<tr><td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['t'] ) ); ?></td>
						<td><?php echo esc_html( self::event_label( $entry['event'] ) ); ?></td>
						<td><?php echo esc_html( $entry['domain'] ); ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<p class="description"><?php esc_html_e( 'Activations and freed sites, newest first. No IP addresses are kept.', 'cielo-license-server' ); ?></p></td></tr>
			<?php endif; ?>
			<?php $audit = $new ? array() : CLS_Audit::entries( array( 'license_id' => $post->ID, 'limit' => 20 ) ); ?>
			<?php if ( $audit ) : ?>
			<tr><th><?php esc_html_e( 'Changes by administrators', 'cielo-license-server' ); ?></th>
				<td><table class="widefat striped"><tbody><?php CLS_Audit::rows( $audit ); ?></tbody></table>
				<p class="description"><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=cielo_license&page=cls-audit&license=' . $post->ID ) ); ?>"><?php esc_html_e( 'Full audit log for this license', 'cielo-license-server' ); ?></a></p></td></tr>
			<?php endif; ?>
			<?php if ( ! $new && $license['email'] ) : ?>
			<tr><th></th><td><label><input type="checkbox" name="cielo_license_send" value="1"> <?php esc_html_e( 'Email the key to the owner when I update', 'cielo-license-server' ); ?></label></td></tr>
			<?php endif; ?>
		</table>
		<?php
	}

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['cielo_license_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cielo_license_nonce'] ) ), 'cielo_save_license' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( cls_license_capability() ) ) {
			return;
		}
		$key = isset( $_POST['cielo_license_key'] ) ? preg_replace( '/[^A-Za-z0-9\-]/', '', sanitize_text_field( wp_unslash( $_POST['cielo_license_key'] ) ) ) : '';
		$made   = '' === (string) get_post_meta( $post_id, '_license_key', true );
		$before = CLS_Audit::snapshot( $post_id );
		if ( '' === (string) get_post_meta( $post_id, '_license_key', true ) ) {
			// A new license: keep the shown key unless another license has it.
			$other = cls_find_license( $key );
			update_post_meta( $post_id, '_license_key', ( $key && ( ! $other || $other === $post_id ) ) ? $key : cls_new_key() );
			update_post_meta( $post_id, '_license_domains', array() );
			cls_terms_accept( $post_id ); // Given by hand: the terms in force when it was made.
		}
		if ( isset( $_POST['cielo_license_email'] ) ) {
			$email = strtolower( sanitize_email( wp_unslash( $_POST['cielo_license_email'] ) ) );
			update_post_meta( $post_id, '_license_email', $email );
			$user = $email ? get_user_by( 'email', $email ) : null;
			if ( $user && (int) $post->post_author !== (int) $user->ID ) {
				remove_action( 'save_post_cielo_license', array( __CLASS__, 'save' ), 10 );
				wp_update_post( array( 'ID' => $post_id, 'post_author' => $user->ID ) );
				add_action( 'save_post_cielo_license', array( __CLASS__, 'save' ), 10, 2 );
			}
		}
		if ( isset( $_POST['cielo_license_notes'] ) ) {
			$notes = sanitize_textarea_field( wp_unslash( $_POST['cielo_license_notes'] ) );
			if ( '' === $notes ) {
				delete_post_meta( $post_id, '_license_notes' );
			} else {
				update_post_meta( $post_id, '_license_notes', $notes );
			}
		}
		if ( isset( $_POST['cielo_license_plugin'] ) ) {
			update_post_meta( $post_id, '_license_plugin', sanitize_key( wp_unslash( $_POST['cielo_license_plugin'] ) ) );
		}
		if ( isset( $_POST['cielo_license_plan'] ) ) {
			update_post_meta( $post_id, '_license_plan', sanitize_key( wp_unslash( $_POST['cielo_license_plan'] ) ) );
		}
		if ( ! empty( $_POST['cielo_license_own_includes'] ) ) {
			update_post_meta( $post_id, '_license_includes', cls_clean_includes( isset( $_POST['cielo_license_includes'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['cielo_license_includes'] ) ) : array() ) );
		} elseif ( isset( $_POST['cielo_license_plan'] ) ) {
			delete_post_meta( $post_id, '_license_includes' );
		}
		if ( isset( $_POST['cielo_license_kind'] ) && in_array( $_POST['cielo_license_kind'], array( 'free', 'paid', 'manual' ), true ) ) {
			update_post_meta( $post_id, '_license_kind', sanitize_key( wp_unslash( $_POST['cielo_license_kind'] ) ) );
		}
		$old_expires = (string) get_post_meta( $post_id, '_license_expires', true );
		$expires     = isset( $_POST['cielo_license_expires'] ) ? sanitize_text_field( wp_unslash( $_POST['cielo_license_expires'] ) ) : '';
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expires ) ) {
			update_post_meta( $post_id, '_license_expires', $expires );
		} else {
			delete_post_meta( $post_id, '_license_expires' );
			$expires = '';
		}
		if ( isset( $_POST['cielo_license_status'] ) && in_array( $_POST['cielo_license_status'], array( 'active', 'revoked', 'expired' ), true ) ) {
			$status = sanitize_key( wp_unslash( $_POST['cielo_license_status'] ) );
			// Moving the end date into the future brings an expired license back.
			if ( 'expired' === $status && $expires !== $old_expires && ! cls_is_past( $expires ) ) {
				$status = 'active';
			}
			update_post_meta( $post_id, '_license_status', $status );
		}
		if ( isset( $_POST['cielo_license_max'] ) ) {
			update_post_meta( $post_id, '_license_max_domains', absint( $_POST['cielo_license_max'] ) );
		}
		if ( ! empty( $_POST['cielo_license_free'] ) && is_array( $_POST['cielo_license_free'] ) ) {
			foreach ( array_map( 'sanitize_text_field', wp_unslash( $_POST['cielo_license_free'] ) ) as $domain ) {
				cls_remove_domain( $post_id, cls_normalize_domain( $domain ), 'freed_admin' );
			}
		}
		CLS_Audit::edited( $post_id, $before, $made ? 'create' : 'edit' );
		if ( ! $made && ! empty( $_POST['cielo_license_new_key'] ) ) {
			$old_key = (string) get_post_meta( $post_id, '_license_key', true );
			if ( '' !== cls_replace_key( $post_id ) ) {
				CLS_Audit::log( 'new_key', $post_id, array( 'old_key' => $old_key ) );
			}
		}
		$offline_key = '';
		if ( ! empty( $_POST['cielo_license_offline'] ) ) {
			$offline_key = CLS_Offline::save(
				$post_id,
				isset( $_POST['cielo_license_offline_site'] ) ? sanitize_text_field( wp_unslash( $_POST['cielo_license_offline_site'] ) ) : '',
				isset( $_POST['cielo_license_offline_until'] ) ? sanitize_text_field( wp_unslash( $_POST['cielo_license_offline_until'] ) ) : ''
			);
		}
		if ( ! empty( $_POST['cielo_license_send'] ) ) {
			cls_send_license_email( $post_id, $offline_key );
			CLS_Audit::log( 'send', $post_id );
		}
	}

	/** Settings > Advanced: how to add a Cloudflare rate limiting rule in front of the API. */
	private static function cloudflare_help() {
		$path = wp_parse_url( rest_url( CLS_API::NS . '/' ), PHP_URL_PATH );
		?>
		<h3 id="cls-cloudflare"><?php esc_html_e( 'A Cloudflare rate limiting rule (optional)', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '3-set-up-your-store' ); ?></h3>
		<p><?php esc_html_e( 'If this site is behind Cloudflare, a rule there stops floods before they reach WordPress. It is a coarse outer guard; the plugin\'s own limits per address, site and key stay the main protection.', 'cielo-license-server' ); ?></p>
		<ol>
			<li><?php esc_html_e( 'Choose CF-Connecting-IP above under Visitor address from, and save.', 'cielo-license-server' ); ?></li>
			<li><?php esc_html_e( 'In the Cloudflare dashboard, open this site, then Security > WAF > Rate limiting rules, and create a rule.', 'cielo-license-server' ); ?></li>
			<li>
			<?php
			/* translators: %s: the license API path, such as /wp-json/cielo-licenses/v1/ */
			echo wp_kses( sprintf( __( 'If incoming requests match: URI Path starts with <code>%s</code>', 'cielo-license-server' ), esc_html( $path ) ), array( 'code' => array() ) );
			?>
			</li>
			<li><?php esc_html_e( 'With the same characteristics: IP. When rate exceeds: 30 requests per 1 minute (a licensed site checks in about twice a day, so this is far above normal use).', 'cielo-license-server' ); ?></li>
			<li><?php esc_html_e( 'Then take action: Block, for 10 minutes. Not a challenge: plugins on other sites cannot solve one.', 'cielo-license-server' ); ?></li>
			<li><?php esc_html_e( 'Deploy. Cloudflare\'s free plan includes one rate limiting rule, which is enough for this.', 'cielo-license-server' ); ?></li>
		</ol>
		<?php
	}

	/** Words for a log event. */
	private static function event_label( $event ) {
		$labels = array(
			'activated'     => __( 'Activated', 'cielo-license-server' ),
			'deactivated'   => __( 'Deactivated by the plugin', 'cielo-license-server' ),
			'freed_account' => __( 'Freed on My licenses', 'cielo-license-server' ),
			'freed_admin'   => __( 'Freed by an administrator', 'cielo-license-server' ),
			'order'         => __( 'Order paid', 'cielo-license-server' ),
			'refunded'      => __( 'Order refunded or cancelled', 'cielo-license-server' ),
			'refund_asked'  => __( 'The customer asked for a refund', 'cielo-license-server' ),
			'erased'        => __( 'Personal data erased', 'cielo-license-server' ),
			'moved'         => __( 'Freed: the license moved to another site', 'cielo-license-server' ),
			'staging'       => __( 'Staging copy started (14 days, no site used)', 'cielo-license-server' ),
			'reminded'      => __( 'Renewal reminder emailed', 'cielo-license-server' ),
		);
		return isset( $labels[ $event ] ) ? $labels[ $event ] : $event;
	}

	public static function columns( $columns ) {
		return array(
			'cb'          => $columns['cb'],
			'title'       => __( 'License', 'cielo-license-server' ),
			'cls_plugin'  => __( 'Plugin', 'cielo-license-server' ),
			'cls_kind'    => __( 'Kind', 'cielo-license-server' ),
			'cls_plan'    => __( 'Plan', 'cielo-license-server' ),
			'cls_updates' => __( 'Updates', 'cielo-license-server' ),
			'cls_domains' => __( 'Active on', 'cielo-license-server' ),
			'date'        => $columns['date'],
		);
	}

	public static function column( $column, $post_id ) {
		$license = cls_license( $post_id );
		if ( 'cls_plugin' === $column ) {
			echo esc_html( $license['plugin'] );
		} elseif ( 'cls_kind' === $column ) {
			echo esc_html( $license['kind'] );
		} elseif ( 'cls_plan' === $column ) {
			echo esc_html( $license['plan'] . ' (' . implode( ', ', cls_license_includes( $license ) ) . ')' );
		} elseif ( 'cls_updates' === $column ) {
			echo esc_html( 'revoked' === $license['status'] ? __( 'Revoked', 'cielo-license-server' ) : ( cls_is_past( $license['expires'] ) ? __( 'Ended', 'cielo-license-server' ) : cls_expiry_text( $license['expires'] ) ) );
		} elseif ( 'cls_domains' === $column ) {
			echo $license['domains'] ? implode( ', ', array_map( array( 'CLS_Sites', 'link' ), $license['domains'] ) ) : '—'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in link().
		}
	}

	/** Filters above the license list: plugin, status and kind. */
	public static function list_filters( $post_type, $which = 'top' ) {
		if ( 'cielo_license' !== $post_type || 'top' !== $which ) {
			return;
		}
		$plugins = array( '' => __( 'All plugins', 'cielo-license-server' ) );
		foreach ( cls_products() as $slug => $product ) {
			$plugins[ $slug ] = $product['name'];
		}
		$plugins['all-access'] = __( 'All plugins (all-access)', 'cielo-license-server' );
		$selects               = array(
			'cls_plugin' => array( __( 'Plugin', 'cielo-license-server' ), $plugins ),
			'cls_state'  => array(
				__( 'Status', 'cielo-license-server' ),
				array(
					''        => __( 'Any status', 'cielo-license-server' ),
					'active'  => __( 'Active', 'cielo-license-server' ),
					'ended'   => __( 'Ended', 'cielo-license-server' ),
					'revoked' => __( 'Revoked', 'cielo-license-server' ),
				),
			),
			'cls_kind'   => array(
				__( 'Kind', 'cielo-license-server' ),
				array(
					''       => __( 'Any kind', 'cielo-license-server' ),
					'free'   => __( 'Free', 'cielo-license-server' ),
					'paid'   => __( 'Paid', 'cielo-license-server' ),
					'manual' => __( 'Made by hand', 'cielo-license-server' ),
				),
			),
		);
		foreach ( $selects as $name => $select ) {
			$current = isset( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A list filter.
			echo '<label class="screen-reader-text" for="' . esc_attr( $name ) . '">' . esc_html( $select[0] ) . '</label><select name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '">';
			foreach ( $select[1] as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		}
	}

	/**
	 * The license list's search and filters. Search finds a license by its key
	 * (also a replaced one), owner email, one of its sites or its title.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function list_query( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'cielo_license' !== $query->get( 'post_type' ) || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'edit-cielo_license' !== $screen->id ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- List filters.
		if ( CLS_Store::live() ) {
			// Filters, sorting and search run on the license tables (indexed).
			$query->set(
				'cls_table',
				array(
					'plugin' => isset( $_GET['cls_plugin'] ) ? sanitize_key( wp_unslash( $_GET['cls_plugin'] ) ) : '',
					'kind'   => isset( $_GET['cls_kind'] ) ? sanitize_key( wp_unslash( $_GET['cls_kind'] ) ) : '',
					'state'  => isset( $_GET['cls_state'] ) ? sanitize_key( wp_unslash( $_GET['cls_state'] ) ) : '',
				)
			);
			$search = trim( (string) $query->get( 's' ) );
			if ( '' !== $search ) {
				$ids = self::search_ids( $search );
				$query->set( 'post__in', $ids ? $ids : array( 0 ) );
				$query->set( 'cls_search', 1 );
			}
			return;
		}
		$meta   = array();
		$plugin = isset( $_GET['cls_plugin'] ) ? sanitize_key( wp_unslash( $_GET['cls_plugin'] ) ) : '';
		if ( '' !== $plugin ) {
			$meta[] = array(
				'key'   => '_license_plugin',
				'value' => $plugin,
			);
		}
		$kind = isset( $_GET['cls_kind'] ) ? sanitize_key( wp_unslash( $_GET['cls_kind'] ) ) : '';
		if ( 'manual' === $kind ) {
			$meta[] = array(
				'relation' => 'OR',
				array(
					'key'   => '_license_kind',
					'value' => 'manual',
				),
				array(
					'key'     => '_license_kind',
					'compare' => 'NOT EXISTS',
				),
			);
		} elseif ( in_array( $kind, array( 'free', 'paid' ), true ) ) {
			$meta[] = array(
				'key'   => '_license_kind',
				'value' => $kind,
			);
		}
		$state = isset( $_GET['cls_state'] ) ? sanitize_key( wp_unslash( $_GET['cls_state'] ) ) : '';
		$today = gmdate( 'Y-m-d' );
		if ( 'revoked' === $state ) {
			$meta[] = array(
				'key'   => '_license_status',
				'value' => 'revoked',
			);
		} elseif ( 'ended' === $state ) {
			$meta[] = array(
				'relation' => 'OR',
				array(
					'key'   => '_license_status',
					'value' => 'expired',
				),
				array(
					'relation' => 'AND',
					array(
						'key'     => '_license_status',
						'value'   => 'revoked',
						'compare' => '!=',
					),
					array(
						'key'     => '_license_expires',
						'value'   => $today,
						'compare' => '<',
					),
					array(
						'key'     => '_license_expires',
						'value'   => '',
						'compare' => '!=',
					),
				),
			);
		} elseif ( 'active' === $state ) {
			$meta[] = array(
				'relation' => 'AND',
				array(
					'relation' => 'OR',
					array(
						'key'     => '_license_status',
						'value'   => 'active',
					),
					array(
						'key'     => '_license_status',
						'compare' => 'NOT EXISTS',
					),
				),
				array(
					'relation' => 'OR',
					array(
						'key'     => '_license_expires',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_license_expires',
						'value'   => '',
					),
					array(
						'key'     => '_license_expires',
						'value'   => $today,
						'compare' => '>=',
					),
				),
			);
		}
		$search = trim( (string) $query->get( 's' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== $search ) {
			$ids = self::search_ids( $search );
			// The matches are found above; the search term stays for the search box.
			$query->set( 'post__in', $ids ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array( 0 ) );
			$query->set( 'cls_search', 1 );
		}
		if ( $meta ) {
			$query->set( 'meta_query', array_merge( array( 'relation' => 'AND' ), $meta ) );
		}
	}

	/**
	 * License ids matching a search: key (also a replaced one), owner email, a site
	 * or staging copy, or the title. At most 500 per field.
	 *
	 * @param string $search What to look for.
	 * @return int[]
	 */
	public static function search_ids( $search ) {
		$search = trim( (string) $search );
		if ( '' === $search ) {
			return array();
		}
		$term   = strtolower( $search );
		if ( CLS_Store::live() ) {
			return CLS_Store::search( $search );
		}
		$by     = function ( $key ) use ( $search, $term ) {
			return get_posts(
				array(
					'post_type'        => 'cielo_license',
					'post_status'      => 'any',
					'posts_per_page'   => 500,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- License lookups must not be changed by other plugins' query filters (or the license list's own search).
					'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- An admin search.
						array(
							'key'     => $key,
							'value'   => '_license_email' === $key || '_license_domains' === $key ? $term : $search,
							'compare' => 'LIKE',
						),
					),
				)
			);
		};
		$ids = array();
		foreach ( array( '_license_key', '_license_old_keys', '_license_email', '_license_domains', '_license_staging' ) as $key ) {
			$ids = array_merge( $ids, $by( $key ) );
		}
		$ids = array_merge(
			$ids,
			get_posts(
				array(
					'post_type'        => 'cielo_license',
					'post_status'      => 'any',
					'posts_per_page'   => 500,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- License lookups must not be changed by other plugins' query filters (or the license list's own search).
					's'                => $search,
				)
			)
		);
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/** Columns the license list can be sorted by (from the license tables). */
	public static function sortable_columns( $columns ) {
		if ( CLS_Store::live() ) {
			$columns['cls_plugin']  = 'cls_plugin';
			$columns['cls_kind']    = 'cls_kind';
			$columns['cls_updates'] = 'cls_expires';
			$columns['cls_domains'] = 'cls_sites';
		}
		return $columns;
	}

	/**
	 * The license list's filters and sorting as SQL on the license tables.
	 *
	 * @param array    $clauses Query clauses.
	 * @param WP_Query $query   The query.
	 */
	public static function list_clauses( $clauses, $query ) {
		global $wpdb;
		$f = $query->get( 'cls_table' );
		if ( ! is_array( $f ) ) {
			return $clauses;
		}
		$l                 = CLS_Store::table();
		$clauses['join']  .= " INNER JOIN {$l} cls_l ON cls_l.id = {$wpdb->posts}.ID";
		$today             = gmdate( 'Y-m-d' );
		$where             = array();
		if ( '' !== $f['plugin'] ) {
			$where[] = $wpdb->prepare( 'cls_l.plugin = %s', $f['plugin'] );
		}
		if ( 'manual' === $f['kind'] ) {
			$where[] = "cls_l.kind IN ('manual', '')";
		} elseif ( in_array( $f['kind'], array( 'free', 'paid' ), true ) ) {
			$where[] = $wpdb->prepare( 'cls_l.kind = %s', $f['kind'] );
		}
		if ( 'revoked' === $f['state'] ) {
			$where[] = "cls_l.status = 'revoked'";
		} elseif ( 'ended' === $f['state'] ) {
			$where[] = $wpdb->prepare( "( cls_l.status = 'expired' OR ( cls_l.status <> 'revoked' AND cls_l.expires <> '' AND cls_l.expires < %s ) )", $today );
		} elseif ( 'active' === $f['state'] ) {
			$where[] = $wpdb->prepare( "cls_l.status IN ('active', '') AND ( cls_l.expires = '' OR cls_l.expires >= %s )", $today );
		}
		if ( $where ) {
			$clauses['where'] .= ' AND ' . implode( ' AND ', $where );
		}
		$order = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';
		$sorts = array(
			'cls_plugin'  => 'cls_l.plugin',
			'cls_kind'    => 'cls_l.kind',
			// No end date sorts last going up.
			'cls_expires' => "CASE WHEN cls_l.expires = '' THEN '9999-99-99' ELSE cls_l.expires END",
			'cls_sites'   => '( SELECT COUNT(*) FROM ' . CLS_Store::table( 'activations' ) . ' cls_a WHERE cls_a.license_id = cls_l.id )',
		);
		$by    = (string) $query->get( 'orderby' );
		if ( isset( $sorts[ $by ] ) ) {
			$clauses['orderby'] = $sorts[ $by ] . ' ' . $order . ", {$wpdb->posts}.ID DESC";
		}
		return $clauses;
	}

	/** The license list's search is done by list_query(): no title search on top. */
	public static function list_search_sql( $sql, $query ) {
		return $query->get( 'cls_search' ) ? '' : $sql;
	}

	/* ---------- Licenses > Settings ---------- */

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Active installations', 'cielo-license-server' ), __( 'Installations', 'cielo-license-server' ), 'manage_options', 'cls-installs', array( __CLASS__, 'installs_page' ) );
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'License settings', 'cielo-license-server' ), __( 'Settings', 'cielo-license-server' ), 'manage_options', 'cls-settings', array( __CLASS__, 'settings_page' ) );
	}

	/** Licenses > Installations: active sites per product, by version and by server address. */
	public static function installs_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$stats    = cls_install_stats();
		$products = cls_products();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Active installations', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'active-installations', __( 'Help guide', 'cielo-license-server' ) ); ?></h1>
			<p><?php esc_html_e( 'Sites that checked in recently, with or without a license: the plugin asks this server about twice a day either way (sites without a license send no key or email). Local and test sites are shown apart. Versions and server addresses cover the last 30 days.', 'cielo-license-server' ); ?></p>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %d: days */ __( 'Sites without a license are forgotten %d days after their last check. Anyone can send such a check, so treat that count as an estimate.', 'cielo-license-server' ), CLS_UNLICENSED_KEEP_DAYS ) ); ?></p>
			<?php if ( ! $stats ) : ?>
				<p><em><?php esc_html_e( 'No site has checked in during the last 30 days.', 'cielo-license-server' ); ?></em></p>
			<?php endif; ?>
			<?php if ( $stats ) : ?>
			<table class="widefat striped cls-products-view" style="max-width:900px">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Product', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Sites (30 days)', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Licensed', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Without a license', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Newest version in use', 'cielo-license-server' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $stats as $slug => $row ) : ?>
					<tr>
						<td><a href="#cls-product-<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( isset( $products[ $slug ] ) ? $products[ $slug ]['name'] : $slug ); ?></a></td>
						<td><a href="<?php echo esc_url( CLS_Sites::url( '', array( 'product' => $slug, 'active' => '30' ) ) ); ?>"><?php echo esc_html( number_format_i18n( $row['d30'] ) ); ?></a></td>
						<td><?php echo esc_html( number_format_i18n( $row['d30'] - $row['free_d30'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['free_d30'] ) ); ?></td>
						<td><?php echo esc_html( $row['versions'] ? key( $row['versions'] ) . ' (' . number_format_i18n( reset( $row['versions'] ) ) . ')' : '' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
			<?php foreach ( $stats as $slug => $row ) : ?>
				<h2 id="cls-product-<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( isset( $products[ $slug ] ) ? $products[ $slug ]['name'] : $slug ); ?></h2>
				<p><a href="<?php echo esc_url( CLS_Sites::url( '', array( 'product' => $slug ) ) ); ?>"><?php esc_html_e( 'Its sites', 'cielo-license-server' ); ?></a></p>
				<table class="widefat striped cls-installs" style="max-width:720px">
					<tbody>
						<tr><th><?php esc_html_e( 'Active in the last 7 days', 'cielo-license-server' ); ?></th><td class="cls-d7"><?php echo esc_html( number_format_i18n( $row['d7'] ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Active in the last 30 days', 'cielo-license-server' ); ?></th><td class="cls-d30"><?php echo esc_html( number_format_i18n( $row['d30'] ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Of these, without a license (7 / 30 days)', 'cielo-license-server' ); ?></th><td class="cls-free"><?php echo esc_html( number_format_i18n( $row['free_d7'] ) . ' / ' . number_format_i18n( $row['free_d30'] ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Local and test sites (30 days)', 'cielo-license-server' ); ?></th><td><?php echo esc_html( number_format_i18n( $row['dev'] ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'By version', 'cielo-license-server' ); ?></th><td>
						<?php foreach ( $row['versions'] as $version => $n ) : ?>
							<div><?php echo esc_html( $version . ': ' . number_format_i18n( $n ) ); ?></div>
						<?php endforeach; ?>
						</td></tr>
						<tr><th><?php esc_html_e( 'By server address', 'cielo-license-server' ); ?></th><td>
						<?php foreach ( $row['hosts'] as $host => $n ) : ?>
							<div><?php echo esc_html( $host . ': ' . number_format_i18n( $n ) ); ?></div>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'The address each site called. When an old address has no sites left, it can be retired.', 'cielo-license-server' ); ?></p>
						</td></tr>
					</tbody>
				</table>
				<?php CLS_Trends::section( $slug ); ?>
			<?php endforeach; ?>
			<p id="cls-sites"><a class="button" href="<?php echo esc_url( CLS_Sites::url() ); ?>"><?php esc_html_e( 'See every site', 'cielo-license-server' ); ?></a></p>
		</div>
		<?php
	}

	public static function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$products = cls_products();
		$import   = CLS_Import::take();
		$filled   = ( $import && empty( $import['error'] ) ) ? $import['slug'] : '';
		if ( '' !== $filled ) {
			// Filled in from the repo's cielo-license.json, for review: nothing is saved until Save.
			$keep                 = isset( $products[ $filled ]['updates_end'] ) ? $products[ $filled ]['updates_end'] : '';
			$products[ $filled ]  = array_merge( $import['product'], array( 'updates_end' => $keep ) );
		}
		$products[] = array(); // An empty card to add a product.
		$tabs       = CLS_Tabs::settings();
		$tab        = CLS_Tabs::current( $tabs );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a notice after a redirect.
		$saved = ! empty( $_GET['saved'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a notice after a redirect.
		$too_soon = isset( $_GET['too_soon'] ) ? sanitize_text_field( wp_unslash( $_GET['too_soon'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a notice after a redirect.
		$bad_price = isset( $_GET['bad_price'] ) ? sanitize_text_field( wp_unslash( $_GET['bad_price'] ) ) : '';
		?>
		<div class="wrap">
			<div class="cls-head">
				<h1><?php esc_html_e( 'License settings', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '4-add-a-product-for-each-plugin', __( 'Help guide', 'cielo-license-server' ) ); ?></h1>
				<?php CLS_Tabs::finder(); ?>
			</div>
			<hr class="wp-header-end">
			<?php if ( $saved ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Settings saved.', 'cielo-license-server' ); ?></p></div>
			<?php endif; ?>
			<?php self::next_step(); ?>
			<?php if ( $too_soon ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: 1: product slugs, 2: days */ __( 'Not saved for %1$s: support can end no sooner than %2$d days from today. The earlier date was kept.', 'cielo-license-server' ), $too_soon, CLS_END_NOTICE_DAYS ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( $bad_price ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: %s: products and plans */ __( 'Price not saved for %s: type a number such as 49 or 9.99. The earlier price was kept.', 'cielo-license-server' ), $bad_price ) ); ?></p></div>
			<?php endif; ?>
			<?php CLS_Prices::show_notes(); ?>
			<?php if ( $import && ! empty( $import['error'] ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $import['error'] ); ?></p></div>
			<?php elseif ( '' !== $filled ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html( ! empty( $import['basics'] ) ? sprintf( /* translators: 1: product slug, 2: owner/name, 3: file name */ __( 'Filled in "%1$s" from the name of github.com/%2$s, which has no %3$s yet. Nothing is saved yet: check the highlighted card, choose its free or paid licenses, then click Save Changes. The file is ready to download after that.', 'cielo-license-server' ), $filled, $import['repo'], CLS_Import::FILE ) : sprintf( /* translators: 1: product slug, 2: file name, 3: owner/name */ __( 'Filled in "%1$s" and its plans from %2$s in github.com/%3$s (highlighted). Nothing is saved yet: check the highlighted cards here and on the Plans tab, then click Save Changes.', 'cielo-license-server' ), $filled, CLS_Import::FILE, $import['repo'] ) ); ?></p></div>
			<?php endif; ?>
			<?php CLS_Tabs::nav( 'cls-settings', $tabs, $tab ); ?>
			<?php CLS_Tabs::open( 'products', $tab ); ?>
			<details class="cls-card cls-cards" id="cls-from-github"<?php echo ( $import && ! empty( $import['error'] ) ) || ! cls_products() ? ' open' : ''; ?>>
			<summary><span class="cls-card-title"><?php esc_html_e( 'Set up a product from GitHub', 'cielo-license-server' ); ?></span>
				<span class="description"><?php esc_html_e( 'Fill in a product and its plans from the plugin\'s repo.', 'cielo-license-server' ); ?></span>
				<?php CLS_Help::the_link( 'set-up-a-product-from-github' ); ?></summary>
			<div class="cls-card-body">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cls_import_product">
				<?php wp_nonce_field( 'cls_import_product', 'cls_import_nonce' ); ?>
				<ol class="cls-steps-row">
					<li><?php esc_html_e( 'Paste the repo\'s address and click Fill in from GitHub.', 'cielo-license-server' ); ?></li>
					<li><?php esc_html_e( 'Check the highlighted card, and its plans on the Plans tab. Nothing is saved yet.', 'cielo-license-server' ); ?></li>
					<li><?php esc_html_e( 'Click Save Changes.', 'cielo-license-server' ); ?></li>
					<li><?php echo esc_html( sprintf( /* translators: %s: file name */ __( 'Download the SDK and %s for the plugin. The buttons show as soon as you save.', 'cielo-license-server' ), CLS_Import::FILE ) ); ?></li>
				</ol>
				<div class="cls-field">
					<label class="cls-label" for="cls-github-link"><?php esc_html_e( 'GitHub repo address', 'cielo-license-server' ); ?></label>
					<div class="cls-inline">
						<input type="text" id="cls-github-link" name="github_link" required placeholder="https://github.com/acme/acme-widgets" aria-describedby="cls-github-help">
						<?php submit_button( __( 'Fill in from GitHub', 'cielo-license-server' ), 'primary', 'cls_import', false ); ?>
					</div>
					<div id="cls-github-help">
						<p><code>https://github.com/[owner-username]/[repo-name]</code></p>
						<ul class="cls-choices">
							<li><strong>[owner-username]</strong>: <?php esc_html_e( 'the GitHub account the project is under.', 'cielo-license-server' ); ?></li>
							<li><strong>[repo-name]</strong>: <?php esc_html_e( 'the project\'s name.', 'cielo-license-server' ); ?></li>
							<li><?php esc_html_e( 'Open the project on GitHub and copy the address from the browser\'s address bar: it has both. For example: https://github.com/acme/acme-widgets', 'cielo-license-server' ); ?></li>
						</ul>
					</div>
				</div>
				<details class="cls-how"><summary><?php esc_html_e( 'Branches, private repos and what is read', 'cielo-license-server' ); ?></summary>
				<ul class="cls-howto">
					<li><?php echo esc_html( sprintf( /* translators: %s: file name */ __( 'If the repo has a %s, the card and its plans are filled in from it. If it has none yet, the ID, name and repo are filled in from the repo\'s name, and you choose the rest.', 'cielo-license-server' ), CLS_Import::FILE ) ); ?></li>
					<li><?php esc_html_e( 'An address ending in /tree/<branch> reads that branch. owner/repo alone works too.', 'cielo-license-server' ); ?></li>
					<li><?php esc_html_e( 'Private repos need the GitHub token on the Client plugins tab, with read access to the repo\'s contents.', 'cielo-license-server' ); ?></li>
					<li><?php esc_html_e( 'Running it again for a product fills it in again and replaces its plans on the form.', 'cielo-license-server' ); ?></li>
					<li><?php esc_html_e( '"Support ends" is never read from the file.', 'cielo-license-server' ); ?></li>
				</ul>
				</details>
			</form>
			</div>
			</details>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-cls-watch>
				<input type="hidden" name="action" value="cls_settings">
				<input type="hidden" name="cls_tab" value="<?php echo esc_attr( $tab ); ?>">
				<input type="hidden" name="cls_filled" value="<?php echo esc_attr( $filled ); ?>">
				<?php wp_nonce_field( 'cls_settings', 'cls_nonce' ); ?>
				<?php CLS_Tabs::open( 'products', $tab ); ?>
				<h2 id="cls-products"><?php esc_html_e( 'Products', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '4-add-a-product-for-each-plugin', __( 'Help: Products', 'cielo-license-server' ) ); ?></h2>
				<details class="cls-how"><summary><?php esc_html_e( 'How this works', 'cielo-license-server' ); ?></summary>
				<ul class="cls-howto">
					<li><strong><?php esc_html_e( 'One card per plugin.', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'Click a card to open it. The line on the card sums up its settings.', 'cielo-license-server' ); ?></li>
					<li><strong><?php esc_html_e( 'Add a plugin:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'open "Add a product" at the end of the list and fill it in, or let "Set up a product from GitHub" above fill it in for you.', 'cielo-license-server' ); ?></li>
					<li><strong><?php esc_html_e( 'Remove a plugin:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'clear its Slug and save. Its licenses stay, but stop working with it.', 'cielo-license-server' ); ?></li>
					<li><strong><?php esc_html_e( 'Dates', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'are days in UTC. "Updates end" and plan terms also take a length of time such as +1 year or +1 month, or nothing for lifetime.', 'cielo-license-server' ); ?></li>
					<li><strong><?php esc_html_e( 'The server decides,', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'never the plugin: every plugin asks this server and follows its signed answer, so a change here reaches every site at its next check (about twice a day) without a plugin release.', 'cielo-license-server' ); ?></li>
					<li><strong><?php esc_html_e( 'Nothing is saved', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'until you click Save Changes. It saves what you changed on every tab with that button.', 'cielo-license-server' ); ?></li>
				</ul>
				</details>
				<?php self::card_tools( 'cls-product-cards' ); ?>
				<div class="cls-cards" id="cls-product-cards">
				<?php
				$i = 0;
				foreach ( $products as $slug => $product ) {
					self::product_card( $i, is_string( $slug ) ? $slug : '', $product, '' !== $filled && $slug === $filled );
					$i++;
				}
				?>
				</div>
				</div>
				<?php CLS_Tabs::open( 'plans', $tab ); ?>
				<?php self::plans_section( $products, $import, $filled ); ?>
				</div>
				<?php CLS_Tabs::open( 'store', $tab ); ?>
				<div class="cls-section">
				<h2 id="cls-store-pages"><?php esc_html_e( 'Name and pages', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '3-set-up-your-store' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cls-store"><?php esc_html_e( 'Store name in emails', 'cielo-license-server' ); ?></label></th>
						<td><input type="text" id="cls-store" name="store_name" class="regular-text" value="<?php echo esc_attr( get_option( 'cls_store_name', '' ) ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></td></tr>
					<tr><th><label for="cls-account"><?php esc_html_e( 'My licenses page', 'cielo-license-server' ); ?></label></th>
						<td><input type="url" id="cls-account" name="account_url" class="regular-text" value="<?php echo esc_attr( get_option( 'cls_account_url', '' ) ); ?>">
						<p class="description"><?php esc_html_e( 'The address of the page with [cielo_my_licenses]. License emails link to it.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><label for="cls-signup-page"><?php esc_html_e( 'Sign-up page', 'cielo-license-server' ); ?></label></th>
						<td>
						<?php
						wp_dropdown_pages(
							array(
								'name'              => 'signup_page',
								'id'                => 'cls-signup-page',
								'selected'          => (int) get_option( 'cls_signup_page', 0 ),
								'show_option_none'  => esc_html__( 'None (one page per product)', 'cielo-license-server' ),
								'option_none_value' => '0',
							)
						);
						?>
						<ul class="cls-choices">
							<li><strong><?php esc_html_e( 'One page for every product:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'make a page with just [cielo_license_signup] (no product) and pick it here. It shows each product\'s form at its own address, the page address followed by the Product ID, such as /sign-up/acme-widgets/, so every sign-up page looks the same. The page alone lists every product that gives free licenses now.', 'cielo-license-server' ); ?></li>
							<li><strong><?php esc_html_e( 'One page per product:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'copy the shortcode from a product\'s card (Free licenses), such as [cielo_license_signup product="acme-widgets"], into its own page.', 'cielo-license-server' ); ?></li>
						</ul>
						<?php CLS_Help::the_link( 'free-sign-up', __( 'Help: sign-up pages', 'cielo-license-server' ) ); ?></td></tr>
				</table>
				</div>
				<div class="cls-section">
				<h2 id="cls-texts"><?php esc_html_e( 'Terms and sign-up text', 'cielo-license-server' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cls-news"><?php esc_html_e( 'News box text', 'cielo-license-server' ); ?></label></th>
						<td><input type="text" id="cls-news" name="news_text" class="large-text" value="<?php echo esc_attr( get_option( 'cls_news_text', '' ) ); ?>">
						<p class="description"><?php esc_html_e( 'The unticked box on the sign-up form. The text someone agreed to is saved with their consent.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><label for="cls-terms"><?php esc_html_e( 'License terms', 'cielo-license-server' ); ?></label></th>
						<td><textarea id="cls-terms" name="terms_text" class="large-text" rows="3" placeholder="<?php echo esc_attr( cls_terms_text() ); ?>"><?php echo esc_textarea( get_option( 'cls_terms_text', '' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Shown on the sign-up form, product pages, receipts, license emails and My licenses. Leave empty for the text shown.', 'cielo-license-server' ); ?></p>
						<?php self::terms_versions_list(); ?></td></tr>
				</table>
				</div>
				<div class="cls-section">
				<?php self::look_section(); ?>
				</div>
				</div>
				<?php CLS_Tabs::open( 'rules', $tab ); ?>
				<div class="cls-section">
				<h2 id="cls-allow"><?php esc_html_e( 'Full access (allow list)', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'full-access-allow-list' ); ?></h2>
				<ul class="cls-howto">
					<li><strong><?php esc_html_e( 'What it does:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'sites listed here get a product in full without any license. It works fully and can update, whatever the product\'s settings say.', 'cielo-license-server' ); ?></li>
					<li><strong><code>partner.example.com</code></strong>: <?php esc_html_e( 'a domain alone covers every product.', 'cielo-license-server' ); ?></li>
					<li><strong><code>staging.example.com acme-widgets</code></strong>: <?php esc_html_e( 'a domain and a product slug covers only that product.', 'cielo-license-server' ); ?></li>
					<li><strong><code>*.agency.example</code></strong>: <?php esc_html_e( 'covers agency.example and every name under it.', 'cielo-license-server' ); ?></li>
					<li><strong><?php esc_html_e( 'One per line.', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'Lines starting with # are notes.', 'cielo-license-server' ); ?></li>
				</ul>
				<textarea id="cls-allow-list" name="allow_list" rows="5" class="large-text code" placeholder="<?php echo esc_attr( "partner.example.com\nstaging.example.com acme-widgets\n*.agency.example" ); ?>"><?php echo esc_textarea( cls_allow_list_text() ); ?></textarea>
				</div>
				<div class="cls-section">
				<h2 id="cls-test-domains"><?php esc_html_e( 'Test and staging sites', 'cielo-license-server' ); ?></h2>
				<ul class="cls-howto">
					<li><strong><?php esc_html_e( 'What it does:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'sites whose address matches a line here can be activated without using up one of the license\'s sites. localhost, *.local, *.test, *.example and private IP addresses always count as test sites.', 'cielo-license-server' ); ?></li>
					<li><strong><code>*.wpengine.com</code></strong>: <?php esc_html_e( 'wpengine.com and every name under it.', 'cielo-license-server' ); ?></li>
					<li><strong><code>staging.*</code></strong>: <?php esc_html_e( 'any address starting with staging.', 'cielo-license-server' ); ?></li>
					<li><strong><code>shop-copy.example.com</code></strong>: <?php esc_html_e( 'that address only.', 'cielo-license-server' ); ?></li>
					<li><strong><?php esc_html_e( 'One per line.', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'Empty the box to have none; Reset brings back the built-in list. Changes apply to new activations; sites already active stay as they are.', 'cielo-license-server' ); ?></li>
				</ul>
				<textarea id="cls-test-domains-box" name="test_domains" rows="6" class="large-text code"><?php echo esc_textarea( implode( "\n", cls_test_domains() ) ); ?></textarea>
				<p><label><input type="checkbox" name="test_domains_reset" value="1"> <?php esc_html_e( 'Reset to the built-in list', 'cielo-license-server' ); ?></label>
				<span class="description"><?php echo esc_html( implode( ', ', cls_default_test_domains() ) ); ?></span></p>
				</div>
				</div>
				<?php CLS_Tabs::open( 'plugins', $tab ); ?>
				<div class="cls-section">
				<h2 id="cls-client-plugins"><?php esc_html_e( 'Address and signing key', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '3-set-up-your-store' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cls-api-url"><?php esc_html_e( 'License API address', 'cielo-license-server' ); ?></label></th>
						<td><input type="url" id="cls-api-url" name="api_url" class="large-text code" value="<?php echo esc_attr( get_option( 'cls_api_url', '' ) ); ?>" placeholder="<?php echo esc_attr( rest_url( CLS_API::NS . '/' ) ); ?>">
						<p class="description"><?php esc_html_e( 'The address client plugins call, built into each plugin. Best on its own subdomain (such as licenses.example.com) pointed at this site, so the main site can move without breaking licenses. Leave empty to use this site\'s own address. Download links use it too. If it ever has to change, keep the old address answering for at least a year: a 308 redirect (301 and 302 turn the plugins\' POST into a GET), and watch Licenses > Installations until no site uses it.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Signing key', 'cielo-license-server' ); ?></th>
						<td>
						<?php $public = CLS_Signing::public_key(); ?>
						<?php if ( '' === $public ) : ?>
							<p><strong><?php esc_html_e( 'Answers cannot be signed: this server\'s PHP has no sodium extension.', 'cielo-license-server' ); ?></strong></p>
						<?php else : ?>
							<input type="text" readonly class="large-text code" id="cls-public-key" value="<?php echo esc_attr( $public ); ?>" onclick="this.select()">
							<p class="description">
							<?php
							/* translators: 1: key id, 2: address of the public key */
							echo esc_html( sprintf( __( 'Public key (id %1$s), also at %2$s. Every answer to a client plugin is signed; build this key into each client plugin so it refuses answers and update packages that did not come from this server, even if the domain is ever lost. Back up this site\'s database (or set the constant CLS_SIGNING_SECRET in wp-config.php): if the secret key is lost, every client plugin needs an update with a new public key.', 'cielo-license-server' ), CLS_Signing::key_id(), cls_api_url() . 'public-key' ) );
							?>
							</p>
						<?php endif; ?>
						</td></tr>
				</table>
				</div>
				<div class="cls-section">
				<h2 id="cls-github"><?php esc_html_e( 'GitHub', 'cielo-license-server' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cls-token"><?php esc_html_e( 'GitHub token', 'cielo-license-server' ); ?></label></th>
						<td><input type="password" id="cls-token" name="github_token" class="regular-text" autocomplete="off" value="" placeholder="<?php echo esc_attr( get_option( 'cls_github_token', '' ) ? __( 'Saved (leave empty to keep)', 'cielo-license-server' ) : '' ); ?>">
						<label><input type="checkbox" name="github_token_clear" value="1"> <?php esc_html_e( 'Remove', 'cielo-license-server' ); ?></label>
						<p class="description"><?php esc_html_e( 'Optional. A read-only token raises GitHub\'s limit from 60 to 5,000 release checks an hour (without it the last release seen is used whenever GitHub refuses), and lets "Fill in from GitHub" read cielo-license.json from private repos (fine-grained token: Contents read-only on those repos).', 'cielo-license-server' ); ?> <?php esc_html_e( 'Products with "Updates from: This server" need it to deliver release zips from a private repo.', 'cielo-license-server' ); ?></p></td></tr>
				</table>
				</div>
				<div class="cls-section">
				<h2 id="cls-older"><?php esc_html_e( 'Older plugins', 'cielo-license-server' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cls-legacy"><?php esc_html_e( 'Product for older clients', 'cielo-license-server' ); ?></label></th>
						<td><select id="cls-legacy" name="legacy_product">
							<option value=""><?php esc_html_e( 'Any product (not recommended)', 'cielo-license-server' ); ?></option>
							<?php foreach ( cls_products() as $slug => $product ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( get_option( 'cls_legacy_product', '' ), $slug ); ?>><?php echo esc_html( $product['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Plugins built for version 1.0 send no product. Their calls count as this product, so keys for other products are refused.', 'cielo-license-server' ); ?></p></td></tr>
				</table>
				</div>
				</div>
				<?php CLS_Tabs::open( 'advanced', $tab ); ?>
				<div class="cls-section">
				<h2 id="cls-proxy"><?php esc_html_e( 'Cloudflare and other proxies', 'cielo-license-server' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cls-ip"><?php esc_html_e( 'Visitor address from', 'cielo-license-server' ); ?></label></th>
						<td><select id="cls-ip" name="ip_header">
							<option value=""><?php esc_html_e( 'The connection (no proxy in front of this site)', 'cielo-license-server' ); ?></option>
							<?php foreach ( array_keys( cls_ip_headers() ) as $header ) : ?>
								<option value="<?php echo esc_attr( $header ); ?>" <?php selected( get_option( 'cls_ip_header', '' ), $header ); ?>><?php echo esc_html( $header ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Rate limits count requests per visitor address, and also per site and per license key. If this site is behind Cloudflare, pick CF-Connecting-IP: it is trusted only on requests that come from Cloudflare\'s published addresses (refreshed weekly). Behind another proxy, pick the header it sets and list the proxy\'s addresses below. Otherwise every site would share the proxy\'s few addresses.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><label for="cls-proxies"><?php esc_html_e( 'Trusted proxy addresses', 'cielo-license-server' ); ?></label></th>
						<td><textarea id="cls-proxies" name="trusted_proxies" class="large-text code" rows="2"><?php echo esc_textarea( get_option( 'cls_trusted_proxies', '' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'For X-Real-IP and X-Forwarded-For only: addresses or ranges (such as 10.0.0.0/8) of your own proxy, one per line. The header is ignored on requests from anywhere else. Not needed for Cloudflare.', 'cielo-license-server' ); ?></p></td></tr>
				</table>
				<?php self::cloudflare_help(); ?>
				</div>
				<div class="cls-section">
				<h2 id="cls-delete"><?php esc_html_e( 'Deleting the plugin', 'cielo-license-server' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e( 'When the plugin is deleted', 'cielo-license-server' ); ?></th>
						<td><label><input type="checkbox" name="remove_data" value="1" <?php checked( (bool) get_option( 'cls_remove_data', false ) ); ?>> <?php esc_html_e( 'Remove all license data when the plugin is deleted', 'cielo-license-server' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off by default: deleting the plugin keeps every license, setting and log, so installing it again brings them back. When ticked, deleting the plugin (Plugins > Delete, not Deactivate) removes all licenses, sites, reports, the audit and email logs, these settings and the signing key kept in the database, at once and without asking again. Download the signing key backup and a backup of all licenses (both under Licenses > Setup) first: client plugins cannot trust a new key.', 'cielo-license-server' ); ?></p></td></tr>
				</table>
				</div>
				</div>
				<?php CLS_Tabs::open( 'products plans store rules plugins advanced', $tab, 'cls-savebar' ); ?>
					<?php submit_button( '', 'primary', 'submit', false ); ?>
					<span class="cls-unsaved" role="status"></span>
					<span class="description"><?php esc_html_e( 'Saves Products, Plans, Store, Site rules, Client plugins and Advanced together. Emails and Webhooks have their own button.', 'cielo-license-server' ); ?></span>
				</div>
			</form>
			<?php CLS_Product_Page::form(); ?>
			<?php CLS_Tabs::open( 'emails', $tab ); ?>
				<?php CLS_Emails::section(); ?>
			</div>
			<?php CLS_Tabs::open( 'webhooks', $tab ); ?>
				<?php CLS_Webhooks::section(); ?>
			</div>
			<script>
			( function () {
				// Open all / Close all.
				document.querySelectorAll( '[data-cls-cards]' ).forEach( function ( button ) {
					button.addEventListener( 'click', function () {
						document.querySelectorAll( '#' + button.getAttribute( 'data-cls-cards' ) + ' > details' ).forEach( function ( card ) {
							card.open = '1' === button.getAttribute( 'data-open' );
						} );
					} );
				} );
				document.querySelectorAll( '[data-cls-copy]' ).forEach( function ( button ) {
					button.addEventListener( 'click', function () {
						var field = document.getElementById( button.getAttribute( 'data-cls-copy' ) );
						field.select();
						( navigator.clipboard ? navigator.clipboard.writeText( field.value ) : Promise.resolve( document.execCommand( 'copy' ) ) ).then( function () {
							button.textContent = <?php echo wp_json_encode( __( 'Copied', 'cielo-license-server' ) ); ?>;
						} );
					} );
				} );
				// License type fills in the fields under it; changing one of them makes it Custom.
				document.querySelectorAll( '[data-cls-type]' ).forEach( function ( type ) {
					var presets = JSON.parse( type.getAttribute( 'data-cls-presets' ) );
					function field( name ) {
						return document.getElementById( type.getAttribute( 'data-cls-type' ) + name );
					}
					type.closest( '.cls-license-type' ).hidden = false;
					type.addEventListener( 'change', function () {
						Object.keys( presets[ type.value ] || {} ).forEach( function ( name ) {
							field( name ).value = presets[ type.value ][ name ];
						} );
					} );
					Object.keys( presets.optional ).forEach( function ( name ) {
						field( name ).addEventListener( 'change', function () {
							if ( 'trial' !== type.value || 'trial_days' !== name || ! ( field( name ).value > 0 ) ) {
								type.value = 'custom';
							}
						} );
					} );
				} );
			}() );
			</script>
		</div>
		<?php
	}

	/** After a product is added or filled in from GitHub and saved: its downloads, right there. */
	private static function next_step() {
		$ready    = isset( $_GET['ready'] ) ? array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $_GET['ready'] ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows links after a redirect.
		$products = cls_products();
		foreach ( array_unique( $ready ) as $slug ) {
			if ( ! isset( $products[ $slug ] ) ) {
				continue;
			}
			echo '<div class="notice notice-info cls-next"><p><strong>' . esc_html( sprintf( /* translators: %s: product name */ __( '%s is ready. Next: put these in the plugin.', 'cielo-license-server' ), $products[ $slug ]['name'] ) ) . '</strong></p><p>';
			CLS_Integrate::buttons( $slug );
			echo ' <a href="' . esc_url( add_query_arg( 'product', $slug, CLS_Tabs::url( 'cls-integrate' ) ) ) . '">' . esc_html__( 'All the steps', 'cielo-license-server' ) . '</a></p></div>';
		}
	}

	/* ---------- Settings: Products and Plans cards ---------- */

	/** "Open all" and "Close all" buttons for a list of cards. */
	private static function card_tools( $list_id ) {
		?>
		<p class="cls-card-tools">
			<button type="button" class="button button-small" data-cls-cards="<?php echo esc_attr( $list_id ); ?>" data-open="1"><?php esc_html_e( 'Open all', 'cielo-license-server' ); ?></button>
			<button type="button" class="button button-small" data-cls-cards="<?php echo esc_attr( $list_id ); ?>" data-open="0"><?php esc_html_e( 'Close all', 'cielo-license-server' ); ?></button>
		</p>
		<?php
	}

	/**
	 * A product's fields in groups: group key => [title, guide anchor, intro, fields].
	 * Each field: [label, type (text|date|number|url|select), description, placeholder or choices].
	 * Select choices: value => [label, what it means].
	 */
	public static function product_groups() {
		$updates_from = cls_updates_from_choices();
		$unlicensed   = cls_unlicensed_choices();
		$betas        = cls_betas_choices();
		$features     = cls_features_choices();
		$signed       = cls_signed_choices();
		$multisite    = cls_multisite_choices();
		$local_mode   = cls_local_mode_choices();
		$ended        = CLS_Product_Terms::ended_choices();
		return array(
			'basics'     => array(
				__( 'Basics', 'cielo-license-server' ),
				'product-basics',
				__( 'Which plugin this is and where its releases are.', 'cielo-license-server' ),
				array(
					'slug'    => array( __( 'Product ID (slug)', 'cielo-license-server' ), 'text', __( 'The product\'s short ID, usually the plugin\'s folder name (acme-widgets for wp-content/plugins/acme-widgets). "Slug" means this ID everywhere: in the sign-up shortcode, in the plugin\'s cielo-license.json and in sign-up page addresses. Lower case letters, digits, - or _. Pick it once: changing it later cuts off existing licenses. Clear it to remove this product.', 'cielo-license-server' ), 'acme-widgets' ),
					'name'    => array( __( 'Name', 'cielo-license-server' ), 'text', __( 'What customers see in emails, on the sign-up form and on My licenses.', 'cielo-license-server' ), 'Acme Widgets' ),
					'repo'    => array( __( 'GitHub repo', 'cielo-license-server' ), 'text', __( 'owner/name of the GitHub repo whose releases sites update to (not the full link).', 'cielo-license-server' ), 'acme/widgets' ),
					'buy_url' => array( __( 'Buy page', 'cielo-license-server' ), 'url', __( 'Where customers buy a license. The sign-up page links here once free licenses close, the plugin\'s Buy button opens it and renewal reminders point to it.', 'cielo-license-server' ), 'https://example.com/product/acme-widgets/' ),
					'addon_of' => array( __( 'Add-on of', 'cielo-license-server' ), 'text', __( 'For a paid add-on plugin with a license of its own: the Product ID (slug) of the plugin it adds to. That plugin\'s License box then lists this add-on with its price and Buy page. The other plugin stays as it is whatever happens to this license.', 'cielo-license-server' ), 'acme-widgets' ),
				),
			),
			'free'       => array(
				__( 'Free licenses', 'cielo-license-server' ),
				'free-licenses',
				__( 'Free keys from the sign-up form and the plugin\'s Get license button. No account is made for them.', 'cielo-license-server' ),
				array(
					'free_from'    => array( __( 'Free from', 'cielo-license-server' ), 'date', __( 'First day free licenses are given. Empty: no free licenses.', 'cielo-license-server' ), '' ),
					'free_until'   => array( __( 'Free until', 'cielo-license-server' ), 'date', __( 'Last day free licenses are given. Empty: no end.', 'cielo-license-server' ), '' ),
					'free_expires' => array( __( 'Free updates end', 'cielo-license-server' ), 'text', __( 'How long a free license gets updates: a date (YYYY-MM-DD), a length of time counted from sign-up (+1 year), or empty for lifetime.', 'cielo-license-server' ), '+1 year' ),
				),
			),
			'paid'       => array(
				__( 'Paid licenses and sites', 'cielo-license-server' ),
				'paid-licenses',
				__( 'Keys sold through WooCommerce, and how many sites a new license covers. The Plans tab can sell more than one kind.', 'cielo-license-server' ),
				array(
					'woo_product_id' => array( __( 'WooCommerce product id', 'cielo-license-server' ), 'number', __( 'The WooCommerce product that sells this license (Products > All Products shows the id when you point at a product). 0: no paid licenses, unless a price is set next to it.', 'cielo-license-server' ), '0' ),
					/* translators: %s: currency code */
					'price'          => array( sprintf( __( 'Price (%s)', 'cielo-license-server' ), CLS_Prices::currency() ), 'text', __( 'What a paid license costs, such as 49 or 9.99. This server keeps the WooCommerce product at this price; with product id 0 it makes a draft product for you. Empty: set the price in WooCommerce instead.', 'cielo-license-server' ), '' ),
					'paid_expires'   => array( __( 'Paid updates end', 'cielo-license-server' ), 'text', __( 'How long a paid license gets updates, counted from the order: a date, a length of time (+1 year), or empty for lifetime.', 'cielo-license-server' ), '+1 year' ),
					'max_domains'    => array( __( 'Sites', 'cielo-license-server' ), 'number', __( 'Sites a new license can be active on at a time. 0 = no limit. Local, test and staging sites never count.', 'cielo-license-server' ), '1' ),
					'multisite'      => array( __( 'Multisite networks', 'cielo-license-server' ), 'select', __( 'When the plugin is network-activated on a WordPress multisite (needs SDK 1.2.2 or later in the plugin).', 'cielo-license-server' ), array(
						'network' => array( $multisite['network'], __( 'the default. Every subsite of the network shares one site of the license, counted as the main site.', 'cielo-license-server' ) ),
						'site'    => array( $multisite['site'], __( 'each subsite with its own address uses up a site.', 'cielo-license-server' ) ),
					) ),
				),
			),
			'page'       => array(
				__( 'Product page', 'cielo-license-server' ),
				'product-pages',
				__( 'A public page about this product. The words and pictures come from its GitHub repo; the free sign-up, plans, prices and download come from these settings, so they are always right.', 'cielo-license-server' ),
				array(),
			),
			'updates'    => array(
				__( 'Updates', 'cielo-license-server' ),
				'where-updates-come-from',
				__( 'Where sites download new versions, and who is offered betas. Only sites whose license includes updates are told where to download, unless "Updates without a license" (under Sites without a license) is Can update.', 'cielo-license-server' ),
				array(
					'updates_from' => array( __( 'Updates from', 'cielo-license-server' ), 'select', '', array(
						'github' => array( $updates_from['github'], __( 'the default. The plugin finds the newest release of the GitHub repo and downloads its zip from GitHub, so release files must be public.', 'cielo-license-server' ) ),
						'url'    => array( $updates_from['url'], __( 'the same, from the latest.json address next to it.', 'cielo-license-server' ) ),
						'server' => array( $updates_from['server'], __( 'a one-hour link on this server that works only for that site. Use it for zips that must stay private.', 'cielo-license-server' ) ),
					) ),
					'updates_url'  => array( __( 'latest.json address', 'cielo-license-server' ), 'url', __( 'Only for Another host: an https:// address of a JSON file with version, package, sha256 and an optional beta.', 'cielo-license-server' ), 'https://downloads.example.com/acme-widgets/latest.json' ),
					'betas'        => array( __( 'Betas', 'cielo-license-server' ), 'select', __( 'Who is also offered GitHub pre-releases (betas, release candidates) or the latest.json beta.', 'cielo-license-server' ), array(
						'beta_sites' => array( $betas['beta_sites'], __( 'the default. Only sites already running a beta get the next one.', 'cielo-license-server' ) ),
						'everyone'   => array( $betas['everyone'], __( 'every site is offered betas.', 'cielo-license-server' ) ),
						'off'        => array( $betas['off'], __( 'only normal releases.', 'cielo-license-server' ) ),
					) ),
					'signed'       => array( __( 'Release signatures', 'cielo-license-server' ), 'select', __( 'Only for GitHub releases and Another host. Turn on once every release has a .sig file and the plugin carries your release key.', 'cielo-license-server' ), array(
						'off'     => array( $signed['off'], __( 'the default. The plugin checks the zip against the SHA-256 this server pinned.', 'cielo-license-server' ) ),
						'require' => array( $signed['require'], __( 'the plugin also checks the release signature with its built-in release key, and refuses a zip without one. Plugin versions from before signatures are offered no updates.', 'cielo-license-server' ) ),
					) ),
				),
			),
			'unlicensed' => array(
				__( 'Sites without a license', 'cielo-license-server' ),
				'sites-without-a-license',
				__( 'What the plugin does on a site that has no license. These sites are still counted under Installations.', 'cielo-license-server' ),
				array(
					'unlicensed' => array( __( 'Updates without a license', 'cielo-license-server' ), 'select', '', array(
						'update'  => array( $unlicensed['update'], __( 'the default. One-click updates like a free plugin.', 'cielo-license-server' ) ),
						'notify'  => array( $unlicensed['notify'], __( 'the site sees that a new version exists but cannot install it. Good for paid-only updates.', 'cielo-license-server' ) ),
						'nothing' => array( $unlicensed['nothing'], __( 'no update is shown at all.', 'cielo-license-server' ) ),
					) ),
					'features'   => array( __( 'Features without a license', 'cielo-license-server' ), 'select', '', array(
						'full'     => array( $features['full'], __( 'the default. Every feature works.', 'cielo-license-server' ) ),
						'licensed' => array( $features['licensed'], __( 'the plugin turns off its licensed (premium) features until it has a license. The plugin itself keeps working.', 'cielo-license-server' ) ),
					) ),
					'free_features' => array( __( 'Premium features that stay free', 'cielo-license-server' ), 'text', __( 'With Need a license: the feature keys (see Premium features) that work without one all the same, separated by commas. Empty: every premium feature needs a license.', 'cielo-license-server' ), 'export-pdf' ),
					'trial_days'    => array( __( 'Free trial (days)', 'cielo-license-server' ), 'number', __( 'With Need a license: a new site uses everything for this many days, counted from its first check-in. Reinstalling the plugin does not start it again. 0: no trial.', 'cielo-license-server' ), '0' ),
					'grace_days'    => array( __( 'Grace days after a license ends', 'cielo-license-server' ), 'number', __( 'With Need a license: the premium features keep working for this many days after a license ends, so a late renewal breaks nothing. 0: none.', 'cielo-license-server' ), '0' ),
					'ended'         => array( __( 'After a license or trial ends', 'cielo-license-server' ), 'select', __( 'With Need a license. When features work fully without a license, they do after one ends too.', 'cielo-license-server' ), array(
						'same' => array( $ended['same'], __( 'the default. The premium features turn off; the plugin keeps working.', 'cielo-license-server' ) ),
						'full' => array( $ended['full'], __( 'everything keeps working. Updates follow Updates without a license.', 'cielo-license-server' ) ),
						'stop' => array( $ended['stop'], __( 'the whole plugin stops. Only plugins that say what stopping means for them can (see Premium features); the others turn their premium features off.', 'cielo-license-server' ) ),
					) ),
					'usage_terms'   => array( __( 'Usage terms shown in the plugin', 'cielo-license-server' ), 'textarea', __( 'A few plain sentences for the site\'s administrator, shown in the License box, such as how many sites one license covers. Up to 1000 characters. Empty: nothing is shown.', 'cielo-license-server' ), '' ),
				),
			),
			'premium'    => array(
				__( 'Premium features', 'cielo-license-server' ),
				'premium-features',
				__( 'What the plugin\'s developer declares in cielo-license.json. Kept here so the file from Licenses > Integrate has it; a change reaches sites with the plugin\'s next release.', 'cielo-license-server' ),
				array(
					'premium_features' => array( __( 'Feature keys', 'cielo-license-server' ), 'text', __( 'The features the plugin asks about with cielo_license_allowed(), separated by commas. Lower case letters, digits and -. Never change what a key means once released.', 'cielo-license-server' ), 'export-pdf, templates' ),
					'premium_off'      => array( __( 'What "off" means', 'cielo-license-server' ), 'text', __( 'One sentence for the site\'s administrator, shown in the License box while the premium features are off.', 'cielo-license-server' ), __( 'PDF export is hidden; files already made stay available.', 'cielo-license-server' ) ),
					'closed_off'       => array( __( 'What "stopped" means', 'cielo-license-server' ), 'text', __( 'Only for a plugin that has no free use and can stop completely (it asks cielo_license_stopped()). One sentence for the site\'s administrator. Leave empty for every other plugin.', 'cielo-license-server' ), '' ),
					'local_mode'       => array( __( 'Local sites that never reached this store', 'cielo-license-server' ), 'select', '', array(
						'full' => array( $local_mode['full'], __( 'the default. Everything works while developing on a local site.', 'cielo-license-server' ) ),
						'free' => array( $local_mode['free'], __( 'the plugin behaves as without a license there.', 'cielo-license-server' ) ),
					) ),
				),
			),
			'end'        => array(
				__( 'Ending support', 'cielo-license-server' ),
				'ending-support',
				'',
				array(
					/* translators: %d: days */
					'updates_end' => array( __( 'Support ends', 'cielo-license-server' ), 'date', sprintf( __( 'Leave empty while you support the plugin. The last day of support and updates; it must be at least %d days away. Saving a new date emails every license holder for this plugin once and shows the notice on My licenses and in the plugin. Plugins keep working after it.', 'cielo-license-server' ), CLS_END_NOTICE_DAYS ), '' ),
				),
			),
		);
	}

	/** One field: label, input, description (and a list of what each choice means). */
	private static function field( $name, $id, $def, $value, $wide = false ) {
		list( $label, $type, $desc, $extra ) = $def;
		?>
		<div class="cls-field<?php echo $wide ? ' cls-field-wide' : ''; ?>">
			<label class="cls-label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<?php if ( 'select' === $type ) : ?>
				<?php
				$current = '' === (string) $value ? key( $extra ) : (string) $value;
				?>
				<select name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $id ); ?>">
				<?php foreach ( $extra as $choice => $choice_def ) : ?>
					<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( $current, $choice ); ?>><?php echo esc_html( $choice_def[0] ); ?></option>
				<?php endforeach; ?>
				</select>
				<?php if ( '' !== $desc ) : ?>
					<p class="description"><?php echo esc_html( $desc ); ?></p>
				<?php endif; ?>
				<ul class="cls-choices">
				<?php foreach ( $extra as $choice_def ) : ?>
					<li><strong><?php echo esc_html( $choice_def[0] ); ?></strong>: <?php echo esc_html( $choice_def[1] ); ?></li>
				<?php endforeach; ?>
				</ul>
			<?php elseif ( 'textarea' === $type ) : ?>
				<textarea name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $id ); ?>" rows="3" maxlength="1000"><?php echo esc_textarea( $value ); ?></textarea>
				<p class="description"><?php echo esc_html( $desc ); ?></p>
			<?php else : ?>
				<input type="<?php echo esc_attr( $type ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" id="<?php echo esc_attr( $id ); ?>"<?php echo 'number' === $type ? ' min="0" step="1"' : ''; ?><?php echo '' !== (string) $extra ? ' placeholder="' . esc_attr( $extra ) . '"' : ''; ?>>
				<p class="description"><?php echo esc_html( $desc ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** One product as a card that opens: a summary line, then its fields in groups. */
	private static function product_card( $i, $slug, $product, $imported ) {
		$new   = '' === $slug;
		$value = function ( $field ) use ( $slug, $product ) {
			if ( 'slug' === $field ) {
				return $slug;
			}
			if ( 'max_domains' === $field && ! isset( $product[ $field ] ) ) {
				return '1';
			}
			return isset( $product[ $field ] ) ? (string) $product[ $field ] : '';
		};
		$open  = $imported ? ' open' : '';
		$class = 'cls-card' . ( $new ? ' cls-card-new' : '' ) . ( $imported ? ' cls-imported' : '' );
		?>
		<details class="<?php echo esc_attr( $class ); ?>"<?php echo $open; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed attribute. ?>>
			<summary>
				<?php if ( $new ) : ?>
					<span class="cls-card-title"><?php esc_html_e( '+ Add a product', 'cielo-license-server' ); ?></span>
					<span class="description"><?php esc_html_e( 'Open to fill in a new plugin, then click Save Changes.', 'cielo-license-server' ); ?></span>
				<?php else : ?>
					<span class="cls-card-title"><?php echo esc_html( '' !== $value( 'name' ) ? $value( 'name' ) : $slug ); ?></span>
					<span class="cls-card-slug"><?php echo esc_html( $slug ); ?></span>
					<?php foreach ( self::product_chips( $product ) as $chip ) : ?>
						<span class="cls-chip"><?php echo esc_html( $chip ); ?></span>
					<?php endforeach; ?>
				<?php endif; ?>
			</summary>
			<div class="cls-card-body">
			<?php foreach ( self::product_groups() as $group_key => $group ) : ?>
				<fieldset class="cls-group">
					<legend><?php echo esc_html( $group[0] ); ?> <?php CLS_Help::the_link( $group[1] ); ?></legend>
					<?php if ( '' !== $group[2] ) : ?>
						<p class="cls-group-intro"><?php echo esc_html( $group[2] ); ?></p>
					<?php endif; ?>
					<div class="cls-fields">
					<?php if ( 'unlicensed' === $group_key ) : ?>
						<?php self::license_type_field( $i, $product ); ?>
					<?php endif; ?>
					<?php foreach ( $group[3] as $field => $def ) : ?>
						<?php self::field( 'products[' . $i . '][' . $field . ']', 'cls-p' . $i . '-' . $field, $def, $value( $field ), in_array( $field, array( 'updates_end', 'usage_terms' ), true ) ); ?>
					<?php endforeach; ?>
					<?php if ( 'free' === $group_key && ! $new ) : ?>
						<?php self::signup_field( $i, $slug ); ?>
					<?php endif; ?>
					<?php if ( 'page' === $group_key && $new ) : ?>
						<p class="cls-field-wide"><?php esc_html_e( 'Save the product first; then its page can be made here.', 'cielo-license-server' ); ?></p>
					<?php elseif ( 'page' === $group_key ) : ?>
						<?php CLS_Product_Page::field( $slug, $product ); ?>
					<?php endif; ?>
					<?php if ( 'unlicensed' === $group_key && ! $new ) : ?>
						<?php self::applies_field( $i, $slug ); ?>
					<?php endif; ?>
					</div>
				</fieldset>
			<?php endforeach; ?>
			</div>
		</details>
		<?php
	}

	/**
	 * On a product card: the license types, a shortcut that fills in the fields
	 * under it. Only the fields are saved, so it is shown when scripts run.
	 */
	private static function license_type_field( $i, $product ) {
		$current = CLS_Product_Terms::preset_of( $product );
		$presets = CLS_Product_Terms::presets();
		?>
		<div class="cls-field cls-field-wide cls-license-type" hidden>
			<label class="cls-label" for="cls-p<?php echo esc_attr( $i ); ?>-type"><?php esc_html_e( 'License type', 'cielo-license-server' ); ?></label>
			<select id="cls-p<?php echo esc_attr( $i ); ?>-type" data-cls-type="cls-p<?php echo esc_attr( $i ); ?>-" data-cls-presets="<?php echo esc_attr( (string) wp_json_encode( wp_list_pluck( $presets, 2 ) ) ); ?>">
			<?php foreach ( $presets as $key => $preset ) : ?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $current, $key ); ?>><?php echo esc_html( $preset[0] ); ?></option>
			<?php endforeach; ?>
				<option value="custom" <?php selected( $current, 'custom' ); ?>><?php esc_html_e( 'Custom', 'cielo-license-server' ); ?></option>
			</select>
			<p class="description"><?php esc_html_e( 'A shortcut: picking one fills in the fields below. Changing a field makes it Custom.', 'cielo-license-server' ); ?></p>
			<ul class="cls-choices">
			<?php foreach ( $presets as $preset ) : ?>
				<li><strong><?php echo esc_html( $preset[0] ); ?></strong>: <?php echo esc_html( $preset[1] ); ?></li>
			<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/** On a product card: which sites a change to these terms reaches, and the terms in force for others. */
	private static function applies_field( $i, $slug ) {
		$versions = CLS_Product_Terms::versions( $slug );
		$last     = end( $versions ); // The same choice as last time, so an edit does not end the earlier terms by surprise.
		$now      = time();
		?>
		<div class="cls-field cls-field-wide">
			<label class="cls-label" for="cls-p<?php echo esc_attr( $i ); ?>-applies"><?php esc_html_e( 'A change to this group applies to', 'cielo-license-server' ); ?></label>
			<select name="products[<?php echo esc_attr( $i ); ?>][applies]" id="cls-p<?php echo esc_attr( $i ); ?>-applies">
				<option value="all"><?php esc_html_e( 'Every site', 'cielo-license-server' ); ?></option>
				<option value="new" <?php selected( $last && 'new' === $last['scope'] ); ?>><?php esc_html_e( 'New installs only', 'cielo-license-server' ); ?></option>
			</select>
			<label for="cls-p<?php echo esc_attr( $i ); ?>-applies-from"><?php esc_html_e( 'from', 'cielo-license-server' ); ?></label>
			<input type="date" name="products[<?php echo esc_attr( $i ); ?>][applies_from]" id="cls-p<?php echo esc_attr( $i ); ?>-applies-from" value="" min="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>">
			<p class="description"><?php esc_html_e( 'New installs only: sites already using the plugin, and licenses already made, keep the terms they have. Without a date it starts when you save; a date starts at midnight UTC. Sites follow at their next check-in, within about 12 hours.', 'cielo-license-server' ); ?></p>
			<?php if ( $versions ) : ?>
				<p><strong><?php esc_html_e( 'Different sites have different terms now:', 'cielo-license-server' ); ?></strong></p>
				<ul class="cls-choices">
				<?php foreach ( $versions as $version ) : ?>
					<?php
					$day = gmdate( 'Y-m-d', $version['from'] );
					if ( ! $version['from'] ) {
						$who = __( 'Earlier terms', 'cielo-license-server' );
					} elseif ( 'new' === $version['scope'] ) {
						/* translators: %s: date */
						$who = sprintf( __( 'Sites installed from %s', 'cielo-license-server' ), $day );
					} elseif ( $version['from'] > $now ) {
						/* translators: %s: date */
						$who = sprintf( __( 'Every site, starting %s', 'cielo-license-server' ), $day );
					} else {
						/* translators: %s: date */
						$who = sprintf( __( 'Every site since %s', 'cielo-license-server' ), $day );
					}
					?>
					<li><strong><?php echo esc_html( $who ); ?></strong>: <?php echo esc_html( CLS_Product_Terms::describe( $version ) ); ?></li>
				<?php endforeach; ?>
				</ul>
				<p><label><input type="checkbox" name="products[<?php echo esc_attr( $i ); ?>][applies_same]" value="1"> <?php esc_html_e( 'Give every site the terms on this form now, and forget the earlier ones', 'cielo-license-server' ); ?></label></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** On a product card: the ready-to-copy sign-up shortcode, and its address on the shared sign-up page. */
	private static function signup_field( $i, $slug ) {
		$code = '[cielo_license_signup product="' . $slug . '"]';
		$url  = cls_signup_url( $slug );
		?>
		<div class="cls-field cls-field-wide cls-signup-code">
			<label class="cls-label" for="cls-p<?php echo esc_attr( $i ); ?>-shortcode"><?php esc_html_e( 'Sign-up form for this product', 'cielo-license-server' ); ?></label>
			<input type="text" readonly class="code" id="cls-p<?php echo esc_attr( $i ); ?>-shortcode" value="<?php echo esc_attr( $code ); ?>">
			<button type="button" class="button" data-cls-copy="cls-p<?php echo esc_attr( $i ); ?>-shortcode"><?php esc_html_e( 'Copy', 'cielo-license-server' ); ?></button>
			<p class="description"><?php esc_html_e( 'Paste this shortcode into any page to show this product\'s free sign-up form. It already has this product\'s ID filled in.', 'cielo-license-server' ); ?>
			<?php if ( '' !== $url ) : ?>
				<?php esc_html_e( 'It also has its own address on the shared sign-up page:', 'cielo-license-server' ); ?> <a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $url ); ?></a>
			<?php else : ?>
				<?php esc_html_e( 'Or pick one shared sign-up page for every product on the Store tab, under Sign-up page.', 'cielo-license-server' ); ?>
			<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/** Settings > Store > Customer pages: where the sign-up and My licenses pages take their colors. */
	private static function look_section() {
		$look     = CLS_Theme::setting();
		$detected = CLS_Theme::detect();
		$presets  = CLS_Theme::presets();
		$options  = array(
			'auto'   => __( 'Match this site', 'cielo-license-server' ),
			'preset' => __( 'A preset', 'cielo-license-server' ),
			'custom' => __( 'My own colors', 'cielo-license-server' ),
		);
		?>
		<h2 id="cls-look"><?php esc_html_e( 'Customer pages', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '11-reference' ); ?></h2>
		<p><?php esc_html_e( 'The colors of the sign-up form, My licenses and the Get license confirmation pages. Fonts always follow the theme.', 'cielo-license-server' ); ?></p>
		<table class="form-table" role="presentation">
			<tr><th><?php esc_html_e( 'Colors', 'cielo-license-server' ); ?></th>
				<td><fieldset id="cls-look-mode">
					<?php foreach ( $options as $value => $label ) : ?>
						<label style="display:block;margin-bottom:.4em"><input type="radio" name="look[mode]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $look['mode'], $value ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<p class="description" data-cls-look="auto">
					<?php self::swatch( $detected['brand'] ); ?> <?php self::swatch( $detected['accent'] ); ?>
					<?php echo esc_html( $detected['source'] ); ?>.
					<?php esc_html_e( 'Looks at the site logo (or site icon) first, then the theme\'s button, link and palette colors. Checked again when the theme, logo or Customizer colors change.', 'cielo-license-server' ); ?>
				</p></td></tr>
			<tr data-cls-look="preset"><th><label for="cls-look-preset"><?php esc_html_e( 'Preset', 'cielo-license-server' ); ?></label></th>
				<td><select id="cls-look-preset" name="look[preset]">
					<?php foreach ( $presets as $key => $preset ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" data-brand="<?php echo esc_attr( $preset[1] ); ?>" data-accent="<?php echo esc_attr( $preset[2] ); ?>" <?php selected( $look['preset'], $key ); ?>><?php echo esc_html( $preset[0] ); ?></option>
					<?php endforeach; ?>
				</select></td></tr>
			<tr data-cls-look="custom"><th><?php esc_html_e( 'Your colors', 'cielo-license-server' ); ?></th>
				<td><label><input type="color" name="look[brand]" value="<?php echo esc_attr( $look['brand'] ); ?>"> <?php esc_html_e( 'Main (buttons, banner)', 'cielo-license-server' ); ?></label>
					&nbsp; <label><input type="color" name="look[accent]" value="<?php echo esc_attr( $look['accent'] ); ?>"> <?php esc_html_e( 'Accent (highlights, Buy)', 'cielo-license-server' ); ?></label>
					<p class="description"><?php esc_html_e( 'Very light or dark colors are adjusted so text on them stays readable.', 'cielo-license-server' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Preview', 'cielo-license-server' ); ?></th>
				<td><?php self::preview( CLS_Theme::colors() ); ?>
					<p class="description"><?php esc_html_e( 'Shows the saved colors. Save to see a change.', 'cielo-license-server' ); ?></p></td></tr>
		</table>
		<script>
		( function () {
			var box = document.getElementById( 'cls-look-mode' );
			function show() {
				var mode = ( box.querySelector( 'input:checked' ) || {} ).value || 'auto';
				document.querySelectorAll( '[data-cls-look]' ).forEach( function ( el ) {
					el.style.display = el.getAttribute( 'data-cls-look' ) === mode ? '' : 'none';
				} );
			}
			box.addEventListener( 'change', show );
			show();
		}() );
		</script>
		<?php
	}

	private static function swatch( $color ) {
		echo '<span style="display:inline-block;width:18px;height:18px;border-radius:50%;vertical-align:-4px;border:1px solid rgba(0,0,0,.15);background:' . esc_attr( $color ) . '"></span>';
	}

	/** A small sample of the customer pages in the given colors. */
	private static function preview( $colors ) {
		$style = CLS_Theme::css_vars( $colors );
		?>
		<div style="<?php echo esc_attr( $style ); ?>max-width:520px;border-radius:14px;overflow:hidden;border:1px solid #dcdcde;background:#fff;font-size:14px">
			<div style="padding:18px 20px;color:#fff;background:radial-gradient(120% 140% at 100% 0%,rgba(var(--cls-brass-rgb),.5) 0%,rgba(var(--cls-brass-rgb),0) 45%),radial-gradient(90% 120% at 0% 100%,rgba(var(--cls-brand-rgb),.7) 0%,rgba(var(--cls-brand-rgb),0) 55%),linear-gradient(135deg,var(--cls-brand-deep),var(--cls-brand-mid))">
				<div style="font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--cls-eyebrow)"><?php echo esc_html( cls_store_name() ); ?></div>
				<div style="font-size:20px;font-weight:700;margin-top:4px"><?php esc_html_e( 'Your licenses', 'cielo-license-server' ); ?></div>
			</div>
			<div style="padding:16px 20px;display:flex;flex-wrap:wrap;gap:10px;align-items:center">
				<span style="padding:9px 18px;border-radius:999px;font-weight:650;color:var(--cls-brand-ink);background:linear-gradient(135deg,var(--cls-brand),var(--cls-brand-2))"><?php esc_html_e( 'Get license', 'cielo-license-server' ); ?></span>
				<span style="padding:9px 18px;border-radius:999px;font-weight:650;color:var(--cls-brass-ink);background:linear-gradient(135deg,var(--cls-brass-light),var(--cls-brass))"><?php esc_html_e( 'Buy a license', 'cielo-license-server' ); ?></span>
				<span style="padding:5px 12px;border-radius:999px;font-weight:600;font-size:12px;color:var(--cls-brand-deep);background:color-mix(in srgb,var(--cls-brand) 14%,#fff)"><?php esc_html_e( 'Copy', 'cielo-license-server' ); ?></span>
				<span style="padding:5px 12px;border-radius:999px;font-weight:600;font-size:12px;color:var(--cls-brass-deep);background:color-mix(in srgb,var(--cls-brass) 20%,#fff)"><?php esc_html_e( 'Email it to me', 'cielo-license-server' ); ?></span>
			</div>
		</div>
		<?php
	}

	/** Short facts for a product card's summary line. */
	private static function product_chips( $product ) {
		$chips = array();
		$from  = isset( $product['free_from'] ) ? $product['free_from'] : '';
		$until = isset( $product['free_until'] ) ? $product['free_until'] : '';
		if ( '' === $from ) {
			$chips[] = __( 'No free licenses', 'cielo-license-server' );
		} else {
			/* translators: 1: first day, 2: last day or "no end" */
			$chips[] = sprintf( __( 'Free %1$s to %2$s', 'cielo-license-server' ), $from, '' !== $until ? $until : __( 'no end', 'cielo-license-server' ) );
		}
		if ( ! empty( $product['woo_product_id'] ) ) {
			/* translators: %d: WooCommerce product id */
			$chips[] = sprintf( __( 'Sold as product #%d', 'cielo-license-server' ), $product['woo_product_id'] );
		}
		if ( isset( $product['price'] ) && '' !== (string) $product['price'] ) {
			/* translators: %s: price */
			$chips[] = sprintf( __( 'Price %s', 'cielo-license-server' ), CLS_Prices::display( $product['price'] ) );
		}
		$updates_from = cls_updates_from_choices();
		$chips[]      = sprintf( /* translators: %s: where updates come from */ __( 'Updates: %s', 'cielo-license-server' ), $updates_from[ cls_clean_updates_from( isset( $product['updates_from'] ) ? $product['updates_from'] : '' ) ] );
		$unlicensed   = cls_unlicensed_choices();
		$type         = CLS_Product_Terms::preset_of( $product );
		if ( 'custom' !== $type ) {
			$chips[] = CLS_Product_Terms::presets()[ $type ][0];
		}
		$chips[]      = sprintf( /* translators: %s: what sites without a license get */ __( 'Without a license: %s', 'cielo-license-server' ), $unlicensed[ cls_clean_unlicensed( isset( $product['unlicensed'] ) ? $product['unlicensed'] : '' ) ] );
		if ( ! empty( $product['updates_end'] ) ) {
			/* translators: %s: date */
			$chips[] = sprintf( __( 'Support ends %s', 'cielo-license-server' ), $product['updates_end'] );
		}
		return $chips;
	}

	/** Settings > Plans: the plans of each product as cards, and a card to add one. */
	private static function plans_section( $products, $import, $filled ) {
		$plan_rows = array();
		foreach ( (array) get_option( 'cls_plans', array() ) as $product_slug => $plans ) {
			foreach ( (array) $plans as $plan_slug => $plan ) {
				$plan_rows[] = array_merge( (array) $plan, array( 'product' => $product_slug, 'plan' => $plan_slug ) );
			}
		}
		if ( '' !== $filled && $import['plans'] ) {
			// The file's plans replace this product's plans on the form.
			$plan_rows = array_values( array_filter( $plan_rows, function ( $row ) use ( $filled ) {
				return $row['product'] !== $filled;
			} ) );
			foreach ( $import['plans'] as $row ) {
				$plan_rows[] = $row + array( 'imported' => true );
			}
		}
		$slugs = array_values( array_filter( array_keys( $products ), 'is_string' ) );
		// Group the cards by product, in the order of the product cards; plans of removed products last.
		usort( $plan_rows, function ( $a, $b ) use ( $slugs ) {
			$x = array_search( $a['product'], $slugs, true );
			$y = array_search( $b['product'], $slugs, true );
			return ( false === $x ? PHP_INT_MAX : $x ) <=> ( false === $y ? PHP_INT_MAX : $y );
		} );
		$plan_rows[] = array();
		?>
		<h2 id="cls-plans"><?php esc_html_e( 'Plans', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'plans-several-license-types-per-plugin', __( 'Help: Plans', 'cielo-license-server' ) ); ?></h2>
		<details class="cls-how"><summary><?php esc_html_e( 'How this works', 'cielo-license-server' ); ?></summary>
		<ul class="cls-howto">
			<li><strong><?php esc_html_e( 'A plan is one kind of license for a plugin,', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'such as Lifetime, Yearly, Monthly, or a Templates pack, each sold by its own WooCommerce product.', 'cielo-license-server' ); ?></li>
			<li><strong><?php esc_html_e( 'Built in:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'every plugin already has a "free" plan (its free sign-up) and a "paid" plan (its WooCommerce product id and Paid updates end), both with updates only. Add a plan with slug free or paid to change one.', 'cielo-license-server' ); ?></li>
			<li><strong><?php esc_html_e( 'Add a plan:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'open "Add a plan" at the end, pick the plugin, fill it in and save. A new plugin must be saved before it can get plans.', 'cielo-license-server' ); ?></li>
			<li><strong><?php esc_html_e( 'Remove a plan:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'clear its Plan slug and save.', 'cielo-license-server' ); ?></li>
			<li><strong><?php esc_html_e( 'Prices are set here:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'give a plan a Price and saving puts it on its WooCommerce product (a plan without one gets a draft product). Price changes made in WooCommerce are put back. Leave Price empty to set it in WooCommerce instead.', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'prices' ); ?></li>
			<li><strong><?php esc_html_e( 'Renewals:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'buying a dated plan again within 30 days of its end, or after it ended, renews the same key from its end date.', 'cielo-license-server' ); ?></li>
			<li><strong><?php esc_html_e( 'Changes reach every license on the plan:', 'cielo-license-server' ); ?></strong> <?php esc_html_e( 'change what a plan includes and all its licenses change. One license can get its own list on its license screen.', 'cielo-license-server' ); ?></li>
		</ul>
		</details>
		<?php self::card_tools( 'cls-plan-cards' ); ?>
		<div class="cls-cards" id="cls-plan-cards">
		<?php
		$shown = null;
		foreach ( $plan_rows as $i => $row ) {
			$product_slug = isset( $row['product'] ) ? $row['product'] : '';
			if ( $row && $product_slug !== $shown ) {
				$shown = $product_slug;
				$title = isset( $products[ $product_slug ]['name'] ) ? $products[ $product_slug ]['name'] : $product_slug;
				echo '<h3 class="cls-plan-product">' . esc_html( sprintf( /* translators: %s: product name */ __( '%s plans', 'cielo-license-server' ), $title ) ) . '</h3>';
			} elseif ( ! $row ) {
				echo '<h3 class="cls-plan-product">' . esc_html__( 'New plan', 'cielo-license-server' ) . '</h3>';
			}
			self::plan_card( $i, $row, $slugs, $products );
		}
		?>
		</div>
		<?php
	}

	/** A plan's fields: [label, type, description, placeholder]. */
	public static function plan_fields() {
		return array(
			'product'        => array( __( 'Plugin', 'cielo-license-server' ), 'select', __( 'The product this plan belongs to.', 'cielo-license-server' ), '' ),
			'plan'           => array( __( 'Plan slug', 'cielo-license-server' ), 'text', __( 'Short id such as lifetime, yearly, monthly or templates: lower case letters, digits, - or _. Sent to the plugin as "plan". Clear it to remove the plan.', 'cielo-license-server' ), 'yearly' ),
			'name'           => array( __( 'Name', 'cielo-license-server' ), 'text', __( 'What customers see on My licenses and in emails.', 'cielo-license-server' ), 'Yearly' ),
			'woo_product_id' => array( __( 'WooCommerce product id', 'cielo-license-server' ), 'number', __( 'The WooCommerce product that sells this plan. Each plan needs its own product. 0 with a price below: one is made for you.', 'cielo-license-server' ), '0' ),
			/* translators: %s: currency code */
			'price'          => array( sprintf( __( 'Price (%s)', 'cielo-license-server' ), CLS_Prices::currency() ), 'text', __( 'What this plan costs, such as 49 or 9.99, billed each term for a subscription product. This server keeps the WooCommerce product at this price; with product id 0 it makes a draft product for you. Empty: set the price in WooCommerce instead.', 'cielo-license-server' ), '' ),
			'term'           => array( __( 'Term', 'cielo-license-server' ), 'text', __( 'How long its updates last: empty for lifetime, a length of time from the order (+1 year, +1 month), or a date.', 'cielo-license-server' ), '+1 year' ),
			'max_domains'    => array( __( 'Sites', 'cielo-license-server' ), 'number', __( 'Sites a license on this plan can be active on at a time. 0 = no limit.', 'cielo-license-server' ), '1' ),
			'includes'       => array( __( 'Includes', 'cielo-license-server' ), 'checks', __( 'What a license on this plan unlocks. Updates are the new versions; templates and add-ons are content the plugin can unlock; support tells the plugin the customer may ask for help.', 'cielo-license-server' ), '' ),
		);
	}

	/** One plan as a card that opens. */
	private static function plan_card( $i, $row, $slugs, $products ) {
		$new      = ! $row;
		$includes = cls_clean_includes( isset( $row['includes'] ) ? $row['includes'] : array() );
		$types    = cls_include_types();
		$class    = 'cls-card' . ( $new ? ' cls-card-new' : '' ) . ( ! empty( $row['imported'] ) ? ' cls-imported' : '' );
		$product  = isset( $row['product'] ) ? (string) $row['product'] : '';
		$choices  = array();
		if ( '' !== $product && ! in_array( $product, $slugs, true ) ) {
			$choices[ $product ] = array( $product, '' );
		}
		foreach ( $slugs as $slug ) {
			$choices[ $slug ] = array( isset( $products[ $slug ]['name'] ) ? $products[ $slug ]['name'] . ' (' . $slug . ')' : $slug, '' );
		}
		?>
		<details class="<?php echo esc_attr( $class ); ?>"<?php echo ! empty( $row['imported'] ) ? ' open' : ''; ?>>
			<summary>
				<?php if ( $new ) : ?>
					<span class="cls-card-title"><?php esc_html_e( '+ Add a plan', 'cielo-license-server' ); ?></span>
					<span class="description"><?php esc_html_e( 'Open to add a kind of license to a plugin, then click Save Changes.', 'cielo-license-server' ); ?></span>
				<?php else : ?>
					<span class="cls-card-title"><?php echo esc_html( ! empty( $row['name'] ) ? $row['name'] : $row['plan'] ); ?></span>
					<span class="cls-card-slug"><?php echo esc_html( $row['plan'] ); ?></span>
					<span class="cls-chip"><?php echo esc_html( empty( $row['term'] ) || 'lifetime' === $row['term'] ? __( 'Lifetime', 'cielo-license-server' ) : sprintf( /* translators: %s: term */ __( 'Term %s', 'cielo-license-server' ), $row['term'] ) ); ?></span>
					<span class="cls-chip"><?php echo esc_html( isset( $row['max_domains'] ) && 0 === (int) $row['max_domains'] && '' !== (string) $row['max_domains'] ? __( 'Any number of sites', 'cielo-license-server' ) : sprintf( /* translators: %d: number of sites */ _n( '%d site', '%d sites', max( 1, (int) ( isset( $row['max_domains'] ) ? $row['max_domains'] : 1 ) ), 'cielo-license-server' ), max( 1, (int) ( isset( $row['max_domains'] ) ? $row['max_domains'] : 1 ) ) ) ); ?></span>
					<span class="cls-chip"><?php echo esc_html( $includes ? implode( ', ', array_map( function ( $key ) use ( $types ) { return $types[ $key ]; }, $includes ) ) : __( 'Includes nothing', 'cielo-license-server' ) ); ?></span>
					<?php if ( isset( $row['price'] ) && '' !== (string) $row['price'] ) : ?>
						<span class="cls-chip"><?php echo esc_html( sprintf( /* translators: %s: price */ __( 'Price %s', 'cielo-license-server' ), CLS_Prices::display( $row['price'] ) ) ); ?></span>
					<?php endif; ?>
					<?php if ( ! empty( $row['woo_product_id'] ) ) : ?>
						<span class="cls-chip"><?php echo esc_html( sprintf( /* translators: %d: WooCommerce product id */ __( 'Sold as product #%d', 'cielo-license-server' ), $row['woo_product_id'] ) ); ?></span>
					<?php endif; ?>
				<?php endif; ?>
			</summary>
			<div class="cls-card-body"><div class="cls-fields">
			<?php foreach ( self::plan_fields() as $field => $def ) : ?>
				<?php
				$name = 'plans[' . $i . '][' . $field . ']';
				$id   = 'cls-plan' . $i . '-' . $field;
				if ( 'product' === $field ) {
					if ( ! $choices ) {
						echo '<div class="cls-field"><p class="description">' . esc_html__( 'Save a product first.', 'cielo-license-server' ) . '</p></div>';
						continue;
					}
					$def[3] = $choices;
					?>
					<div class="cls-field">
						<label class="cls-label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $def[0] ); ?></label>
						<select name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $id ); ?>">
						<?php foreach ( $choices as $choice => $choice_def ) : ?>
							<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( '' === $product ? key( $choices ) : $product, $choice ); ?>><?php echo esc_html( $choice_def[0] ); ?></option>
						<?php endforeach; ?>
						</select>
						<p class="description"><?php echo esc_html( $def[2] ); ?></p>
					</div>
					<?php
					continue;
				}
				if ( 'includes' === $field ) {
					?>
					<div class="cls-field cls-field-wide">
						<span class="cls-label"><strong><?php echo esc_html( $def[0] ); ?></strong></span>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[]" value="">
						<div class="cls-checks">
						<?php foreach ( $types as $key => $label ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $new ? 'updates' === $key : in_array( $key, $includes, true ) ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
						</div>
						<p class="description"><?php echo esc_html( $def[2] ); ?></p>
					</div>
					<?php
					continue;
				}
				$value = isset( $row[ $field ] ) ? (string) $row[ $field ] : ( 'max_domains' === $field ? '1' : '' );
				self::field( $name, $id, $def, $value );
				?>
			<?php endforeach; ?>
			</div></div>
		</details>
		<?php
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_settings', 'cls_nonce' );
		$products  = array();
		$old       = cls_products();
		$old_plans = (array) get_option( 'cls_plans', array() );
		$too_soon  = array();
		$bad_price = array();
		$same      = array(); // Products whose earlier terms are forgotten.
		// A price that isn't a number keeps the saved one and is named in a notice.
		$price = function ( $row, $saved, $label ) use ( &$bad_price ) {
			$clean = cls_clean_price( isset( $row['price'] ) ? $row['price'] : '' );
			if ( null === $clean ) {
				$bad_price[] = $label;
				return (string) cls_clean_price( $saved );
			}
			return $clean;
		};
		$notify   = array();
		$rows     = isset( $_POST['products'] ) && is_array( $_POST['products'] ) ? wp_unslash( $_POST['products'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is cleaned below.
		$date = function ( $v ) {
			$v = sanitize_text_field( (string) $v );
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
		};
		$rule = function ( $v ) {
			$v = sanitize_text_field( (string) $v );
			return ( '' === $v || 'lifetime' === $v || preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) || preg_match( '/^\+\d+ (day|week|month|year)s?$/', $v ) ) ? $v : '';
		};
		foreach ( $rows as $row ) {
			$slug = isset( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
			if ( '' === $slug || 'all-access' === $slug ) {
				continue;
			}
			$repo                = isset( $row['repo'] ) ? sanitize_text_field( $row['repo'] ) : '';
			$products[ $slug ] = array(
				'name'           => isset( $row['name'] ) && '' !== trim( $row['name'] ) ? sanitize_text_field( $row['name'] ) : $slug,
				'repo'           => preg_match( '#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo ) ? $repo : '',
				'woo_product_id' => isset( $row['woo_product_id'] ) ? absint( $row['woo_product_id'] ) : 0,
				'price'          => $price( $row, isset( $old[ $slug ]['price'] ) ? $old[ $slug ]['price'] : '', $slug ),
				'free_from'      => $date( isset( $row['free_from'] ) ? $row['free_from'] : '' ),
				'free_until'     => $date( isset( $row['free_until'] ) ? $row['free_until'] : '' ),
				'free_expires'   => $rule( isset( $row['free_expires'] ) ? $row['free_expires'] : '' ),
				'paid_expires'   => $rule( isset( $row['paid_expires'] ) ? $row['paid_expires'] : '' ),
				'max_domains'    => isset( $row['max_domains'] ) && '' !== $row['max_domains'] ? absint( $row['max_domains'] ) : 1,
				'updates_end'    => '',
				'buy_url'        => isset( $row['buy_url'] ) ? esc_url_raw( $row['buy_url'] ) : '',
				'updates_from'   => cls_clean_updates_from( isset( $row['updates_from'] ) ? sanitize_key( $row['updates_from'] ) : '' ),
				'updates_url'    => isset( $row['updates_url'] ) && 0 === strpos( trim( (string) $row['updates_url'] ), 'https://' ) ? esc_url_raw( trim( (string) $row['updates_url'] ), array( 'https' ) ) : '',
				'unlicensed'     => cls_clean_unlicensed( isset( $row['unlicensed'] ) ? sanitize_key( $row['unlicensed'] ) : '' ),
				'betas'          => cls_clean_betas( isset( $row['betas'] ) ? sanitize_key( $row['betas'] ) : '' ),
				'addon_of'       => isset( $row['addon_of'] ) && sanitize_key( $row['addon_of'] ) !== $slug ? sanitize_key( $row['addon_of'] ) : '',
				'features'       => cls_clean_features( isset( $row['features'] ) ? sanitize_key( $row['features'] ) : '' ),
				'free_features'  => implode( ', ', cls_clean_feature_keys( isset( $row['free_features'] ) && is_string( $row['free_features'] ) ? $row['free_features'] : '' ) ),
				'trial_days'     => CLS_Product_Terms::clean_days( isset( $row['trial_days'] ) ? $row['trial_days'] : 0 ),
				'grace_days'     => CLS_Product_Terms::clean_days( isset( $row['grace_days'] ) ? $row['grace_days'] : 0 ),
				'ended'          => CLS_Product_Terms::clean_ended( isset( $row['ended'] ) ? $row['ended'] : '' ),
				'usage_terms'    => CLS_Product_Terms::clean_text( isset( $row['usage_terms'] ) ? $row['usage_terms'] : '' ),
				'closed_off'     => isset( $row['closed_off'] ) && is_string( $row['closed_off'] ) ? sanitize_text_field( $row['closed_off'] ) : '',
				'signed'         => cls_clean_signed( isset( $row['signed'] ) ? sanitize_key( $row['signed'] ) : '' ),
				'multisite'      => cls_clean_multisite( isset( $row['multisite'] ) ? sanitize_key( $row['multisite'] ) : '' ),
				'premium_features' => implode( ', ', cls_clean_feature_keys( isset( $row['premium_features'] ) && is_string( $row['premium_features'] ) ? $row['premium_features'] : '' ) ),
				'premium_off'    => isset( $row['premium_off'] ) && is_string( $row['premium_off'] ) ? sanitize_text_field( $row['premium_off'] ) : '',
				'local_mode'     => cls_clean_local_mode( isset( $row['local_mode'] ) ? sanitize_key( $row['local_mode'] ) : '' ),
			);
			if ( ! empty( $row['applies_same'] ) ) {
				$same[] = $slug;
			} else {
				$start = $date( isset( $row['applies_from'] ) ? $row['applies_from'] : '' );
				CLS_Product_Terms::plan( $slug, isset( $row['applies'] ) && 'new' === $row['applies'] ? 'new' : 'all', '' === $start ? 0 : (int) strtotime( $start . ' 00:00:00 UTC' ) );
			}
			// Support can only end with at least a year's notice: a new or earlier date
			// must be CLS_END_NOTICE_DAYS away. A later date, or clearing it, is fine.
			$old_end = isset( $old[ $slug ]['updates_end'] ) ? (string) $old[ $slug ]['updates_end'] : '';
			$new_end = $date( isset( $row['updates_end'] ) ? $row['updates_end'] : '' );
			$soonest = gmdate( 'Y-m-d', time() + CLS_END_NOTICE_DAYS * DAY_IN_SECONDS );
			if ( '' !== $new_end && $new_end !== $old_end && ( '' === $old_end || $new_end < $old_end ) && $new_end < $soonest ) {
				$too_soon[] = $slug;
				$new_end    = $old_end;
			}
			$products[ $slug ]['updates_end'] = $new_end;
			if ( '' !== $new_end && $new_end !== $old_end ) {
				$notify[] = $slug;
			}
		}
		update_option( 'cls_products', $products );
		foreach ( $same as $slug ) {
			CLS_Product_Terms::same_for_all( $slug );
		}
		$plans     = array();
		$plan_rows = isset( $_POST['plans'] ) && is_array( $_POST['plans'] ) ? wp_unslash( $_POST['plans'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is cleaned below.
		foreach ( $plan_rows as $row ) {
			$product_slug = isset( $row['product'] ) ? sanitize_key( $row['product'] ) : '';
			$plan_slug    = isset( $row['plan'] ) ? sanitize_key( $row['plan'] ) : '';
			if ( '' === $plan_slug || ! isset( $products[ $product_slug ] ) ) {
				continue;
			}
			$plans[ $product_slug ][ $plan_slug ] = array(
				'name'           => isset( $row['name'] ) && '' !== trim( $row['name'] ) ? sanitize_text_field( $row['name'] ) : $plan_slug,
				'woo_product_id' => isset( $row['woo_product_id'] ) ? absint( $row['woo_product_id'] ) : 0,
				'price'          => $price( $row, isset( $old_plans[ $product_slug ][ $plan_slug ]['price'] ) ? $old_plans[ $product_slug ][ $plan_slug ]['price'] : '', $product_slug . ' / ' . $plan_slug ),
				'term'           => $rule( isset( $row['term'] ) ? $row['term'] : '' ),
				'max_domains'    => isset( $row['max_domains'] ) && '' !== $row['max_domains'] ? absint( $row['max_domains'] ) : 1,
				'includes'       => cls_clean_includes( isset( $row['includes'] ) ? ( is_array( $row['includes'] ) ? array_map( 'sanitize_text_field', $row['includes'] ) : sanitize_text_field( $row['includes'] ) ) : '' ),
			);
		}
		update_option( 'cls_plans', $plans );
		CLS_Prices::remember( CLS_Prices::sync() );
		if ( ! empty( $_POST['test_domains_reset'] ) ) {
			delete_option( 'cls_test_domains' );
		} elseif ( isset( $_POST['test_domains'] ) ) {
			update_option( 'cls_test_domains', cls_parse_test_domains( sanitize_textarea_field( wp_unslash( $_POST['test_domains'] ) ) ) );
		}
		update_option( 'cls_allow_list', cls_parse_allow_list( isset( $_POST['allow_list'] ) ? sanitize_textarea_field( wp_unslash( $_POST['allow_list'] ) ) : '' ) );
		update_option( 'cls_store_name', isset( $_POST['store_name'] ) ? sanitize_text_field( wp_unslash( $_POST['store_name'] ) ) : '' );
		update_option( 'cls_account_url', isset( $_POST['account_url'] ) ? esc_url_raw( wp_unslash( $_POST['account_url'] ) ) : '' );
		$signup_page = isset( $_POST['signup_page'] ) ? absint( $_POST['signup_page'] ) : 0;
		if ( $signup_page !== (int) get_option( 'cls_signup_page', 0 ) ) {
			update_option( 'cls_signup_page', 'page' === get_post_type( $signup_page ) ? $signup_page : 0 );
			CLS_Frontend::add_rewrite();
			flush_rewrite_rules( false );
		}
		update_option( 'cls_terms_text', isset( $_POST['terms_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['terms_text'] ) ) : '' );
		cls_terms_record(); // A changed text becomes a new version; licenses keep the version they accepted.
		update_option( 'cls_remove_data', ! empty( $_POST['remove_data'] ), false );
		update_option( 'cls_look', CLS_Theme::clean( isset( $_POST['look'] ) ? map_deep( wp_unslash( $_POST['look'] ), 'sanitize_text_field' ) : array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by map_deep and clean().
		CLS_Theme::forget();
		update_option( 'cls_news_text', isset( $_POST['news_text'] ) ? sanitize_text_field( wp_unslash( $_POST['news_text'] ) ) : '' );
		$api_url = isset( $_POST['api_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['api_url'] ) ) ), array( 'https', 'http' ) ) : '';
		update_option( 'cls_api_url', '' === $api_url ? '' : trailingslashit( $api_url ) );
		$legacy = isset( $_POST['legacy_product'] ) ? sanitize_key( wp_unslash( $_POST['legacy_product'] ) ) : '';
		update_option( 'cls_legacy_product', isset( $products[ $legacy ] ) ? $legacy : '' );
		$header = isset( $_POST['ip_header'] ) ? sanitize_text_field( wp_unslash( $_POST['ip_header'] ) ) : '';
		update_option( 'cls_ip_header', array_key_exists( $header, cls_ip_headers() ) ? $header : '' );
		$proxies = isset( $_POST['trusted_proxies'] ) ? preg_split( '/[\s,]+/', sanitize_textarea_field( wp_unslash( $_POST['trusted_proxies'] ) ) ) : array();
		update_option( 'cls_trusted_proxies', implode( "\n", array_filter( $proxies, function ( $range ) {
			return (bool) preg_match( '#^[0-9a-f:.]+(/\d{1,3})?$#i', $range );
		} ) ) );
		cls_schedule_cloudflare_refresh();
		if ( ! empty( $_POST['github_token_clear'] ) ) {
			delete_option( 'cls_github_token' );
		} elseif ( ! empty( $_POST['github_token'] ) ) {
			update_option( 'cls_github_token', preg_replace( '/[^A-Za-z0-9_]/', '', sanitize_text_field( wp_unslash( $_POST['github_token'] ) ) ), false );
		}
		foreach ( $notify as $slug ) {
			wp_schedule_single_event( time(), 'cls_send_end_notices', array( $slug ) );
		}
		$tab  = isset( $_POST['cls_tab'] ) ? sanitize_key( wp_unslash( $_POST['cls_tab'] ) ) : '';
		$args = array( 'saved' => 1 );
		// A new product, or one filled in from GitHub: offer its files next.
		$filled = isset( $_POST['cls_filled'] ) ? sanitize_key( wp_unslash( $_POST['cls_filled'] ) ) : '';
		$new    = array_keys( array_diff_key( $products, $old ) );
		if ( isset( $products[ $filled ] ) ) {
			$new[] = $filled;
		}
		if ( $new ) {
			$args['ready'] = rawurlencode( implode( ',', array_unique( $new ) ) );
		}
		if ( $too_soon ) {
			$args['too_soon'] = rawurlencode( implode( ', ', $too_soon ) );
		}
		if ( $bad_price ) {
			$args['bad_price'] = rawurlencode( implode( ', ', $bad_price ) );
		}
		wp_safe_redirect( add_query_arg( $args, CLS_Tabs::url( 'cls-settings', array_key_exists( $tab, CLS_Tabs::settings() ) ? $tab : '' ) ) );
		exit;
	}
}
