<?php
/**
 * Licenses > Integrate: everything a plugin developer needs to add licensing to a
 * product, filled in from this store's settings. Pick a product, download the SDK
 * folder and the product's cielo-license.json (with this store's addresses and
 * public key written in), then add two lines to the plugin.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Integrate {

	/** The oldest SDK a plugin should ship: older ones install updates without a checksum. */
	const SDK_MIN = '1.2.0';

	/** The conformance test kit, in this project's public repository. */
	const KIT_URL = 'https://github.com/qrussell/cielo-license-server/tree/main/test-kit';

	/** The skill that teaches an AI assistant to set up products and plugins, as a zip. */
	const SKILL = 'https://license-server.cielocloud.org/assets/cielo-license-integration-skill.zip';

	/** The SDK folder's name inside a plugin. */
	const SDK_FOLDER = 'cielo-license';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_cls_integrate_download', array( __CLASS__, 'download' ) );
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Add licensing to a plugin', 'cielo-license-server' ), __( 'Integrate', 'cielo-license-server' ), 'manage_options', 'cls-integrate', array( __CLASS__, 'page' ) );
	}

	/**
	 * The SDK's files: name in the folder => path on this server. The release zip
	 * carries them in cielo-license-server/sdk/ (bin/build-zip.sh); a checkout of the
	 * repo reads sdk/ and examples/license-client/ instead.
	 *
	 * @return array<string, string> Empty when a file is missing.
	 */
	public static function sdk_files() {
		$names = array( 'cielo-license.php', 'class-cielo-license-sdk.php', 'class-cielo-license-client.php', 'README.md' );
		$built = dirname( CLS_FILE ) . '/sdk/';
		$repo  = dirname( dirname( CLS_FILE ) ) . '/';
		$files = array();
		foreach ( $names as $name ) {
			if ( is_readable( $built . $name ) ) {
				$files[ $name ] = $built . $name;
			} elseif ( 'class-cielo-license-client.php' === $name && is_readable( $repo . 'examples/license-client/' . $name ) ) {
				$files[ $name ] = $repo . 'examples/license-client/' . $name;
			} elseif ( is_readable( $repo . 'sdk/' . $name ) ) {
				$files[ $name ] = $repo . 'sdk/' . $name;
			} else {
				return array();
			}
		}
		return $files;
	}

	/**
	 * Addresses a plugin should call: the License API address, then this site's own
	 * REST address as the fallback when they differ.
	 *
	 * @return string[]
	 */
	public static function servers() {
		$servers = array( cls_api_url() );
		$own     = trailingslashit( rest_url( 'cielo-licenses/v1/' ) );
		if ( $own !== $servers[0] ) {
			$servers[] = $own;
		}
		return $servers;
	}

	/**
	 * The published page with this product's sign-up form, or the Buy page, or ''.
	 *
	 * @param string $slug    Product slug.
	 * @param array  $product Product settings.
	 */
	public static function get_url( $slug, array $product ) {
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				's'              => '[cielo_license_signup',
				'posts_per_page' => 20,
				'fields'         => 'ids',
			)
		);
		foreach ( $pages as $id ) {
			if ( preg_match( '/\[cielo_license_signup[^\]]*product=["\']?' . preg_quote( $slug, '/' ) . '["\'\s\]]/', (string) get_post_field( 'post_content', $id ) ) ) {
				return (string) get_permalink( $id );
			}
		}
		return (string) $product['buy_url'];
	}

	/**
	 * A product's cielo-license.json: the store's fields (so Settings > Set up a
	 * product from GitHub can read it back) and the "client" object the SDK reads.
	 *
	 * @param string $slug Product slug.
	 * @return array|null
	 */
	public static function config( $slug ) {
		$products = cls_products();
		if ( ! isset( $products[ $slug ] ) ) {
			return null;
		}
		$p      = $products[ $slug ];
		$config = array(
			'slug'           => $slug,
			'name'           => $p['name'],
			'repo'           => $p['repo'],
			'free_from'      => $p['free_from'],
			'free_until'     => $p['free_until'],
			'free_expires'   => $p['free_expires'],
			'paid_expires'   => $p['paid_expires'],
			'sites'          => (int) $p['max_domains'],
			'buy_url'        => $p['buy_url'],
			'woo_product_id' => (int) $p['woo_product_id'],
			'price'          => (string) $p['price'],
			'updates_from'   => $p['updates_from'],
			'updates_url'    => $p['updates_url'],
			'unlicensed'     => $p['unlicensed'],
			'betas'          => $p['betas'],
			'features'       => isset( $p['features'] ) ? $p['features'] : 'full',
			'free_features'  => cls_clean_feature_keys( $p['free_features'] ),
			'trial_days'     => (int) $p['trial_days'],
			'grace_days'     => (int) $p['grace_days'],
			'ended'          => $p['ended'],
			'addon_of'       => $p['addon_of'],
			'usage_terms'    => $p['usage_terms'],
			'signed'         => isset( $p['signed'] ) ? $p['signed'] : 'off',
			'multisite'      => isset( $p['multisite'] ) ? $p['multisite'] : 'network',
		);
		$saved = get_option( 'cls_plans', array() );
		if ( is_array( $saved ) && ! empty( $saved[ $slug ] ) ) {
			$config['plans'] = array();
			foreach ( (array) $saved[ $slug ] as $plan_slug => $plan ) {
				$plan                          = (array) $plan;
				$config['plans'][ $plan_slug ] = array(
					'name'           => isset( $plan['name'] ) ? (string) $plan['name'] : $plan_slug,
					'term'           => isset( $plan['term'] ) ? (string) $plan['term'] : '',
					'sites'          => isset( $plan['max_domains'] ) ? (int) $plan['max_domains'] : 1,
					'includes'       => cls_clean_includes( isset( $plan['includes'] ) ? $plan['includes'] : array( 'updates' ) ),
					'woo_product_id' => isset( $plan['woo_product_id'] ) ? (int) $plan['woo_product_id'] : 0,
					'price'          => isset( $plan['price'] ) ? (string) cls_clean_price( $plan['price'] ) : '',
				);
			}
		}
		$sells = (int) $p['woo_product_id'] > 0;
		foreach ( isset( $config['plans'] ) ? $config['plans'] : array() as $plan ) {
			$sells = $sells || $plan['woo_product_id'] > 0;
		}
		$config['client'] = array(
			'servers'     => self::servers(),
			'public_keys' => CLS_Signing::keys(),
			'get_url'     => self::get_url( $slug, $p ),
			'free_button' => '' !== $p['free_from'],
			'buy_button'  => $sells && class_exists( 'WooCommerce' ),
			// Local sites that never reached the store: "full", or "free" (licensed features off).
			'local_mode'  => $p['local_mode'],
			// What the plugin gates with cielo_license_allowed(), and what "off" means.
			'premium_features' => cls_clean_feature_keys( $p['premium_features'] ),
			'premium_off'      => (string) $p['premium_off'],
			// Only for a plugin with no free use: what "stops working" means for it.
			'closed_off'       => (string) $p['closed_off'],
		);
		return $config;
	}

	/** The version of the SDK this server hands out, or ''. */
	public static function sdk_version() {
		$files = self::sdk_files();
		$code  = $files ? (string) file_get_contents( $files['cielo-license.php'] ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		return preg_match( "/version_compare\( '(\d+\.\d+\.\d+)', \\\$GLOBALS/", $code, $m ) ? $m[1] : '';
	}

	/**
	 * The SDK versions a product's sites run, from their system reports (the last
	 * 1000 sites): plugin version => SDK version => sites, newest plugin first. An
	 * unknown SDK is '' (before 1.2.4, or a site that sends only the minimum).
	 *
	 * @param string $slug Product slug.
	 * @return array<string, array<string, int>>
	 */
	public static function sdk_in_use( $slug ) {
		$out = array();
		foreach ( cls_reports( 1000 ) as $report ) {
			if ( empty( $report['products'][ $slug ] ) ) {
				continue;
			}
			$row     = $report['products'][ $slug ];
			$version = isset( $row['version'] ) ? (string) $row['version'] : '';
			$sdk     = isset( $row['sdk'] ) ? (string) $row['sdk'] : '';
			$out[ $version ][ $sdk ] = ( isset( $out[ $version ][ $sdk ] ) ? $out[ $version ][ $sdk ] : 0 ) + 1;
		}
		uksort(
			$out,
			function ( $a, $b ) {
				return version_compare( (string) $b, (string) $a );
			}
		);
		return $out;
	}

	/** Licenses > Integrate, "Check it": the test kit, and the SDK versions sites run. */
	private static function check_section( $slug ) {
		$now = self::sdk_version();
		$use = self::sdk_in_use( $slug );
		?>
		<h2 id="cls-check"><?php esc_html_e( '6. Check it before each release', 'cielo-license-server' ); ?></h2>
		<p><?php echo wp_kses_post( sprintf( /* translators: %s: link to the test kit */ __( 'The <a href="%s">conformance test kit</a> checks the plugin\'s files against the integration standard, then plays a pretend store against it: no license, a valid, ended or revoked one, a store that can\'t be reached, forged answers and local sites. Run it on a test site or in the plugin\'s CI.', 'cielo-license-server' ), esc_url( self::KIT_URL ) ) ); ?></p>
		<textarea class="large-text code" rows="2" readonly onclick="this.select()"><?php echo esc_textarea( "php test-kit/check-files.php path/to/{$slug}\nphp test-kit/play-store.php --wp=path/to/test-site --plugin={$slug} --test-site" ); ?></textarea>
		<p><?php echo esc_html( sprintf( /* translators: 1: version, 2: version */ __( 'This store hands out SDK %1$s. Plugins should ship %2$s or later; older ones keep working, but should move to a newer SDK in their next release.', 'cielo-license-server' ), $now, self::SDK_MIN ) ); ?></p>
		<?php if ( ! $use ) : ?>
			<p><em><?php esc_html_e( 'No site has reported this plugin yet.', 'cielo-license-server' ); ?></em></p>
			<?php return; ?>
		<?php endif; ?>
		<table class="widefat striped cls-sdk-use" style="max-width:720px">
			<thead><tr><th><?php esc_html_e( 'Plugin version', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'SDK it ships', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Sites', 'cielo-license-server' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $use as $version => $sdks ) : ?>
				<?php foreach ( $sdks as $sdk => $sites ) : ?>
					<?php
					$sdk = (string) $sdk;
					if ( '' === $sdk ) {
						$text = __( 'Not reported (before 1.2.4, or the site sends only the minimum)', 'cielo-license-server' );
					} elseif ( version_compare( $sdk, self::SDK_MIN, '<' ) ) {
						/* translators: %s: version */
						$text = sprintf( __( '%s: too old, ship a newer SDK', 'cielo-license-server' ), $sdk );
					} elseif ( '' !== $now && version_compare( $sdk, $now, '<' ) ) {
						/* translators: %s: version */
						$text = sprintf( __( '%s: fine, a newer one is available', 'cielo-license-server' ), $sdk );
					} else {
						/* translators: %s: version */
						$text = sprintf( __( '%s: current', 'cielo-license-server' ), $sdk );
					}
					?>
					<tr><td><?php echo esc_html( (string) $version ); ?></td><td><?php echo esc_html( $text ); ?></td><td><?php echo esc_html( number_format_i18n( $sites ) ); ?></td></tr>
				<?php endforeach; ?>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/** The JSON text of a product's cielo-license.json. */
	public static function config_json( $slug ) {
		$config = self::config( $slug );
		return null === $config ? '' : wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/** The two downloads for a product: the SDK (the same for all) and its cielo-license.json, with the product's name on it. */
	public static function buttons( $slug ) {
		$sdk     = self::sdk_files();
		$product = cls_product( $slug );
		/* translators: %s: product name */
		$config  = sprintf( esc_html__( 'cielo-license.json for %s', 'cielo-license-server' ), '<span class="cls-config-name">' . esc_html( $product ? $product['name'] : $slug ) . '</span>' );
		?>
				<?php if ( $sdk ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cls_integrate_download&what=sdk&product=' . rawurlencode( $slug ) ), 'cls_integrate_download' ) ); ?>"><?php esc_html_e( 'The SDK (cielo-license folder, zip)', 'cielo-license-server' ); ?></a>
				<?php else : ?>
					<span class="description"><?php esc_html_e( 'The SDK files are missing from this copy of the server plugin.', 'cielo-license-server' ); ?></span>
				<?php endif; ?>
				<a class="button cls-config" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cls_integrate_download&what=config&product=' . rawurlencode( $slug ) ), 'cls_integrate_download' ) ); ?>"><?php echo $config; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></a>
		<?php
	}

	/** Licenses > Integrate. */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$products = cls_products();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the product shown.
		$slug = isset( $_GET['product'] ) ? sanitize_key( wp_unslash( $_GET['product'] ) ) : (string) key( $products );
		if ( ! isset( $products[ $slug ] ) ) {
			$slug = (string) key( $products );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Add licensing to a plugin', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( '6-add-licensing-to-your-plugin', __( 'Help guide', 'cielo-license-server' ) ); ?></h1>
			<?php if ( ! $products ) : ?>
				<p><?php esc_html_e( 'No products yet. Add the plugin first; its files are ready to download as soon as you save it.', 'cielo-license-server' ); ?></p>
				<p><a class="button button-primary" href="<?php echo esc_url( CLS_Tabs::url( 'cls-settings', 'products', 'cls-from-github' ) ); ?>"><?php esc_html_e( 'Set up a product from GitHub', 'cielo-license-server' ); ?></a></p>
			</div>
				<?php
				return;
			endif;
			?>
			<form method="get" id="cls-pick" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
				<input type="hidden" name="post_type" value="cielo_license">
				<input type="hidden" name="page" value="cls-integrate">
				<p><label><?php esc_html_e( 'Plugin:', 'cielo-license-server' ); ?>
					<select name="product" autocomplete="off" data-shown="<?php echo esc_attr( $slug ); ?>">
						<?php foreach ( $products as $product_slug => $product ) : ?>
							<option value="<?php echo esc_attr( $product_slug ); ?>" data-name="<?php echo esc_attr( $product['name'] ); ?>" <?php selected( $slug, $product_slug ); ?>><?php echo esc_html( $product['name'] . ' (' . $product_slug . ')' ); ?></option>
						<?php endforeach; ?>
					</select></label>
					<noscript><?php submit_button( __( 'Show', 'cielo-license-server' ), 'secondary', '', false ); ?></noscript>
					<?php esc_html_e( 'Not in the list?', 'cielo-license-server' ); ?> <a href="<?php echo esc_url( CLS_Tabs::url( 'cls-settings', 'products', 'cls-from-github' ) ); ?>"><?php esc_html_e( 'Set up a product from GitHub', 'cielo-license-server' ); ?></a>
				</p>
			</form>
			<?php if ( '' === CLS_Signing::public_key() ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'This server has no signing key (PHP\'s sodium extension is missing), so plugins could not check its answers. Fix that first.', 'cielo-license-server' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( '1. Download two things', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'quick-start-the-sdk-two-lines' ); ?></h2>
			<p>
				<?php self::buttons( $slug ); ?>
			</p>
			<p id="cls-pick-wait" role="status"></p>
			<div id="cls-steps">
			<p><?php esc_html_e( 'The SDK is the same for every plugin; cielo-license.json is different for each. The file must keep the name cielo-license.json: if your browser saved it as "cielo-license (1).json", rename it. The "slug" at its top says which plugin it is for.', 'cielo-license-server' ); ?></p>
			<p><?php esc_html_e( 'Unzip the SDK into your plugin\'s folder (it makes a cielo-license folder) and put cielo-license.json next to your main plugin file. The file already holds this store\'s License API address, its fallback, the public key and the product\'s settings; the "client" part is what the plugin reads, the rest lets Settings > Products > Set up a product from GitHub read the same file back. Download it again if you change the License API address or the signing key.', 'cielo-license-server' ); ?></p>
			<details><summary><?php esc_html_e( 'See cielo-license.json', 'cielo-license-server' ); ?></summary>
				<textarea class="large-text code" rows="16" readonly onclick="this.select()"><?php echo esc_textarea( self::config_json( $slug ) ); ?></textarea>
			</details>

			<h2><?php esc_html_e( '2. Add two lines to the main plugin file', 'cielo-license-server' ); ?></h2>
			<textarea class="large-text code" rows="3" readonly onclick="this.select()">require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_register( __FILE__ );</textarea>
			<p><?php echo wp_kses_post( sprintf( /* translators: %s: example header line */ __( 'Also add %s to the plugin header, so WordPress.org never offers another plugin with the same folder name as an update.', 'cielo-license-server' ), '<code>Update URI: ' . esc_html( home_url( '/' . $slug ) ) . '</code>' ) ); ?></p>
			<p><?php esc_html_e( 'That gives the plugin an "Add license" link on the Plugins screen (a License page with Get license, Activate and Deactivate), and updates through Dashboard > Updates as this store decides. The plugin keeps working without a license.', 'cielo-license-server' ); ?></p>

			<h2><?php esc_html_e( '3. Free the license when the plugin is deleted', 'cielo-license-server' ); ?></h2>
			<p><?php esc_html_e( 'In uninstall.php:', 'cielo-license-server' ); ?></p>
			<textarea class="large-text code" rows="2" readonly onclick="this.select()"><?php echo esc_textarea( "require_once __DIR__ . '/cielo-license/cielo-license.php';\ncielo_license_uninstall( '" . $slug . "' );" ); ?></textarea>

			<h2><?php esc_html_e( '4. Say what it sends', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'step-5-say-what-it-sends' ); ?></h2>
			<p><?php esc_html_e( 'Paste under "External services" in readme.txt:', 'cielo-license-server' ); ?></p>
			<textarea class="large-text" rows="5" readonly onclick="this.select()"><?php echo esc_textarea( self::readme_text( $products[ $slug ] ) ); ?></textarea>

			<h2><?php esc_html_e( '5. Ask before every premium feature', 'cielo-license-server' ); ?></h2>
			<?php $keys = cls_clean_feature_keys( $products[ $slug ]['premium_features'] ); ?>
			<p><?php echo wp_kses_post( sprintf( /* translators: %s: link to Settings */ __( 'Only for a plugin with premium features. List their keys on the <a href="%s">product\'s card</a> (they go into cielo-license.json), then ask both where the feature is shown and where it runs. This store decides the answer, with no plugin release.', 'cielo-license-server' ), esc_url( admin_url( 'edit.php?post_type=cielo_license&page=cls-settings#cls-products' ) ) ) ); ?></p>
			<textarea class="large-text code" rows="3" readonly onclick="this.select()"><?php echo esc_textarea( "if ( cielo_license_allowed( '" . $slug . "', '" . ( $keys ? $keys[0] : 'export-pdf' ) . "' ) ) {\n\t// Show it, and run it.\n}" ); ?></textarea>

			<?php self::check_section( $slug ); ?>

			<h2><?php esc_html_e( 'Let an AI assistant do it', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'work-with-an-ai-assistant' ); ?></h2>
			<p><?php esc_html_e( 'The free cielo-license-integration skill teaches Claude these steps: set up a product, build a new plugin with licensing, or add it to one you have. Give it the two downloads above. Never give it the signing key or a customer\'s license key.', 'cielo-license-server' ); ?></p>
			<p><a class="button" href="<?php echo esc_url( self::SKILL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Download the AI skill', 'cielo-license-server' ); ?></a></p>

			<h2><?php esc_html_e( 'Optional', 'cielo-license-server' ); ?></h2>
			<ul style="list-style:disc;margin-left:2em">
				<li><?php echo wp_kses_post( sprintf( /* translators: %s: code */ __( 'Unlock what a plan includes: %s (true only while a valid license that includes it is active here).', 'cielo-license-server' ), '<code>cielo_license( \'' . esc_html( $slug ) . '\' )->includes( \'templates\' )</code>' ) ); ?></li>
				<li><?php echo wp_kses_post( sprintf( /* translators: 1: code, 2: code */ __( 'Show the License box on your own settings page: %1$s, and register with %2$s to drop the SDK\'s own page.', 'cielo-license-server' ), '<code>cielo_license( \'' . esc_html( $slug ) . '\' )->render_box()</code>', '<code>cielo_license_register( __FILE__, array( \'license_page\' => false ) )</code>' ) ); ?></li>
				<li><?php esc_html_e( 'Call cielo_license() from plugins_loaded at priority 2 or later, or any hook after it (init, admin_init).', 'cielo-license-server' ); ?></li>
				<li><?php esc_html_e( 'Several of your plugins can ship the SDK: nothing to rename, the newest copy is loaded once.', 'cielo-license-server' ); ?></li>
			</ul>
			</div>
		</div>
		<?php
		self::pick_script();
	}

	/**
	 * Picking a plugin: its cielo-license.json button follows at once, the rest of the
	 * page is loaded again. The list and the button must never name different plugins,
	 * also when that takes long or fails, or after the browser's Back button.
	 */
	private static function pick_script() {
		/* translators: %s: product name */
		$wait = __( 'Loading the steps for %s…', 'cielo-license-server' );
		?>
		<script>
		( function () {
			var form = document.getElementById( 'cls-pick' );
			var list = form.elements.product;
			var steps = document.getElementById( 'cls-steps' );
			var wait = document.getElementById( 'cls-pick-wait' );
			var button = document.querySelector( '.cls-config' );
			function follow() {
				var name = list.options[ list.selectedIndex ].getAttribute( 'data-name' );
				var loading = list.value !== list.getAttribute( 'data-shown' );
				var link = new URL( button.href );
				link.searchParams.set( 'product', list.value );
				button.href = link.href;
				button.querySelector( '.cls-config-name' ).textContent = name;
				steps.style.opacity = loading ? '0.3' : '';
				steps.setAttribute( 'aria-busy', loading ? 'true' : 'false' );
				wait.textContent = loading ? <?php echo wp_json_encode( $wait, JSON_HEX_TAG | JSON_HEX_AMP ); ?>.replace( '%s', function () {
					return name;
				} ) : '';
			}
			list.addEventListener( 'change', function () {
				follow();
				form.submit();
			} );
			// Back and Forward can restore an earlier choice in the list: show this page's own plugin.
			window.addEventListener( 'pageshow', function () {
				list.value = list.getAttribute( 'data-shown' );
				follow();
			} );
		}() );
		</script>
		<?php
	}

	/** Suggested readme.txt "External services" text for a product. */
	public static function readme_text( array $product ) {
		$host  = (string) wp_parse_url( cls_api_url(), PHP_URL_HOST );
		$text  = sprintf(
			/* translators: 1: store name, 2: host name */
			__( 'Licenses and updates: this plugin contacts %1$s\'s license server (%2$s) when you use Get license, Activate or Deactivate, when you install a template or add-on from the store, when the plugin is turned off or deleted, and about twice a day with WordPress\'s update check. It sends the license key and email when one is saved, this site\'s domain (and, on a multisite network where the plugin is turned on for the whole network, the main site\'s domain), the plugin\'s slug and its version. With the update check it also sends whether the plugin is active and licensed and the WordPress and PHP versions, and, unless the site\'s administrator chooses "Send only the minimum" in the plugin\'s License box, a system report to help reproduce problems: web server, database, memory limits, language, multisite, theme and parent theme, the version of the license code, and the other active plugins with their versions. No names, email addresses, users or content are sent.', 'cielo-license-server' ),
			cls_store_name(),
			$host
		);
		if ( 'github' === $product['updates_from'] ) {
			$text .= ' ' . __( 'Update downloads come from GitHub (api.github.com, github.com), which receives only an ordinary download request.', 'cielo-license-server' );
		} elseif ( 'url' === $product['updates_from'] && '' !== $product['updates_url'] ) {
			/* translators: %s: host name */
			$text .= ' ' . sprintf( __( 'Update downloads come from %s, which receives only an ordinary download request.', 'cielo-license-server' ), (string) wp_parse_url( $product['updates_url'], PHP_URL_HOST ) );
		}
		/* translators: %s: address of the license terms or the store */
		$text .= ' ' . sprintf( __( 'Terms and privacy: %s', 'cielo-license-server' ), cls_account_url() );
		return $text;
	}

	/**
	 * Writes the SDK zip (files under cielo-license/) with PHP's zip extension, or
	 * WordPress's bundled PclZip where the extension is missing.
	 *
	 * @param string $path  Zip file to write.
	 * @param array  $files Name in the folder => path.
	 */
	public static function make_zip( $path, array $files ) {
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path, ZipArchive::OVERWRITE ) ) {
				return false;
			}
			foreach ( $files as $name => $file ) {
				$zip->addFile( $file, self::SDK_FOLDER . '/' . $name );
			}
			return $zip->close();
		}
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		wp_delete_file( $path ); // PclZip makes the file itself.
		$list = array();
		foreach ( $files as $name => $file ) {
			$list[] = array(
				PCLZIP_ATT_FILE_NAME          => $file,
				PCLZIP_ATT_FILE_NEW_FULL_NAME => self::SDK_FOLDER . '/' . $name,
			);
		}
		$zip = new PclZip( $path );
		return 0 !== $zip->create( $list );
	}

	/** admin-post: the SDK zip or a product's cielo-license.json. */
	public static function download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_integrate_download' );
		$what = isset( $_GET['what'] ) ? sanitize_key( wp_unslash( $_GET['what'] ) ) : '';
		$slug = isset( $_GET['product'] ) ? sanitize_key( wp_unslash( $_GET['product'] ) ) : '';
		if ( 'config' === $what ) {
			$json = self::config_json( $slug );
			if ( '' === $json ) {
				wp_die( esc_html__( 'Unknown product.', 'cielo-license-server' ), 404 );
			}
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="cielo-license.json"' );
			echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON file download.
			exit;
		}
		$files = self::sdk_files();
		$tmp   = $files ? wp_tempnam( 'cielo-license-sdk' ) : '';
		if ( ! $files || ! self::make_zip( $tmp, $files ) ) {
			if ( $tmp ) {
				wp_delete_file( $tmp );
			}
			wp_die( esc_html__( 'The SDK zip can\'t be made here.', 'cielo-license-server' ), 500 );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="cielo-license-sdk.zip"' );
		header( 'Content-Length: ' . filesize( $tmp ) );
		readfile( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Sends the zip just made.
		wp_delete_file( $tmp );
		exit;
	}
}
