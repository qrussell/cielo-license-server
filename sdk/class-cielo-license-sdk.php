<?php
/**
 * Cielo License SDK: starts a Cielo_License_Client for each plugin that called
 * cielo_license_register(), and gives each one a License page and a "License"
 * link on the Plugins screen. Loaded once, from the newest copy of the SDK.
 *
 * @package Cielo_License_SDK
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cielo_License_SDK {

	/** The settings file read next to the plugin's main file. */
	const CONFIG_FILE = 'cielo-license.json';

	/** @var Cielo_License_Client[] By product slug. */
	protected static $clients = array();

	/** @var array Settings by product slug, as started. */
	protected static $settings = array();

	/**
	 * Starts licensing for one plugin.
	 *
	 * Settings come from cielo-license.json next to $file ("slug", "name" and the
	 * "client" object), then from $args, which win:
	 *
	 * - servers      License API addresses, the store's first, then fallbacks.
	 * - public_keys  Key id => base64 Ed25519 public key, from the store.
	 * - product      The product slug (the file's "slug").
	 * - name         The plugin's name (the file's "name").
	 * - get_url      Where people get a key. Optional.
	 * - free_button  Show Get license (default true).
	 * - buy_button   Show Buy a license (default false).
	 * - buy_plan     The plan Buy a license sells (default "paid").
	 * - option       Option name for the saved license (default "<product>_license").
	 * - premium_features Keys of the features the plugin asks about with
	 *                cielo_license_allowed().
	 * - premium_off  One sentence: what "premium features off" means. Shown in the
	 *                License box while they are off.
	 * - local_mode   full (default) or free: local sites that never reached the store.
	 * - license_page Add a License page and a Plugins-screen link (default true). Set
	 *                false when the plugin shows render_box() on its own page.
	 *
	 * @param string $file The plugin's main file.
	 * @param array  $args Settings that override the file.
	 * @return Cielo_License_Client|null Null when a required setting is missing.
	 */
	public static function start( $file, array $args = array() ) {
		$settings = array_merge( self::read_config( $file ), $args );
		$settings = wp_parse_args(
			$settings,
			array(
				'servers'      => array(),
				'public_keys'  => array(),
				'product'      => '',
				'license_page' => true,
			)
		);
		$settings['file']    = $file;
		$settings['product'] = sanitize_key( $settings['product'] );
		if ( '' === $settings['product'] || ( ! $settings['servers'] && empty( $settings['server'] ) ) || ! $settings['public_keys'] ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Tells the developer what is missing.
				error_log( sprintf( 'Cielo License SDK: %s needs a product slug, servers and public_keys (in %s or the arguments). Licensing is off for it.', $file, self::CONFIG_FILE ) );
			}
			return null;
		}
		$product = $settings['product'];
		if ( isset( self::$clients[ $product ] ) ) {
			return self::$clients[ $product ];
		}
		$client                     = new Cielo_License_Client( $settings );
		self::$clients[ $product ]  = $client;
		self::$settings[ $product ] = $settings;
		self::remember( $product, $settings );
		if ( method_exists( $client, 'checkin_hook' ) ) {
			// A scheduled check-in: one call for every plugin that is due, before the client's own.
			add_action( $client->checkin_hook(), array( __CLASS__, 'ask_together' ), 5 );
		}
		// Before each client asks on its own: one call for all of them.
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'batch' ), 5 );
		if ( $settings['license_page'] ) {
			add_action( 'admin_menu', array( __CLASS__, 'add_pages' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( $file ), array( __CLASS__, 'plugin_link' ), 10, 2 );
		}
		return $client;
	}

	/**
	 * Asks for every registered plugin's update in one call per license server
	 * (update-many), when two or more are due. Each answer is checked and kept by
	 * its own client exactly as if it had asked itself; a plugin whose answer is
	 * missing or refused simply asks on its own afterwards. Servers before 1.4.1
	 * answer 404, and every plugin asks on its own as before.
	 *
	 * @param mixed $transient The update_plugins value being saved.
	 * @return mixed Unchanged.
	 */
	public static function batch( $transient ) {
		static $done = false;
		if ( ! $done && is_object( $transient ) && ! empty( $transient->checked ) ) {
			$done = true;
			self::ask_together();
		}
		return $transient;
	}

	/** The one call per license server, for every plugin whose answer has run out. */
	public static function ask_together() {
		if ( count( self::$clients ) < 2 ) {
			return;
		}
		$groups = array();
		foreach ( self::$clients as $product => $client ) {
			if ( ! method_exists( $client, 'update_item' ) ) {
				continue; // An older client class loaded by another plugin.
			}
			$item = $client->update_item();
			if ( ! $item ) {
				continue;
			}
			$servers                            = $client->server_list();
			$group                              = implode( '|', $servers );
			$groups[ $group ]['servers']        = $servers;
			$groups[ $group ]['site']           = $client->site();
			$groups[ $group ]['items'][ $product ] = $item;
			if ( ! isset( $groups[ $group ]['report'] ) && method_exists( $client, 'report' ) ) {
				$groups[ $group ]['report'] = $client->report(); // One for the site; each item says if it is licensed.
			}
		}
		foreach ( $groups as $group ) {
			if ( count( $group['items'] ) < 2 ) {
				continue;
			}
			$reached = false;
			foreach ( $group['servers'] as $server ) {
				$response = wp_remote_post(
					$server . 'update-many',
					array(
						// 5 seconds, or 15 when an administrator clicked Check again and waits.
						'timeout' => method_exists( 'Cielo_License_Client', 'force_check' ) && Cielo_License_Client::force_check() ? 15 : 5,
						'headers' => array(
							'Content-Type' => 'application/json',
							'Accept'       => 'application/json',
						),
						'body'    => wp_json_encode(
							array(
								'domain' => $group['site'],
								'items'  => array_values( $group['items'] ),
								'report' => isset( $group['report'] ) ? $group['report'] : null,
								// Dashboard > Updates > Check again: the server looks releases up again too.
								'fresh'  => method_exists( 'Cielo_License_Client', 'force_check' ) && Cielo_License_Client::force_check(),
							)
						),
					)
				);
				$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
				if ( 0 === $code || $code >= 500 ) {
					continue; // Can't be reached: the next address.
				}
				$reached = true;
				$data = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
				if ( is_array( $data ) && isset( $data['items'] ) && is_array( $data['items'] ) ) {
					foreach ( $data['items'] as $product => $answer ) {
						if ( isset( $group['items'][ $product ], self::$clients[ $product ] ) && is_array( $answer ) ) {
							self::$clients[ $product ]->take_update( $answer );
						}
					}
				}
				break; // Answered (or an older server without update-many): the clients do the rest.
			}
			if ( ! $reached ) {
				// No address answers: each client asks again in an hour, not one after another now.
				foreach ( array_keys( $group['items'] ) as $product ) {
					if ( method_exists( self::$clients[ $product ], 'not_reached' ) ) {
						self::$clients[ $product ]->not_reached();
					}
				}
			}
		}
	}

	/**
	 * The client for a product, or null.
	 *
	 * @param string $product Product slug.
	 * @return Cielo_License_Client|null
	 */
	public static function client( $product ) {
		$product = sanitize_key( $product );
		return isset( self::$clients[ $product ] ) ? self::$clients[ $product ] : null;
	}

	/**
	 * Frees the license on this site and forgets the saved settings.
	 *
	 * @param string $product Product slug.
	 */
	public static function uninstall( $product ) {
		$product = sanitize_key( $product );
		$client  = self::client( $product );
		if ( ! $client ) {
			$saved = get_option( self::option( $product ) );
			if ( is_array( $saved ) && ! empty( $saved['file'] ) ) {
				$saved['license_page'] = false;
				$client                = self::start( $saved['file'], $saved );
			}
		}
		if ( $client ) {
			$client->tell( 'removed' );
			$client->deactivate();
		}
		delete_option( self::option( $product ) );
	}

	/**
	 * Settings from cielo-license.json next to the main plugin file: "slug", "name",
	 * "features" and the "client" object. Other fields in the file are the store's and are not read.
	 *
	 * @param string $file The plugin's main file.
	 * @return array
	 */
	protected static function read_config( $file ) {
		$path = dirname( $file ) . '/' . self::CONFIG_FILE;
		if ( ! is_readable( $path ) ) {
			return array();
		}
		$json = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		if ( ! is_array( $json ) ) {
			return array();
		}
		$settings = isset( $json['client'] ) && is_array( $json['client'] ) ? $json['client'] : array();
		if ( ! empty( $json['slug'] ) ) {
			$settings['product'] = (string) $json['slug'];
		}
		if ( ! empty( $json['name'] ) && empty( $settings['name'] ) ) {
			$settings['name'] = (string) $json['name'];
		}
		if ( ! empty( $json['features'] ) ) {
			// Only for a site that has not reached the store in its first 7 days.
			$settings['features'] = (string) $json['features'];
		}
		return $settings;
	}

	/** Option that keeps a product's settings for cielo_license_uninstall(). */
	protected static function option( $product ) {
		return 'cielo_license_sdk_' . str_replace( '-', '_', $product );
	}

	/** Saves the settings for uninstall, only when they changed. */
	protected static function remember( $product, array $settings ) {
		$keep = array_intersect_key( $settings, array_flip( array( 'file', 'servers', 'server', 'public_keys', 'product', 'name', 'option' ) ) );
		if ( get_option( self::option( $product ) ) !== $keep ) {
			update_option( self::option( $product ), $keep, false );
		}
	}

	/** Page slug of a product's License page. */
	protected static function page( $product ) {
		return $product . '-license';
	}

	/** Adds each product's License page, reached from its Plugins-screen link (not shown in the menu). */
	public static function add_pages() {
		static $added = false;
		if ( $added ) {
			return;
		}
		$added = true;
		foreach ( self::$settings as $product => $settings ) {
			if ( ! $settings['license_page'] ) {
				continue;
			}
			$name = isset( $settings['name'] ) && '' !== $settings['name'] ? $settings['name'] : $product;
			/* translators: %s: plugin name */
			$title = sprintf( __( '%s license', 'cielo-license-client' ), $name );
			add_submenu_page( 'options.php', $title, $title, 'manage_options', self::page( $product ), array( __CLASS__, 'render_page' ) );
		}
	}

	/** The License page: the plugin's name and its License box. */
	public static function render_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which box to show.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		foreach ( self::$settings as $product => $settings ) {
			if ( self::page( $product ) === $page ) {
				echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
				self::$clients[ $product ]->render_box();
				echo '</div>';
				return;
			}
		}
	}

	/**
	 * Adds "License" to the plugin's row on the Plugins screen.
	 *
	 * @param array  $links  Action links.
	 * @param string $plugin plugin-folder/plugin-file.php.
	 * @return array
	 */
	public static function plugin_link( $links, $plugin ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		foreach ( self::$settings as $product => $settings ) {
			if ( $settings['license_page'] && plugin_basename( $settings['file'] ) === $plugin ) {
				$client = self::$clients[ $product ];
				$label  = $client->is_active() ? __( 'License', 'cielo-license-client' ) : __( 'Add license', 'cielo-license-client' );
				$links  = array_merge( array( 'cielo-license' => '<a href="' . esc_url( admin_url( 'options.php?page=' . self::page( $product ) ) ) . '">' . esc_html( $label ) . '</a>' ), $links );
			}
		}
		return $links;
	}
}
