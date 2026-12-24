<?php
/**
 * Set up a product from its GitHub repo: Licenses > Settings > "Set up from
 * GitHub" takes a repo link, reads cielo-license.json from the repo (with the
 * GitHub token saved in Settings, so private repos work) and fills in the
 * product row and its plans on the settings form. Nothing is saved until the
 * store owner checks the rows and clicks Save.
 *
 * cielo-license.json (every field optional except slug):
 *
 *     {
 *       "slug": "acme-widgets",
 *       "name": "Acme Widgets",
 *       "repo": "acme/acme-widgets-releases",   (default: the linked repo)
 *       "free_from": "2030-01-01", "free_until": "2030-06-30",
 *       "free_expires": "", "paid_expires": "+1 year",
 *       "sites": 1,
 *       "buy_url": "https://store.example.com/acme-widgets/",
 *       "woo_product_id": 0,
 *       "updates_from": "github", "updates_url": "",
 *       "unlicensed": "notify", "betas": "beta_sites",
 *       "client": { "premium_features": [ "export-pdf" ], "premium_off": "PDF export is hidden.", "local_mode": "full" },
 *       "plans": {
 *         "free":   { "name": "Free", "includes": [ "updates" ] },
 *         "yearly": { "name": "Yearly", "term": "+1 year", "sites": 1, "includes": [ "updates", "support" ], "woo_product_id": 0, "price": "49" }
 *       }
 *     }
 *
 * "Support ends" is never read from the file: ending support needs a year's
 * notice and emails every license holder, so it is set by hand.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Import {

	/** The file read from the repo's root. */
	const FILE = 'cielo-license.json';

	public static function init() {
		add_action( 'admin_post_cls_import_product', array( __CLASS__, 'handle' ) );
	}

	/** The transient that carries the imported rows to the settings page, per user. */
	public static function key() {
		return 'cls_import_' . get_current_user_id();
	}

	/** owner/name from a GitHub link (https://github.com/owner/name[/tree/<ref>…]), or owner/name itself. */
	public static function parse_link( $link ) {
		$link = trim( (string) $link );
		if ( preg_match( '#^(?:https?://)?(?:www\.)?github\.com/([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?(?:/tree/([^?\#]+))?/?(?:[?\#].*)?$#i', $link, $m ) ) {
			return array( $m[1] . '/' . $m[2], isset( $m[3] ) ? rawurldecode( $m[3] ) : '' );
		}
		if ( preg_match( '#^([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+)$#', $link, $m ) ) {
			return array( $m[1] . '/' . $m[2], '' );
		}
		return array( '', '' );
	}

	/**
	 * Reads cielo-license.json from a repo.
	 *
	 * @return array|WP_Error The decoded file.
	 */
	public static function fetch( $repo, $ref = '' ) {
		$url     = 'https://api.github.com/repos/' . $repo . '/contents/' . self::FILE . ( '' !== $ref ? '?ref=' . rawurlencode( $ref ) : '' );
		$headers = array(
			'Accept'     => 'application/vnd.github.raw+json',
			'User-Agent' => 'Cielo-License-Server',
		);
		$token   = (string) get_option( 'cls_github_token', '' );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'unreachable', __( 'GitHub could not be reached. Try again in a minute.', 'cielo-license-server' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $code ) {
			return new WP_Error(
				'not_found',
				'' === $token
					/* translators: %s: file name */
					? sprintf( __( 'No %s found. If the repo is private, save a GitHub token (with read access to its contents) on the Client plugins tab, then try again.', 'cielo-license-server' ), self::FILE )
					/* translators: %s: file name */
					: sprintf( __( 'No %s found in that repo, or the saved GitHub token can\'t read it.', 'cielo-license-server' ), self::FILE )
			);
		}
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status */
			return new WP_Error( 'refused', sprintf( __( 'GitHub refused the request (HTTP %d). A GitHub token on the Client plugins tab may help.', 'cielo-license-server' ), $code ) );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		$data = strlen( $body ) <= 65536 ? json_decode( $body, true ) : null;
		if ( ! is_array( $data ) ) {
			/* translators: %s: file name */
			return new WP_Error( 'bad_json', sprintf( __( '%s is not valid JSON.', 'cielo-license-server' ), self::FILE ) );
		}
		return $data;
	}

	/**
	 * Turns the file into a product row and plan rows for the settings form.
	 * The settings form's own Save cleans every field again.
	 *
	 * @return array|WP_Error { slug, product: field => value, plans: [ row, … ] }
	 */
	public static function rows( array $data, $repo ) {
		$slug = isset( $data['slug'] ) && is_string( $data['slug'] ) ? sanitize_key( $data['slug'] ) : '';
		if ( '' === $slug || 'all-access' === $slug ) {
			/* translators: %s: file name */
			return new WP_Error( 'no_slug', sprintf( __( '%s needs a "slug": the plugin slug its licenses are for.', 'cielo-license-server' ), self::FILE ) );
		}
		$text = function ( $key ) use ( $data ) {
			return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? sanitize_text_field( (string) $data[ $key ] ) : '';
		};
		$own_repo = $text( 'repo' );
		$client   = isset( $data['client'] ) && is_array( $data['client'] ) ? $data['client'] : array();
		$product  = array(
			'name'           => '' !== $text( 'name' ) ? $text( 'name' ) : $slug,
			'repo'           => preg_match( '#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $own_repo ) ? $own_repo : $repo,
			'woo_product_id' => absint( $text( 'woo_product_id' ) ),
			'price'          => (string) cls_clean_price( $text( 'price' ) ),
			'free_from'      => $text( 'free_from' ),
			'free_until'     => $text( 'free_until' ),
			'free_expires'   => $text( 'free_expires' ),
			'paid_expires'   => $text( 'paid_expires' ),
			'max_domains'    => '' !== $text( 'sites' ) ? absint( $text( 'sites' ) ) : ( '' !== $text( 'max_domains' ) ? absint( $text( 'max_domains' ) ) : 1 ),
			'buy_url'        => esc_url_raw( $text( 'buy_url' ) ),
			'updates_from'   => cls_clean_updates_from( $text( 'updates_from' ) ),
			'updates_url'    => 0 === strpos( $text( 'updates_url' ), 'https://' ) ? esc_url_raw( $text( 'updates_url' ), array( 'https' ) ) : '',
			'unlicensed'     => cls_clean_unlicensed( $text( 'unlicensed' ) ),
			'betas'          => cls_clean_betas( $text( 'betas' ) ),
			'features'       => cls_clean_features( $text( 'features' ) ),
			'free_features'  => implode( ', ', cls_clean_feature_keys( isset( $data['free_features'] ) ? $data['free_features'] : array() ) ),
			'trial_days'     => CLS_Product_Terms::clean_days( $text( 'trial_days' ) ),
			'grace_days'     => CLS_Product_Terms::clean_days( $text( 'grace_days' ) ),
			'ended'          => CLS_Product_Terms::clean_ended( $text( 'ended' ) ),
			'addon_of'       => sanitize_key( $text( 'addon_of' ) ),
			'usage_terms'    => CLS_Product_Terms::clean_text( isset( $data['usage_terms'] ) ? $data['usage_terms'] : '' ),
			'signed'         => cls_clean_signed( $text( 'signed' ) ),
			'multisite'      => cls_clean_multisite( $text( 'multisite' ) ),
			'premium_features' => implode( ', ', cls_clean_feature_keys( isset( $client['premium_features'] ) ? $client['premium_features'] : array() ) ),
			'premium_off'    => isset( $client['premium_off'] ) && is_scalar( $client['premium_off'] ) ? sanitize_text_field( (string) $client['premium_off'] ) : '',
			'closed_off'     => isset( $client['closed_off'] ) && is_scalar( $client['closed_off'] ) ? sanitize_text_field( (string) $client['closed_off'] ) : '',
			'local_mode'     => cls_clean_local_mode( isset( $client['local_mode'] ) && is_string( $client['local_mode'] ) ? $client['local_mode'] : '' ),
		);
		$plans = array();
		foreach ( isset( $data['plans'] ) && is_array( $data['plans'] ) ? $data['plans'] : array() as $plan_slug => $plan ) {
			$plan_slug = sanitize_key( (string) $plan_slug );
			if ( '' === $plan_slug || ! is_array( $plan ) ) {
				continue;
			}
			$includes = isset( $plan['includes'] ) ? $plan['includes'] : array( 'updates' );
			$sites    = isset( $plan['sites'] ) ? $plan['sites'] : ( isset( $plan['max_domains'] ) ? $plan['max_domains'] : 1 );
			$plans[]  = array(
				'product'        => $slug,
				'plan'           => $plan_slug,
				'name'           => isset( $plan['name'] ) && is_scalar( $plan['name'] ) ? sanitize_text_field( (string) $plan['name'] ) : $plan_slug,
				'woo_product_id' => isset( $plan['woo_product_id'] ) && is_scalar( $plan['woo_product_id'] ) ? absint( $plan['woo_product_id'] ) : 0,
				'price'          => isset( $plan['price'] ) && is_scalar( $plan['price'] ) ? (string) cls_clean_price( $plan['price'] ) : '',
				'term'           => isset( $plan['term'] ) && is_scalar( $plan['term'] ) ? sanitize_text_field( (string) $plan['term'] ) : '',
				'max_domains'    => is_scalar( $sites ) ? absint( $sites ) : 1,
				'includes'       => implode( ', ', cls_clean_includes( is_array( $includes ) ? $includes : (string) $includes ) ),
			);
		}
		return array(
			'slug'    => $slug,
			'repo'    => $repo,
			'product' => $product,
			'plans'   => $plans,
		);
	}

	/**
	 * For a repo without cielo-license.json, as a new plugin's is: a product with the
	 * ID, name and repo from the repo's own name, and the defaults for the rest.
	 *
	 * @param string   $repo  owner/name.
	 * @param WP_Error $error What to say when the repo can't be seen either.
	 * @return array|WP_Error As rows(), with basics => true.
	 */
	private static function basics( $repo, $error ) {
		foreach ( cls_products() as $slug => $product ) {
			if ( 0 === strcasecmp( $product['repo'], $repo ) || strtolower( basename( $repo ) ) === $slug ) {
				/* translators: 1: product name, 2: file name */
				return new WP_Error( 'exists', sprintf( __( '%1$s is a product here already, and its repo has no %2$s to read. Change it on its card; download the file under Licenses > Integrate.', 'cielo-license-server' ), $product['name'], self::FILE ) );
			}
		}
		$token    = (string) get_option( 'cls_github_token', '' );
		$response = wp_remote_get(
			'https://api.github.com/repos/' . $repo,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Cielo-License-Server',
				) + ( '' !== $token ? array( 'Authorization' => 'Bearer ' . $token ) : array() ),
			)
		);
		$info = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $info ) || empty( $info['full_name'] ) || ! is_string( $info['full_name'] ) ) {
			return $error;
		}
		$name = basename( $info['full_name'] );
		$rows = self::rows(
			array(
				'slug' => str_replace( '.', '-', strtolower( $name ) ),
				'name' => ucwords( trim( strtr( $name, '-_.', '   ' ) ) ),
			),
			$info['full_name']
		);
		return is_wp_error( $rows ) ? $rows : $rows + array( 'basics' => true );
	}

	/** admin-post: read the file, keep the rows for the settings page, go back to it. */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_import_product', 'cls_import_nonce' );
		$link             = isset( $_POST['github_link'] ) ? sanitize_text_field( wp_unslash( $_POST['github_link'] ) ) : '';
		list( $repo, $ref ) = self::parse_link( $link );
		$back             = admin_url( 'edit.php?post_type=cielo_license&page=cls-settings&tab=products' );
		if ( '' === $repo ) {
			$result = new WP_Error( 'bad_link', __( 'Paste the GitHub repo address, such as https://github.com/acme/acme-widgets: the account name, then the repo name.', 'cielo-license-server' ) );
		} else {
			$data   = self::fetch( $repo, $ref );
			$result = is_wp_error( $data ) ? $data : self::rows( $data, $repo );
			if ( is_wp_error( $data ) && 'not_found' === $data->get_error_code() && '' === $ref ) {
				$result = self::basics( $repo, $data );
			}
		}
		if ( is_wp_error( $result ) ) {
			set_transient( self::key(), array( 'error' => $result->get_error_message() ), 10 * MINUTE_IN_SECONDS );
		} else {
			set_transient( self::key(), $result, 10 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( add_query_arg( 'imported', 1, $back ) );
		exit;
	}

	/**
	 * For the settings page: the imported rows (once), or null.
	 *
	 * @return array|null
	 */
	public static function take() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads this user's own pending import.
		if ( empty( $_GET['imported'] ) ) {
			return null;
		}
		$rows = get_transient( self::key() );
		delete_transient( self::key() );
		return is_array( $rows ) ? $rows : null;
	}
}
