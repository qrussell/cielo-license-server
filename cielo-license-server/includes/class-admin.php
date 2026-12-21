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
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_boxes' ) );
		add_action( 'save_post_cielo_license', array( __CLASS__, 'save' ), 10, 2 );
		add_filter( 'manage_cielo_license_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_cielo_license_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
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
				'capability_type' => 'post',
				'capabilities'    => array( 'create_posts' => CLS_Self_License::locked() ? 'do_not_allow' : 'manage_options' ),
				'map_meta_cap'    => true,
			)
		);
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
		<table class="form-table" role="presentation">
			<tr><th><label for="cielo_license_key"><?php esc_html_e( 'License key', 'cielo-license-server' ); ?></label></th>
				<td><input type="text" id="cielo_license_key" name="cielo_license_key" value="<?php echo esc_attr( $key ); ?>" class="regular-text code" readonly>
				<p class="description"><?php esc_html_e( 'Made automatically. It never changes, also when the license is renewed or upgraded.', 'cielo-license-server' ); ?></p></td></tr>
			<tr><th><label for="cielo_license_email"><?php esc_html_e( 'Owner email', 'cielo-license-server' ); ?></label></th>
				<td><input type="email" id="cielo_license_email" name="cielo_license_email" value="<?php echo esc_attr( $license['email'] ); ?>" class="regular-text">
				<p class="description"><?php esc_html_e( 'Sites activate with this email and the key. The account with this email sees the license under My licenses.', 'cielo-license-server' ); ?>
				<?php
				$owner = $license['owner'] ? get_userdata( $license['owner'] ) : null;
				if ( $owner ) {
					/* translators: %s: user name */
					echo ' ' . esc_html( sprintf( __( 'Account: %s.', 'cielo-license-server' ), $owner->user_login ) );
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
				<p class="description"><?php esc_html_e( 'Plans come from Licenses > Settings. Save after changing the plugin to see its plans.', 'cielo-license-server' ); ?></p></td></tr>
			<tr><th><label for="cielo_license_kind"><?php esc_html_e( 'Kind', 'cielo-license-server' ); ?></label></th>
				<td><select id="cielo_license_kind" name="cielo_license_kind">
				<?php foreach ( array( 'free' => __( 'Free', 'cielo-license-server' ), 'paid' => __( 'Paid', 'cielo-license-server' ), 'manual' => __( 'Given by hand', 'cielo-license-server' ) ) as $kind => $label ) : ?>
					<option value="<?php echo esc_attr( $kind ); ?>" <?php selected( $license['kind'], $kind ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
				</select></td></tr>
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
				<p class="description"><?php esc_html_e( '0 = no limit.', 'cielo-license-server' ); ?></p></td></tr>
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
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key = isset( $_POST['cielo_license_key'] ) ? preg_replace( '/[^A-Za-z0-9\-]/', '', sanitize_text_field( wp_unslash( $_POST['cielo_license_key'] ) ) ) : '';
		if ( '' === (string) get_post_meta( $post_id, '_license_key', true ) ) {
			// A new license: keep the shown key unless another license has it.
			$other = cls_find_license( $key );
			update_post_meta( $post_id, '_license_key', ( $key && ( ! $other || $other === $post_id ) ) ? $key : cls_new_key() );
			update_post_meta( $post_id, '_license_domains', array() );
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
		if ( ! empty( $_POST['cielo_license_send'] ) ) {
			cls_send_license_email( $post_id );
		}
	}

	/** After install: how to add a Cloudflare rate limiting rule in front of the API. */
	private static function cloudflare_help() {
		$path = wp_parse_url( rest_url( CLS_API::NS . '/' ), PHP_URL_PATH );
		?>
		<h2 id="cls-cloudflare"><?php esc_html_e( 'After install: a Cloudflare rate limiting rule (optional)', 'cielo-license-server' ); ?></h2>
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
			echo esc_html( $license['domains'] ? implode( ', ', $license['domains'] ) : '—' );
		}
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
			<h1><?php esc_html_e( 'Active installations', 'cielo-license-server' ); ?></h1>
			<p><?php esc_html_e( 'Sites that checked in recently, with or without a license: the plugin asks this server about twice a day either way (sites without a license send no key or email). Local and test sites are shown apart. Versions and server addresses cover the last 30 days.', 'cielo-license-server' ); ?></p>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %d: days */ __( 'Sites without a license are forgotten %d days after their last check. Anyone can send such a check, so treat that count as an estimate.', 'cielo-license-server' ), CLS_UNLICENSED_KEEP_DAYS ) ); ?></p>
			<?php if ( ! $stats ) : ?>
				<p><em><?php esc_html_e( 'No site has checked in during the last 30 days.', 'cielo-license-server' ); ?></em></p>
			<?php endif; ?>
			<?php foreach ( $stats as $slug => $row ) : ?>
				<h2><?php echo esc_html( isset( $products[ $slug ] ) ? $products[ $slug ]['name'] : $slug ); ?></h2>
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
			<?php endforeach; ?>
			<?php self::reports_section(); ?>
		</div>
		<?php
	}

	/**
	 * Licenses > Installations, Sites: each site's last system report, newest
	 * first, so a problem can be reproduced on the same WordPress, PHP, theme and
	 * plugins. Sites that chose "Send only the minimum" show versions only.
	 */
	private static function reports_section() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A filter on a read-only report.
		$find    = isset( $_GET['site'] ) ? cls_normalize_domain( sanitize_text_field( wp_unslash( $_GET['site'] ) ) ) : '';
		$reports = cls_reports( 200, $find );
		$names   = cls_products();
		?>
		<h2 id="cls-sites"><?php esc_html_e( 'Sites', 'cielo-license-server' ); ?></h2>
		<p><?php echo esc_html( sprintf( /* translators: %d: days */ __( 'The last system report from each site (plugins with the SDK 1.1.2 or later send one with their update check). Sites that chose "Send only the minimum" send only the WordPress and PHP versions and their plugins\' state. Reports are deleted %d days after a site\'s last check.', 'cielo-license-server' ), CLS_UNLICENSED_KEEP_DAYS ) ); ?></p>
		<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
			<input type="hidden" name="post_type" value="cielo_license"><input type="hidden" name="page" value="cls-installs">
			<label><?php esc_html_e( 'Site', 'cielo-license-server' ); ?> <input type="search" name="site" value="<?php echo esc_attr( $find ); ?>" placeholder="shop.example.com"></label>
			<button class="button"><?php esc_html_e( 'Find', 'cielo-license-server' ); ?></button>
		</form>
		<?php if ( ! $reports ) : ?>
			<p><em><?php esc_html_e( 'No system report yet.', 'cielo-license-server' ); ?></em></p>
			<?php return; ?>
		<?php endif; ?>
		<table class="widefat striped cls-reports">
			<thead><tr>
				<th><?php esc_html_e( 'Site', 'cielo-license-server' ); ?></th>
				<th><?php esc_html_e( 'Last report', 'cielo-license-server' ); ?></th>
				<th><?php esc_html_e( 'WordPress', 'cielo-license-server' ); ?></th>
				<th><?php esc_html_e( 'PHP', 'cielo-license-server' ); ?></th>
				<th><?php esc_html_e( 'Products', 'cielo-license-server' ); ?></th>
				<th><?php esc_html_e( 'Details', 'cielo-license-server' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $reports as $r ) : ?>
				<tr>
					<td><?php echo esc_html( $r['domain'] ); ?><?php echo cls_is_dev_domain( $r['domain'] ) ? ' <span class="description">' . esc_html__( '(local or test)', 'cielo-license-server' ) . '</span>' : ''; ?></td>
					<td><?php echo esc_html( sprintf( /* translators: %s: time */ __( '%s ago', 'cielo-license-server' ), human_time_diff( $r['seen'] ) ) ); ?></td>
					<td><?php echo esc_html( $r['wp'] ); ?></td>
					<td><?php echo esc_html( $r['php'] ); ?></td>
					<td>
					<?php foreach ( $r['products'] as $slug => $p ) : ?>
						<div><?php echo esc_html( ( isset( $names[ $slug ] ) ? $names[ $slug ]['name'] : $slug ) . ' ' . ( isset( $p['version'] ) ? $p['version'] : '' ) . ( empty( $p['licensed'] ) ? '' : ' · ' . __( 'licensed', 'cielo-license-server' ) ) . ( isset( $p['active'] ) && ! $p['active'] ? ' · ' . __( 'inactive', 'cielo-license-server' ) : '' ) ); ?></div>
					<?php endforeach; ?>
					</td>
					<td>
					<?php if ( 'minimum' === $r['level'] || ! $r['env'] ) : ?>
						<span class="description"><?php esc_html_e( 'Minimum only (the site opted out)', 'cielo-license-server' ); ?></span>
					<?php else : ?>
						<?php $e = $r['env']; ?>
						<details><summary><?php esc_html_e( 'System report', 'cielo-license-server' ); ?></summary>
							<div><?php echo esc_html( __( 'Web server:', 'cielo-license-server' ) . ' ' . $e['server'] ); ?></div>
							<div><?php echo esc_html( __( 'Database:', 'cielo-license-server' ) . ' ' . $e['db'] ); ?></div>
							<div><?php echo esc_html( __( 'Memory (PHP / WordPress):', 'cielo-license-server' ) . ' ' . $e['php_memory'] . ' / ' . $e['wp_memory'] ); ?></div>
							<div><?php echo esc_html( __( 'Language:', 'cielo-license-server' ) . ' ' . $e['locale'] . ( $e['multisite'] ? ' · ' . __( 'multisite', 'cielo-license-server' ) : '' ) ); ?></div>
							<div><?php echo esc_html( __( 'Theme:', 'cielo-license-server' ) . ' ' . trim( $e['theme']['name'] . ' ' . $e['theme']['version'] ) . ( '' !== $e['parent_theme']['name'] ? ' (' . sprintf( /* translators: %s: theme */ __( 'child of %s', 'cielo-license-server' ), trim( $e['parent_theme']['name'] . ' ' . $e['parent_theme']['version'] ) ) . ')' : '' ) ); ?></div>
							<div><?php echo esc_html( sprintf( /* translators: %d: count */ __( 'Active plugins (%d):', 'cielo-license-server' ), count( $e['plugins'] ) ) ); ?></div>
							<ul style="margin:0 0 0 1.5em;list-style:disc">
							<?php foreach ( $e['plugins'] as $file => $v ) : ?>
								<li><code><?php echo esc_html( $file ); ?></code> <?php echo esc_html( $v ); ?></li>
							<?php endforeach; ?>
							</ul>
						</details>
					<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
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
		$products[] = array(); // An empty row to add a product.
		$fields     = array(
			'slug'           => __( 'Slug', 'cielo-license-server' ),
			'name'           => __( 'Name', 'cielo-license-server' ),
			'repo'           => __( 'GitHub repo', 'cielo-license-server' ),
			'woo_product_id' => __( 'WooCommerce product id', 'cielo-license-server' ),
			'free_from'      => __( 'Free from', 'cielo-license-server' ),
			'free_until'     => __( 'Free until', 'cielo-license-server' ),
			'free_expires'   => __( 'Free updates end', 'cielo-license-server' ),
			'paid_expires'   => __( 'Paid updates end', 'cielo-license-server' ),
			'max_domains'    => __( 'Sites', 'cielo-license-server' ),
			'updates_end'    => __( 'Support ends', 'cielo-license-server' ),
			'buy_url'        => __( 'Buy page', 'cielo-license-server' ),
			'updates_from'   => __( 'Updates from', 'cielo-license-server' ),
			'updates_url'    => __( 'latest.json address', 'cielo-license-server' ),
			'unlicensed'     => __( 'Sites without a license', 'cielo-license-server' ),
			'betas'          => __( 'Betas', 'cielo-license-server' ),
			'features'       => __( 'Features without a license', 'cielo-license-server' ),
		);
		$choices = array(
			'updates_from' => cls_updates_from_choices(),
			'unlicensed'   => cls_unlicensed_choices(),
			'betas'        => cls_betas_choices(),
			'features'     => cls_features_choices(),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a notice after a redirect.
		$saved = ! empty( $_GET['saved'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a notice after a redirect.
		$too_soon = isset( $_GET['too_soon'] ) ? sanitize_text_field( wp_unslash( $_GET['too_soon'] ) ) : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'License settings', 'cielo-license-server' ); ?></h1>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Settings saved.', 'cielo-license-server' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $too_soon ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: 1: product slugs, 2: days */ __( 'Not saved for %1$s: support can end no sooner than %2$d days from today. The earlier date was kept.', 'cielo-license-server' ), $too_soon, CLS_END_NOTICE_DAYS ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( $import && ! empty( $import['error'] ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $import['error'] ); ?></p></div>
			<?php elseif ( '' !== $filled ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html( sprintf( /* translators: 1: product slug, 2: file name, 3: owner/name */ __( 'Filled in "%1$s" and its plans from %2$s in github.com/%3$s (highlighted). Nothing is saved yet: check the rows, then click Save Changes.', 'cielo-license-server' ), $filled, CLS_Import::FILE, $import['repo'] ) ); ?></p></div>
			<?php endif; ?>
			<h2><?php esc_html_e( 'Set up a product from GitHub', 'cielo-license-server' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cls_import_product">
				<?php wp_nonce_field( 'cls_import_product', 'cls_import_nonce' ); ?>
				<p>
					<input type="text" name="github_link" class="regular-text" placeholder="https://github.com/owner/plugin" aria-label="<?php esc_attr_e( 'GitHub repo link', 'cielo-license-server' ); ?>">
					<?php submit_button( __( 'Fill in from GitHub', 'cielo-license-server' ), 'secondary', 'cls_import', false ); ?>
				</p>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: file name */ __( 'Reads %s from the root of the repo (a /tree/<branch> link reads that branch) and fills in the product row and its plans below for you to check and save. Private repos need the GitHub token under Client plugins, with read access to the repo\'s contents. "Support ends" is never read from the file.', 'cielo-license-server' ), CLS_Import::FILE ) ); ?></p>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cls_settings">
				<?php wp_nonce_field( 'cls_settings', 'cls_nonce' ); ?>
				<h2 id="cls-products"><?php esc_html_e( 'Products', 'cielo-license-server' ); ?></h2>
				<p><?php esc_html_e( 'One row per plugin. The slug is what the plugin sends as "plugin". Dates are YYYY-MM-DD (UTC). "Updates end" takes a date, a time such as +1 year, or blank for lifetime. Clear the slug to remove a row.', 'cielo-license-server' ); ?></p>
				<p><?php esc_html_e( 'Updates are decided here, never by the plugin: the plugin asks this server and follows its signed answer. "Updates from": GitHub releases (the default; the plugin finds the newest release of the GitHub repo itself and downloads its zip from GitHub, so the release assets must be public), Another host (the same from the latest.json address: {"version", "package", "sha256", "beta": {…}}), or This server (a one-hour link on this server that works only for that site; it redirects to the GitHub zip, or serves a private zip through the cls_download_url filter). Only sites whose license includes updates are told where to download, unless "Sites without a license" is Can update. "See new versions" shows them the new version without a download. "Betas": who is also offered GitHub pre-releases (betas, release candidates) or the latest.json beta.', 'cielo-license-server' ); ?></p>
				<p><?php echo esc_html( sprintf( /* translators: %d: days */ __( '"Support ends" announces the last day of support and updates. It must be at least %d days away. Saving a new date emails every holder of a license for that plugin and shows the notice on My licenses and in the plugin. Leave empty while support continues.', 'cielo-license-server' ), CLS_END_NOTICE_DAYS ) ); ?></p>
				<table class="widefat striped">
					<thead><tr><?php foreach ( $fields as $label ) : ?><th><?php echo esc_html( $label ); ?></th><?php endforeach; ?></tr></thead>
					<tbody>
					<?php $i = 0; foreach ( $products as $slug => $product ) : ?>
						<tr<?php echo ( '' !== $filled && $slug === $filled ) ? ' class="cls-imported" style="outline:2px solid #dba617"' : ''; ?>>
						<?php foreach ( $fields as $field => $label ) : ?>
							<?php $value = 'slug' === $field ? ( is_string( $slug ) ? $slug : '' ) : ( isset( $product[ $field ] ) ? $product[ $field ] : '' ); ?>
							<?php if ( isset( $choices[ $field ] ) ) : ?>
							<td><select name="products[<?php echo esc_attr( $i ); ?>][<?php echo esc_attr( $field ); ?>]" aria-label="<?php echo esc_attr( $label ); ?>">
								<?php foreach ( $choices[ $field ] as $choice => $choice_label ) : ?>
									<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( '' === $value ? ( 'betas' === $field ? 'beta_sites' : key( $choices[ $field ] ) ) : $value, $choice ); ?>><?php echo esc_html( $choice_label ); ?></option>
								<?php endforeach; ?>
							</select></td>
							<?php else : ?>
							<td><input type="text" name="products[<?php echo esc_attr( $i ); ?>][<?php echo esc_attr( $field ); ?>]" value="<?php echo esc_attr( $value ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" style="width:100%"></td>
							<?php endif; ?>
						<?php endforeach; ?>
						</tr>
					<?php $i++; endforeach; ?>
					</tbody>
				</table>
				<h2><?php esc_html_e( 'Plans', 'cielo-license-server' ); ?></h2>
				<p><?php esc_html_e( 'License types per plugin, such as lifetime, yearly, or templates and add-ons. Every plugin already has a "free" plan (its free sign-up) and a "paid" plan (its WooCommerce product id and Paid updates end), both with updates only; add a row with that slug to change one. Term: blank for lifetime, a time such as +1 year, or a date. Includes: updates, templates, addons, separated by commas. Buying a dated plan again within 30 days of its end, or after it has ended, renews the same key from its end date. Clear the plan slug to remove a row.', 'cielo-license-server' ); ?></p>
				<?php
				$plan_fields = array(
					'product'        => __( 'Plugin slug', 'cielo-license-server' ),
					'plan'           => __( 'Plan slug', 'cielo-license-server' ),
					'name'           => __( 'Name', 'cielo-license-server' ),
					'woo_product_id' => __( 'WooCommerce product id', 'cielo-license-server' ),
					'term'           => __( 'Term', 'cielo-license-server' ),
					'max_domains'    => __( 'Sites', 'cielo-license-server' ),
					'includes'       => __( 'Includes', 'cielo-license-server' ),
				);
				$plan_rows   = array();
				foreach ( (array) get_option( 'cls_plans', array() ) as $product_slug => $plans ) {
					foreach ( (array) $plans as $plan_slug => $plan ) {
						$plan_rows[] = array_merge( (array) $plan, array( 'product' => $product_slug, 'plan' => $plan_slug, 'includes' => implode( ', ', (array) ( isset( $plan['includes'] ) ? $plan['includes'] : array() ) ) ) );
					}
				}
				if ( '' !== $filled && $import['plans'] ) {
					// The file's plans replace this product's plan rows on the form.
					$plan_rows = array_values( array_filter( $plan_rows, function ( $row ) use ( $filled ) {
						return $row['product'] !== $filled;
					} ) );
					foreach ( $import['plans'] as $row ) {
						$plan_rows[] = $row + array( 'imported' => true );
					}
				}
				$plan_rows[] = array();
				?>
				<table class="widefat striped">
					<thead><tr><?php foreach ( $plan_fields as $label ) : ?><th><?php echo esc_html( $label ); ?></th><?php endforeach; ?></tr></thead>
					<tbody>
					<?php foreach ( $plan_rows as $i => $row ) : ?>
						<tr<?php echo ! empty( $row['imported'] ) ? ' class="cls-imported" style="outline:2px solid #dba617"' : ''; ?>>
						<?php foreach ( $plan_fields as $field => $label ) : ?>
							<td><input type="text" name="plans[<?php echo esc_attr( $i ); ?>][<?php echo esc_attr( $field ); ?>]" value="<?php echo esc_attr( isset( $row[ $field ] ) ? $row[ $field ] : '' ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" style="width:100%"></td>
						<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<h2 id="cls-allow"><?php esc_html_e( 'Full access (allow list)', 'cielo-license-server' ); ?></h2>
				<p><?php esc_html_e( 'Sites listed here get a product in full without any license: it works fully and can update, whatever the product\'s settings say. One per line: a domain for every product, or a domain and a product slug. *.example.com covers example.com and every name under it.', 'cielo-license-server' ); ?></p>
				<textarea id="cls-allow-list" name="allow_list" rows="5" class="large-text code" placeholder="<?php echo esc_attr( "partner.example.com\nstaging.example.com acme-widgets\n*.agency.example" ); ?>"><?php echo esc_textarea( cls_allow_list_text() ); ?></textarea>
				<h2><?php esc_html_e( 'Store', 'cielo-license-server' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="cls-store"><?php esc_html_e( 'Store name in emails', 'cielo-license-server' ); ?></label></th>
						<td><input type="text" id="cls-store" name="store_name" class="regular-text" value="<?php echo esc_attr( get_option( 'cls_store_name', '' ) ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></td></tr>
					<tr><th><label for="cls-account"><?php esc_html_e( 'My licenses page', 'cielo-license-server' ); ?></label></th>
						<td><input type="url" id="cls-account" name="account_url" class="regular-text" value="<?php echo esc_attr( get_option( 'cls_account_url', '' ) ); ?>">
						<p class="description"><?php esc_html_e( 'The page with [cielo_my_licenses]. Emails link to it. Put [cielo_license_signup product="slug"] on a page to offer free licenses.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><label for="cls-news"><?php esc_html_e( 'News box text', 'cielo-license-server' ); ?></label></th>
						<td><input type="text" id="cls-news" name="news_text" class="large-text" value="<?php echo esc_attr( get_option( 'cls_news_text', '' ) ); ?>">
						<p class="description"><?php esc_html_e( 'The unticked box on the sign-up form. The text someone agreed to is saved with their consent.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><label for="cls-terms"><?php esc_html_e( 'License terms', 'cielo-license-server' ); ?></label></th>
						<td><textarea id="cls-terms" name="terms_text" class="large-text" rows="3" placeholder="<?php echo esc_attr( cls_terms_text() ); ?>"><?php echo esc_textarea( get_option( 'cls_terms_text', '' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Shown on the sign-up form, product pages, receipts, license emails and My licenses. Leave empty for the text shown.', 'cielo-license-server' ); ?></p></td></tr>
					<tr><th><label for="cls-reminders"><?php esc_html_e( 'Renewal reminders', 'cielo-license-server' ); ?></label></th>
						<td><select id="cls-reminders" name="reminders">
							<?php foreach ( CLS_Reminders::choices() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( CLS_Reminders::setting(), $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Emails the owner 30 days and 7 days before a license\'s updates end, with a link to the product\'s Buy page (else My licenses). Lifetime licenses never get one.', 'cielo-license-server' ); ?></p></td></tr>
				</table>
				<?php self::look_section(); ?>
				<h2><?php esc_html_e( 'Client plugins', 'cielo-license-server' ); ?></h2>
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
					<tr><th><label for="cls-legacy"><?php esc_html_e( 'Product for older clients', 'cielo-license-server' ); ?></label></th>
						<td><select id="cls-legacy" name="legacy_product">
							<option value=""><?php esc_html_e( 'Any product (not recommended)', 'cielo-license-server' ); ?></option>
							<?php foreach ( cls_products() as $slug => $product ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( get_option( 'cls_legacy_product', '' ), $slug ); ?>><?php echo esc_html( $product['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Plugins built for version 1.0 send no product. Their calls count as this product, so keys for other products are refused.', 'cielo-license-server' ); ?></p></td></tr>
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
					<tr><th><label for="cls-token"><?php esc_html_e( 'GitHub token', 'cielo-license-server' ); ?></label></th>
						<td><input type="password" id="cls-token" name="github_token" class="regular-text" autocomplete="off" value="" placeholder="<?php echo esc_attr( get_option( 'cls_github_token', '' ) ? __( 'Saved (leave empty to keep)', 'cielo-license-server' ) : '' ); ?>">
						<label><input type="checkbox" name="github_token_clear" value="1"> <?php esc_html_e( 'Remove', 'cielo-license-server' ); ?></label>
						<p class="description"><?php esc_html_e( 'Optional. A read-only token raises GitHub\'s limit from 60 to 5,000 release checks an hour (without it the last release seen is used whenever GitHub refuses), and lets "Fill in from GitHub" read cielo-license.json from private repos (fine-grained token: Contents read-only on those repos).', 'cielo-license-server' ); ?></p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<?php self::cloudflare_help(); ?>
		</div>
		<?php
	}

	/** Settings > Customer pages: where the sign-up and My licenses pages take their colors. */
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
		<h2 id="cls-look"><?php esc_html_e( 'Customer pages', 'cielo-license-server' ); ?></h2>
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

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_settings', 'cls_nonce' );
		$products = array();
		$old      = cls_products();
		$too_soon = array();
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
				'features'       => cls_clean_features( isset( $row['features'] ) ? sanitize_key( $row['features'] ) : '' ),
			);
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
				'term'           => $rule( isset( $row['term'] ) ? $row['term'] : '' ),
				'max_domains'    => isset( $row['max_domains'] ) && '' !== $row['max_domains'] ? absint( $row['max_domains'] ) : 1,
				'includes'       => cls_clean_includes( isset( $row['includes'] ) ? sanitize_text_field( $row['includes'] ) : '' ),
			);
		}
		update_option( 'cls_plans', $plans );
		update_option( 'cls_allow_list', cls_parse_allow_list( isset( $_POST['allow_list'] ) ? sanitize_textarea_field( wp_unslash( $_POST['allow_list'] ) ) : '' ) );
		update_option( 'cls_store_name', isset( $_POST['store_name'] ) ? sanitize_text_field( wp_unslash( $_POST['store_name'] ) ) : '' );
		update_option( 'cls_account_url', isset( $_POST['account_url'] ) ? esc_url_raw( wp_unslash( $_POST['account_url'] ) ) : '' );
		update_option( 'cls_terms_text', isset( $_POST['terms_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['terms_text'] ) ) : '' );
		$reminders = isset( $_POST['reminders'] ) ? sanitize_key( wp_unslash( $_POST['reminders'] ) ) : 'paid';
		update_option( 'cls_reminders', array_key_exists( $reminders, CLS_Reminders::choices() ) ? $reminders : 'paid' );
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
		$args = array( 'saved' => 1 );
		if ( $too_soon ) {
			$args['too_soon'] = rawurlencode( implode( ', ', $too_soon ) );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php?post_type=cielo_license&page=cls-settings' ) ) );
		exit;
	}
}
