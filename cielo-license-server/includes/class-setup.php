<?php
/**
 * Licenses > Setup: the steps to go live, each with its status, the public key
 * to build into client plugins, and backups (the signing key, and every
 * license with this plugin's settings).
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Setup {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		add_action( 'admin_post_cls_backup_key', array( __CLASS__, 'backup_key' ) );
		add_action( 'admin_post_cls_backup_licenses', array( __CLASS__, 'backup_licenses' ) );
		add_action( 'admin_post_cls_check_address', array( __CLASS__, 'check_address' ) );
		add_action( 'admin_post_cls_test_email', array( __CLASS__, 'test_email' ) );
		add_action( 'admin_post_cls_drop_db_key', array( __CLASS__, 'drop_db_key' ) );
		add_action( 'admin_post_cls_key_prepare', array( __CLASS__, 'key_prepare' ) );
		add_action( 'admin_post_cls_key_switch', array( __CLASS__, 'key_switch' ) );
		add_action( 'admin_post_cls_key_back', array( __CLASS__, 'key_back' ) );
		add_action( 'admin_post_cls_key_discard', array( __CLASS__, 'key_discard' ) );
		add_action( 'admin_post_cls_backup_next_key', array( __CLASS__, 'backup_next_key' ) );
		// A key change made in wp-config.php is finished on the next admin page.
		add_action( 'admin_init', array( 'CLS_Signing', 'settle' ) );
		add_action( 'admin_notices', array( __CLASS__, 'key_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'swapped_notice' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health_tests' ) );
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Set up the license server', 'cielo-license-server' ), __( 'Setup', 'cielo-license-server' ), 'manage_options', 'cls-setup', array( __CLASS__, 'page' ), 0 );
	}

	/** The first published page whose content has a shortcode, or null. */
	private static function page_with( $shortcode ) {
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				's'              => '[' . $shortcode,
			)
		);
		foreach ( $pages as $page ) {
			if ( has_shortcode( $page->post_content, $shortcode ) ) {
				return $page;
			}
		}
		return null;
	}

	/** Each step: [ done (bool|null for "check yourself"), title, what to do (HTML allowed: a, code, strong) ]. */
	public static function steps() {
		$products  = cls_products();
		$settings  = function ( $tab, $label ) {
			return '<a href="' . esc_url( CLS_Tabs::url( 'cls-settings', $tab ) ) . '">' . esc_html( $label ) . '</a>';
		};
		$signup    = self::page_with( 'cielo_license_signup' );
		$account   = self::page_with( 'cielo_my_licenses' );
		$saved_url = (string) get_option( 'cls_account_url', '' );
		$api_url   = (string) get_option( 'cls_api_url', '' );
		$checked   = get_option( 'cls_address_check' );
		$header    = (string) get_option( 'cls_ip_header', '' );
		$key       = CLS_Signing::key_state();
		$plans_set = (array) get_option( 'cls_plans', array() );
		$steps     = array();

		$steps[] = array(
			(bool) $products,
			__( 'Add your plugins', 'cielo-license-server' ),
			sprintf(
				/* translators: 1: link to Settings > Products, 2: list of product ids */
				__( 'One card per plugin under %1$s: slug, name, GitHub repo, free sign-up dates, sites at a time. Products now: %2$s.', 'cielo-license-server' ),
				$settings( 'products', __( 'Settings > Products', 'cielo-license-server' ) ),
				$products ? esc_html( implode( ', ', array_keys( $products ) ) ) : esc_html__( 'none', 'cielo-license-server' )
			),
		);
		$steps[] = array(
			$products ? (bool) $plans_set : false,
			__( 'Set up plans (license types)', 'cielo-license-server' ),
			sprintf(
				/* translators: %s: link to Settings > Plans */
				__( 'Each plugin has a "free" plan (its free sign-up) and a "paid" plan (its WooCommerce product), with updates only. Add plans under %s for lifetime, yearly, template or add-on licenses. To give free licenses templates too, add a plan with plan slug <code>free</code>, term blank and includes <code>updates, templates</code>.', 'cielo-license-server' ),
				$settings( 'plans', __( 'Settings > Plans', 'cielo-license-server' ) )
			),
		);
		$steps[] = array(
			(bool) ( $signup && $account && $saved_url ),
			__( 'Make the sign-up and My licenses pages', 'cielo-license-server' ),
			sprintf(
				/* translators: 1: sign-up page state, 2: My licenses page state, 3: link to Settings > Store */
				__( 'A page with <code>[cielo_license_signup product="slug"]</code> (now: %1$s), and a page with <code>[cielo_my_licenses]</code> whose address is saved under %3$s (now: %2$s).', 'cielo-license-server' ),
				$signup ? '<a href="' . esc_url( get_permalink( $signup ) ) . '">' . esc_html( get_the_title( $signup ) ) . '</a>' : esc_html__( 'missing', 'cielo-license-server' ),
				$account && $saved_url ? '<a href="' . esc_url( $saved_url ) . '">' . esc_html( $saved_url ) . '</a>' : esc_html__( 'missing', 'cielo-license-server' ),
				$settings( 'store', __( 'Settings > Store', 'cielo-license-server' ) )
			),
		);
		$steps[] = array(
			(bool) get_option( 'cls_test_email_at' ) ? true : null,
			__( 'Make sure this site sends email', 'cielo-license-server' ),
			__( 'Keys and password links go by email. Use an SMTP plugin, then send yourself a test below and check it arrived (and not in spam).', 'cielo-license-server' ),
		);
		$steps[] = array(
			'' !== $api_url && is_array( $checked ) && ! empty( $checked['ok'] ) && $checked['url'] === cls_api_url(),
			__( 'Give the license API its own address', 'cielo-license-server' ),
			sprintf(
				/* translators: 1: current address, 2: link to Settings > Client plugins */
				__( 'Optional but recommended. Add a DNS CNAME record such as <code>licenses</code> pointing at the domain of this site (host name only, no path), add <code>licenses.example.com</code> to this site on your host (cPanel: Domains &gt; Create a New Domain with Share document root; otherwise a domain alias) so it does not answer 404, make sure it has HTTPS, then enter <code>https://licenses.example.com/wp-json/cielo-licenses/v1/</code> as License API address under %2$s, then press Check the address below. Now: <code>%1$s</code>.', 'cielo-license-server' ),
				esc_html( cls_api_url() ),
				$settings( 'plugins', __( 'Settings > Client plugins', 'cielo-license-server' ) )
			),
		);
		$steps[] = array(
			'' !== CLS_Signing::public_key() ? null : false,
			__( 'Build the public key into each client plugin', 'cielo-license-server' ),
			sprintf(
				/* translators: %s: address of the Signing key tab */
				__( 'Copy the public key on the <a href="%s">Signing key</a> tab into each plugin that uses this server, with the License API address. Plugins then refuse any answer or update that did not come from this server.', 'cielo-license-server' ),
				esc_url( CLS_Tabs::url( 'cls-setup', 'key' ) )
			),
		);
		$steps[] = array(
			'ok' === $key['constant'] && ! $key['db_copy'],
			__( 'Back up the signing key and keep it out of the database', 'cielo-license-server' ),
			self::key_step_text( $key ),
		);
		$steps[] = array(
			'' !== $header ? true : null,
			__( 'Behind Cloudflare? Set the visitor address and add a rate limiting rule', 'cielo-license-server' ),
			sprintf(
				/* translators: %s: link to Settings > Advanced */
				__( 'Choose CF-Connecting-IP under %s &gt; Visitor address from, then add the rule described there. Not behind a proxy? Nothing to do.', 'cielo-license-server' ),
				$settings( 'advanced', __( 'Settings > Advanced', 'cielo-license-server' ) )
			),
		);
		$steps[] = array(
			'' !== (string) get_option( 'cls_legacy_product', '' ) ? true : null,
			__( 'Older client plugins', 'cielo-license-server' ),
			sprintf(
				/* translators: %s: link to Settings > Client plugins */
				__( 'If plugins built for version 1.0 use this server, pick their product under %s &gt; Product for older clients, so other products\' keys are refused.', 'cielo-license-server' ),
				$settings( 'plugins', __( 'Settings > Client plugins', 'cielo-license-server' ) )
			),
		);
		$steps[] = array(
			null,
			__( 'Terms and privacy', 'cielo-license-server' ),
			sprintf(
				/* translators: 1: link to WordPress's Settings > Privacy, 2: link to Settings > Store */
				__( 'Have the License terms under %2$s checked before launch, and add the suggested text to your <a href="%1$s">privacy policy</a> (license emails, accounts for paid orders, domains, check-ins, news consent).', 'cielo-license-server' ),
				esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ),
				$settings( 'store', __( 'Settings > Store', 'cielo-license-server' ) )
			),
		);
		$steps[] = array(
			null,
			__( 'Test from a scratch site, then release the client plugins', 'cielo-license-server' ),
			__( 'Sign up, get the key, activate, free the site on My licenses, activate again, check for an update. Only then release client plugins with licensing: a plugin with license checks but no working server cannot update.', 'cielo-license-server' ),
		);
		$store   = CLS_Store::status_line();
		$steps[] = array(
			$store[0],
			__( 'License tables', 'cielo-license-server' ),
			esc_html( $store[1] ) . ' ' . esc_html__( 'Or run: wp cielo-license migrate', 'cielo-license-server' ),
		);
		return $steps;
	}

	/** What the signing key step says, for each state of CLS_Signing::key_state(). */
	private static function key_step_text( $key ) {
		$how = __( 'Anyone with the key can sign answers and point every client plugin at an update, and a database backup or leak would carry it. Download the key backup on the Signing key tab of Licenses > Setup, keep it in a password manager, and add its <code>define( \'CLS_SIGNING_SECRET\', … );</code> line to wp-config.php. Then press Remove the copy in the database there.', 'cielo-license-server' );
		if ( 'invalid' === $key['constant'] ) {
			return '<strong>' . __( 'CLS_SIGNING_SECRET in wp-config.php is not a valid key, so answers are not signed and client plugins refuse them. Paste the line from the key backup again.', 'cielo-license-server' ) . '</strong>';
		}
		if ( 'ok' === $key['constant'] && false === $key['same'] ) {
			/* translators: 1: key id of the constant, 2: key id of the database copy */
			return '<strong>' . sprintf( __( 'CLS_SIGNING_SECRET in wp-config.php (key id %1$s) is not the key this store used before (key id %2$s). Answers are signed with the new key, which client plugins built with the old one refuse. Put back the line from the key backup, unless every client plugin already carries the new key.', 'cielo-license-server' ), esc_html( CLS_Signing::key_id() ), esc_html( $key['db_id'] ) ) . '</strong>';
		}
		if ( 'ok' === $key['constant'] && $key['db_copy'] ) {
			return __( 'The key is in wp-config.php and is the same as the copy in the database. Press Remove the copy in the database on the Signing key tab of Licenses > Setup, so database backups no longer hold it.', 'cielo-license-server' );
		}
		if ( 'ok' === $key['constant'] ) {
			return __( 'The key is kept in wp-config.php (CLS_SIGNING_SECRET) and nowhere in the database. Keep the key backup in a password manager: if it is lost, every client plugin needs an update with a new public key.', 'cielo-license-server' );
		}
		return $how;
	}

	/** Shown on every admin screen while a release's zip differs from the one this server pinned. */
	public static function swapped_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$swapped = get_option( 'cls_swapped_releases', array() );
		if ( ! is_array( $swapped ) || ! $swapped ) {
			return;
		}
		foreach ( $swapped as $where => $info ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Cielo License Server:', 'cielo-license-server' ) . '</strong> ';
			/* translators: 1: version, 2: GitHub repo or latest.json address */
			echo esc_html( sprintf( __( 'The zip of release %1$s at %2$s is not the one this server saw first: its checksum changed. No site is told to download it. If you replaced the zip on purpose, publish it as a new version; otherwise check that account, since someone may have changed the release.', 'cielo-license-server' ), isset( $info['version'] ) ? $info['version'] : '?', $where ) );
			echo '</p></div>';
		}
	}

	/** Shown on every admin screen when the signing key setting would make client plugins refuse answers. */
	public static function key_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key = CLS_Signing::key_state();
		if ( 'invalid' !== $key['constant'] && false !== $key['same'] ) {
			return;
		}
		$setup = CLS_Tabs::url( 'cls-setup', 'key' );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Cielo License Server:', 'cielo-license-server' ) . '</strong> ';
		echo wp_kses( self::key_step_text( $key ), array( 'strong' => array(), 'code' => array() ) );
		echo ' <a href="' . esc_url( $setup ) . '">' . esc_html__( 'Open Setup', 'cielo-license-server' ) . '</a></p></div>';
	}

	/**
	 * Tools > Site Health: where the signing key is kept.
	 *
	 * @param array $tests Site Health tests.
	 */
	public static function site_health_tests( $tests ) {
		$tests['direct']['cls_signing_key'] = array(
			'label' => __( 'License server signing key', 'cielo-license-server' ),
			'test'  => array( __CLASS__, 'site_health_key' ),
		);
		return $tests;
	}

	/** The Site Health result for the signing key. */
	public static function site_health_key() {
		$key    = CLS_Signing::key_state();
		$status = 'recommended';
		$label  = __( 'The license server\'s signing key is kept in the database', 'cielo-license-server' );
		if ( 'invalid' === $key['constant'] || false === $key['same'] ) {
			$status = 'critical';
			$label  = __( 'The license server\'s signing key in wp-config.php needs attention', 'cielo-license-server' );
		} elseif ( 'ok' === $key['constant'] && ! $key['db_copy'] ) {
			$status = 'good';
			$label  = __( 'The license server\'s signing key is kept outside the database', 'cielo-license-server' );
		} elseif ( 'ok' === $key['constant'] ) {
			$label = __( 'The license server\'s signing key still has a copy in the database', 'cielo-license-server' );
		}
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'cielo-license-server' ),
				'color' => 'blue',
			),
			'description' => '<p>' . wp_kses( self::key_step_text( $key ), array( 'strong' => array(), 'code' => array() ) ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( CLS_Tabs::url( 'cls-setup', 'key' ) ) . '">' . esc_html__( 'Open Licenses > Setup', 'cielo-license-server' ) . '</a></p>',
			'test'        => 'cls_signing_key',
		);
	}

	/** Removes the database copy of the signing key (Setup button; needs the confirmation box). */
	public static function drop_db_key() {
		self::guard( 'cls_drop_db_key' );
		$confirmed = ! empty( $_POST['cls_confirm'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		self::back( $confirmed && CLS_Signing::drop_database_copy() ? 'key_dropped' : 'key_not_dropped' );
	}

	private static function button( $action, $label, $primary = false ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 8px 8px 0">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action, 'cls_nonce' ); ?>
			<button type="submit" class="button<?php echo $primary ? ' button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a notice after a redirect.
		$done   = isset( $_GET['cls_done'] ) ? sanitize_key( wp_unslash( $_GET['cls_done'] ) ) : '';
		$notes  = array(
			'address_ok'  => array( 'success', __( 'The License API address answers with this server\'s public key.', 'cielo-license-server' ) ),
			'address_bad' => array( 'error', __( 'The License API address did not answer with this server\'s public key. Check the DNS and the web server\'s site alias, and that the address ends in /wp-json/cielo-licenses/v1/.', 'cielo-license-server' ) ),
			'email'       => array( 'success', __( 'Test email sent to your address. Check that it arrived.', 'cielo-license-server' ) ),
			'key_prepared'  => array( 'success', __( 'The next signing key is ready. Download its backup, then release your client plugins with both public keys (Licenses > Integrate already adds both).', 'cielo-license-server' ) ),
			'key_switched'  => array( 'success', __( 'Answers are now signed with the new key. Client plugins that carry only the old key keep working on their last answer, then show a notice after 30 days.', 'cielo-license-server' ) ),
			'key_not_switched' => array( 'error', __( 'The key was not changed: tick the box first.', 'cielo-license-server' ) ),
			'key_back'      => array( 'success', __( 'Answers are signed with the previous key again. The newer key is kept as the next key.', 'cielo-license-server' ) ),
			'key_discarded' => array( 'success', __( 'The prepared next key is forgotten.', 'cielo-license-server' ) ),
			'key_dropped' => array( 'success', __( 'The copy of the signing key in the database is removed. The key now lives only in wp-config.php and your key backup.', 'cielo-license-server' ) ),
			'restore_no_file'   => array( 'error', __( 'No backup file arrived, or it was too large. Choose the JSON file from "Download a backup of all licenses".', 'cielo-license-server' ) ),
			'restore_checked'   => array( 'info', __( 'Backup checked. Nothing has changed yet: see below what a restore would do.', 'cielo-license-server' ) ),
			'restore_cancelled' => array( 'info', __( 'Restore cancelled. Nothing changed.', 'cielo-license-server' ) ),
			'key_not_dropped' => array( 'error', __( 'The database copy was kept: tick the box, and make sure CLS_SIGNING_SECRET in wp-config.php holds the same key.', 'cielo-license-server' ) ),
		);
		$public = CLS_Signing::public_key();
		$steps  = self::steps();
		$ready  = count( array_filter( $steps, function ( $s ) {
			return true === $s[0];
		} ) );
		$tabs   = CLS_Tabs::setup();
		$tab    = CLS_Tabs::current( $tabs );
		?>
		<div class="wrap cls-setup">
			<h1><?php esc_html_e( 'Set up the license server', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '3-set-up-your-store', __( 'Help guide', 'cielo-license-server' ) ); ?></h1>
			<?php if ( isset( $notes[ $done ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notes[ $done ][0] ); ?>"><p><?php echo esc_html( $notes[ $done ][1] ); ?></p></div>
			<?php endif; ?>
			<?php CLS_Tabs::nav( 'cls-setup', $tabs, $tab ); ?>
			<?php CLS_Tabs::open( 'checklist', $tab ); ?>
			<p>
			<?php
			/* translators: 1: steps done, 2: steps that can be checked */
			echo esc_html( sprintf( __( '%1$d of %2$d steps done. Steps marked "check" are for you to confirm.', 'cielo-license-server' ), $ready, count( $steps ) ) );
			?>
			</p>
			<ol class="cls-steps">
			<?php foreach ( $steps as $step ) : ?>
				<?php
				if ( true === $step[0] ) {
					$badge = '<span class="cls-badge cls-done" style="color:#166534">&#10003; ' . esc_html__( 'done', 'cielo-license-server' ) . '</span>';
				} elseif ( null === $step[0] ) {
					$badge = '<span class="cls-badge cls-check" style="color:#92400e">' . esc_html__( 'check', 'cielo-license-server' ) . '</span>';
				} else {
					$badge = '<span class="cls-badge cls-todo" style="color:#b91c1c">' . esc_html__( 'to do', 'cielo-license-server' ) . '</span>';
				}
				?>
				<li style="margin-bottom:12px"><strong><?php echo esc_html( $step[1] ); ?></strong> <?php echo wp_kses_post( $badge ); ?><br>
					<?php echo wp_kses( $step[2], array( 'a' => array( 'href' => array() ), 'code' => array(), 'strong' => array() ) ); ?></li>
			<?php endforeach; ?>
			</ol>
			<div class="cls-section">
			<h2 id="cls-checks"><?php esc_html_e( 'Checks', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '10-troubleshooting', __( 'Help: Troubleshooting', 'cielo-license-server' ) ); ?></h2>
			<p>
			<?php
			self::button( 'cls_check_address', __( 'Check the address', 'cielo-license-server' ) );
			self::button( 'cls_test_email', __( 'Send me a test email', 'cielo-license-server' ) );
			?>
			</p>
			</div>
			</div>
			<?php CLS_Tabs::open( 'key', $tab ); ?>
			<div class="cls-section">
			<h2><?php esc_html_e( 'Public key for client plugins', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '3-set-up-your-store' ); ?></h2>
			<?php if ( '' === $public ) : ?>
				<p><strong><?php esc_html_e( 'Answers cannot be signed: this server\'s PHP has no sodium extension.', 'cielo-license-server' ); ?></strong></p>
			<?php else : ?>
				<p><input type="text" readonly class="large-text code" id="cls-setup-key" value="<?php echo esc_attr( $public ); ?>">
				<button type="button" class="button" id="cls-copy-key"><?php esc_html_e( 'Copy', 'cielo-license-server' ); ?></button></p>
				<p class="description">
				<?php
				/* translators: 1: key id, 2: License API address */
				echo esc_html( sprintf( __( 'Key id %1$s. License API address: %2$s', 'cielo-license-server' ), CLS_Signing::key_id(), cls_api_url() ) );
				?>
				</p>
				<script>
				document.getElementById( 'cls-copy-key' ).addEventListener( 'click', function () {
					var field = document.getElementById( 'cls-setup-key' );
					field.select();
					if ( navigator.clipboard ) { navigator.clipboard.writeText( field.value ); } else { document.execCommand( 'copy' ); }
					this.textContent = <?php echo wp_json_encode( __( 'Copied', 'cielo-license-server' ) ); ?>;
				} );
				</script>
			<?php endif; ?>

			</div>
			<div class="cls-section">
			<h2 id="cls-key-backup"><?php esc_html_e( 'Back up the signing key', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '3-set-up-your-store' ); ?></h2>
			<p><?php self::button( 'cls_backup_key', __( 'Download the signing key backup', 'cielo-license-server' ), true ); ?></p>
			<?php $key = CLS_Signing::key_state(); ?>
			<?php if ( 'ok' === $key['constant'] && $key['db_copy'] && true === $key['same'] ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="cls_drop_db_key">
					<?php wp_nonce_field( 'cls_drop_db_key', 'cls_nonce' ); ?>
					<label><input type="checkbox" name="cls_confirm" value="1" required> <?php esc_html_e( 'I keep the key backup somewhere safe, outside this site.', 'cielo-license-server' ); ?></label>
					<button type="submit" class="button"><?php esc_html_e( 'Remove the copy in the database', 'cielo-license-server' ); ?></button>
				</form>
			<?php endif; ?>
			<p class="description">
			<?php
			$at = (int) get_option( 'cls_key_backup_at', 0 );
			if ( defined( 'CLS_SIGNING_SECRET' ) && CLS_SIGNING_SECRET ) {
				esc_html_e( 'The signing key is set in wp-config.php (CLS_SIGNING_SECRET).', 'cielo-license-server' );
			} elseif ( $at ) {
				/* translators: %s: date */
				echo esc_html( sprintf( __( 'Signing key last downloaded on %s.', 'cielo-license-server' ), wp_date( get_option( 'date_format' ), $at ) ) );
			} else {
				esc_html_e( 'The signing key has not been backed up yet.', 'cielo-license-server' );
			}
			echo ' ';
			esc_html_e( 'The key backup is a secret: anyone with it can sign answers as this server.', 'cielo-license-server' );
			?>
			</p>
			</div>
			<div class="cls-section">
			<?php self::rotation_section(); ?>
			</div>
			</div>
			<?php CLS_Tabs::open( 'backups', $tab ); ?>
			<div class="cls-section">
			<h2 id="cls-backup"><?php esc_html_e( 'Back up licenses', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'back-up-and-restore-licenses' ); ?></h2>
			<p>
			<?php
			self::button( 'cls_backup_licenses', __( 'Download a backup of all licenses', 'cielo-license-server' ) );
			self::button( 'cls_export_csv', __( 'Download licenses as CSV', 'cielo-license-server' ) );
			?>
			</p>
			<p class="description"><?php esc_html_e( 'The licenses backup (JSON) holds every license, its sites and history, and the store\'s settings, without the signing key; it is personal data, so store it safely. Full database backups are still needed (your host or a backup plugin).', 'cielo-license-server' ); ?></p>
			</div>
			<div class="cls-section">
			<?php CLS_Restore::section(); ?>
			</div>
			</div>
			<?php CLS_Tabs::open( 'closing', $tab ); ?>
			<div class="cls-section">
			<?php CLS_Closing::section(); ?>
			</div>
			</div>
		</div>
		<?php
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( $action, 'cls_nonce' );
	}

	private static function back( $done ) {
		wp_safe_redirect( add_query_arg( 'cls_done', $done, CLS_Tabs::url( 'cls-setup', 0 === strpos( $done, 'key_' ) ? 'key' : 'checklist' ) ) );
		exit;
	}

	public static function key_prepare() {
		self::guard( 'cls_key_prepare' );
		CLS_Signing::prepare_next();
		self::back( 'key_prepared' );
	}

	public static function key_switch() {
		self::guard( 'cls_key_switch' );
		$confirmed = ! empty( $_POST['cls_confirm'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		self::back( $confirmed && CLS_Signing::switch_to_next() ? 'key_switched' : 'key_not_switched' );
	}

	public static function key_back() {
		self::guard( 'cls_key_back' );
		self::back( CLS_Signing::switch_back() ? 'key_back' : 'key_not_switched' );
	}

	public static function key_discard() {
		self::guard( 'cls_key_discard' );
		CLS_Signing::discard_next();
		self::back( 'key_discarded' );
	}

	/** Downloads the next key's backup: the wp-config.php line that makes it the key. */
	public static function backup_next_key() {
		self::guard( 'cls_backup_next_key' );
		$next   = CLS_Signing::next_key();
		$secret = CLS_Signing::next_secret_b64();
		if ( ! $next || '' === $secret ) {
			wp_die( esc_html__( 'There is no next signing key to back up.', 'cielo-license-server' ) );
		}
		update_option( 'cls_next_key_backup_at', time(), false );
		$lines = array(
			'Cielo License Server NEXT signing key backup',
			'Site: ' . home_url( '/' ),
			'Made: ' . gmdate( 'Y-m-d H:i' ) . ' UTC',
			'Key id: ' . $next['kid'],
			'Public key: ' . $next['public_key'],
			'',
			'SECRET. Anyone with this file can sign answers as this server once it is the key. Keep it in a password manager.',
			'',
			'This key is not in use yet. To switch to it when the key is kept in wp-config.php, replace the',
			'CLS_SIGNING_SECRET line with this one; the next admin page finishes the change:',
			'',
			"define( 'CLS_SIGNING_SECRET', '" . $secret . "' );",
			'',
		);
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cielo-license-next-signing-key-' . gmdate( 'Y-m-d' ) . '.txt"' );
		echo implode( "\n", $lines ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A plain text download.
		exit;
	}

	/** Setup's "Change the signing key" section. */
	private static function rotation_section() {
		if ( '' === CLS_Signing::public_key() ) {
			return;
		}
		$next     = CLS_Signing::next_key();
		$previous = CLS_Signing::previous_id();
		$constant = defined( 'CLS_SIGNING_SECRET' ) && CLS_SIGNING_SECRET;
		?>
		<h2 id="cls-key-change"><?php esc_html_e( 'Change the signing key', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'change-the-signing-key' ); ?></h2>
		<?php if ( ! $next ) : ?>
			<p><?php esc_html_e( 'Change the key if it may have leaked, or on a schedule. It takes two steps so no plugin is cut off: first prepare the next key and release your plugins with both public keys; switch only once most sites run those releases.', 'cielo-license-server' ); ?></p>
			<p><?php self::button( 'cls_key_prepare', __( 'Prepare the next signing key', 'cielo-license-server' ) ); ?></p>
		<?php else : ?>
			<p>
			<?php
			/* translators: 1: next key id, 2: current key id */
			echo esc_html( sprintf( __( 'Next key prepared: key id %1$s (current: %2$s). Licenses > Integrate and the public-key address now give both public keys. Release your client plugins with both, then check Licenses > Installations for how many sites run those releases.', 'cielo-license-server' ), $next['kid'], CLS_Signing::key_id() ) );
			?>
			</p>
			<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( wp_json_encode( array( $next['kid'] => $next['public_key'] ) ) ); ?>"></p>
			<p>
			<?php
			self::button( 'cls_backup_next_key', __( 'Download the next key backup', 'cielo-license-server' ), true );
			self::button( 'cls_key_discard', __( 'Forget the next key', 'cielo-license-server' ) );
			?>
			</p>
			<?php if ( $constant ) : ?>
				<p><?php echo wp_kses( __( 'The key is kept in wp-config.php: to switch, replace the <code>CLS_SIGNING_SECRET</code> line with the one in the next key backup. The next admin page finishes the change.', 'cielo-license-server' ), array( 'code' => array() ) ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="cls_key_switch">
					<?php wp_nonce_field( 'cls_key_switch', 'cls_nonce' ); ?>
					<label><input type="checkbox" name="cls_confirm" value="1" required> <?php esc_html_e( 'Most sites run plugin releases that carry the next key, and I have its backup.', 'cielo-license-server' ); ?></label>
					<button type="submit" class="button"><?php esc_html_e( 'Switch to the next key', 'cielo-license-server' ); ?></button>
				</form>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( '' !== $previous && ! $constant ) : ?>
			<p>
			<?php
			/* translators: %s: key id */
			echo esc_html( sprintf( __( 'Previous key %s is kept, so the change can be undone.', 'cielo-license-server' ), $previous ) );
			echo ' ';
			self::button( 'cls_key_back', __( 'Switch back to the previous key', 'cielo-license-server' ) );
			?>
			</p>
		<?php endif; ?>
		<?php
	}

	/** Downloads the signing key as a text file, with how to restore it. */
	public static function backup_key() {
		self::guard( 'cls_backup_key' );
		$secret = (string) ( defined( 'CLS_SIGNING_SECRET' ) && CLS_SIGNING_SECRET ? CLS_SIGNING_SECRET : get_option( 'cls_signing_secret', '' ) );
		if ( '' === $secret || '' === CLS_Signing::public_key() ) {
			wp_die( esc_html__( 'There is no signing key to back up.', 'cielo-license-server' ) );
		}
		update_option( 'cls_key_backup_at', time(), false );
		$lines = array(
			'Cielo License Server signing key backup',
			'Site: ' . home_url( '/' ),
			'Made: ' . gmdate( 'Y-m-d H:i' ) . ' UTC',
			'Key id: ' . CLS_Signing::key_id(),
			'Public key: ' . CLS_Signing::public_key(),
			'',
			'SECRET. Anyone with this file can sign answers as this server. Keep it in a password manager.',
			'',
			'To restore, or to keep the key out of the database, add this line to wp-config.php',
			'(above "That\'s all, stop editing!"):',
			'',
			"define( 'CLS_SIGNING_SECRET', '" . $secret . "' );",
			'',
		);
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cielo-license-signing-key-' . gmdate( 'Y-m-d' ) . '.txt"' );
		echo implode( "\n", $lines ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A plain text download.
		exit;
	}

	/** Downloads every license (with meta) and this plugin's settings as JSON, without the signing key. */
	public static function backup_licenses() {
		self::guard( 'cls_backup_licenses' );
		$data = CLS_Restore::export();
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cielo-licenses-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON download.
		exit;
	}

	/** Asks the License API address for the public key and compares it with this server's. */
	public static function check_address() {
		self::guard( 'cls_check_address' );
		$url  = cls_api_url();
		$data = null;
		if ( wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) && untrailingslashit( $url ) === untrailingslashit( rest_url( 'cielo-licenses/v1' ) ) ) {
			// Same site: ask the API directly, because some hosts can't call themselves.
			$result = rest_do_request( new WP_REST_Request( 'GET', '/cielo-licenses/v1/public-key' ) );
			$data   = $result->is_error() ? null : $result->get_data();
		} else {
			$response = wp_remote_get( $url . 'public-key', array( 'timeout' => 10 ) );
			$data     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		}
		$ok       = is_array( $data ) && isset( $data['kid'] ) && CLS_Signing::key_id() === $data['kid'];
		update_option(
			'cls_address_check',
			array(
				'url' => $url,
				'ok'  => $ok,
				'at'  => time(),
			),
			false
		);
		self::back( $ok ? 'address_ok' : 'address_bad' );
	}

	public static function test_email() {
		self::guard( 'cls_test_email' );
		$user = wp_get_current_user();
		/* translators: %s: store name */
		CLS_Emails::send( 'test', $user->user_email, sprintf( __( 'Test email from %s', 'cielo-license-server' ), cls_store_name() ), __( 'This site can send email. License keys and password links will reach your customers the same way.', 'cielo-license-server' ) );
		update_option( 'cls_test_email_at', time(), false );
		self::back( 'email' );
	}
}
