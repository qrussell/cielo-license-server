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
 *             // The store's License API address first, then fallbacks.
 *             'servers'     => array(
 *                 'https://licenses.example.com/wp-json/cielo-licenses/v1/',
 *                 'https://store.example.com/wp-json/cielo-licenses/v1/',
 *             ),
 *             // From the store's Licenses > Settings > Signing key: key id => public key.
 *             'public_keys' => array( '3f9a0c1d2e4b5a69' => 'base64 public key' ),
 *             'product' => 'acme-widgets',          // The slug in Licenses > Settings.
 *             'file'    => __FILE__,                // Your main plugin file.
 *             'name'    => 'Acme Widgets',
 *             'get_url' => 'https://store.example.com/acme-widgets/license/',
 *             // Optional: a "Buy a license" button that opens the store's checkout.
 *             'buy_button' => true,
 *         )
 *     );
 *
 * and show the box on your settings page with $acme_license->render_box().
 *
 * What it does, following the server's client rules (docs/API.md, "Rules for
 * client plugins"):
 * - Calls the License API address, then each fallback address in order when one
 *   can't be reached (network error, HTTP 5xx or a bad signature); never on a
 *   refusal such as a wrong key.
 * - Accepts only answers signed by the store's built-in public key, for this
 *   site and no more than 24 hours old.
 * - The license server decides where updates come from (its product settings);
 *   the plugin follows the signed answer and decides nothing itself. The
 *   answer's package is either a download link (with package_sha256) or a
 *   pointer: "github:owner/name" (the newest release of that GitHub repo, its
 *   first asset, checked against GitHub's SHA-256 digest) or
 *   "url:https://…/latest.json" (another host: version, package, sha256), with
 *   "#betas" when this site may take betas and release candidates too. Every
 *   download first asks the server again and follows that fresh answer.
 * - Without a saved license it asks the server with no key, at most every 12
 *   hours; the store decides whether such sites see new versions, may update,
 *   or get nothing.
 * - Sends the key, the license email, this site's domain, the product slug
 *   and the installed version, and with the update check a system report
 *   (report()): always whether the plugin is active and licensed and the
 *   WordPress and PHP versions; unless the site's administrator chose "Send
 *   only the minimum" in the License box (one choice for every plugin on the
 *   site that uses this client), also the web server, database, memory limits,
 *   language, multisite, theme, parent theme, the version of this license
 *   code and other active plugins with their versions. No names, emails, users or content. GitHub and other
 *   update hosts get a plain GET with nothing about the site or the license.
 * - Asks the server at most every 12 hours, in WP-Cron (or, where WP-Cron does not
 *   run, once a page has been sent), with a 5-second timeout. No page waits for
 *   it: a page shows the last answer known. Only clicks (Activate, Check now,
 *   Check for updates, Get license, an update) wait, up to 15 seconds an address.
 * - Keeps the last good answer when the server can't be reached, with a notice
 *   in the License box after 30 days; the plugin never switches anything off.
 *   Only the update download needs a valid license.
 * - Treats a copy of the site on another domain as unlicensed until it is
 *   activated there.
 * - Local mode: on a local site (a local domain such as localhost or *.test, on
 *   a private or loopback IP address) that has never reached the store and
 *   whose last call failed, the plugin follows its own "local_mode" setting
 *   ("full" by default, or "free") and the box shows no warnings. The first
 *   signed answer ends it.
 * - The License box follows the store: which buttons it shows (Get license,
 *   Buy a license, or a link to the store's Buy page) and what it says to sites
 *   without a license come from the product's offers in the server's signed
 *   answers (second signature; Cielo License Server releases after 1.4.0). The
 *   free_button / buy_button settings below are used only until such an answer
 *   has arrived, or with an older server.
 * - Get license: one click asks the server for a free license for this site.
 *   The server emails a confirm link; once the owner confirms, the box picks up
 *   the key by itself and activates it. "Buy a license" (optional) opens the
 *   store's checkout and picks up the key the same way once the order is paid.
 *   Both need Cielo License Server 1.3.0 or later.
 *
 * Also replace the text domain "cielo-license-client" with your own.
 *
 * Needs WordPress 5.8+ and PHP 7.4+ (signatures use WordPress's bundled sodium
 * functions). License: GPLv2 or later.
 *
 * @package Cielo_License_Client
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cielo_License_Client {

	/** This client's version (the SDK's, which ships it). */
	const VERSION = '1.2.7';

	/** How long an answer is trusted before the server is asked again. */
	const TTL = 12 * HOUR_IN_SECONDS;

	/** True while an admin's own "check now" runs: the server looks the release up again too. */
	protected $fresh = false;

	/** Whether an update answer was taken in this request (asked now, or by the SDK's batch). */
	protected $taken = false;

	/** True while someone waits for an update they started. */
	protected $clicked = false;

	/** Whether the last call reached no license server. */
	protected $unreachable = false;

	/** @var WP_Error|null Why the last call got no usable answer (no address answered, or the server is busy). */
	protected $no_answer = null;

	/** @var bool|null Whether GitHub or the other host answered when a release was last looked up there; null when it was not asked. */
	protected $source_ok = null;

	/** Seconds one call may take while nobody waits for it (WP-Cron, or after the page was sent). */
	const TIMEOUT = 5;

	/** Seconds one call may take when an administrator clicked and waits for the answer. */
	const TIMEOUT_CLICK = 15;

	/** A scheduled check-in this late means WP-Cron does not run here: check in after the page instead. */
	const CRON_LATE = HOUR_IN_SECONDS;

	/** True once this request's page has been sent, so a check-in may run without anyone waiting. */
	protected static $page_sent = false;

	/** Whether this request is Dashboard > Updates > Check again (force-check), by someone who may update. */
	public static function force_check() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress's own link; it only skips saved answers.
		return is_admin() && ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' );
	}

	/** How far a signed answer's time may be from this site's clock. */
	const MAX_SKEW = DAY_IN_SECONDS;

	/** A new site that never reaches the store works fully for this long, then as "features" says. */
	const WINDOW = 7 * DAY_IN_SECONDS;

	/** After this long without a good answer, the License box shows a notice. */
	const GRACE = 30 * DAY_IN_SECONDS;

	/** How long a Get license request waits for the email link or the payment. */
	const CLAIM_TTL = DAY_IN_SECONDS;

	/** @var array Settings: servers, public_keys, product, file, name, get_url, option, free_button, buy_button, buy_plan. */
	protected $args;

	/** @var string plugin-folder/plugin-file.php */
	protected $basename;

	/**
	 * @param array $args {
	 *     @type string[] $servers     License API addresses, ending in /wp-json/cielo-licenses/v1/:
	 *                                 the store's License API address first, then fallbacks.
	 *                                 ("server" with one address is accepted too.)
	 *     @type array    $public_keys Key id => base64 Ed25519 public key, from the store's
	 *                                 Licenses > Settings > Signing key. Keep the old key
	 *                                 here for a release when the store replaces it.
	 *     @type string $product The product slug, as in the server's Licenses > Settings.
	 *     @type string $file    The plugin's main file (__FILE__ there).
	 *     @type string $name    The plugin's name, for messages.
	 *     @type string $get_url Where people get a key (your sign-up or shop page). Optional.
	 *     @type string $option  Option name for the saved license. Default "<product>_license".
	 *     @type bool   $free_button Show "Get a free license" (default true). Turn it off for
	 *                               products without free licenses.
	 *     @type bool   $buy_button  Show "Buy a license", which opens the store's checkout
	 *                               (default false; needs WooCommerce on the store).
	 *     @type string $buy_plan    The plan "Buy a license" sells (default "paid": the
	 *                               product's first plan sold in WooCommerce).
	 *     @type string $local_mode  "full" (default) or "free": how the plugin behaves in
	 *                               local mode, on a local site that has never reached the
	 *                               store ("free": licensed features off, as without a license).
	 *     @type string[] $premium_features The keys of the features the plugin asks about with
	 *                               allowed(): lower case letters, digits and "-".
	 *     @type string $premium_off One sentence for administrators: what "premium features off"
	 *                               means for this plugin. Shown in the License box while they are off.
	 *     @type string $closed_off  Only for a plugin with no free use, which asks stopped():
	 *                               one sentence for administrators, what "stopped" means for it.
	 *     @type string $features    What sites without a license have when they have not reached the
	 *                               store for WINDOW: "full" (default) or "licensed" (premium
	 *                               features off). The store's answers replace it.
	 *     @type array  $release_keys Key id => base64 Ed25519 public key of the plugin's
	 *                               release key: a zip with a release signature (a
	 *                               "<zip>.sig" GitHub asset, or "signature" in latest.json)
	 *                               installs only if the signature checks out. When the
	 *                               store requires signed releases ("#signed" in its
	 *                               signed package pointer), an unsigned zip is refused.
	 * }
	 */
	public function __construct( array $args ) {
		$this->args     = wp_parse_args(
			$args,
			array(
				'servers'     => array(),
				'server'      => '',
				'public_keys' => array(),
				'release_keys' => array(),
				'product'     => '',
				'file'    => '',
				'name'    => '',
				'get_url' => '',
				'option'  => '',
				'free_button' => true,
				'buy_button'  => false,
				'buy_plan'    => 'paid',
				'local_mode'  => 'full',
				'premium_features' => array(),
				'premium_off' => '',
				'closed_off'  => '',
				'features'    => 'full',
			)
		);
		$this->args['premium_features'] = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'feature_key' ), array_filter( (array) $this->args['premium_features'], 'is_scalar' ) ) ) ) );
		$this->args['premium_off']      = is_scalar( $this->args['premium_off'] ) ? trim( (string) $this->args['premium_off'] ) : '';
		$this->args['closed_off'] = is_scalar( $this->args['closed_off'] ) ? trim( (string) $this->args['closed_off'] ) : '';
		$this->args['features']   = 'licensed' === $this->args['features'] ? 'licensed' : 'full';
		$this->args['local_mode'] = 'free' === $this->args['local_mode'] ? 'free' : 'full';
		$this->args['product'] = sanitize_key( $this->args['product'] );
		if ( '' === $this->args['option'] ) {
			$this->args['option'] = str_replace( '-', '_', $this->args['product'] ) . '_license';
		}
		if ( '' === $this->args['name'] ) {
			$this->args['name'] = $this->args['product'];
		}
		$this->basename = plugin_basename( $this->args['file'] );
		if ( '' !== $this->args['server'] ) {
			array_unshift( $this->args['servers'], $this->args['server'] );
		}

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'add_update' ) );
		add_filter( 'upgrader_pre_download', array( $this, 'download_package' ), 10, 4 );
		add_action( 'in_plugin_update_message-' . $this->basename, array( $this, 'update_message' ), 10, 2 );
		add_action( 'admin_post_' . $this->args['option'], array( $this, 'handle_form' ) );
		add_action( 'wp_ajax_' . $this->args['option'] . '_poll', array( $this, 'ajax_poll' ) );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_' . $this->args['option'] . '_updates', array( $this, 'check_updates' ) );
		add_action( 'admin_notices', array( $this, 'updates_notice' ) );
		add_action( 'admin_notices', array( $this, 'stopped_notice' ) );
		add_action( 'admin_notices', array( $this, 'closing_notice' ) );
		if ( '' !== $this->basename ) {
			add_action( 'deactivate_' . $this->basename, array( $this, 'turned_off' ) );
		}
		add_action( $this->checkin_hook(), array( $this, 'checkin' ) );
	}

	/* ---------- Checking in without holding up a page ---------- */

	/**
	 * Whether this request may call the store on its own: in WP-Cron, on the
	 * command line, or once the page has been sent. While a visitor or an
	 * administrator waits for a page it may not (only a click on Check for
	 * updates, Check now, Check again, Activate or Update does).
	 */
	protected static function may_ask() {
		return self::$page_sent || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || in_array( PHP_SAPI, array( 'cli', 'phpdbg' ), true );
	}

	/** The one-off WP-Cron event that checks in. */
	public function checkin_hook() {
		return $this->args['option'] . '_checkin';
	}

	/**
	 * Has the store asked soon, without this page waiting: by WP-Cron, or, when
	 * an earlier event is more than an hour late because WP-Cron does not run
	 * here, once this page has been sent.
	 */
	protected function check_soon() {
		$due = wp_next_scheduled( $this->checkin_hook() );
		if ( ! $due ) {
			wp_schedule_single_event( time(), $this->checkin_hook() );
		} elseif ( time() - $due > self::CRON_LATE && ! has_action( 'shutdown', array( $this, 'checkin_after_page' ) ) ) {
			add_action( 'shutdown', array( $this, 'checkin_after_page' ), 1000 );
		}
	}

	/** Sends the page, then checks in. */
	public function checkin_after_page() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
		self::$page_sent = true;
		wp_clear_scheduled_hook( $this->checkin_hook() );
		do_action( $this->checkin_hook() ); // Runs checkin(), and the SDK's batch before it.
	}

	/** Asks the store when the last answer has run out, and puts a new version in WordPress's update list. */
	public function checkin() {
		$this->latest();
		$this->refresh_catalog();
		$list = get_site_transient( 'update_plugins' );
		if ( ! is_object( $list ) || empty( $list->checked ) ) {
			return; // WordPress has not looked yet; it asks this client when it does.
		}
		foreach ( array( 'response', 'no_update' ) as $part ) {
			if ( isset( $list->$part ) && is_array( $list->$part ) && isset( $list->$part[ $this->basename ]->id ) && $this->basename === $list->$part[ $this->basename ]->id ) {
				unset( $list->$part[ $this->basename ] ); // Our own earlier entry; add_update() makes the new one.
			}
		}
		set_site_transient( 'update_plugins', $list );
	}

	/** Keeps an update answer: for 12 hours as fresh (a week once the store has closed), and longer as the last one known. */
	protected function keep_answer( $cache, array $data ) {
		set_transient( $cache, $data, $this->closed() ? WEEK_IN_SECONDS : self::TTL );
		set_transient( $cache . '_last', $data, self::GRACE );
	}

	/** The last update answer known, however old, for a page that must not wait for a new one. */
	protected function last_answer( $cache ) {
		$this->check_soon();
		$last = get_transient( $cache . '_last' );
		return is_array( $last ) && $last ? $last : null;
	}

	/** After a call that reached no address: ask again later (see retry_after()). */
	public function not_reached() {
		$license  = $this->get();
		$licensed = '' !== $license['key'] && $this->site() === $license['site'];
		$this->reached( false );
		set_transient( ( $licensed ? 'cls_client_' : 'cls_client_anon_' ) . md5( $this->args['option'] ), array(), $this->retry_after() );
		$this->unreachable = true;
	}

	/**
	 * Seconds until the store is asked again after a call that got no good answer:
	 * an hour. A site that has never reached the store asks 1 hour and 6 hours
	 * after its first try, then every 12 hours. Once the store has closed, a week.
	 */
	protected function retry_after() {
		if ( $this->closed() ) {
			return WEEK_IN_SECONDS;
		}
		$reach = $this->reach();
		if ( $reach['heard'] || ! $reach['failed'] || $this->get()['ok'] ) {
			return HOUR_IN_SECONDS;
		}
		$tried = time() - $reach['failed'];
		if ( $tried < HOUR_IN_SECONDS ) {
			return HOUR_IN_SECONDS;
		}
		return $tried < 6 * HOUR_IN_SECONDS ? max( HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS - $tried ) : self::TTL;
	}

	/* ---------- Check for updates (Plugins page) ---------- */

	/** A "Check for updates" link under the plugin's description on the Plugins page. */
	public function row_meta( $meta, $file ) {
		if ( $file !== $this->basename || ! current_user_can( 'update_plugins' ) ) {
			return $meta;
		}
		$url    = wp_nonce_url( admin_url( 'admin-post.php?action=' . rawurlencode( $this->args['option'] . '_updates' ) ), $this->args['option'] . '_updates' );
		$meta[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for updates', 'cielo-license-client' ) . '</a>';
		return $meta;
	}

	/**
	 * Asks the license server and the release host now (no saved answers), then
	 * has WordPress look again, and goes back to the Plugins page with the result.
	 */
	public function check_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to update plugins.', 'cielo-license-client' ), 403 );
		}
		check_admin_referer( $this->args['option'] . '_updates' );
		$this->fresh       = true;
		$this->unreachable = false;
		$this->source_ok   = null;
		$release           = $this->latest( true );
		$result            = $this->check_result( $release );
		delete_site_transient( 'update_plugins' );
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins(); // Fills the update list again, with this answer.
		}
		$args = array( 'cls_updates' => $this->args['option'] . ':' . $result );
		if ( $release ) {
			$args['cls_version'] = $release['version'];
		}
		wp_safe_redirect( add_query_arg( $args, self_admin_url( 'plugins.php' ) ) );
		exit;
	}

	/**
	 * What Check for updates found, just after latest( true ) asked. "none" (up
	 * to date) only when the store or the release host named the newest version
	 * now; anything else says why that is not known.
	 *
	 * @param array|null $release From latest( true ).
	 * @return string new, locked, held, no_download, none, fail, busy, closed,
	 *                unknown, or the store's update_note.
	 */
	protected function check_result( $release ) {
		if ( $this->unreachable ) {
			return 'fail';
		}
		if ( $this->closed() ) {
			return 'closed';
		}
		$data = $this->answer();
		if ( $release && version_compare( $release['version'], $this->version(), '>' ) ) {
			if ( '' !== $release['package'] ) {
				return 'new';
			}
			if ( $data && ! empty( $data['package'] ) ) {
				return 'no_download'; // This site may have it, but did not find it where the store points.
			}
			return '' !== $this->held_text() ? 'held' : 'locked';
		}
		if ( $this->no_answer ) {
			return 'busy';
		}
		$note = $data && isset( $data['update_note'] ) && is_string( $data['update_note'] ) ? $data['update_note'] : ''; // Server 1.4.11 and later.
		if ( $release && ( $this->source_ok || ( ! empty( $data['new_version'] ) && ! in_array( $note, array( 'stale', 'no_release' ), true ) ) ) ) {
			return 'none';
		}
		if ( in_array( $note, array( 'unknown_product', 'site_blocked', 'not_offered', 'no_source', 'no_release', 'host_down', 'stale' ), true ) ) {
			return $note;
		}
		return false === $this->source_ok ? 'host_down' : 'unknown';
	}

	/** Why Check for updates can't say whether this is the newest version, or '' for another result. */
	protected function not_known_text( $result ) {
		switch ( $result ) {
			case 'busy':
				return __( 'The license server is busy. Please try again in a few minutes.', 'cielo-license-client' );
			case 'closed':
				return $this->closing_text();
			case 'unknown_product':
				/* translators: %s: product ID */
				return sprintf( __( 'The license server has no product with the ID "%s", so it offers no updates for it. If the store is yours, add the product there under Licenses > Settings > Products. Otherwise, please tell the store.', 'cielo-license-client' ), $this->args['product'] );
			case 'site_blocked':
				return $this->status_text( 'site_blocked' );
			case 'not_offered':
				return __( 'The store offers new versions only to sites with a license, and this site has none.', 'cielo-license-client' );
			case 'no_source':
				return __( 'The store has not set where this plugin\'s updates come from. If the store is yours, fill in the GitHub repo (or the other host\'s address) on the product\'s card under Licenses > Settings > Products. Otherwise, please tell the store.', 'cielo-license-client' );
			case 'no_release':
				return __( 'The license server found no release where this plugin\'s updates come from. If the store is yours, check the GitHub repo (or the other host\'s address) on the product\'s card, that a release is published there and, for a private repo, the GitHub token. Otherwise, please tell the store.', 'cielo-license-client' );
			case 'host_down':
			case 'stale':
				return __( 'GitHub, or the other host the updates come from, gave no answer just now. Please try again later. If the store is yours and this keeps happening, add a GitHub token under Licenses > Settings > Client plugins.', 'cielo-license-client' );
			case 'unknown':
				return __( 'The license server did not name any version. Please ask the store.', 'cielo-license-client' );
		}
		return '';
	}

	/** The result of Check for updates, on the Plugins page. */
	public function updates_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only picks a notice after a redirect; nothing is changed.
		$got = isset( $_GET['cls_updates'] ) ? sanitize_text_field( wp_unslash( $_GET['cls_updates'] ) ) : '';
		$ver = isset( $_GET['cls_version'] ) ? sanitize_text_field( wp_unslash( $_GET['cls_version'] ) ) : '';
		// phpcs:enable
		$parts = explode( ':', $got );
		if ( 2 !== count( $parts ) || $parts[0] !== $this->args['option'] || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$name = $this->args['name'];
		$ver  = preg_replace( '/[^0-9A-Za-z.\-+]/', '', $ver );
		if ( 'new' === $parts[1] ) {
			/* translators: 1: plugin name, 2: version */
			$text  = sprintf( __( '%1$s %2$s is available. Update it below.', 'cielo-license-client' ), $name, $ver );
			$class = 'notice-warning';
		} elseif ( 'locked' === $parts[1] ) {
			/* translators: 1: plugin name, 2: version */
			$text  = sprintf( __( '%1$s %2$s is available, but this site needs a license to download it.', 'cielo-license-client' ), $name, $ver );
			$class = 'notice-warning';
		} elseif ( 'held' === $parts[1] ) {
			/* translators: 1: plugin name, 2: version */
			$text  = sprintf( __( '%1$s %2$s is out, but the store is holding it back: its file was replaced after it was published. The update comes once the store has published a new version.', 'cielo-license-client' ), $name, $ver );
			$class = 'notice-warning';
		} elseif ( 'no_download' === $parts[1] ) {
			/* translators: 1: plugin name, 2: version */
			$text  = sprintf( __( '%1$s %2$s is out, but this site could not find it where the store publishes it (GitHub or another host). Please try again later.', 'cielo-license-client' ), $name, $ver );
			$class = 'notice-warning';
		} elseif ( '' !== $this->not_known_text( $parts[1] ) ) {
			/* translators: 1: plugin name, 2: installed version, 3: the reason, one or more sentences */
			$text  = sprintf( __( 'Could not tell whether %1$s %2$s is the newest version. %3$s', 'cielo-license-client' ), $name, $this->version(), $this->not_known_text( $parts[1] ) );
			$class = 'notice-warning';
		} elseif ( 'none' === $parts[1] ) {
			/* translators: 1: plugin name, 2: version */
			$text  = sprintf( __( '%1$s is up to date (version %2$s).', 'cielo-license-client' ), $name, $this->version() );
			$class = 'notice-success';
		} else {
			/* translators: %s: plugin name */
			$text  = sprintf( __( 'Could not check for %s updates: the license server or the release host did not answer. Please try again later.', 'cielo-license-client' ), $name );
			$class = 'notice-error';
		}
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/* ---------- The saved license ---------- */

	/**
	 * The saved license: email, key, status (the server's last answer), expires
	 * ("lifetime" or Y-m-d), site (the domain it was activated for), checked
	 * (time of the last answer), ok (time of the last signed answer), notice (an
	 * announced end of support), new_version, plan (the license's plan slug, such
	 * as free, lifetime or yearly) and includes (what it unlocks: updates,
	 * templates, addons). While a Get license request waits, claim holds it:
	 * id, token, kind (free or buy), email, at.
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
				'ok'          => 0,
				'notice'      => '',
				'new_version' => '',
				'plan'        => '',
				'includes'    => array(),
				'claim'       => array(),
				'held_by'     => '',
				'staging'     => '',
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

	/**
	 * The main site of this multisite network when the plugin is network-activated
	 * (the store may count the whole network as one site), or ''.
	 */
	public function network() {
		if ( ! is_multisite() || '' === $this->basename ) {
			return '';
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( $this->basename ) ) {
			return '';
		}
		$main = wp_parse_url( network_home_url() );
		$host = strtolower( isset( $main['host'] ) ? $main['host'] : '' );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host . ( ! empty( $main['port'] ) ? ':' . (int) $main['port'] : '' );
	}

	/**
	 * Whether this site's license includes something: "updates", "templates" or
	 * "addons" (the store's plan decides). From the last signed answer, no request.
	 * Unlock licensed templates or add-ons only when this is true.
	 */
	public function includes( $type ) {
		return $this->is_active() && in_array( $type, (array) $this->get()['includes'], true );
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
	 * The store's moves to another address, oldest first, from its signed terms:
	 * url, at (from when), keys (its public keys, when they are others) and old
	 * (the id of the key that signed the announcement).
	 */
	protected function moves() {
		$saved = get_option( $this->args['option'] . '_moves' );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * The public key with this id, for an answer signed at $ts, or ''. The
	 * plugin's own keys, and those of a server the store has moved to, vouched for
	 * by the store's signature. From the day of a move to a server with another
	 * key, the key it replaces no longer signs answers.
	 */
	protected function public_key( $kid, $ts ) {
		$keys = $this->args['public_keys'];
		foreach ( $this->moves() as $move ) {
			if ( $move['at'] <= $ts && $move['at'] <= time() && $move['keys'] ) {
				unset( $keys[ $move['old'] ] );
				$keys = $move['keys'] + $keys;
			}
		}
		return isset( $keys[ $kid ] ) ? (string) $keys[ $kid ] : '';
	}

	/**
	 * License API addresses to try, in order: those in the store's signed terms (its
	 * server, then its backups), then the plugin's own, which are always kept as a
	 * last resort. Filter for the plugin's own: "<option>_servers".
	 */
	protected function servers() {
		$servers = (array) apply_filters( $this->args['option'] . '_servers', $this->args['servers'] );
		$terms   = $this->terms();
		$servers = array_merge( isset( $terms['servers'] ) ? $terms['servers'] : array(), $servers );
		foreach ( $this->moves() as $move ) {
			if ( $move['at'] <= time() ) {
				array_unshift( $servers, $move['url'] ); // The store has moved: its new address first, the old ones after it.
			}
		}
		return array_values( array_unique( array_map( 'trailingslashit', array_filter( array_map( 'esc_url_raw', array_map( 'strval', $servers ) ) ) ) ) );
	}

	/**
	 * Calls the server: activate, deactivate, verify or update. Tries each address
	 * in turn while one can't be reached or answers with a bad signature.
	 *
	 * @return array|WP_Error The signed answer (always has "status"), or WP_Error
	 *                        when no address gave a good answer.
	 */
	public function request( $action, array $license, array $extra = array() ) {
		// Activate and deactivate are always clicks; an update check is one only when asked for.
		$timeout = 'update' !== $action || $this->fresh || $this->clicked ? self::TIMEOUT_CLICK : self::TIMEOUT;
		$error = new WP_Error( 'license_server', __( 'The license server did not answer. Please try again later.', 'cielo-license-client' ) );
		foreach ( $this->servers() as $server ) {
			$response = wp_remote_post(
				$server . $action,
				array(
					'timeout' => $timeout,
					'headers' => array(
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json',
					),
					'body'    => wp_json_encode(
						array_merge(
							$extra,
							array(
								'license_key' => $license['key'],
								'email'       => $license['email'],
								'domain'      => $this->site(),
								'plugin'      => $this->args['product'],
								'version'     => $this->version(),
							),
							'' !== $this->network() ? array( 'network' => $this->network() ) : array(),
							'update' === $action ? array( 'report' => $this->report() ) : array(),
							'update' === $action && 'full' === self::report_level() ? array( 'sdk' => $this->sdk_version() ) : array(),
							'update' === $action && $this->fresh ? array( 'fresh' => 1 ) : array()
						)
					),
				)
			);
			if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) >= 500 ) {
				continue; // Can't be reached: try the next address.
			}
			$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $data ) || empty( $data['status'] ) || ! $this->signed( $action, $data ) ) {
				continue; // Not an answer from our store: treat it like an unreachable server.
			}
			$this->keep_offers( $action, $data );
			$this->reached( true );
			$this->unreachable = false;
			$this->no_answer   = null;
			if ( 'rate_limited' === $data['status'] ) {
				$this->no_answer = new WP_Error( 'license_rate_limited', __( 'The license server is busy. Please try again in a few minutes.', 'cielo-license-client' ) );
				return $this->no_answer;
			}
			return $data;
		}
		$this->reached( false );
		$this->unreachable = true;
		$this->no_answer   = $error;
		return $error;
	}

	/**
	 * Remembers whether the store answered: the time of the first signed answer
	 * ever (heard), and since when no address answers (failed, cleared by the
	 * next signed answer). Written only when one of them changes. Local mode uses it.
	 */
	protected function reached( $ok ) {
		$reach = $this->reach();
		$new   = $reach;
		if ( $ok ) {
			$new['heard']  = $reach['heard'] ? $reach['heard'] : time();
			$new['failed'] = 0;
		} elseif ( ! $reach['failed'] ) {
			$new['failed'] = time();
		}
		if ( $new !== $reach ) {
			update_option( $this->args['option'] . '_reach', $new, false );
		}
	}

	/** @return array { heard: int, failed: int } Times, 0 when not yet. */
	protected function reach() {
		$saved = get_option( $this->args['option'] . '_reach' );
		return array(
			'heard'  => is_array( $saved ) && ! empty( $saved['heard'] ) ? (int) $saved['heard'] : 0,
			'failed' => is_array( $saved ) && ! empty( $saved['failed'] ) ? (int) $saved['failed'] : 0,
		);
	}

	/**
	 * Whether this site is a local site: a local domain (localhost, an IP address,
	 * or a name ending in .localhost, .local, .test, .example, .invalid, .lan,
	 * .internal or .home.arpa) on a private or loopback IP address. Filter:
	 * "<option>_is_local".
	 */
	public function is_local_site() {
		$host  = trim( preg_replace( '/:\d+$/', '', $this->site() ), '[]' );
		$local = '' !== $host && ( 'localhost' === $host || filter_var( $host, FILTER_VALIDATE_IP ) || preg_match( '/\.(localhost|local|test|example|invalid|lan|internal|home\.arpa)$/', $host ) );
		if ( $local ) {
			$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : '';
			if ( '' === $ip && isset( $_SERVER['SERVER_ADDR'] ) && filter_var( wp_unslash( $_SERVER['SERVER_ADDR'] ), FILTER_VALIDATE_IP ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked as an IP address.
				$ip = (string) wp_unslash( $_SERVER['SERVER_ADDR'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked as an IP address.
			}
			if ( '' === $ip ) {
				$found = gethostbyname( $host );
				$ip    = filter_var( $found, FILTER_VALIDATE_IP ) ? $found : '';
			}
			// Private (10/8, 172.16/12, 192.168/16, fc00::/7) or reserved (127/8, ::1, 169.254/16…).
			$local = '' !== $ip && ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return (bool) apply_filters( $this->args['option'] . '_is_local', (bool) $local, $host );
	}

	/**
	 * Local mode: a local site (is_local_site()) whose last call could not reach
	 * the store, and that has never had a signed answer from it. The plugin then
	 * follows its own local_mode setting ("full" or "free") and the License box
	 * shows no warnings. Any signed answer ends local mode for good: from then on
	 * the store's settings apply, as on any site.
	 *
	 * @return string "" when not in local mode, else "full" or "free".
	 */
	public function local_mode() {
		$reach = $this->reach();
		if ( $reach['heard'] || ! $reach['failed'] || $this->get()['ok'] || ! $this->is_local_site() ) {
			return '';
		}
		return $this->args['local_mode'];
	}

	/**
	 * Whether an answer carries a good signature: by a built-in key, for this
	 * call, this site and this plugin, and made within a day of this site's clock.
	 */
	public function signed( $action, array $data, $version = 1 ) {
		$key = 1 === $version ? 'signature' : 'signature' . $version;
		$sig = isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? $data[ $key ] : array();
		$kid = isset( $sig['kid'] ) ? (string) $sig['kid'] : '';
		$b64 = '' === $kid ? '' : $this->public_key( $kid, isset( $sig['ts'] ) ? (int) $sig['ts'] : 0 );
		if ( '' === $b64 || empty( $sig['sig'] ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}
		$site = isset( $sig['site'] ) ? (string) $sig['site'] : '';
		$ts   = isset( $sig['ts'] ) ? (int) $sig['ts'] : 0;
		if ( $site !== $this->site() || abs( time() - $ts ) > self::MAX_SKEW ) {
			return false;
		}
		$fields = array( 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes' );
		if ( $version >= 2 ) {
			array_push( $fields, 'offers', 'unlicensed', 'buy_url', 'features' );
		}
		if ( $version >= 3 ) {
			$fields[] = 'terms';
		}
		$lines = array( 'cls-sig-v' . (int) $version, $action, $site, $this->args['product'] );
		foreach ( $fields as $field ) {
			$lines[] = isset( $data[ $field ] ) && is_scalar( $data[ $field ] ) ? (string) $data[ $field ] : '';
		}
		$lines[] = (string) $ts;
		$signature = base64_decode( (string) $sig['sig'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A signature, not code.
		$public    = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
		if ( false === $signature || false === $public || 64 !== strlen( $signature ) || 32 !== strlen( $public ) ) {
			return false;
		}
		try {
			return sodium_crypto_sign_verify_detached( $signature, implode( "\n", $lines ), $public );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Keeps the product's offers from an answer whose second signature checks
	 * out (servers up to 1.4.0 send none: then nothing changes). Kept in their
	 * own option, apart from the saved license, and used by the License box.
	 */
	protected function keep_offers( $action, array $data ) {
		if ( ! isset( $data['offers'], $data['unlicensed'] ) || ! $this->signed( $action, $data, 2 ) ) {
			return;
		}
		$offers  = array_values( array_intersect( array( 'free', 'buy' ), array_map( 'trim', explode( ',', (string) $data['offers'] ) ) ) );
		$buy_url = isset( $data['buy_url'] ) ? esc_url_raw( (string) $data['buy_url'], array( 'https', 'http' ) ) : '';
		$kept    = array(
			'offers'     => $offers,
			'unlicensed' => in_array( $data['unlicensed'], array( 'nothing', 'notify', 'update' ), true ) ? (string) $data['unlicensed'] : 'nothing',
			'buy_url'    => $buy_url,
			'features'   => isset( $data['features'] ) && 'licensed' === $data['features'] ? 'licensed' : 'full',
		);
		if ( get_option( $this->args['option'] . '_offers' ) !== $kept ) {
			update_option( $this->args['option'] . '_offers', $kept, false );
		}
		$this->keep_terms( $action, $data );
	}

	/**
	 * Keeps the product's terms from an answer whose third signature checks out
	 * (servers before 1.4.7 send none). An answer without them, or one signed
	 * before the terms already kept, changes nothing.
	 */
	protected function keep_terms( $action, array $data ) {
		if ( ! isset( $data['terms'] ) || ! is_string( $data['terms'] ) || ! $this->signed( $action, $data, 3 ) ) {
			return;
		}
		$got = json_decode( $data['terms'], true );
		if ( ! is_array( $got ) ) {
			return;
		}
		$kept  = $this->terms();
		$terms = array(
			'features'   => isset( $got['features'] ) && 'licensed' === $got['features'] ? 'licensed' : 'full',
			'free'       => array_values( array_filter( array_map( array( __CLASS__, 'feature_key' ), array_filter( isset( $got['free'] ) ? (array) $got['free'] : array(), 'is_scalar' ) ) ) ),
			'trial_ends' => isset( $got['trial_ends'] ) && is_numeric( $got['trial_ends'] ) ? max( 0, (int) $got['trial_ends'] ) : 0,
			'grace'      => isset( $got['grace'] ) && is_numeric( $got['grace'] ) ? min( 365, max( 0, (int) $got['grace'] ) ) : 0,
			'ended'      => isset( $got['ended'] ) && in_array( $got['ended'], array( 'full', 'stop' ), true ) ? $got['ended'] : 'same',
			'text'       => isset( $got['text'] ) && is_scalar( $got['text'] ) ? sanitize_textarea_field( (string) $got['text'] ) : '',
			'closing'    => null,
			'plans'      => array(),
			'addons'     => array(),
			'library'    => isset( $got['library'] ) && is_string( $got['library'] ) ? substr( sanitize_key( $got['library'] ), 0, 40 ) : '',
			'servers'    => array_values( array_filter( array_map( array( __CLASS__, 'https_url' ), isset( $got['servers'] ) && is_array( $got['servers'] ) ? array_slice( $got['servers'], 0, 6 ) : array() ) ) ),
			'account'    => isset( $got['account'] ) && is_string( $got['account'] ) ? esc_url_raw( $got['account'], array( 'https' ) ) : '',
		);
		foreach ( isset( $got['plans'] ) && is_array( $got['plans'] ) ? array_slice( $got['plans'], 0, 10 ) : array() as $plan ) {
			if ( isset( $plan['id'], $plan['name'], $plan['price'] ) && is_string( $plan['id'] ) && is_string( $plan['name'] ) && is_string( $plan['price'] ) && '' !== sanitize_key( $plan['id'] ) ) {
				$terms['plans'][] = array(
					'id'       => sanitize_key( $plan['id'] ),
					'name'     => sanitize_text_field( $plan['name'] ),
					'price'    => sanitize_text_field( $plan['price'] ),
					'sites'    => isset( $plan['sites'] ) && is_numeric( $plan['sites'] ) ? max( 0, (int) $plan['sites'] ) : 0,
					'includes' => array_values( array_filter( array_map( 'sanitize_key', array_filter( isset( $plan['includes'] ) ? (array) $plan['includes'] : array(), 'is_string' ) ) ) ),
				);
			}
		}
		foreach ( isset( $got['addons'] ) && is_array( $got['addons'] ) ? array_slice( $got['addons'], 0, 20 ) : array() as $addon ) {
			if ( isset( $addon['id'], $addon['name'], $addon['url'] ) && is_string( $addon['id'] ) && is_string( $addon['name'] ) && is_string( $addon['url'] ) && '' !== esc_url_raw( $addon['url'], array( 'https', 'http' ) ) ) {
				$terms['addons'][] = array(
					'id'    => sanitize_key( $addon['id'] ),
					'name'  => sanitize_text_field( $addon['name'] ),
					'price' => isset( $addon['price'] ) && is_string( $addon['price'] ) ? sanitize_text_field( $addon['price'] ) : '',
					'url'   => esc_url_raw( $addon['url'], array( 'https', 'http' ) ),
				);
			}
		}
		if ( isset( $got['closing']['at'] ) && is_numeric( $got['closing']['at'] ) && (int) $got['closing']['at'] > 0 ) {
			$terms['closing'] = array(
				'at'    => (int) $got['closing']['at'],
				'state' => isset( $got['closing']['state'] ) && 'unusable' === $got['closing']['state'] ? 'unusable' : 'usable',
				'text'  => isset( $got['closing']['text'] ) && is_scalar( $got['closing']['text'] ) ? sanitize_textarea_field( (string) $got['closing']['text'] ) : '',
			);
		}
		$ts    = (int) $data['signature3']['ts'];
		if ( $kept && $ts < $kept['ts'] ) {
			return; // An older answer, sent again.
		}
		$this->keep_move( isset( $got['successor'] ) && is_array( $got['successor'] ) ? $got['successor'] : null, (string) $data['signature3']['kid'] );
		if ( ! $kept || array_merge( $kept, $terms ) !== $kept ) {
			update_option( $this->args['option'] . '_terms', array_merge( $terms, array( 'ts' => $ts ) ), false );
		}
	}

	/** An https address, or "". */
	protected static function https_url( $url ) {
		return is_string( $url ) ? esc_url_raw( $url, array( 'https' ) ) : '';
	}

	/**
	 * Remembers where the store moves to, apart from the terms: the new server's own
	 * answers don't repeat it. A move that has not happened yet is forgotten when
	 * the store no longer announces it.
	 *
	 * @param array|null $next The terms' successor: url, at, keys.
	 * @param string     $kid  The id of the key that signed them.
	 */
	protected function keep_move( $next, $kid ) {
		$moves = $this->moves();
		$url   = isset( $next['url'] ) && is_string( $next['url'] ) ? esc_url_raw( $next['url'], array( 'https' ) ) : '';
		$url   = '' === $url ? '' : trailingslashit( $url );
		$at    = isset( $next['at'] ) && is_numeric( $next['at'] ) ? (int) $next['at'] : 0;
		$keys  = array();
		foreach ( isset( $next['keys'] ) && is_array( $next['keys'] ) ? $next['keys'] : array() as $id => $key ) {
			$raw = is_string( $key ) ? base64_decode( $key, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
			if ( false !== $raw && 32 === strlen( $raw ) && substr( hash( 'sha256', $raw ), 0, 16 ) === (string) $id ) {
				$keys[ (string) $id ] = $key;
			}
		}
		$new = array();
		foreach ( $moves as $move ) {
			if ( $move['at'] <= time() && $move['url'] !== $url ) {
				$new[] = $move;
			} elseif ( $move['url'] === $url && $move['at'] <= time() ) {
				$kid = $move['old']; // Already moved there; only the day or keys may differ.
			}
		}
		if ( '' !== $url && $at > 0 ) {
			$new[] = array(
				'url'  => $url,
				'at'   => $at,
				'keys' => $keys,
				'old'  => $kid,
			);
		}
		$new = array_slice( $new, -5 );
		if ( $new !== $moves ) {
			update_option( $this->args['option'] . '_moves', $new, false );
		}
	}

	/** The store's announced closing (at, state, text), whether it has happened or not, or null. */
	public function closing() {
		$terms = $this->terms();
		return $terms && ! empty( $terms['closing'] ) ? $terms['closing'] : null;
	}

	/** Whether the store has closed for this product: it stays in its final state until a new signed answer. */
	public function closed() {
		$closing = $this->closing();
		return $closing && $closing['at'] <= time();
	}

	/** What the closing means for this site, in words, or ''. */
	public function closing_text() {
		$closing = $this->closing();
		if ( ! $closing ) {
			return '';
		}
		$day = wp_date( 'Y-m-d', $closing['at'] );
		$off = '' !== $this->args['closed_off'];
		if ( $closing['at'] > time() ) {
			/* translators: 1: plugin name, 2: date */
			$text = sprintf( __( 'The license server closes for %1$s on %2$s.', 'cielo-license-client' ), $this->args['name'], $day ) . ' ';
			if ( 'usable' === $closing['state'] ) {
				$text .= __( 'Everything keeps working on this site after that, without updates.', 'cielo-license-client' );
			} else {
				$text .= $off ? __( 'The plugin stops on this site that day.', 'cielo-license-client' ) . ' ' . $this->args['closed_off'] : __( 'The plugin keeps working after that, without its premium features and without updates.', 'cielo-license-client' );
			}
		} else {
			/* translators: 1: plugin name, 2: date */
			$text = sprintf( __( 'The license server closed for %1$s on %2$s.', 'cielo-license-client' ), $this->args['name'], $day ) . ' ';
			if ( 'usable' === $closing['state'] ) {
				$text .= __( 'Everything keeps working on this site, without updates. No license is needed.', 'cielo-license-client' );
			} else {
				$text .= $off ? __( 'The plugin has stopped on this site.', 'cielo-license-client' ) . ' ' . $this->args['closed_off'] : __( 'The plugin keeps working without its premium features and without updates.', 'cielo-license-client' );
			}
		}
		return trim( $text . ' ' . $closing['text'] );
	}

	/** Before a closing that turns something off: a notice on the Dashboard and Plugins screens, for administrators. */
	public function closing_notice() {
		$closing = $this->closing();
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $closing && 'unusable' === $closing['state'] && ! $this->closed() && $screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $this->closing_text() ) . '</p></div>';
		}
	}

	/** @return array|null The product's terms from the store: features, free, trial_ends, grace, ended, text, closing, plans, account, ts. */
	protected function terms() {
		$kept = get_option( $this->args['option'] . '_terms' );
		return is_array( $kept ) && isset( $kept['features'], $kept['free'], $kept['trial_ends'], $kept['ended'], $kept['text'], $kept['ts'] ) ? $kept : null;
	}

	/** The store's usage terms for this product, or ''. */
	public function usage_terms() {
		$terms = $this->terms();
		return $terms ? $terms['text'] : '';
	}

	/** The plans on sale, as the store last sent them: [ { id, name, price (words), sites (0 = no limit), includes } ]. */
	public function plans() {
		$terms = $this->terms();
		return $terms && ! empty( $terms['plans'] ) && ! $this->closed() ? $terms['plans'] : array();
	}

	/** The store's page where a customer manages licenses and subscriptions, or ''. */
	public function account_url() {
		$terms = $this->terms();
		return $terms && ! empty( $terms['account'] ) ? $terms['account'] : '';
	}

	/** Until when an ended license's premium features keep working (Unix time), or 0 when the store gives no such days. */
	public function grace_ends() {
		$terms   = $this->terms();
		$expires = (string) $this->get()['expires'];
		return $terms && ! empty( $terms['grace'] ) && preg_match( '/^\d{4}-\d\d-\d\d$/', $expires ) ? strtotime( $expires . ' 23:59:59 UTC' ) + $terms['grace'] * DAY_IN_SECONDS : 0;
	}

	/** When this site's free trial ends or ended (Unix time), or 0 when there is none. */
	public function trial_ends() {
		$terms = $this->terms();
		return $terms ? $terms['trial_ends'] : 0;
	}

	/**
	 * Where this site stands, from saved answers only (no request):
	 * closed (the store has closed: closing() says how the plugin stays), local (local mode), licensed, trial, grace (its license ended, the store's grace days run), ended (its license ended),
	 * trial_ended, new (no answer yet, first 7 days), unreached (no answer in 7
	 * days) or unlicensed.
	 */
	public function state() {
		if ( $this->closed() ) {
			return 'closed';
		}
		if ( '' !== $this->local_mode() ) {
			return 'local';
		}
		if ( $this->is_active() ) {
			return 'licensed';
		}
		$trial = $this->trial_ends();
		if ( $trial > time() ) {
			return 'trial';
		}
		$license = $this->get();
		if ( '' !== $license['key'] && $this->site() === $license['site'] && in_array( $license['status'], array( 'valid', 'expired' ), true ) ) {
			return $this->grace_ends() > time() ? 'grace' : 'ended'; // "valid" with a past end date, or the store said so.
		}
		if ( $trial ) {
			return 'trial_ended';
		}
		$reach = $this->reach();
		if ( ! $reach['heard'] && ! $license['ok'] && ! $this->terms() && ! is_array( get_option( $this->args['option'] . '_offers' ) ) ) {
			return $reach['failed'] && time() - $reach['failed'] > self::WINDOW && ! $this->is_local_site() ? 'unreached' : 'new';
		}
		return 'unlicensed';
	}

	/**
	 * What the plugin may do here now, apart from what a license unlocks: "full",
	 * "licensed" (premium features need a license), "off" (they are off for
	 * everyone) or "stop".
	 */
	protected function rule() {
		$state = $this->state();
		if ( 'closed' === $state ) {
			return 'usable' === $this->closing()['state'] ? 'full' : ( '' !== $this->args['closed_off'] ? 'stop' : 'off' );
		}
		if ( 'local' === $state ) {
			return 'free' === $this->local_mode() ? 'licensed' : 'full';
		}
		if ( 'unreached' === $state ) {
			return $this->args['features'];
		}
		$terms    = $this->terms();
		$features = $terms ? $terms['features'] : $this->offers()['features'];
		if ( 'licensed' !== $features || in_array( $state, array( 'trial', 'new', 'grace' ), true ) ) {
			return 'full';
		}
		if ( $terms && in_array( $state, array( 'ended', 'trial_ended' ), true ) && 'same' !== $terms['ended'] ) {
			return $terms['ended'];
		}
		return 'licensed';
	}

	/**
	 * Whether the whole plugin must stop here: its license or trial has ended and the
	 * store's terms say it then stops, or the store has closed that way, and the plugin has declared what that means
	 * (closed_off). Always false for a plugin that did not: its premium features
	 * turn off instead. Reads saved answers only; no request.
	 */
	public function stopped() {
		return '' !== $this->args['closed_off'] && 'stop' === $this->rule();
	}

	/** On every admin screen while the plugin is stopped: why, and where to go. */
	public function stopped_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->stopped() ) {
			return;
		}
		if ( $this->closed() ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $this->closing_text() ) . '</p></div>';
			return;
		}
		/* translators: %s: plugin name */
		echo '<div class="notice notice-error"><p><strong>' . esc_html( sprintf( __( '%s has stopped on this site.', 'cielo-license-client' ), $this->args['name'] ) ) . '</strong> ' . esc_html( $this->args['closed_off'] ) . ' ' . esc_html__( 'Add a license to use it again.', 'cielo-license-client' ) . '</p></div>';
	}

	/**
	 * What the License box offers: the store's last signed offers, or the
	 * plugin's own settings until the store has sent some.
	 *
	 * @return array { free: bool, buy: bool, buy_url: string, unlicensed: string ('' = unknown), features: full|licensed }
	 */
	public function offers() {
		$kept = get_option( $this->args['option'] . '_offers' );
		if ( $this->closed() ) { // Nothing is given out any more, also when the last answer came before that day.
			$kept = array( 'offers' => array(), 'unlicensed' => 'nothing' );
		}
		if ( is_array( $kept ) && isset( $kept['offers'], $kept['unlicensed'] ) ) {
			return array(
				'free'       => in_array( 'free', (array) $kept['offers'], true ),
				'buy'        => in_array( 'buy', (array) $kept['offers'], true ),
				'buy_url'    => isset( $kept['buy_url'] ) ? (string) $kept['buy_url'] : '',
				'unlicensed' => (string) $kept['unlicensed'],
				'features'   => isset( $kept['features'] ) ? (string) $kept['features'] : 'full',
			);
		}
		return array(
			'free'       => (bool) $this->args['free_button'],
			'buy'        => (bool) $this->args['buy_button'],
			'buy_url'    => '',
			'unlicensed' => '',
			'features'   => 'full',
		);
	}

	/**
	 * Whether the plugin's licensed features may run here. Until the store says
	 * otherwise they always may: a plugin that has never heard from the store, or
	 * whose product is set to "Features without a license: Work fully", works
	 * fully without a license. Once the store's signed answer says "Need a
	 * license", they need a valid license here (and, with $type, one whose plan
	 * includes it, such as "addons"). Reads saved answers only; no request.
	 * Like the rest of the saved answer, the store's last word stays in force
	 * while it can't be reached. In local mode (see local_mode()) the plugin's own
	 * local_mode setting decides instead: "full", or "free" (as without a license).
	 * During the store's free trial they may run too, and for the store's grace days
	 * after a license ends; once a license or trial has
	 * ended, the store's terms say whether they still do. A public site that has not
	 * reached the store in its first 7 days follows the plugin's own "features".
	 *
	 * @param string $type Optional: what the license's plan must include.
	 */
	public function features_unlocked( $type = '' ) {
		$rule = $this->rule();
		if ( '' !== $type && 'grace' === $this->state() && 'licensed' === $this->terms()['features'] ) {
			return in_array( $type, (array) $this->get()['includes'], true ); // What the ended license's plan had, no more.
		}
		if ( 'full' === $rule || 'off' === $rule || $this->closed() ) {
			return 'full' === $rule;
		}
		return '' === $type ? $this->is_active() : $this->includes( $type );
	}

	/** A premium feature's key as written in premium_features: lower case letters, digits and "-". */
	public static function feature_key( $feature ) {
		return trim( preg_replace( '/[^a-z0-9\-]+/', '-', strtolower( trim( (string) $feature ) ) ), '-' );
	}

	/** @return string[] The premium features the plugin declares in cielo-license.json. */
	public function premium_features() {
		return $this->args['premium_features'];
	}

	/**
	 * Whether one premium feature may run here now, from saved answers only (no
	 * request, so ask every time instead of keeping the result). The same rules as
	 * features_unlocked(): yes until the store says the product's features need a
	 * license, then only with a valid license here, during the free trial, or when
	 * the store leaves this feature free. A feature named after something
	 * plans include ("templates" or "addons") also needs a plan that includes it.
	 *
	 * @param string $feature A key from premium_features in cielo-license.json.
	 */
	public function allowed( $feature ) {
		$key = self::feature_key( $feature );
		if ( ! in_array( $key, $this->args['premium_features'], true ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'The premium feature "%1$s" of %2$s is not in premium_features in cielo-license.json.', (string) $feature, $this->args['product'] ) ), '1.2.4' );
		}
		$terms = $this->terms();
		if ( $terms && in_array( $key, $terms['free'], true ) && ! $this->stopped() && ! $this->closed() ) {
			return true;
		}
		return $this->features_unlocked( in_array( $key, array( 'templates', 'addons' ), true ) ? $key : '' );
	}

	/* ---------- The store's library: templates, content and add-ons ---------- */

	/** Add-ons the store sells for this plugin as products of their own: [ { id, name, price (words or ""), url } ]. */
	public function addons() {
		$terms = $this->terms();
		return $terms && ! empty( $terms['addons'] ) && ! $this->closed() ? $terms['addons'] : array();
	}

	/**
	 * The library items this site may have, by their ID: slug, kind (template,
	 * content or addon), title, version, size, sha256, needs (lowest version of this
	 * plugin, or ""), installed (the version here, or ""), update (a newer one than
	 * here is offered) and fits (this plugin's version is high enough).
	 *
	 * Reads the saved list, which the regular check keeps current; no request.
	 *
	 * @param bool $fresh Ask the store now: only for a click, or in WP-Cron.
	 */
	public function catalog( $fresh = false ) {
		if ( $fresh ) {
			$this->ask_catalog();
		}
		$saved = get_option( $this->args['option'] . '_items' );
		$here  = $this->installed_items();
		$out   = array();
		foreach ( is_array( $saved ) && isset( $saved['items'] ) && ! $this->closed() ? (array) $saved['items'] : array() as $slug => $item ) {
			$item['installed'] = isset( $here[ $slug ] ) ? $here[ $slug ]['version'] : '';
			$item['update']    = '' !== $item['installed'] && version_compare( $item['version'], $item['installed'], '>' );
			$item['fits']      = '' === $item['needs'] || version_compare( $this->version(), $item['needs'], '>=' );
			$out[ $slug ]      = $item;
		}
		return $out;
	}

	/** What the saved list was asked for: the store's library as it says it is now, and this site's license. */
	protected function catalog_for() {
		$terms   = $this->terms();
		$license = $this->get();
		return $terms && ! empty( $terms['library'] ) ? md5( implode( '|', array( $terms['library'], $license['key'], $license['status'], $license['plan'], implode( ',', (array) $license['includes'] ), $this->site() ) ) ) : '';
	}

	/** At the regular check: asks for the list only when the library or the license has changed. */
	protected function refresh_catalog() {
		$saved = get_option( $this->args['option'] . '_items' );
		$for   = $this->catalog_for();
		if ( '' === $for ) {
			delete_option( $this->args['option'] . '_items' );
		} elseif ( ! is_array( $saved ) || ! isset( $saved['for'] ) || $saved['for'] !== $for ) {
			$this->ask_catalog();
		}
	}

	/** @return true|WP_Error */
	protected function ask_catalog() {
		$data = $this->request( 'catalog', $this->get() );
		if ( is_wp_error( $data ) ) {
			return $data; // The saved list stays.
		}
		$items = array();
		$text  = isset( $data['items'] ) && is_string( $data['items'] ) ? $data['items'] : '';
		if ( '' !== $text && isset( $data['package_sha256'] ) && hash_equals( (string) $data['package_sha256'], hash( 'sha256', $text ) ) ) {
			foreach ( (array) json_decode( $text, true ) as $item ) {
				$slug = isset( $item['slug'] ) && is_string( $item['slug'] ) ? sanitize_key( $item['slug'] ) : '';
				if ( '' === $slug || ! isset( $item['kind'], $item['version'], $item['sha256'] ) || ! in_array( $item['kind'], array( 'template', 'content', 'addon' ), true ) || ! preg_match( '/^[0-9a-f]{64}$/', (string) $item['sha256'] ) ) {
					continue;
				}
				$items[ $slug ] = array(
					'slug'    => $slug,
					'kind'    => $item['kind'],
					'title'   => isset( $item['title'] ) && is_string( $item['title'] ) && '' !== $item['title'] ? sanitize_text_field( $item['title'] ) : $slug,
					'version' => sanitize_text_field( (string) $item['version'] ),
					'size'    => isset( $item['size'] ) ? (int) $item['size'] : 0,
					'sha256'  => (string) $item['sha256'],
					'needs'   => isset( $item['needs'] ) && is_string( $item['needs'] ) ? sanitize_text_field( $item['needs'] ) : '',
				);
			}
		} elseif ( '' !== $text ) {
			return new WP_Error( 'license_items', __( 'The store\'s list does not check out, so it was not used.', 'cielo-license-client' ) );
		}
		update_option(
			$this->args['option'] . '_items',
			array(
				'for'   => $this->catalog_for(),
				'items' => $items,
			),
			false
		);
		return true;
	}

	/** What was installed from the library, by ID: { kind, title, version, at, plugin (an add-on's plugin file, or "") }. */
	public function installed_items() {
		$here = get_option( $this->args['option'] . '_library' );
		return is_array( $here ) ? $here : array();
	}

	/**
	 * An installed template's or content item's data (its JSON as an array), or
	 * null when it is not here. It stays after the license ends.
	 */
	public function item_data( $slug ) {
		$data = get_option( $this->args['option'] . '_item_' . sanitize_key( $slug ) );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Installs a library item, or the newer version of one, for a click: asks the
	 * store for its link, checks the file against the signed list, then keeps a
	 * template's or content's data (item_data()) or installs an add-on's zip as a
	 * plugin, without turning it on. An add-on needs a user who may install plugins.
	 *
	 * @return array|WP_Error The item as in installed_items().
	 */
	public function install_item( $slug ) {
		$slug  = sanitize_key( $slug );
		$items = $this->catalog();
		if ( ! isset( $items[ $slug ] ) ) {
			$items = $this->catalog( true );
		}
		if ( ! isset( $items[ $slug ] ) ) {
			return new WP_Error( 'license_item', __( 'The store does not offer this item for this license.', 'cielo-license-client' ) );
		}
		if ( ! $items[ $slug ]['fits'] ) {
			/* translators: 1: plugin name, 2: version */
			return new WP_Error( 'license_item_needs', sprintf( __( 'This item needs %1$s %2$s or later. Update the plugin first.', 'cielo-license-client' ), $this->args['name'], $items[ $slug ]['needs'] ) );
		}
		if ( 'addon' === $items[ $slug ]['kind'] && ! current_user_can( 'install_plugins' ) ) {
			return new WP_Error( 'license_item_may', __( 'You can\'t install plugins on this site.', 'cielo-license-client' ) );
		}
		$data = $this->request( 'fetch', $this->get(), array( 'item' => $slug ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['package'] ) || empty( $data['package_sha256'] ) ) {
			return new WP_Error( 'license_item', 'no_item' === $data['status'] ? __( 'The store does not offer this item for this license.', 'cielo-license-client' ) : $this->status_text( $data['status'], $data ) );
		}
		if ( $data['package_sha256'] !== $items[ $slug ]['sha256'] ) {
			$items = $this->catalog( true ); // A newer version came since the list was saved.
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = download_url( (string) $data['package'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		// The list is signed too: the file must be this item, not another one of the store's.
		if ( ! isset( $items[ $slug ] ) || ! hash_equals( $items[ $slug ]['sha256'], (string) hash_file( 'sha256', $file ) ) ) {
			wp_delete_file( $file );
			return new WP_Error( 'license_item_mismatch', __( 'The download does not match the item the store announced, so it was not installed.', 'cielo-license-client' ) );
		}
		$plugin = '';
		if ( 'addon' === $items[ $slug ]['kind'] ) {
			$plugin = $this->install_zip( $file );
		} else {
			$content = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A downloaded file.
			if ( is_array( $content ) ) {
				update_option( $this->args['option'] . '_item_' . $slug, $content, false );
			} else {
				$plugin = new WP_Error( 'license_item_data', __( 'The item is not readable, so it was not installed.', 'cielo-license-client' ) );
			}
		}
		wp_delete_file( $file );
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		$here          = $this->installed_items();
		$here[ $slug ] = array(
			'kind'    => $items[ $slug ]['kind'],
			'title'   => $items[ $slug ]['title'],
			'version' => $items[ $slug ]['version'],
			'at'      => time(),
			'plugin'  => $plugin,
		);
		update_option( $this->args['option'] . '_library', $here, false );
		/**
		 * Fires after an item was installed or updated: "<option>_item_installed".
		 *
		 * @param string $slug The item's ID.
		 * @param array  $item kind, title, version, at, plugin.
		 */
		do_action( $this->args['option'] . '_item_installed', $slug, $here[ $slug ] );
		return $here[ $slug ];
	}

	/** Installs an add-on's zip over an earlier version. @return string|WP_Error Its plugin file. */
	protected function install_zip( $file ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		if ( 'direct' !== get_filesystem_method( array(), WP_PLUGIN_DIR ) ) {
			return new WP_Error( 'license_item_files', __( 'WordPress can\'t write to the plugins folder here without a password, so the add-on was not installed.', 'cielo-license-client' ) );
		}
		$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		$done     = $upgrader->install( $file, array( 'overwrite_package' => true ) );
		$plugin   = true === $done ? $upgrader->plugin_info() : '';
		if ( is_wp_error( $done ) || ! $plugin ) {
			return is_wp_error( $done ) ? $done : new WP_Error( 'license_item_zip', __( 'WordPress could not install the add-on.', 'cielo-license-client' ) );
		}
		return (string) $plugin;
	}

	/** Forgets a template or content item here. An add-on is deleted on the Plugins screen, like any plugin. */
	public function remove_item( $slug ) {
		$slug = sanitize_key( $slug );
		$here = $this->installed_items();
		if ( ! isset( $here[ $slug ] ) || 'addon' === $here[ $slug ]['kind'] ) {
			return false;
		}
		unset( $here[ $slug ] );
		delete_option( $this->args['option'] . '_item_' . $slug );
		return update_option( $this->args['option'] . '_library', $here, false );
	}

	/** In the License box: the library's items with Install and Update, and the store's add-on products. */
	protected function render_items() {
		$id    = $this->args['option'];
		$kinds = array(
			'template' => __( 'Template', 'cielo-license-client' ),
			'content'  => __( 'Content', 'cielo-license-client' ),
			'addon'    => __( 'Add-on', 'cielo-license-client' ),
		);
		$items = $this->catalog();
		$here  = $this->installed_items();
		if ( $items ) :
			?>
			<h3><?php esc_html_e( 'Included with your license', 'cielo-license-client' ); ?></h3>
			<table class="widefat striped" style="max-width:720px;margin:1em 0">
				<tbody>
				<?php foreach ( $items as $slug => $item ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $item['title'] ); ?></strong> <?php echo esc_html( $item['version'] ); ?><br><span class="description"><?php echo esc_html( $kinds[ $item['kind'] ] ); ?></span></td>
						<td>
						<?php if ( ! $item['fits'] ) : ?>
							<?php echo esc_html( sprintf( /* translators: 1: plugin name, 2: version */ __( 'Needs %1$s %2$s', 'cielo-license-client' ), $this->args['name'], $item['needs'] ) ); ?>
						<?php elseif ( '' !== $item['installed'] && ! $item['update'] ) : ?>
							<?php esc_html_e( 'Installed', 'cielo-license-client' ); ?>
							<?php if ( 'addon' === $item['kind'] && ! empty( $here[ $slug ]['plugin'] ) && ! is_plugin_active( $here[ $slug ]['plugin'] ) ) : ?>
								&middot; <a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'turn it on under Plugins', 'cielo-license-client' ); ?></a>
							<?php endif; ?>
						<?php else : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="<?php echo esc_attr( $id ); ?>"><input type="hidden" name="do" value="item"><input type="hidden" name="item" value="<?php echo esc_attr( $slug ); ?>">
								<?php wp_nonce_field( $id, $id . '_nonce', true ); ?>
								<button class="button" aria-label="<?php echo esc_attr( ( $item['update'] ? __( 'Update', 'cielo-license-client' ) : __( 'Install', 'cielo-license-client' ) ) . ' ' . $item['title'] ); ?>"><?php echo esc_html( $item['update'] ? __( 'Update', 'cielo-license-client' ) : __( 'Install', 'cielo-license-client' ) ); ?></button>
							</form>
						<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		endif;
		if ( $this->addons() ) :
			?>
			<h3><?php esc_html_e( 'Add-ons', 'cielo-license-client' ); ?></h3>
			<ul>
			<?php foreach ( $this->addons() as $addon ) : ?>
				<li><a href="<?php echo esc_url( $addon['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $addon['name'] ); ?></a><?php echo esc_html( '' !== $addon['price'] ? ' (' . $addon['price'] . ')' : '' ); ?></li>
			<?php endforeach; ?>
			</ul>
			<?php
		endif;
	}

	/* ---------- System report ---------- */

	/** Site-wide choice, shared by every plugin that uses this client: "full" (default) or "minimum". */
	const REPORT_OPTION = 'cielo_license_report';

	/**
	 * What the update check sends about this site: "full" or "minimum". Filter
	 * "cielo_license_report_level" lets a site owner fix it in code.
	 */
	public static function report_level() {
		$level = (string) apply_filters( 'cielo_license_report_level', get_option( self::REPORT_OPTION, 'full' ) );
		return 'minimum' === $level ? 'minimum' : 'full';
	}

	/**
	 * The system report sent with the update check, so the store can reproduce
	 * problems. Always: level, WordPress and PHP versions, whether this plugin is
	 * active and licensed here. With the full report (unless the administrator
	 * chose "Send only the minimum"): web server, database server, memory limits,
	 * language, multisite, theme and parent theme, and the other active plugins
	 * with their versions. Never names, emails, users, content or paths.
	 *
	 * @return array
	 */
	public function report() {
		$out = array(
			'level'    => self::report_level(),
			'wp'       => (string) get_bloginfo( 'version' ),
			'php'      => PHP_VERSION,
			'active'   => true, // This code runs only while the plugin is active.
			'licensed' => $this->is_active(),
		);
		if ( 'full' === $out['level'] ) {
			$out['env'] = self::environment();
		}
		return $out;
	}

	/** The site's environment for the full report; read once per request. */
	public static function environment() {
		static $env = null;
		if ( null !== $env ) {
			return $env;
		}
		global $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all     = get_plugins();
		$active  = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$plugins = array();
		foreach ( array_slice( array_unique( $active ), 0, 100 ) as $file ) {
			$plugins[ (string) $file ] = isset( $all[ $file ]['Version'] ) ? (string) $all[ $file ]['Version'] : '';
		}
		$theme  = wp_get_theme();
		$parent = $theme->parent();
		$env    = array(
			'server'       => isset( $_SERVER['SERVER_SOFTWARE'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ), 0, 100 ) : '',
			'db'           => is_object( $wpdb ) && method_exists( $wpdb, 'db_server_info' ) ? substr( (string) $wpdb->db_server_info(), 0, 100 ) : '',
			'multisite'    => is_multisite(),
			'locale'       => get_locale(),
			'php_memory'   => (string) ini_get( 'memory_limit' ),
			'wp_memory'    => defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '',
			'theme'        => array( 'name' => (string) $theme->get( 'Name' ), 'version' => (string) $theme->get( 'Version' ) ),
			'parent_theme' => $parent ? array( 'name' => (string) $parent->get( 'Name' ), 'version' => (string) $parent->get( 'Version' ) ) : array( 'name' => '', 'version' => '' ),
			'plugins'      => $plugins,
		);
		return $env;
	}

	/**
	 * The version of the SDK this plugin ships in cielo-license/ (another plugin on
	 * the site may have brought the newer one that runs), or this client's own
	 * version for a plugin that carries only the client. Part of the full report.
	 */
	public function sdk_version() {
		$loader = dirname( $this->args['file'] ) . '/cielo-license/cielo-license.php';
		if ( ! is_readable( $loader ) ) {
			return self::VERSION;
		}
		$code = (string) file_get_contents( $loader ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		return preg_match( "/version_compare\( '(\d+\.\d+\.\d+)', \\\$GLOBALS/", $code, $m ) ? $m[1] : '';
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
		if ( 'valid' === $license['status'] ) {
			$license['plan']     = isset( $data['plan'] ) ? sanitize_key( (string) $data['plan'] ) : '';
			$license['includes'] = isset( $data['includes'] ) ? array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $data['includes'] ) ) ) ) : array();
		}
		$license['checked'] = time();
		$license['ok']      = time(); // Only signed answers get here.
		if ( isset( $data['new_version'] ) ) {
			$license['new_version'] = sanitize_text_field( (string) $data['new_version'] );
		}
		// Where the license is held when this site was refused (domain_limit), and the
		// last day of a staging copy's updates. For the License box only.
		$license['held_by'] = 'domain_limit' === $license['status'] && isset( $data['domain'] ) ? sanitize_text_field( (string) $data['domain'] ) : '';
		$license['staging'] = 'valid' === $license['status'] && isset( $data['staging_until'] ) ? sanitize_text_field( (string) $data['staging_until'] ) : '';
		return $license;
	}

	/**
	 * Activates a license on this site.
	 *
	 * @return true|WP_Error
	 */
	public function activate( $email, $key, $mode = '' ) {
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
		// "move": free the license's other site(s) and use it here. "staging": a test
		// copy of a licensed site, updated for 14 days without using a site.
		$data = $this->request( 'activate', $license, in_array( $mode, array( 'move', 'staging' ), true ) ? array( 'mode' => $mode ) : array() );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$this->save( $this->remember( $license, $data ) );
		// Look for an update with the new license, not with an earlier one's answer.
		delete_transient( 'cls_client_' . md5( $this->args['option'] ) );
		delete_transient( 'cls_client_' . md5( $this->args['option'] ) . '_last' );
		delete_site_transient( 'update_plugins' );
		$this->check_soon();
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
		delete_option( $this->args['option'] . '_offers' );
		delete_option( $this->args['option'] . '_reach' );
		if ( defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// While the plugin stays, so do the product's terms (a trial, a closing) and the store's new address.
			delete_option( $this->args['option'] . '_terms' );
			delete_option( $this->args['option'] . '_moves' );
			delete_option( $this->args['option'] . '_items' );
			foreach ( array_keys( $this->installed_items() ) as $slug ) {
				delete_option( $this->args['option'] . '_item_' . $slug );
			}
			delete_option( $this->args['option'] . '_library' );
		}
		foreach ( array( 'cls_client_', 'cls_client_anon_' ) as $cache ) {
			delete_transient( $cache . md5( $this->args['option'] ) );
			delete_transient( $cache . md5( $this->args['option'] ) . '_last' );
		}
		wp_clear_scheduled_hook( $this->checkin_hook() );
		delete_site_transient( 'update_plugins' );
		if ( is_wp_error( $data ) ) {
			return new WP_Error( 'license_server', __( 'The key was removed from this site, but the license server could not be reached to free it. Free the site on the store\'s My licenses page before activating elsewhere.', 'cielo-license-client' ) );
		}
		return true;
	}

	/**
	 * Tells the store that the plugin was turned off ("deactivated") or deleted
	 * ("removed") here, so it is not counted as in use. Sent without a key, and
	 * nobody waits for the answer. Only when the store has answered this site before.
	 */
	public function tell( $event ) {
		$servers = $this->servers();
		$reach   = get_option( $this->args['option'] . '_reach' );
		if ( ! $servers || ( ! $this->terms() && empty( $reach['heard'] ) ) || $this->closed() ) {
			return;
		}
		wp_remote_post(
			reset( $servers ) . 'event',
			array(
				'timeout'  => 1,
				'blocking' => false,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode(
					array(
						'domain'  => $this->site(),
						'plugin'  => $this->args['product'],
						'version' => $this->version(),
						'event'   => $event,
					)
				),
			)
		);
	}

	/** The plugin is being turned off: tells the store, and asks it again soon after it is turned on. */
	public function turned_off() {
		$this->tell( 'deactivated' );
		foreach ( array( 'cls_client_', 'cls_client_anon_' ) as $cache ) {
			delete_transient( $cache . md5( $this->args['option'] ) );
		}
		wp_clear_scheduled_hook( $this->checkin_hook() );
	}

	/**
	 * Asks the server about the license and the latest version, at most every
	 * 12 hours unless $force. Keeps the last answer when the server can't be
	 * reached. Returns the update answer (with "package" when valid) or null.
	 */
	public function check( $force = false ) {
		$license = $this->get();
		if ( '' === $license['key'] || $this->site() !== $license['site'] ) {
			return $this->check_unlicensed( $force ); // No license, or a copy of the site on another domain.
		}
		$cache = 'cls_client_' . md5( $this->args['option'] );
		if ( ! $force ) {
			$cached = get_transient( $cache );
			if ( is_array( $cached ) ) {
				return $cached;
			}
			if ( ! self::may_ask() ) {
				return $this->last_answer( $cache );
			}
		}
		$data = $this->request( 'update', $license );
		if ( is_wp_error( $data ) ) {
			set_transient( $cache, array(), $this->retry_after() ); // Try again later; keep the saved status.
			return null;
		}
		return $this->take_update( $data, false );
	}

	/**
	 * The update call this site would make now, for a batch of several plugins
	 * (the SDK's update-many), or null when the last answer is still fresh.
	 *
	 * @return array|null { plugin, version, license_key, email, licensed }
	 */
	public function update_item() {
		$license  = $this->get();
		$licensed = '' !== $license['key'] && $this->site() === $license['site'];
		if ( ! self::force_check() && is_array( get_transient( $licensed ? 'cls_client_' . md5( $this->args['option'] ) : 'cls_client_anon_' . md5( $this->args['option'] ) ) ) ) {
			return null;
		}
		if ( ! self::force_check() && ! self::may_ask() ) {
			$this->check_soon();
			return null; // Someone waits for this page.
		}
		return array_merge(
			array(
				'plugin'      => $this->args['product'],
				'version'     => $this->version(),
				'license_key' => $licensed ? $license['key'] : '',
				'email'       => $licensed ? $license['email'] : '',
				'licensed'    => $this->is_active(),
			),
			'full' === self::report_level() ? array( 'sdk' => $this->sdk_version() ) : array()
		);
	}

	/**
	 * Takes an update answer: from check(), or from a batch call ($check true).
	 * Only an answer signed for this site and plugin is kept.
	 *
	 * @param array $data  The answer.
	 * @param bool  $check Check the signature (a batch answer has not been checked yet).
	 * @return array|null The answer, or null when it was not taken.
	 */
	public function take_update( array $data, $check = true ) {
		if ( $check && ( empty( $data['status'] ) || 'rate_limited' === $data['status'] || ! $this->signed( 'update', $data ) ) ) {
			return null;
		}
		$this->taken = true;
		if ( $check ) { // A batch answer: what request() does for its own answers.
			$this->keep_offers( 'update', $data );
			$this->reached( true );
		}
		$license = $this->get();
		if ( '' === $license['key'] || $this->site() !== $license['site'] ) {
			if ( 'no_license' !== $data['status'] ) {
				return null;
			}
			$this->keep_answer( 'cls_client_anon_' . md5( $this->args['option'] ), $data );
			return $data;
		}
		$this->save( $this->remember( $license, $data ) );
		$this->keep_answer( 'cls_client_' . md5( $this->args['option'] ), $data );
		return $data;
	}

	/** License API addresses, in order (for the SDK's batch call). */
	public function server_list() {
		return $this->servers();
	}

	/**
	 * For a site without a license here: asks the server, with no key or email,
	 * what the store lets such sites have (nothing, the new version number, or
	 * the download too). At most every 12 hours; nothing is saved but the cache.
	 *
	 * @return array|null The signed answer (status no_license), or null.
	 */
	protected function check_unlicensed( $force = false ) {
		$cache = 'cls_client_anon_' . md5( $this->args['option'] );
		if ( ! $force ) {
			$cached = get_transient( $cache );
			if ( is_array( $cached ) ) {
				return $cached ? $cached : null;
			}
			if ( ! self::may_ask() ) {
				return $this->last_answer( $cache );
			}
		}
		$data = $this->request(
			'update',
			array(
				'key'   => '',
				'email' => '',
			)
		);
		if ( is_wp_error( $data ) || 'no_license' !== $data['status'] ) {
			set_transient( $cache, array(), $this->retry_after() );
			if ( ! is_wp_error( $data ) ) {
				delete_transient( $cache . '_last' ); // A refusal: what an earlier answer allowed no longer counts.
			}
			return null;
		}
		$this->keep_answer( $cache, $data );
		return $data;
	}

	/* ---------- Get license (one click) ---------- */

	/**
	 * Posts to the server without a signature check, trying each address in turn
	 * while one can't be reached. For the Get license calls only: what they give
	 * back (a key) is checked by the signed activate call that follows.
	 *
	 * @return array|WP_Error
	 */
	protected function post( $path, array $body ) {
		foreach ( $this->servers() as $server ) {
			$response = wp_remote_post(
				$server . $path,
				array(
					'timeout' => self::TIMEOUT_CLICK,
					'headers' => array(
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json',
					),
					'body'    => wp_json_encode( $body ),
				)
			);
			if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) >= 500 ) {
				continue;
			}
			$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $data ) || empty( $data['status'] ) ) {
				continue;
			}
			if ( 'rate_limited' === $data['status'] ) {
				return new WP_Error( 'license_rate_limited', __( 'Too many requests just now. Please try again later.', 'cielo-license-client' ) );
			}
			return $data;
		}
		return new WP_Error( 'license_server', __( 'The license server did not answer. Please try again later.', 'cielo-license-client' ) );
	}

	/**
	 * Asks the server for a license for this site: "free" (the server emails a
	 * confirm link to $email) or "buy" (answers a checkout address). The request
	 * is saved and picked up by poll_claim().
	 *
	 * @param string $kind       free or buy.
	 * @param string $email      Where the confirm link goes (free), or the checkout's email (buy).
	 * @param string $return_url Where the store's pages link back to (this settings page).
	 * @return array|WP_Error The server's answer: status pending (+ email) or checkout (+ checkout_url).
	 */
	public function claim( $kind, $email, $return_url = '', $plan = '' ) {
		$email = strtolower( sanitize_email( (string) $email ) );
		if ( 'free' === $kind && ! is_email( $email ) ) {
			return new WP_Error( 'license_input', __( 'Enter the email address the license should go to.', 'cielo-license-client' ) );
		}
		$data = $this->post(
			'claim',
			array(
				'email'      => $email,
				'domain'     => $this->site(),
				'plugin'     => $this->args['product'],
				'version'    => $this->version(),
				'plan'       => 'buy' === $kind ? ( '' !== $plan ? $plan : $this->args['buy_plan'] ) : 'free',
				'return_url' => $return_url,
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! in_array( $data['status'], array( 'pending', 'checkout' ), true ) || empty( $data['claim'] ) || empty( $data['token'] ) ) {
			return new WP_Error( 'license_' . sanitize_key( (string) $data['status'] ), ! empty( $data['error'] ) ? sanitize_text_field( (string) $data['error'] ) : $this->status_text( 'unreachable' ) );
		}
		if ( 'checkout' === $data['status'] && ! wp_http_validate_url( isset( $data['checkout_url'] ) ? (string) $data['checkout_url'] : '' ) ) {
			return new WP_Error( 'license_server', $this->status_text( 'unreachable' ) );
		}
		$license          = $this->get();
		$license['claim'] = array(
			'id'    => sanitize_key( (string) $data['claim'] ),
			'token' => preg_replace( '/[^A-Za-z0-9]/', '', (string) $data['token'] ),
			'kind'  => 'buy' === $kind ? 'buy' : 'free',
			'email' => $email,
			'at'    => time(),
		);
		$this->save( $license );
		return $data;
	}

	/** The waiting Get license request, or null. Forgets one older than a day. */
	public function pending_claim() {
		$claim = $this->get()['claim'];
		if ( ! is_array( $claim ) || empty( $claim['id'] ) ) {
			return null;
		}
		if ( time() - (int) $claim['at'] > self::CLAIM_TTL ) {
			$this->forget_claim();
			return null;
		}
		return $claim;
	}

	/** Forgets the waiting Get license request. */
	public function forget_claim() {
		$license          = $this->get();
		$license['claim'] = array();
		$this->save( $license );
	}

	/**
	 * Asks the server whether the waiting request has its license yet; when it
	 * has, activates it here (a signed activate call, as if typed in).
	 *
	 * @return string|WP_Error none (nothing waiting), pending, active, or an error
	 *                         (the request is forgotten unless the server could not be reached).
	 */
	public function poll_claim() {
		$claim = $this->pending_claim();
		if ( ! $claim ) {
			return 'none';
		}
		$data = $this->post(
			'claim/status',
			array(
				'claim' => $claim['id'],
				'token' => $claim['token'],
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( 'pending' === $data['status'] ) {
			return 'pending';
		}
		$this->forget_claim();
		if ( 'ready' !== $data['status'] || empty( $data['license_key'] ) || empty( $data['email'] ) ) {
			return new WP_Error( 'license_claim', __( 'The request ran out before it was confirmed. Click Get license again.', 'cielo-license-client' ) );
		}
		$result = $this->activate( (string) $data['email'], (string) $data['license_key'] );
		return is_wp_error( $result ) ? $result : 'active';
	}

	/** The License box's check while it waits (admin-ajax, every few seconds). */
	public function ajax_poll() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( $this->args['option'] . '_poll', 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		$result = $this->poll_claim();
		if ( is_wp_error( $result ) && $this->pending_claim() ) {
			$result = 'pending'; // The store did not answer or is busy; the request still waits, so keep asking.
		}
		wp_send_json_success(
			array(
				'status'  => is_wp_error( $result ) ? 'error' : $result,
				'message' => is_wp_error( $result ) ? $result->get_error_message() : ( 'active' === $result ? __( 'License activated. This site now gets updates.', 'cielo-license-client' ) : '' ),
			)
		);
	}

	/* ---------- WordPress updates ---------- */

	/**
	 * The update answer to go by: the store's, or, while it gives none (no address
	 * answers, or it is busy), the last one it signed, as far as that still allows
	 * an update from GitHub or another host. Any signed answer since then, a
	 * refusal too, has replaced it.
	 *
	 * @return array|null
	 */
	protected function answer( $fresh = false ) {
		$data = $this->check( $fresh );
		return is_array( $data ) && ! empty( $data['status'] ) ? $data : $this->last_allowed();
	}

	/**
	 * The last signed update answer (kept for 30 days), if this site may still
	 * update by it without asking the store: it was given to this site, it names a
	 * GitHub repo or another host (a link to the store itself lasts an hour and
	 * needs the store), and neither the license nor the product's updates have
	 * ended since.
	 *
	 * @return array|null
	 */
	protected function last_allowed() {
		$license  = $this->get();
		$licensed = '' !== $license['key'] && $this->site() === $license['site'];
		$data     = get_transient( ( $licensed ? 'cls_client_' : 'cls_client_anon_' ) . md5( $this->args['option'] ) . '_last' );
		if ( ! is_array( $data ) || empty( $data['status'] ) || ! isset( $data['package'], $data['signature']['site'] ) || $this->site() !== $data['signature']['site'] ) {
			return null;
		}
		if ( ! preg_match( '/^(github|url):/', (string) $data['package'] ) ) {
			return null;
		}
		$end = isset( $data['updates_end'] ) ? (string) $data['updates_end'] : '';
		if ( '' !== $end && strtotime( $end . ' 23:59:59 UTC' ) < time() ) {
			return null;
		}
		if ( 'valid' === $data['status'] && ! $this->is_active() && 'update' !== $this->offers()['unlicensed'] ) {
			return null; // The license has ended since, and this product's updates need one.
		}
		return $data;
	}

	/** Why the store gives this site no download of a release it would otherwise get, or ''. */
	protected function held_text() {
		$data = $this->answer();
		if ( ! $data || empty( $data['held'] ) || ! empty( $data['package'] ) ) {
			return '';
		}
		/* translators: %s: version number */
		return sprintf( __( 'The store is holding back version %s: its file was replaced after it was published, so it can no longer be trusted. Nothing is wrong on this site, and the installed version keeps working. The update comes once the store has published a new version.', 'cielo-license-client' ), isset( $data['new_version'] ) ? sanitize_text_field( (string) $data['new_version'] ) : '' );
	}

	/** After download_package() asked for an update and got no download: why, in words. */
	protected function no_download_text() {
		if ( $this->closed() ) {
			return $this->closing_text();
		}
		$held = $this->held_text();
		if ( '' !== $held ) {
			return $held;
		}
		$license = $this->get();
		$here    = '' !== $license['key'] && $this->site() === $license['site'];
		$status  = $here ? $license['status'] : '';
		$anyone  = 'update' === $this->offers()['unlicensed']; // Sites without a license may update too.
		if ( $this->no_answer && ( ! $here || $anyone || $this->is_active() ) ) {
			return $this->no_answer->get_error_message();
		}
		$data = $this->no_answer ? null : $this->answer();
		if ( $data && ! empty( $data['package'] ) ) {
			return __( 'The new version could not be found where the store publishes it (GitHub or another host). Please try again later.', 'cielo-license-client' );
		}
		if ( $this->is_active() && ! $anyone && ! $this->includes( 'updates' ) ) {
			return $this->status_text( 'no_updates' );
		}
		if ( $this->is_active() || ( $anyone && 'site_blocked' !== $status ) ) {
			return __( 'The store offers no download of a new version right now. Please try again later.', 'cielo-license-client' );
		}
		return $this->status_text( 'valid' === $status ? 'expired' : $status ); // Still "valid" here: its end date has passed.
	}

	/**
	 * The update the server's signed answer allows, or null. While the store gives
	 * no answer, its last one counts (see answer()).
	 *
	 * @param bool $fresh Ask the server (and GitHub or the other host) again.
	 * @return array|null { version, package ('' when this site may not download
	 *                    it), sha256 }
	 */
	public function latest( $fresh = false ) {
		$data = $this->answer( $fresh );
		if ( $this->closed() ) {
			return null; // No updates after the store closed.
		}
		if ( ! $data ) {
			return null;
		}
		$release = array(
			'version' => isset( $data['new_version'] ) ? sanitize_text_field( (string) $data['new_version'] ) : '',
			'package' => '',
			'sha256'  => '',
		);
		$package = isset( $data['package'] ) ? (string) $data['package'] : '';
		// The server signs a package only for a site that may use it: a license that
		// includes updates, or any site when the store lets sites without a license
		// update (then also an ended license, or a plan without updates).
		$may     = '' !== $package;
		if ( $may && preg_match( '/^(github|url):/', $package ) ) {
			$found = $this->source_release( $package, $fresh );
			if ( $found && ( '' === $release['version'] || version_compare( $found['version'], $release['version'], '>=' ) ) ) {
				// The server pins the zip of the release it announces (signed
				// package_sha256): only those bytes install, whatever the host says now.
				$pinned = isset( $data['package_sha256'] ) && preg_match( '/^[0-9a-f]{64}$/', strtolower( (string) $data['package_sha256'] ) ) ? strtolower( (string) $data['package_sha256'] ) : '';
				if ( '' !== $pinned && $found['version'] === $release['version'] ) {
					$found['sha256'] = $pinned;
				}
				$release = $found;
			}
		} elseif ( $may ) {
			$release['package'] = esc_url_raw( $package, array( 'https', 'http' ) );
			$release['sha256']  = isset( $data['package_sha256'] ) ? strtolower( (string) $data['package_sha256'] ) : '';
		}
		return '' === $release['version'] ? null : $release;
	}

	/**
	 * Finds the newest release where the server's answer points: a GitHub repo
	 * ("github:owner/name") or another host's latest.json ("url:https://…"),
	 * betas included when it ends in "#betas". Cached for 12 hours (an hour after
	 * a failure, keeping the last release seen).
	 *
	 * @return array|null { version, package, sha256 }
	 */
	protected function source_release( $pointer, $fresh = false ) {
		// "github:owner/name" or "url:https://…", then flags: "#betas" (betas too),
		// "#signed" (the store requires a release signature).
		$flags  = explode( '#', $pointer );
		$where  = (string) array_shift( $flags );
		$betas  = in_array( 'betas', $flags, true );
		$signed = in_array( 'signed', $flags, true );
		$cache = 'cls_client_rel_' . md5( $this->args['option'] . '|' . $pointer );
		$saved = get_transient( $cache );
		if ( ! $fresh && is_array( $saved ) && isset( $saved['at'] ) && time() - $saved['at'] < ( empty( $saved['release'] ) ? HOUR_IN_SECONDS : self::TTL ) ) {
			return $saved['release'] ? $saved['release'] : null;
		}
		if ( ! $fresh && ! self::may_ask() ) {
			$this->check_soon();
			return is_array( $saved ) && ! empty( $saved['release'] ) ? $saved['release'] : null;
		}
		$timeout = $fresh ? self::TIMEOUT_CLICK : self::TIMEOUT;
		$release = null;
		if ( 0 === strpos( $where, 'github:' ) && preg_match( '#^github:([A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+)$#', $where, $m ) ) {
			$response = wp_remote_get(
				'https://api.github.com/repos/' . $m[1] . '/releases?per_page=30',
				array(
					'timeout' => $timeout,
					'headers' => array( 'Accept' => 'application/vnd.github+json' ),
				)
			);
			$list = ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
			$this->source_ok = is_array( $list );
			foreach ( is_array( $list ) ? $list : array() as $item ) {
				if ( ! is_array( $item ) || ! empty( $item['draft'] ) || ( ! $betas && ! empty( $item['prerelease'] ) ) || empty( $item['tag_name'] ) || empty( $item['assets'][0]['browser_download_url'] ) ) {
					continue;
				}
				$digest = isset( $item['assets'][0]['digest'] ) ? (string) $item['assets'][0]['digest'] : '';
				$found  = array(
					'version' => ltrim( (string) $item['tag_name'], 'v' ),
					'package' => (string) $item['assets'][0]['browser_download_url'],
					'sha256'  => preg_match( '/^sha256:([0-9a-f]{64})$/', $digest, $d ) ? $d[1] : '',
				);
				// The release signature, if published: an asset named "<zip name>.sig".
				$zip_name = isset( $item['assets'][0]['name'] ) ? (string) $item['assets'][0]['name'] : basename( (string) wp_parse_url( $found['package'], PHP_URL_PATH ) );
				foreach ( $item['assets'] as $asset ) {
					if ( is_array( $asset ) && isset( $asset['name'], $asset['browser_download_url'] ) && $zip_name . '.sig' === $asset['name'] && 0 === strpos( (string) $asset['browser_download_url'], 'https://' ) ) {
						$found['sig_url'] = (string) $asset['browser_download_url'];
					}
				}
				if ( ! $release || version_compare( $found['version'], $release['version'], '>' ) ) {
					$release = $found;
				}
			}
		} elseif ( 0 === strpos( $where, 'url:https://' ) ) {
			$response = wp_remote_get( substr( $where, 4 ), array( 'timeout' => $timeout ) );
			$json     = ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
			$this->source_ok = is_array( $json );
			foreach ( array( $json, $betas && is_array( $json ) && isset( $json['beta'] ) ? $json['beta'] : null ) as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['version'] ) || ! is_scalar( $entry['version'] ) ) {
					continue;
				}
				$package = isset( $entry['package'] ) ? $entry['package'] : ( isset( $entry['download_url'] ) ? $entry['download_url'] : '' );
				$sha256  = isset( $entry['sha256'] ) && is_string( $entry['sha256'] ) ? strtolower( $entry['sha256'] ) : '';
				$found   = array(
					'version' => ltrim( (string) $entry['version'], 'v' ),
					'package' => is_string( $package ) ? $package : '',
					'sha256'  => preg_match( '/^[0-9a-f]{64}$/', $sha256 ) ? $sha256 : '',
				);
				if ( isset( $entry['signature'] ) && is_array( $entry['signature'] ) ) {
					$found['sig'] = $entry['signature'];
				}
				if ( ! $release || version_compare( $found['version'], $release['version'], '>' ) ) {
					$release = $found;
				}
			}
		}
		if ( $release ) {
			$release['signed']  = $signed;
			$release['version'] = sanitize_text_field( $release['version'] );
			$release['package'] = 0 === strpos( $release['package'], 'https://' ) ? esc_url_raw( $release['package'], array( 'https' ) ) : '';
			if ( '' === $release['version'] || '' === $release['package'] ) {
				$release = null;
			}
		}
		if ( ! $release && is_array( $saved ) && ! empty( $saved['release'] ) ) {
			set_transient( $cache, array( 'at' => time() - self::TTL + HOUR_IN_SECONDS, 'release' => $saved['release'] ), WEEK_IN_SECONDS );
			return $saved['release']; // Can't be reached: keep the last release seen, ask again in an hour.
		}
		set_transient( $cache, array( 'at' => time(), 'release' => $release ), WEEK_IN_SECONDS );
		return $release;
	}

	/**
	 * Adds this plugin to WordPress's update list when the server (or the
	 * GitHub repo or host it points to) has a newer version. Without a license
	 * the store allows to update, the update shows with no download link.
	 */
	public function add_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}
		static $forced = array();
		if ( self::force_check() && empty( $forced[ $this->basename ] ) && ! $this->taken ) {
			// Dashboard > Updates > Check again: ask now, once per page load.
			$forced[ $this->basename ] = true;
			$this->fresh               = true;
			$release                   = $this->latest( true );
			$this->fresh               = false;
		} else {
			$release = $this->latest();
		}
		if ( ! $release ) {
			return $transient;
		}
		$item = (object) array(
			'id'          => $this->basename,
			'slug'        => dirname( $this->basename ),
			'plugin'      => $this->basename,
			'new_version' => $release['version'],
			'package'     => $release['package'],
			'url'         => $this->args['get_url'],
		);
		// Minimum WordPress and PHP and "Tested up to" for the new version, so
		// WordPress itself holds back an update this site can't run.
		$info = $this->info();
		foreach ( array( 'requires', 'requires_php', 'tested' ) as $key ) {
			if ( isset( $info[ $key ] ) ) {
				$item->$key = $info[ $key ];
			}
		}
		if ( version_compare( $item->new_version, $this->version(), '>' ) ) {
			$transient->response[ $this->basename ] = $item;
		} else {
			$transient->no_update[ $this->basename ] = $item;
		}
		return $transient;
	}

	/**
	 * Downloads this plugin's update from a fresh signed answer (and a fresh
	 * look at the GitHub repo or host it points to) instead of the link saved
	 * in WordPress's update list, and refuses a zip that does not match the
	 * SHA-256 given for it. When the store gives no answer, the last signed one
	 * counts (see answer()), so an outage doesn't stop an update it allowed.
	 *
	 * @param false|string|WP_Error $reply      Another filter's answer.
	 * @param string                $package    The package WordPress would download.
	 * @param WP_Upgrader           $upgrader   The upgrader.
	 * @param array                 $hook_extra Which plugin is being updated.
	 * @return false|string|WP_Error The downloaded file, an error, or $reply for other plugins.
	 */
	public function download_package( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply || ! is_array( $hook_extra ) || ! isset( $hook_extra['plugin'] ) || $this->basename !== $hook_extra['plugin'] ) {
			return $reply;
		}
		$this->clicked = true;
		$release       = $this->latest( true );
		$this->clicked = false;
		if ( ! $release || '' === $release['package'] ) {
			return new WP_Error( 'license_package', $this->no_download_text() );
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = download_url( $release['package'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		// No checksum from the server or the host: nothing proves the zip is the
		// release, so it is not installed.
		if ( '' === $release['sha256'] ) {
			wp_delete_file( $file );
			return new WP_Error( 'license_package_unchecked', __( 'The update has no checksum from the license server or its host, so it was not installed.', 'cielo-license-client' ) );
		}
		$sha256 = (string) hash_file( 'sha256', $file );
		$signed = $this->release_signature( $release, $sha256 );
		if ( false === $signed || ( null === $signed && ! empty( $release['signed'] ) ) ) {
			wp_delete_file( $file );
			return new WP_Error( 'license_package_signature', false === $signed ? __( 'The update\'s release signature does not check out, so it was not installed.', 'cielo-license-client' ) : __( 'The update has no release signature this plugin can check, and the license server requires one, so it was not installed.', 'cielo-license-client' ) );
		}
		if ( ! hash_equals( $release['sha256'], $sha256 ) ) {
			wp_delete_file( $file );
			return new WP_Error( 'license_package_mismatch', __( 'The downloaded update does not match the one the license server announced, so it was not installed.', 'cielo-license-client' ) );
		}
		return $file;
	}

	/**
	 * Checks a release's signature, made with the plugin's release key over
	 * "cls-release-v1", the product slug, the version and the zip's SHA-256 (one
	 * per line). The signature is a "<zip>.sig" GitHub asset or "signature" in
	 * latest.json: {v, alg, kid, sig}.
	 *
	 * @param array  $release From latest(): version, and sig_url or sig.
	 * @param string $sha256  The downloaded zip's SHA-256.
	 * @return bool|null True when it checks out, false when it does not, null when
	 *                   there is none (or no release key to check it with).
	 */
	public function release_signature( array $release, $sha256 ) {
		if ( ! $this->args['release_keys'] || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return null;
		}
		$sig = isset( $release['sig'] ) && is_array( $release['sig'] ) ? $release['sig'] : null;
		if ( ! $sig && ! empty( $release['sig_url'] ) ) {
			$response = wp_remote_get( $release['sig_url'], array( 'timeout' => 10, 'limit_response_size' => 4096 ) );
			$sig      = ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
			if ( ! is_array( $sig ) ) {
				return false; // A signature was published but can't be read.
			}
		}
		if ( ! $sig ) {
			return null;
		}
		$kid = isset( $sig['kid'] ) ? (string) $sig['kid'] : '';
		if ( '' === $kid || empty( $this->args['release_keys'][ $kid ] ) || empty( $sig['sig'] ) ) {
			return false;
		}
		$message   = implode( "\n", array( 'cls-release-v1', $this->args['product'], (string) $release['version'], strtolower( (string) $sha256 ) ) );
		$signature = base64_decode( (string) $sig['sig'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A signature, not code.
		$public    = base64_decode( (string) $this->args['release_keys'][ $kid ], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
		if ( false === $signature || false === $public || 64 !== strlen( $signature ) || 32 !== strlen( $public ) ) {
			return false;
		}
		try {
			return sodium_crypto_sign_verify_detached( $signature, $message, $public );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * What the server says about the latest release (unsigned, display only):
	 * requires, requires_php, tested (version numbers), changelog (Markdown), date.
	 */
	public function info() {
		$data = $this->answer();
		$info = is_array( $data ) && isset( $data['info'] ) && is_array( $data['info'] ) ? $data['info'] : array();
		$out  = array();
		foreach ( array( 'requires', 'requires_php', 'tested' ) as $key ) {
			if ( isset( $info[ $key ] ) && is_string( $info[ $key ] ) && preg_match( '/^[0-9][0-9.]{0,15}$/', $info[ $key ] ) ) {
				$out[ $key ] = $info[ $key ];
			}
		}
		if ( isset( $info['date'] ) && is_string( $info['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $info['date'] ) ) {
			$out['date'] = $info['date'];
		}
		if ( isset( $info['changelog'] ) && is_string( $info['changelog'] ) ) {
			$out['changelog'] = substr( $info['changelog'], 0, 20000 );
		}
		return $out;
	}

	/**
	 * "View details" on the Plugins and Updates screens: the new version, what it
	 * needs, and the release notes from the server.
	 *
	 * @param false|object|array $result Another filter's answer.
	 * @param string             $action plugins_api action.
	 * @param object             $args   Has slug.
	 * @return false|object|array
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || empty( $args->slug ) || dirname( $this->basename ) !== $args->slug ) {
			return $result;
		}
		$release = $this->latest();
		$info    = $this->info();
		$details = (object) array(
			'name'          => $this->args['name'],
			'slug'          => dirname( $this->basename ),
			'version'       => $release ? $release['version'] : $this->version(),
			'requires'      => isset( $info['requires'] ) ? $info['requires'] : '',
			'requires_php'  => isset( $info['requires_php'] ) ? $info['requires_php'] : '',
			'tested'        => isset( $info['tested'] ) ? $info['tested'] : '',
			'last_updated'  => isset( $info['date'] ) ? $info['date'] : '',
			'homepage'      => $this->args['get_url'],
			'download_link' => $release ? $release['package'] : '',
			'sections'      => array(
				'changelog' => isset( $info['changelog'] ) && '' !== trim( $info['changelog'] ) ? self::markdown( $info['changelog'] ) : '<p>' . esc_html__( 'No release notes.', 'cielo-license-client' ) . '</p>',
			),
		);
		return $details;
	}

	/** A small, safe Markdown to HTML for release notes: headings, lists, bold, code, links. */
	public static function markdown( $text ) {
		$html = '';
		$list = false;
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line   = rtrim( $line );
			$inline = function ( $t ) {
				$t = esc_html( $t );
				$t = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $t );
				$t = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $t );
				return preg_replace_callback(
					'/\[([^\]]+)\]\((https:\/\/[^\s)]+)\)/',
					function ( $m ) {
						return '<a href="' . esc_url( html_entity_decode( $m[2] ) ) . '">' . $m[1] . '</a>';
					},
					$t
				);
			};
			if ( preg_match( '/^\s*[-*]\s+(.*)$/', $line, $m ) ) {
				$html .= ( $list ? '' : '<ul>' ) . '<li>' . $inline( $m[1] ) . '</li>';
				$list  = true;
				continue;
			}
			if ( $list ) {
				$html .= '</ul>';
				$list  = false;
			}
			if ( preg_match( '/^#{1,6}\s+(.*)$/', $line, $m ) ) {
				$html .= '<h4>' . $inline( $m[1] ) . '</h4>';
			} elseif ( '' !== trim( $line ) ) {
				$html .= '<p>' . $inline( $line ) . '</p>';
			}
		}
		return wp_kses_post( $html . ( $list ? '</ul>' : '' ) );
	}

	/** Whether a signed answer's "includes" list has a type. */
	protected function answer_includes( array $data, $type ) {
		return in_array( $type, array_map( 'trim', explode( ',', isset( $data['includes'] ) ? (string) $data['includes'] : '' ) ), true );
	}

	/** Under "There is a new version…" on the Plugins screen: why there is no "update now" link. */
	public function update_message( $plugin_data, $response ) {
		if ( ! empty( $response->package ) ) {
			return;
		}
		$held = $this->held_text();
		if ( '' !== $held ) {
			echo ' <strong>' . esc_html( $held ) . '</strong>';
			return;
		}
		echo ' <strong>' . esc_html( $this->status_text( $this->is_active() ? ( $this->includes( 'updates' ) ? 'valid' : 'no_updates' ) : $this->get()['status'] ) ) . '</strong>';
	}

	/* ---------- The License box ---------- */

	/** Words for a status, for the License box and messages. */
	public function status_text( $status, $data = array() ) {
		if ( $this->closed() ) {
			return $this->closing_text();
		}
		switch ( $status ) {
			case 'valid':
				return __( 'Active on this site.', 'cielo-license-client' );
			case 'no_updates':
				return __( 'Your license\'s plan does not include updates. Upgrade it on the store to get new versions.', 'cielo-license-client' );
			case 'unreachable':
				return __( 'The license server did not answer. Please try again later.', 'cielo-license-client' );
			case 'site_inactive':
				return __( 'Not active on this site. Click Activate.', 'cielo-license-client' );
			case 'domain_limit':
				/* translators: %s: the site that holds the license */
				return sprintf( __( 'This license is already active on %s. Move it here, use this site as a staging copy for 14 days, or deactivate it there first.', 'cielo-license-client' ), ! empty( $data['domain'] ) ? sanitize_text_field( (string) $data['domain'] ) : ( '' !== $this->get()['held_by'] ? $this->get()['held_by'] : __( 'another site', 'cielo-license-client' ) ) );
			case 'site_blocked':
				return __( 'The store does not serve this site. Please contact the store.', 'cielo-license-client' );
			case 'staging_used':
				return __( 'This staging copy\'s 14 days have ended. Move the license here, or use a key of its own.', 'cielo-license-client' );
			case 'staging_limit':
				return __( 'This license already has 3 staging copies running. Wait for one to end, or deactivate it there.', 'cielo-license-client' );
			case 'expired':
				if ( 'grace' === $this->state() && 'licensed' === $this->terms()['features'] ) {
					/* translators: 1: date the license ended, 2: date */
					return sprintf( __( 'This license ended on %1$s. Its premium features keep working through %2$s; renew the license to keep them.', 'cielo-license-client' ), $this->get()['expires'], gmdate( 'Y-m-d', $this->grace_ends() ) );
				}
				if ( $this->stopped() ) {
					return __( 'This license has ended, and the plugin has stopped. Renew the license to use it again.', 'cielo-license-client' );
				}
				if ( ! $this->features_unlocked() ) {
					return __( 'This license has ended. The plugin keeps working without its premium features; renew the license to use them again.', 'cielo-license-client' );
				}
				if ( 'update' === $this->offers()['unlicensed'] ) {
					return __( 'This license has ended. The plugin keeps working and still gets updates.', 'cielo-license-client' );
				}
				return __( 'This license has ended. The plugin keeps working; updates need a renewed license.', 'cielo-license-client' );
			case 'revoked':
				return __( 'This license has been turned off. Please contact the store.', 'cielo-license-client' );
			case 'replaced':
				return __( 'The store replaced this license key with a new one. Enter the new key from your license email, or from your licenses on the store.', 'cielo-license-client' );
			case 'email_mismatch':
				return __( 'This key belongs to a different email address. Use the email the key was sent to.', 'cielo-license-client' );
			case 'invalid':
			case 'wrong_plugin':
				return __( 'This key was not found for this plugin. Check the key in your license email.', 'cielo-license-client' );
			default:
				// The store may let sites without a license update too (its "Sites without
				// a license: Can update"): then a license brings no updates of its own.
				if ( 'trial' === $this->state() ) {
					$days = max( 1, (int) ceil( ( $this->trial_ends() - time() ) / DAY_IN_SECONDS ) );
					/* translators: 1: days left, 2: date */
					return sprintf( _n( 'Free trial: %1$d day left (through %2$s). Everything works until then.', 'Free trial: %1$d days left (through %2$s). Everything works until then.', $days, 'cielo-license-client' ), $days, wp_date( 'Y-m-d', $this->trial_ends() ) );
				}
				if ( $this->stopped() ) {
					return __( 'The free trial has ended, and the plugin has stopped. Add a license to use it.', 'cielo-license-client' );
				}
				if ( ! $this->features_unlocked() ) {
					return 'trial_ended' === $this->state()
						? __( 'The free trial has ended. The plugin keeps working; its premium features need a license.', 'cielo-license-client' )
						: __( 'No license yet. The plugin works without one; its premium features need a license.', 'cielo-license-client' );
				}
				$unlicensed = $this->offers()['unlicensed'];
				if ( '' === $unlicensed ) { // Older server: go by its last keyless answer.
					$anon       = get_transient( 'cls_client_anon_' . md5( $this->args['option'] ) );
					$unlicensed = is_array( $anon ) && ! empty( $anon['package'] ) ? 'update' : 'nothing';
				}
				if ( 'update' === $unlicensed ) {
					return __( 'No license yet. The plugin works and gets updates without one; a license is optional.', 'cielo-license-client' );
				}
				return __( 'No license yet. The plugin works without one; a license brings updates.', 'cielo-license-client' );
		}
	}

	/**
	 * In the License box: the plans on sale with their prices, each with a Buy
	 * button when $buy; and, for a paid license, the link to manage it.
	 */
	protected function render_plans( $buy ) {
		$license = $this->get();
		if ( '' !== $license['key'] && ! in_array( $license['plan'], array( '', 'free' ), true ) && '' !== $this->account_url() ) {
			echo '<p><a href="' . esc_url( $this->account_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Manage my subscription', 'cielo-license-client' ) . '</a></p>';
		}
		if ( ! $buy || ! $this->plans() ) {
			return;
		}
		$id = $this->args['option'];
		?>
		<table class="widefat striped" style="max-width:720px;margin:1em 0">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Plan', 'cielo-license-client' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Price', 'cielo-license-client' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Sites', 'cielo-license-client' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Includes', 'cielo-license-client' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Buy', 'cielo-license-client' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $this->plans() as $plan ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $plan['name'] ); ?></strong></td>
					<td><?php echo esc_html( $plan['price'] ); ?></td>
					<td><?php echo esc_html( $plan['sites'] ? number_format_i18n( $plan['sites'] ) : __( 'No limit', 'cielo-license-client' ) ); ?></td>
					<td><?php echo esc_html( implode( ', ', $plan['includes'] ) ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( $id ); ?>">
							<input type="hidden" name="plan" value="<?php echo esc_attr( $plan['id'] ); ?>">
							<?php wp_nonce_field( $id, $id . '_nonce', true ); ?>
							<button class="button" name="do" value="buy" aria-label="<?php /* translators: %s: plan name */ echo esc_attr( sprintf( __( 'Buy %s', 'cielo-license-client' ), $plan['name'] ) ); ?>"><?php esc_html_e( 'Buy', 'cielo-license-client' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Buy opens the store\'s checkout, where you see the final price with any tax. The license turns on here by itself once it is paid.', 'cielo-license-client' ); ?></p>
		<?php
	}

	/** The License box: put it on your settings page. Administrators only. */
	public function render_box() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$id      = $this->args['option'];
		$license = $this->get();
		$active  = $this->is_active();
		$claim   = $this->pending_claim();
		$offers  = $this->offers();
		$buttons = $offers['free'] || $offers['buy'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a notice after a redirect.
		$message = isset( $_GET[ $id . '_msg' ] ) ? sanitize_text_field( wp_unslash( $_GET[ $id . '_msg' ] ) ) : '';
		?>
		<div class="card" id="<?php echo esc_attr( $id ); ?>" style="max-width:760px">
			<h2 class="title"><?php esc_html_e( 'License', 'cielo-license-client' ); ?></h2>
			<?php if ( '' !== $message ) : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html( $message ); ?></p></div>
			<?php endif; ?>
			<?php if ( $this->closing() ) : ?>
				<div class="notice notice-<?php echo $this->closed() ? 'info' : 'warning'; ?> inline"><p><?php echo esc_html( $this->closing_text() ); ?></p></div>
			<?php endif; ?>
			<?php foreach ( $this->moves() as $move ) : ?>
				<?php if ( $move['at'] > time() ) : ?>
					<div class="notice notice-info inline"><p>
					<?php
					/* translators: 1: host name, 2: date */
					echo esc_html( sprintf( __( 'The license server moves to %1$s on %2$s. This site follows by itself; your license stays the same.', 'cielo-license-client' ), (string) wp_parse_url( $move['url'], PHP_URL_HOST ), wp_date( 'Y-m-d', $move['at'] ) ) );
					?>
					</p></div>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php if ( ! $this->closed() && '' !== $license['key'] && $license['ok'] && time() - (int) $license['ok'] > self::GRACE ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'The license server has not answered for more than 30 days. The plugin keeps working; updates resume once it answers again.', 'cielo-license-client' ); ?></p></div>
			<?php endif; ?>
			<?php if ( 'full' === $this->local_mode() ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'Local mode: this site has a local address and has not reached the license server yet. The plugin works fully here.', 'cielo-license-client' ); ?></p></div>
			<?php elseif ( 'free' === $this->local_mode() ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'Local mode: this site has a local address and has not reached the license server yet. Licensed features stay off here until it reaches the license server.', 'cielo-license-client' ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== $license['notice'] ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( $license['notice'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $this->closed() ) : ?>
			<p><strong><?php esc_html_e( 'Status:', 'cielo-license-client' ); ?></strong>
				<?php echo esc_html( $this->status_text( ( '' !== $license['key'] && $this->site() !== $license['site'] ) ? 'site_inactive' : $license['status'] ) ); ?>
				<?php if ( $active ) : ?>
					<?php if ( '' !== $license['plan'] ) : ?>
						&middot; <?php echo esc_html( sprintf( /* translators: 1: plan, 2: what it includes, such as "updates, templates" */ __( 'Plan: %1$s (%2$s)', 'cielo-license-client' ), $license['plan'], implode( ', ', $license['includes'] ) ) ); ?>
					<?php endif; ?>
					&middot; <?php echo esc_html( 'lifetime' === $license['expires'] || '' === $license['expires'] ? __( 'Lifetime', 'cielo-license-client' ) : sprintf( /* translators: %s: date */ __( 'Through %s', 'cielo-license-client' ), $license['expires'] ) ); ?>
				<?php endif; ?>
			</p>
			<?php endif; ?>
			<?php if ( $this->closed() ) : ?>
				<?php // The notice above says it all. ?>
			<?php elseif ( $this->stopped() ) : ?>
				<p><strong><?php esc_html_e( 'The plugin has stopped on this site:', 'cielo-license-client' ); ?></strong> <?php echo esc_html( $this->args['closed_off'] ); ?></p>
			<?php elseif ( '' !== $this->args['premium_off'] && ! $this->features_unlocked() ) : ?>
				<p><strong><?php esc_html_e( 'Premium features are off on this site:', 'cielo-license-client' ); ?></strong> <?php echo esc_html( $this->args['premium_off'] ); ?></p>
			<?php endif; ?>
			<?php $this->render_plans( ! $active && ! $claim && $offers['buy'] ); ?>
			<?php $this->render_items(); ?>
			<?php if ( '' !== $this->usage_terms() ) : ?>
				<p class="description"><?php echo nl2br( esc_html( $this->usage_terms() ) ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( $id ); ?>">
				<?php wp_nonce_field( $id, $id . '_nonce' ); ?>
				<?php if ( $this->closed() ) : ?>
					<button class="button" name="do" value="check"><?php esc_html_e( 'Check now', 'cielo-license-client' ); ?></button>
				<?php elseif ( $claim && ! $active ) : ?>
					<p id="<?php echo esc_attr( $id ); ?>_waiting"><span class="spinner is-active" style="float:none;margin:0 6px 0 0"></span>
						<?php
						if ( 'buy' === $claim['kind'] ) {
							esc_html_e( 'Waiting for your order. Finish the purchase in the store\'s checkout; the license turns on here by itself once it is paid.', 'cielo-license-client' );
						} else {
							/* translators: %s: email address */
							echo esc_html( sprintf( __( 'We emailed a link to %s. Open it and click Confirm; the license turns on here by itself.', 'cielo-license-client' ), $claim['email'] ) );
						}
						?>
					</p>
					<p>
						<button class="button" name="do" value="check_claim"><?php esc_html_e( 'Check now', 'cielo-license-client' ); ?></button>
						<button class="button-link" name="do" value="cancel_claim"><?php esc_html_e( 'Cancel', 'cielo-license-client' ); ?></button>
					</p>
					<script>
					( function () {
						var tries = 0, form = new FormData();
						form.append( 'action', <?php echo wp_json_encode( $id . '_poll' ); ?> );
						form.append( 'nonce', <?php echo wp_json_encode( wp_create_nonce( $id . '_poll' ) ); ?> );
						function poll() {
							if ( ++tries > 360 ) { return; } // About half an hour; Check now still works.
							fetch( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', body: form, credentials: 'same-origin' } )
								.then( function ( r ) { return r.json(); } )
								.then( function ( r ) {
									if ( ! r || ! r.data || 'pending' === r.data.status ) { setTimeout( poll, 5000 ); return; }
									var url = new URL( window.location.href );
									if ( r.data.message ) { url.searchParams.set( <?php echo wp_json_encode( $id . '_msg' ); ?>, r.data.message ); }
									url.hash = '';
									window.location.replace( url.toString() );
								} )
								.catch( function () { setTimeout( poll, 15000 ); } );
						}
						poll(); // The page itself never waits for the license server.
					} )();
					</script>
				<?php elseif ( '' === $license['key'] || ! $active ) : ?>
					<?php if ( '' !== $license['key'] && ( 'domain_limit' === $license['status'] || $this->site() !== $license['site'] ) ) : ?>
						<p><?php echo esc_html( $this->status_text( 'domain_limit' ) ); ?></p>
						<p>
							<button class="button button-primary" name="do" value="move"><?php esc_html_e( 'Move the license here', 'cielo-license-client' ); ?></button>
							<button class="button" name="do" value="staging"><?php esc_html_e( 'This is a staging copy (14 days)', 'cielo-license-client' ); ?></button>
						</p>
						<p class="description">
							<?php
							/* translators: %s: this site's domain */
							echo esc_html( sprintf( __( 'Move frees the other site and activates %s. A staging copy gets updates for 14 days without using a site. Both send the saved email and key with this site\'s address.', 'cielo-license-client' ), $this->site() ) );
							?>
						</p>
					<?php endif; ?>
					<?php if ( $buttons ) : ?>
						<?php if ( $offers['free'] ) : ?>
							<p><label><?php esc_html_e( 'Email for the license', 'cielo-license-client' ); ?><br><input type="email" name="claim_email" class="regular-text" value="<?php echo esc_attr( '' !== $license['email'] ? $license['email'] : get_option( 'admin_email' ) ); ?>"></label></p>
						<?php endif; ?>
						<?php if ( $offers['free'] || ! $this->plans() ) : ?>
						<p>
							<?php if ( $offers['free'] ) : ?>
								<button class="button button-primary" name="do" value="get_free"><?php esc_html_e( 'Get license', 'cielo-license-client' ); ?></button>
							<?php endif; ?>
							<?php if ( $offers['buy'] && ! $this->plans() ) : ?>
								<button class="button<?php echo $offers['free'] ? '' : ' button-primary'; ?>" name="do" value="buy"><?php esc_html_e( 'Buy a license', 'cielo-license-client' ); ?></button>
							<?php elseif ( '' !== $offers['buy_url'] && ! $offers['buy'] ) : ?>
								<a class="button" href="<?php echo esc_url( $offers['buy_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Buy a license', 'cielo-license-client' ); ?></a>
							<?php endif; ?>
						</p>
						<p class="description">
							<?php
							/* translators: %s: this site's domain */
							echo esc_html( sprintf( __( 'Sends the email and this site\'s address (%s) to the license server. You get an email with a link to confirm; nothing else to copy or paste.', 'cielo-license-client' ), $this->site() ) );
							?>
						</p>
						<?php endif; ?>
						<details style="margin:1em 0"><summary><?php esc_html_e( 'Already have a key?', 'cielo-license-client' ); ?></summary>
					<?php elseif ( '' !== $offers['buy_url'] ) : ?>
						<p><a class="button" href="<?php echo esc_url( $offers['buy_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Buy a license', 'cielo-license-client' ); ?></a></p>
					<?php endif; ?>
					<p><label><?php esc_html_e( 'License email', 'cielo-license-client' ); ?><br><input type="email" name="license_email" class="regular-text" value="<?php echo esc_attr( $license['email'] ); ?>"></label></p>
					<p><label><?php esc_html_e( 'License key', 'cielo-license-client' ); ?><br><input type="text" name="license_key" class="regular-text code" autocomplete="off"></label></p>
					<p class="description">
						<?php
						/* translators: %s: this site's domain */
						echo esc_html( sprintf( __( 'Activating sends the email, the key and this site\'s address (%s) to the license server.', 'cielo-license-client' ), $this->site() ) );
						if ( '' !== $this->args['get_url'] ) {
							echo ' <a href="' . esc_url( $this->args['get_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get a key', 'cielo-license-client' ) . '</a>';
						}
						?>
					</p>
					<button class="button<?php echo ( $buttons ) ? '' : ' button-primary'; ?>" name="do" value="activate"><?php esc_html_e( 'Activate', 'cielo-license-client' ); ?></button>
					<?php if ( $buttons ) : ?>
						</details>
					<?php endif; ?>
				<?php else : ?>
					<?php if ( '' !== $license['staging'] ) : ?>
						<p><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Staging copy: updates through %s, without using a site. Move the license here to keep this site.', 'cielo-license-client' ), $license['staging'] ) ); ?>
							<button class="button-link" name="do" value="move"><?php esc_html_e( 'Move the license here', 'cielo-license-client' ); ?></button></p>
					<?php endif; ?>
					<button class="button" name="do" value="check"><?php esc_html_e( 'Check now', 'cielo-license-client' ); ?></button>
					<button class="button" name="do" value="deactivate"><?php esc_html_e( 'Deactivate on this site', 'cielo-license-client' ); ?></button>
				<?php endif; ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em;border-top:1px solid #dcdcde">
				<input type="hidden" name="action" value="<?php echo esc_attr( $id ); ?>">
				<?php wp_nonce_field( $id, $id . '_nonce' ); ?>
				<h3><?php esc_html_e( 'System report', 'cielo-license-client' ); ?></h3>
				<p class="description">
					<?php
					/* translators: %s: plugin name */
					echo esc_html( sprintf( __( 'About twice a day, with WordPress\'s update check, %s tells the license server this site\'s address, the plugin\'s version, whether it is active and licensed, and the WordPress and PHP versions. Unless you choose the minimum, it also sends a system report so problems can be reproduced: web server, database, memory limits, language, theme and parent theme, the version of the license code, and the other active plugins with their versions. No names, email addresses, users or content are sent. When the plugin is turned off or deleted, it tells the license server that too.', 'cielo-license-client' ), $this->args['name'] ) );
					?>
				</p>
				<p><label><input type="checkbox" name="report_minimum" value="1" <?php checked( 'minimum', self::report_level() ); ?>> <?php esc_html_e( 'Send only the minimum', 'cielo-license-client' ); ?></label>
					<button class="button" name="do" value="report"><?php esc_html_e( 'Save', 'cielo-license-client' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'This choice applies to every plugin on this site that uses the same license client.', 'cielo-license-client' ); ?></p>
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
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$back = wp_get_referer() ? wp_get_referer() : admin_url();
		if ( ( 'get_free' === $do && ! $this->offers()['free'] ) || ( 'buy' === $do && ! $this->offers()['buy'] ) ) {
			$message = __( 'The store does not offer this right now.', 'cielo-license-client' );
		} elseif ( 'get_free' === $do || 'buy' === $do ) {
			$result = $this->claim(
				'buy' === $do ? 'buy' : 'free',
				isset( $_POST['claim_email'] ) ? sanitize_email( wp_unslash( $_POST['claim_email'] ) ) : ( isset( $_POST['plan'] ) ? '' : get_option( 'admin_email' ) ), // The checkout asks for the email.
				remove_query_arg( $id . '_msg', $back ),
				isset( $_POST['plan'] ) ? sanitize_key( wp_unslash( $_POST['plan'] ) ) : ''
			);
			if ( ! is_wp_error( $result ) && 'checkout' === $result['status'] ) {
				// The store's checkout, on another site: the address came from the license server.
				wp_redirect( esc_url_raw( (string) $result['checkout_url'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The store is another site by design.
				exit;
			}
			$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'Check your email and click the link in it.', 'cielo-license-client' );
		} elseif ( 'item' === $do ) {
			$result  = $this->install_item( isset( $_POST['item'] ) ? sanitize_key( wp_unslash( $_POST['item'] ) ) : '' );
			/* translators: 1: item, 2: version */
			$message = is_wp_error( $result ) ? $result->get_error_message() : sprintf( __( 'Installed: %1$s %2$s.', 'cielo-license-client' ), $result['title'], $result['version'] );
		} elseif ( 'check_claim' === $do ) {
			$result  = $this->poll_claim();
			$message = is_wp_error( $result ) ? $result->get_error_message() : ( 'active' === $result ? __( 'License activated. This site now gets updates.', 'cielo-license-client' ) : __( 'Not confirmed yet.', 'cielo-license-client' ) );
		} elseif ( 'cancel_claim' === $do ) {
			$this->forget_claim();
			$message = __( 'Request cancelled.', 'cielo-license-client' );
		} elseif ( 'activate' === $do ) {
			$result = $this->activate(
				isset( $_POST['license_email'] ) ? sanitize_email( wp_unslash( $_POST['license_email'] ) ) : '',
				isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : ''
			);
			$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'License activated. This site now gets updates.', 'cielo-license-client' );
		} elseif ( 'move' === $do || 'staging' === $do ) {
			$saved   = $this->get();
			$result  = $this->activate( $saved['email'], $saved['key'], $do );
			$message = is_wp_error( $result ) ? $result->get_error_message() : ( 'staging' === $do ? __( 'Staging copy: this site gets updates for 14 days without using a site.', 'cielo-license-client' ) : __( 'License moved here. This site now gets updates.', 'cielo-license-client' ) );
		} elseif ( 'report' === $do ) {
			$minimum = ! empty( $_POST['report_minimum'] );
			update_option( self::REPORT_OPTION, $minimum ? 'minimum' : 'full' );
			$message = $minimum ? __( 'Saved: only the minimum is sent from now on.', 'cielo-license-client' ) : __( 'Saved: the full system report is sent from now on.', 'cielo-license-client' );
		} elseif ( 'deactivate' === $do ) {
			$result  = $this->deactivate();
			$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'License deactivated on this site. You can now activate it on another site.', 'cielo-license-client' );
		} else {
			$this->fresh = true;
			$data        = $this->check( true );
			$message = null === $data ? __( 'The license server did not answer. Please try again later.', 'cielo-license-client' ) : $this->status_text( $data['status'], $data );
			delete_site_transient( 'update_plugins' );
		}
		if ( in_array( $do, array( 'activate', 'move', 'check_claim', 'check' ), true ) ) {
			$this->refresh_catalog(); // Only asks when the library or this license changed.
		}
		wp_safe_redirect( add_query_arg( $id . '_msg', rawurlencode( $message ), remove_query_arg( $id . '_msg', $back ) ) . '#' . $id );
		exit;
	}
}
