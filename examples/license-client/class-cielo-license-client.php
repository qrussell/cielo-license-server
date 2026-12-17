<?php
/**
 * Cielo License Client: a drop-in license box and update checker for a plugin
 * whose licenses come from a Cielo License Server.
 *
 * Copy this file into your plugin and RENAME THE CLASS with your own prefix
 * (for example Acme_License_Client), so two plugins that both ship it never
 * clash. Then, in your main plugin file:
 *
 *     require_once __DIR__ . '/includes/class-acme-license-client.php';
 *     $acme_license = new Acme_License_Client(
 *         array(
 *             'server'  => 'https://store.example.com/wp-json/cielo-licenses/v1/',
 *             'product' => 'acme-widgets',          // The slug in Licenses > Settings.
 *             'file'    => __FILE__,                // Your main plugin file.
 *             'name'    => 'Acme Widgets',
 *             'get_url' => 'https://store.example.com/acme-widgets/license/',
 *         )
 *     );
 *
 * and show the box on your settings page with $acme_license->render_box().
 *
 * What it does, following the server's client rules (docs/GUIDE.md):
 * - Sends nothing until the site owner saves a license.
 * - Sends only the key, the license email, this site's domain, the product
 *   slug and the installed version.
 * - Asks the server at most every 12 hours, when WordPress checks for updates.
 * - Keeps the last answer when the server can't be reached; the plugin never
 *   switches anything off. Only the update download needs a valid license.
 * - Treats a copy of the site on another domain as unlicensed until it is
 *   activated there.
 *
 * Needs WordPress 5.8+ and PHP 7.4+. License: GPLv2 or later.
 *
 * @package Cielo_License_Client
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cielo_License_Client {

	/** How long an answer is trusted before the server is asked again. */
	const TTL = 12 * HOUR_IN_SECONDS;

	/** @var array Settings: server, product, file, name, get_url, option, text_domain. */
	protected $args;

	/** @var string plugin-folder/plugin-file.php */
	protected $basename;

	/**
	 * @param array $args {
	 *     @type string $server  The server's API base, ending in /wp-json/cielo-licenses/v1/.
	 *     @type string $product The product slug, as in the server's Licenses > Settings.
	 *     @type string $file    The plugin's main file (__FILE__ there).
	 *     @type string $name    The plugin's name, for messages.
	 *     @type string $get_url Where people get a key (your sign-up or shop page). Optional.
	 *     @type string $option  Option name for the saved license. Default "<product>_license".
	 * }
	 */
	public function __construct( array $args ) {
		$this->args     = wp_parse_args(
			$args,
			array(
				'server'  => '',
				'product' => '',
				'file'    => '',
				'name'    => '',
				'get_url' => '',
				'option'  => '',
			)
		);
		$this->args['product'] = sanitize_key( $this->args['product'] );
		if ( '' === $this->args['option'] ) {
			$this->args['option'] = str_replace( '-', '_', $this->args['product'] ) . '_license';
		}
		if ( '' === $this->args['name'] ) {
			$this->args['name'] = $this->args['product'];
		}
		$this->basename = plugin_basename( $this->args['file'] );

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'add_update' ) );
		add_action( 'in_plugin_update_message-' . $this->basename, array( $this, 'update_message' ), 10, 2 );
		add_action( 'admin_post_' . $this->args['option'], array( $this, 'handle_form' ) );
	}

	/* ---------- The saved license ---------- */

	/**
	 * The saved license: email, key, status (the server's last answer), expires
	 * ("lifetime" or Y-m-d), site (the domain it was activated for), checked
	 * (time of the last answer), notice (an announced end of support), new_version.
	 */
	public function get() {
		$saved = get_option( $this->args['option'], array() );
		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'email'       => '',
				'key'         => '',
				'status'      => '',
				'expires'     => '',
				'site'        => '',
				'checked'     => 0,
				'notice'      => '',
				'new_version' => '',
			)
		);
	}

	protected function save( array $license ) {
		update_option( $this->args['option'], $license, false );
	}

	/** This site's domain as the server stores it: host, lower case, no "www.", port kept. */
	public function site() {
		$home = wp_parse_url( home_url() );
		$host = strtolower( isset( $home['host'] ) ? $home['host'] : '' );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host . ( ! empty( $home['port'] ) ? ':' . (int) $home['port'] : '' );
	}

	/** Whether this site holds a valid license, from the saved answer (no request). */
	public function is_active() {
		$license = $this->get();
		if ( '' === $license['key'] || 'valid' !== $license['status'] || $this->site() !== $license['site'] ) {
			return false;
		}
		$expires = $license['expires'];
		return '' === $expires || 'lifetime' === $expires || strtotime( $expires . ' 23:59:59 UTC' ) >= time();
	}

	/* ---------- Talking to the server ---------- */

	/**
	 * Calls the server: activate, deactivate, verify or update.
	 *
	 * @return array|WP_Error The answer (always has "status"), or WP_Error when unreachable.
	 */
	public function request( $action, array $license ) {
		$response = wp_remote_post(
			trailingslashit( $this->args['server'] ) . $action,
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'license_key' => $license['key'],
						'email'       => $license['email'],
						'domain'      => $this->site(),
						'plugin'      => $this->args['product'],
						'version'     => $this->version(),
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['status'] ) || ( 200 !== $code && 'rate_limited' !== $data['status'] ) ) {
			return new WP_Error( 'license_server', __( 'The license server did not answer. Please try again later.', 'cielo-license-client' ) );
		}
		if ( 'rate_limited' === $data['status'] ) {
			return new WP_Error( 'license_rate_limited', __( 'The license server is busy. Please try again in a few minutes.', 'cielo-license-client' ) );
		}
		return $data;
	}

	/** The installed version, from the plugin header. */
	protected function version() {
		$header = get_file_data( $this->args['file'], array( 'Version' => 'Version' ) );
		return (string) $header['Version'];
	}

	/** Copies the fields every answer may carry into the saved license. */
	protected function remember( array $license, array $data ) {
		$license['status']  = sanitize_key( (string) $data['status'] );
		$license['expires'] = isset( $data['expires'] ) ? sanitize_text_field( (string) $data['expires'] ) : $license['expires'];
		$license['notice']  = isset( $data['notice'] ) ? sanitize_text_field( (string) $data['notice'] ) : '';
		$license['checked'] = time();
		if ( isset( $data['new_version'] ) ) {
			$license['new_version'] = sanitize_text_field( (string) $data['new_version'] );
		}
		return $license;
	}

	/**
	 * Activates a license on this site.
	 *
	 * @return true|WP_Error
	 */
	public function activate( $email, $key ) {
		$email = strtolower( sanitize_email( (string) $email ) );
		$key   = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $key );
		if ( ! is_email( $email ) || '' === $key || strlen( $key ) > 64 ) {
			return new WP_Error( 'license_input', __( 'Enter the email address and the key from your license email.', 'cielo-license-client' ) );
		}
		$old = $this->get();
		if ( '' !== $old['key'] && $old['key'] !== $key && 'valid' === $old['status'] && $this->site() === $old['site'] ) {
			$this->request( 'deactivate', $old ); // Switching licenses: free the old one.
		}
		$license = array_merge(
			$this->get(),
			array(
				'email' => $email,
				'key'   => $key,
				'site'  => $this->site(),
			)
		);
		$data = $this->request( 'activate', $license );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$this->save( $this->remember( $license, $data ) );
		delete_site_transient( 'update_plugins' ); // Look for an update with the new license.
		return 'valid' === $data['status'] ? true : new WP_Error( 'license_' . sanitize_key( (string) $data['status'] ), $this->status_text( $data['status'], $data ) );
	}

	/**
	 * Frees the license from this site and forgets it here. Call it from your
	 * uninstall.php too, so the license can be used on another site.
	 *
	 * @return true|WP_Error WP_Error when the server could not be reached (the key is forgotten anyway).
	 */
	public function deactivate() {
		$license = $this->get();
		$data    = null;
		if ( '' !== $license['key'] && $this->site() === $license['site'] ) {
			$data = $this->request( 'deactivate', $license );
		}
		delete_option( $this->args['option'] );
		delete_site_transient( 'update_plugins' );
		if ( is_wp_error( $data ) ) {
			return new WP_Error( 'license_server', __( 'The key was removed from this site, but the license server could not be reached to free it. Free the site on the store\'s My licenses page before activating elsewhere.', 'cielo-license-client' ) );
		}
		return true;
	}

	/**
	 * Asks the server about the license and the latest version, at most every
	 * 12 hours unless $force. Keeps the last answer when the server can't be
	 * reached. Returns the update answer (with "package" when valid) or null.
	 */
	public function check( $force = false ) {
		$license = $this->get();
		if ( '' === $license['key'] || $this->site() !== $license['site'] ) {
			return null; // No license, or a copy of the site on another domain: send nothing.
		}
		$cache = 'cls_client_' . md5( $this->args['option'] );
		if ( ! $force ) {
			$cached = get_transient( $cache );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$data = $this->request( 'update', $license );
		if ( is_wp_error( $data ) ) {
			set_transient( $cache, array(), HOUR_IN_SECONDS ); // Try again in an hour; keep the saved status.
			return null;
		}
		$this->save( $this->remember( $license, $data ) );
		set_transient( $cache, $data, self::TTL );
		return $data;
	}

	/* ---------- WordPress updates ---------- */

	/**
	 * Adds this plugin to WordPress's update list when the server has a newer
	 * version. Without a valid license the update shows with no download link.
	 */
	public function add_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}
		$data = $this->check();
		if ( empty( $data['new_version'] ) ) {
			return $transient;
		}
		$package = '';
		if ( 'valid' === $data['status'] && ! empty( $data['package'] ) ) {
			$package = esc_url_raw( (string) $data['package'], array( 'https', 'http' ) );
		}
		$item = (object) array(
			'id'          => $this->basename,
			'slug'        => dirname( $this->basename ),
			'plugin'      => $this->basename,
			'new_version' => sanitize_text_field( (string) $data['new_version'] ),
			'package'     => $package,
			'url'         => $this->args['get_url'],
		);
		if ( version_compare( $item->new_version, $this->version(), '>' ) ) {
			$transient->response[ $this->basename ] = $item;
		} else {
			$transient->no_update[ $this->basename ] = $item;
		}
		return $transient;
	}

	/** Under "There is a new version…" on the Plugins screen: why there is no "update now" link. */
	public function update_message( $plugin_data, $response ) {
		if ( ! empty( $response->package ) ) {
			return;
		}
		echo ' <strong>' . esc_html( $this->status_text( $this->is_active() ? 'valid' : $this->get()['status'] ) ) . '</strong>';
	}

	/* ---------- The License box ---------- */

	/** Words for a status, for the License box and messages. */
	public function status_text( $status, $data = array() ) {
		switch ( $status ) {
			case 'valid':
				return __( 'Active on this site. Updates are on.', 'cielo-license-client' );
			case 'site_inactive':
				return __( 'Not active on this site. Click Activate.', 'cielo-license-client' );
			case 'domain_limit':
				/* translators: %s: the site that holds the license */
				return sprintf( __( 'This license is already active on %s. Deactivate it there first, or free that site on the store\'s My licenses page.', 'cielo-license-client' ), isset( $data['domain'] ) ? sanitize_text_field( (string) $data['domain'] ) : __( 'another site', 'cielo-license-client' ) );
			case 'expired':
				return __( 'This license has ended. The plugin keeps working; updates need a renewed license.', 'cielo-license-client' );
			case 'revoked':
				return __( 'This license has been turned off. Please contact the store.', 'cielo-license-client' );
			case 'email_mismatch':
				return __( 'This key belongs to a different email address. Use the email the key was sent to.', 'cielo-license-client' );
			case 'invalid':
			case 'wrong_plugin':
				return __( 'This key was not found for this plugin. Check the key in your license email.', 'cielo-license-client' );
			default:
				return __( 'No license yet. The plugin works without one; a license brings updates.', 'cielo-license-client' );
		}
	}

	/** The License box: put it on your settings page. Administrators only. */
	public function render_box() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$license = $this->get();
		$active  = $this->is_active();
		$id      = $this->args['option'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a notice after a redirect.
		$message = isset( $_GET[ $id . '_msg' ] ) ? sanitize_text_field( wp_unslash( $_GET[ $id . '_msg' ] ) ) : '';
		?>
		<div class="card" id="<?php echo esc_attr( $id ); ?>" style="max-width:760px">
			<h2 class="title"><?php esc_html_e( 'License', 'cielo-license-client' ); ?></h2>
			<?php if ( '' !== $message ) : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html( $message ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== $license['notice'] ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( $license['notice'] ); ?></p></div>
			<?php endif; ?>
			<p><strong><?php esc_html_e( 'Status:', 'cielo-license-client' ); ?></strong>
				<?php echo esc_html( $this->status_text( ( '' !== $license['key'] && $this->site() !== $license['site'] ) ? 'site_inactive' : $license['status'] ) ); ?>
				<?php if ( $active ) : ?>
					&middot; <?php echo esc_html( 'lifetime' === $license['expires'] || '' === $license['expires'] ? __( 'Updates for life', 'cielo-license-client' ) : sprintf( /* translators: %s: date */ __( 'Updates through %s', 'cielo-license-client' ), $license['expires'] ) ); ?>
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( $id ); ?>">
				<?php wp_nonce_field( $id, $id . '_nonce' ); ?>
				<?php if ( '' === $license['key'] || ! $active ) : ?>
					<p><label><?php esc_html_e( 'License email', 'cielo-license-client' ); ?><br><input type="email" name="license_email" class="regular-text" value="<?php echo esc_attr( $license['email'] ); ?>" required></label></p>
					<p><label><?php esc_html_e( 'License key', 'cielo-license-client' ); ?><br><input type="text" name="license_key" class="regular-text code" autocomplete="off" required></label></p>
					<p class="description">
						<?php
						/* translators: %s: this site's domain */
						echo esc_html( sprintf( __( 'Activating sends the email, the key and this site\'s address (%s) to the license server.', 'cielo-license-client' ), $this->site() ) );
						if ( '' !== $this->args['get_url'] ) {
							echo ' <a href="' . esc_url( $this->args['get_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get a key', 'cielo-license-client' ) . '</a>';
						}
						?>
					</p>
					<button class="button button-primary" name="do" value="activate"><?php esc_html_e( 'Activate', 'cielo-license-client' ); ?></button>
				<?php else : ?>
					<button class="button" name="do" value="check"><?php esc_html_e( 'Check now', 'cielo-license-client' ); ?></button>
					<button class="button" name="do" value="deactivate"><?php esc_html_e( 'Deactivate on this site', 'cielo-license-client' ); ?></button>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/** Handles the License box's buttons, then goes back to the page it came from. */
	public function handle_form() {
		$id = $this->args['option'];
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-client' ), 403 );
		}
		check_admin_referer( $id, $id . '_nonce' );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'activate' === $do ) {
			$result = $this->activate(
				isset( $_POST['license_email'] ) ? sanitize_email( wp_unslash( $_POST['license_email'] ) ) : '',
				isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : ''
			);
			$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'License activated. This site now gets updates.', 'cielo-license-client' );
		} elseif ( 'deactivate' === $do ) {
			$result  = $this->deactivate();
			$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'License deactivated on this site. You can now activate it on another site.', 'cielo-license-client' );
		} else {
			$data    = $this->check( true );
			$message = null === $data ? __( 'The license server did not answer. Please try again later.', 'cielo-license-client' ) : $this->status_text( $data['status'], $data );
			delete_site_transient( 'update_plugins' );
		}
		$back = wp_get_referer() ? wp_get_referer() : admin_url();
		wp_safe_redirect( add_query_arg( $id . '_msg', rawurlencode( $message ), remove_query_arg( $id . '_msg', $back ) ) . '#' . $id );
		exit;
	}
}
