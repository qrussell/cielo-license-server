<?php
/**
 * Tabs on the bigger admin screens (Licenses > Settings and Licenses > Setup), the
 * "Find a setting" box, and the order of the Licenses menu.
 *
 * Every tab is in the page at once and only the chosen one shows, so changing tabs
 * keeps what was typed and Save saves the whole form. The tabs are plain links
 * (&tab=plans), so they also work without scripts; assets/admin.js switches them
 * in place, and follows links to a section (#cls-plans) to the tab that has it.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Tabs {

	/** The Licenses menu from top to bottom; each inner list is a group with a line above it. */
	const ORDER = array(
		array( 'edit.php?post_type=cielo_license', 'post-new.php?post_type=cielo_license', 'cls-sites', 'cls-installs' ),
		array( 'cls-settings', 'cls-library' ),
		array( 'cls-setup', 'cls-integrate', 'cls-nodes' ),
		array( 'cls-audit' ),
	);

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'order_menu' ), 100 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'scripts' ), 20 );
	}

	/** Licenses > Settings: tab => [label, what is on it]. */
	public static function settings() {
		return array(
			'products' => array( __( 'Products', 'cielo-license-server' ), __( 'One card per plugin: free and paid licenses, updates, and what it does without a license.', 'cielo-license-server' ) ),
			'plans'    => array( __( 'Plans', 'cielo-license-server' ), __( 'The kinds of license you give or sell for each plugin, with their prices.', 'cielo-license-server' ) ),
			'store'    => array( __( 'Store', 'cielo-license-server' ), __( 'Your store\'s name, customer pages, license terms and colors.', 'cielo-license-server' ) ),
			'emails'   => array( __( 'Emails', 'cielo-license-server' ), __( 'Renewal reminders, the text of each email, and the emails sent.', 'cielo-license-server' ) ),
			'rules'    => array( __( 'Site rules', 'cielo-license-server' ), __( 'Sites that need no license, and test sites that don\'t count toward one.', 'cielo-license-server' ) ),
			'plugins'  => array( __( 'Client plugins', 'cielo-license-server' ), __( 'How your plugins reach and trust this server, and how it reads GitHub.', 'cielo-license-server' ) ),
			'webhooks' => array( __( 'Webhooks', 'cielo-license-server' ), __( 'Tell other systems when licenses change.', 'cielo-license-server' ) ),
			'advanced' => array( __( 'Advanced', 'cielo-license-server' ), __( 'Cloudflare and other proxies, and what happens when this plugin is deleted.', 'cielo-license-server' ) ),
		);
	}

	/** Licenses > Setup: tab => [label, what is on it]. */
	public static function setup() {
		return array(
			'checklist' => array( __( 'Checklist', 'cielo-license-server' ), __( 'The steps to go live, and two quick checks.', 'cielo-license-server' ) ),
			'key'       => array( __( 'Signing key', 'cielo-license-server' ), __( 'The public key for your plugins, its backup, and changing it.', 'cielo-license-server' ) ),
			'backups'   => array( __( 'Backup and restore', 'cielo-license-server' ), __( 'Download every license, or bring licenses back from a file.', 'cielo-license-server' ) ),
			'closing'   => array( __( 'Close or move', 'cielo-license-server' ), __( 'Retire a product, stop running this server, or move it to another address.', 'cielo-license-server' ) ),
		);
	}

	/** The address of a tab: url( 'cls-settings', 'plans' ), with a section to scroll to if given. */
	public static function url( $page, $tab = '', $section = '' ) {
		return admin_url( 'edit.php?post_type=cielo_license&page=' . $page . ( '' !== $tab ? '&tab=' . $tab : '' ) . ( '' !== $section ? '#' . $section : '' ) );
	}

	/** The tab asked for in the address, or the first one. */
	public static function current( $tabs ) {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		return isset( $tabs[ $tab ] ) ? $tab : (string) key( $tabs );
	}

	/** The row of tabs, and the line that says what is on each. */
	public static function nav( $page, $tabs, $current ) {
		echo '<nav class="nav-tab-wrapper cls-tabs" aria-label="' . esc_attr__( 'Sections of this page', 'cielo-license-server' ) . '">';
		foreach ( $tabs as $tab => $def ) {
			echo '<a class="nav-tab' . ( $tab === $current ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $page, $tab ) ) . '" data-cls-tab="' . esc_attr( $tab ) . '"' . ( $tab === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $def[0] ) . '</a>';
		}
		echo '</nav>';
		foreach ( $tabs as $tab => $def ) {
			self::open( $tab, $current, 'cls-tab-intro' );
			echo '<p>' . esc_html( $def[1] ) . '</p></div>';
		}
	}

	/**
	 * Opens a part of the page that shows on one tab, or on several (names with spaces
	 * between them). Close it with </div>.
	 */
	public static function open( $tabs, $current, $css = '' ) {
		echo '<div class="' . esc_attr( trim( 'cls-panel ' . $css ) ) . '" data-cls-panel="' . esc_attr( $tabs ) . '"' . ( in_array( $current, explode( ' ', $tabs ), true ) ? '' : ' hidden' ) . '>';
	}

	/** The "Find a setting" box. Its results come from the page itself, plus elsewhere(). */
	public static function finder() {
		?>
		<div class="cls-find" hidden data-cls-elsewhere="<?php echo esc_attr( (string) wp_json_encode( self::elsewhere() ) ); ?>">
			<label class="screen-reader-text" for="cls-find"><?php esc_html_e( 'Find a setting', 'cielo-license-server' ); ?></label>
			<input type="search" id="cls-find" autocomplete="off" aria-controls="cls-find-results" placeholder="<?php esc_attr_e( 'Find a setting, such as price or betas', 'cielo-license-server' ); ?>">
			<div id="cls-find-results" class="cls-find-results" hidden></div>
			<span class="screen-reader-text" role="status" id="cls-find-count"></span>
		</div>
		<?php
	}

	/** What people look for in Settings that is on another screen: [label, where, address, more words]. */
	private static function elsewhere() {
		$setup = __( 'Setup', 'cielo-license-server' );
		return array(
			array( __( 'Go-live checklist', 'cielo-license-server' ), $setup, self::url( 'cls-setup', 'checklist' ), 'steps start install' ),
			array( __( 'Check the address', 'cielo-license-server' ), $setup, self::url( 'cls-setup', 'checklist', 'cls-checks' ), 'api test dns' ),
			array( __( 'Send me a test email', 'cielo-license-server' ), $setup, self::url( 'cls-setup', 'checklist', 'cls-checks' ), 'smtp mail' ),
			array( __( 'Signing key backup', 'cielo-license-server' ), $setup, self::url( 'cls-setup', 'key', 'cls-key-backup' ), 'secret download public' ),
			array( __( 'Change the signing key', 'cielo-license-server' ), $setup, self::url( 'cls-setup', 'key', 'cls-key-change' ), 'rotate next leaked' ),
			array( __( 'Backup of all licenses', 'cielo-license-server' ), $setup, self::url( 'cls-setup', 'backups', 'cls-backup' ), 'download export json csv' ),
			array( __( 'Restore licenses', 'cielo-license-server' ), $setup, self::url( 'cls-setup', 'backups', 'cls-restore' ), 'import csv json' ),
			array( __( 'Close or move the store', 'cielo-license-server' ), $setup, self::url( 'cls-setup', 'closing', 'cls-closing' ), 'retire shut down server' ),
			array( __( 'SDK and cielo-license.json', 'cielo-license-server' ), __( 'Integrate', 'cielo-license-server' ), self::url( 'cls-integrate' ), 'download plugin developer' ),
			array( __( 'Shops and backup servers', 'cielo-license-server' ), __( 'Nodes', 'cielo-license-server' ), self::url( 'cls-nodes' ), 'store sell master' ),
			array( __( 'Templates and add-ons', 'cielo-license-server' ), __( 'Library', 'cielo-license-server' ), self::url( 'cls-library' ), 'upload download' ),
			array( __( 'Block a site', 'cielo-license-server' ), __( 'Sites', 'cielo-license-server' ), self::url( 'cls-sites' ), 'abuse' ),
			array( __( 'Who changed what', 'cielo-license-server' ), __( 'Audit log', 'cielo-license-server' ), self::url( 'cls-audit' ), 'history' ),
		);
	}

	/**
	 * Puts the Licenses menu in ORDER: licenses and sites first, then what you sell,
	 * then the server itself. Names and addresses stay as they were. Items this does
	 * not know (the help guide, another plugin's page) follow at the end.
	 */
	public static function order_menu() {
		global $submenu;
		$parent = 'edit.php?post_type=cielo_license';
		if ( empty( $submenu[ $parent ] ) ) {
			return;
		}
		$left = $submenu[ $parent ];
		$out  = array();
		foreach ( self::ORDER as $n => $group ) {
			$line = $n > 0;
			foreach ( $group as $slug ) {
				foreach ( $left as $key => $item ) {
					if ( $slug === $item[2] ) {
						if ( $line ) {
							$item[4] = trim( ( isset( $item[4] ) ? $item[4] : '' ) . ' cls-menu-line' );
							$line    = false;
						}
						$out[] = $item;
						unset( $left[ $key ] );
					}
				}
			}
		}
		$submenu[ $parent ] = array_merge( $out, array_values( $left ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Orders this plugin's own menu.
		add_action( 'admin_head', array( __CLASS__, 'menu_style' ) );
	}

	/** The thin lines between the menu's groups. On every admin screen, since the menu is. */
	public static function menu_style() {
		echo '<style>#adminmenu .wp-submenu li.cls-menu-line{margin-top:6px;padding-top:6px;border-top:1px solid rgba(255,255,255,.16)}</style>';
	}

	public static function scripts() {
		$screen = get_current_screen();
		if ( ! $screen || ( false === strpos( (string) $screen->id, 'cls-settings' ) && false === strpos( (string) $screen->id, 'cls-setup' ) ) ) {
			return;
		}
		wp_enqueue_script( 'cls-admin', plugins_url( 'assets/admin.js', CLS_FILE ), array(), CLS_VERSION, true );
		wp_localize_script(
			'cls-admin',
			'clsAdmin',
			array(
				'none'     => __( 'Nothing found. Try another word.', 'cielo-license-server' ),
				/* translators: %d: number of results */
				'found'    => __( '%d found', 'cielo-license-server' ),
				/* translators: %d: number of results left out */
				'more'     => __( '%d more. Add a word, such as the plugin\'s name.', 'cielo-license-server' ),
				'unsaved'  => __( 'You have unsaved changes.', 'cielo-license-server' ),
				'sections' => __( 'Settings of this product', 'cielo-license-server' ),
			)
		);
	}
}
