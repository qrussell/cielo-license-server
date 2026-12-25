<?php
/**
 * Help everywhere in the admin: links to the guide next to each section, a Help tab
 * (top right of every Licenses screen) and a "Help guide" item in the Licenses menu.
 *
 * The guide is docs/GUIDE.md. Links go to its copy on GitHub; the cls_help_url filter
 * can point them somewhere else (such as your own copy of the guide).
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Help {

	const GUIDE = 'https://github.com/qrussell/cielo-license-server/blob/main/docs/GUIDE.md';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 99 );
		add_action( 'current_screen', array( __CLASS__, 'tabs' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
	}

	/** The guide's address, at a section (a heading's anchor, such as "ending-support"). */
	public static function url( $anchor = '' ) {
		$url = self::GUIDE . ( '' !== $anchor ? '#' . $anchor : '' );
		return (string) apply_filters( 'cls_help_url', $url, $anchor );
	}

	/** A "Help: ..." link to a section of the guide, opening in a new tab. */
	public static function link( $anchor, $label = '' ) {
		$label = '' !== $label ? $label : __( 'Help', 'cielo-license-server' );
		return '<a class="cls-help-link" href="' . esc_url( self::url( $anchor ) ) . '" target="_blank" rel="noopener noreferrer">'
			. '<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>' . esc_html( $label )
			. '<span class="screen-reader-text"> ' . esc_html__( '(opens the help guide in a new tab)', 'cielo-license-server' ) . '</span></a>';
	}

	/** Echoes link(). */
	public static function the_link( $anchor, $label = '' ) {
		echo self::link( $anchor, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in link().
	}

	/** Licenses > Help guide: opens the whole guide. */
	public static function menu() {
		global $submenu;
		$parent = 'edit.php?post_type=cielo_license';
		if ( current_user_can( 'manage_options' ) && isset( $submenu[ $parent ] ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Adds a link to the guide at the end of the Licenses menu.
			$submenu[ $parent ][] = array( __( 'Help guide', 'cielo-license-server' ), 'manage_options', self::url() );
		}
	}

	/** Is this one of the plugin's admin screens? */
	private static function ours( $screen ) {
		return $screen && ( 'cielo_license' === $screen->post_type || false !== strpos( (string) $screen->id, 'cls-' ) );
	}

	public static function styles() {
		if ( self::ours( get_current_screen() ) ) {
			wp_enqueue_style( 'cls-admin', plugins_url( 'assets/admin.css', CLS_FILE ), array(), CLS_VERSION );
		}
	}

	/** Sections of the guide that help on each screen: [anchor, title, what it explains]. */
	public static function topics( $screen_id ) {
		$licenses = array(
			array( '5-give-out-licenses', __( 'Give out licenses', 'cielo-license-server' ), __( 'Free sign-up, the Get license button, WooCommerce orders and licenses made by hand.', 'cielo-license-server' ) ),
			array( 'by-hand', __( 'Make a license by hand', 'cielo-license-server' ), __( 'Every field on the license screen: owner, plan, updates through, sites at a time, status.', 'cielo-license-server' ) ),
			array( 'offline-keys-for-apps', __( 'Offline keys for apps', 'cielo-license-server' ), __( 'A license an app checks without internet, for one computer or any, and its limits.', 'cielo-license-server' ) ),
			array( '8-day-to-day', __( 'Day to day', 'cielo-license-server' ), __( 'Moves to a new domain, lost keys, changed emails, renewals, refunds and abuse.', 'cielo-license-server' ) ),
			array( 'copies-staging-sites-and-moves', __( 'Copies, staging sites and moves', 'cielo-license-server' ), __( 'Which sites count toward a license and how a site moves.', 'cielo-license-server' ) ),
			array( 'how-sites-are-counted', __( 'How sites are counted', 'cielo-license-server' ), __( 'Which sites use up a license, multisite networks, and what to do at the limit.', 'cielo-license-server' ) ),
			array( 'changing-plans-and-renewing', __( 'Changing plans, renewing and refunds', 'cielo-license-server' ), __( 'What customers can do under My licenses, and how unused time is credited.', 'cielo-license-server' ) ),
		);
		$map = array(
			'cls-settings'     => array(
				array( 'find-your-way-around', __( 'Find your way around', 'cielo-license-server' ), __( 'What is on each tab, and the box that finds any setting.', 'cielo-license-server' ) ),
				array( '4-add-a-product-for-each-plugin', __( 'Products', 'cielo-license-server' ), __( 'One card per plugin. What each field does, with common set-ups.', 'cielo-license-server' ) ),
				array( 'set-up-a-product-from-github', __( 'Set up a product from GitHub', 'cielo-license-server' ), __( 'Fill in a product and its plans from the plugin\'s cielo-license.json.', 'cielo-license-server' ) ),
				array( 'product-pages', __( 'Product pages', 'cielo-license-server' ), __( 'A public page per product, written in its repo, with the right sign-up or prices.', 'cielo-license-server' ) ),
				array( 'where-updates-come-from', __( 'Where updates come from', 'cielo-license-server' ), __( 'GitHub releases, another host or this server, and who gets betas.', 'cielo-license-server' ) ),
				array( 'sites-without-a-license', __( 'Sites without a license', 'cielo-license-server' ), __( 'What a plugin does before it has a license: update, see new versions, work fully.', 'cielo-license-server' ) ),
				array( 'premium-features', __( 'Premium features', 'cielo-license-server' ), __( 'Which features can need a license, and what the plugin says while they are off.', 'cielo-license-server' ) ),
				array( 'common-set-ups', __( 'Common set-ups', 'cielo-license-server' ), __( 'Free, paid, trial or free core: which settings to choose.', 'cielo-license-server' ) ),
				array( 'plans-several-license-types-per-plugin', __( 'Plans', 'cielo-license-server' ), __( 'Several license types per plugin: lifetime, yearly, monthly, templates, support.', 'cielo-license-server' ) ),
				array( 'prices', __( 'Prices', 'cielo-license-server' ), __( 'Set prices here; the WooCommerce products follow.', 'cielo-license-server' ) ),
				array( 'paid-add-ons-for-a-free-plugin', __( 'Paid add-ons for a free plugin', 'cielo-license-server' ), __( 'Sell a separate add-on and show it in the free plugin.', 'cielo-license-server' ) ),
				array( 'how-sites-are-counted', __( 'How sites are counted', 'cielo-license-server' ), __( 'Site limits, and how a multisite network counts.', 'cielo-license-server' ) ),
				array( 'ending-support', __( 'Ending support', 'cielo-license-server' ), __( 'Announce the last day of support with a year\'s notice.', 'cielo-license-server' ) ),
				array( 'full-access-allow-list', __( 'Full access (allow list)', 'cielo-license-server' ), __( 'Sites that get a product in full without a license.', 'cielo-license-server' ) ),
				array( 'test-and-staging-sites', __( 'Test and staging sites', 'cielo-license-server' ), __( 'Addresses that never use up a license.', 'cielo-license-server' ) ),
				array( 'renewal-reminders', __( 'Renewal reminders and emails', 'cielo-license-server' ), __( 'When owners are reminded, and changing the text of each email.', 'cielo-license-server' ) ),
				array( 'scripts-and-other-systems', __( 'Webhooks', 'cielo-license-server' ), __( 'Tell other systems when a license changes, and check who sent the message.', 'cielo-license-server' ) ),
				array( '3-set-up-your-store', __( 'Store and Client plugins', 'cielo-license-server' ), __( 'Store name, pages, terms, the License API address, signing key and proxies.', 'cielo-license-server' ) ),
			),
			'cls-sites'        => array(
				array( 'sites', __( 'Sites', 'cielo-license-server' ), __( 'The list, its filters, a site\'s page, CSV, and blocking a site.', 'cielo-license-server' ) ),
				array( 'system-report', __( 'System report', 'cielo-license-server' ), __( 'What a site sends about its setup, and what "minimum" leaves out.', 'cielo-license-server' ) ),
			),
			'cls-library'      => array(
				array( 'library-templates-content-and-add-ons', __( 'Library', 'cielo-license-server' ), __( 'Templates, content and add-ons for licensed sites, and how a plugin uses them.', 'cielo-license-server' ) ),
			),
			'cls-nodes'        => array(
				array( 'sell-from-several-stores', __( 'Sell from several stores', 'cielo-license-server' ), __( 'Shops on other sites that sell this server\'s licenses, their prices, and orders that wait.', 'cielo-license-server' ) ),
				array( 'keep-a-backup-server', __( 'Keep a backup server', 'cielo-license-server' ), __( 'A second site that answers your plugins while this one is down, and can take over.', 'cielo-license-server' ) ),
			),
			'cls-audit'        => array(
				array( 'audit-log', __( 'Audit log', 'cielo-license-server' ), __( 'What is recorded, for how long, and what is left out.', 'cielo-license-server' ) ),
				array( 'scripts-and-other-systems', __( 'Scripts and other systems', 'cielo-license-server' ), __( 'WP-CLI, the management API and webhooks; their changes are logged too.', 'cielo-license-server' ) ),
			),
			'cls-installs'     => array(
				array( 'active-installations', __( 'Active installations', 'cielo-license-server' ), __( 'How sites are counted, with and without a license, and what the system report holds.', 'cielo-license-server' ) ),
				array( 'system-report', __( 'System report', 'cielo-license-server' ), __( 'What a site sends about its setup, and what "minimum" leaves out.', 'cielo-license-server' ) ),
				array( '8-day-to-day', __( 'Day to day', 'cielo-license-server' ), __( 'Common customer requests and what to do.', 'cielo-license-server' ) ),
			),
			'cls-setup'        => array(
				array( '3-set-up-your-store', __( 'Set up your store', 'cielo-license-server' ), __( 'Install, pages, store settings and the signing key, step by step.', 'cielo-license-server' ) ),
				array( 'give-the-license-api-its-own-address', __( 'Give the license API its own address', 'cielo-license-server' ), __( 'A subdomain such as licenses.example.com: DNS, the web host and HTTPS.', 'cielo-license-server' ) ),
				array( 'work-with-an-ai-assistant', __( 'Work with an AI assistant', 'cielo-license-server' ), __( 'A skill for Claude that sets up products, builds plugins and adds licensing.', 'cielo-license-server' ) ),
				array( 'close-or-move-the-store', __( 'Close or move the store', 'cielo-license-server' ), __( 'Retire a product, stop the server, or move it to another address.', 'cielo-license-server' ) ),
				array( 'change-the-signing-key', __( 'Change the signing key', 'cielo-license-server' ), __( 'Replace the key in two steps, so no plugin is cut off.', 'cielo-license-server' ) ),
				array( 'back-up-and-restore-licenses', __( 'Back up and restore licenses', 'cielo-license-server' ), __( 'Download every license, restore a backup, or import from another license plugin.', 'cielo-license-server' ) ),
				array( '10-troubleshooting', __( 'Troubleshooting', 'cielo-license-server' ), __( 'What each status and error means and how to fix it.', 'cielo-license-server' ) ),
			),
			'cls-integrate'    => array(
				array( '6-add-licensing-to-your-plugin', __( 'Add licensing to your plugin', 'cielo-license-server' ), __( 'The SDK in two lines, or the drop-in client step by step.', 'cielo-license-server' ) ),
				array( 'work-with-an-ai-assistant', __( 'Work with an AI assistant', 'cielo-license-server' ), __( 'A skill for Claude that sets up products, builds plugins and adds licensing.', 'cielo-license-server' ) ),
				array( 'premium-features', __( 'Premium features', 'cielo-license-server' ), __( 'Ask before a feature that can need a license.', 'cielo-license-server' ) ),
				array( 'client-rules', __( 'Client rules', 'cielo-license-server' ), __( 'What every client plugin must do.', 'cielo-license-server' ) ),
				array( '7-publish-releases', __( 'Publish releases', 'cielo-license-server' ), __( 'Releases that sites can update to.', 'cielo-license-server' ) ),
				array( 'sign-your-releases-optional-recommended', __( 'Sign your releases', 'cielo-license-server' ), __( 'Protect sites from a zip somebody else uploaded.', 'cielo-license-server' ) ),
				array( '9-test-before-you-ship', __( 'Test before you ship', 'cielo-license-server' ), __( 'What to try, and rehearsing a switch from free to paid.', 'cielo-license-server' ) ),
				array( '10-troubleshooting', __( 'Troubleshooting', 'cielo-license-server' ), __( 'What each status and error means and how to fix it.', 'cielo-license-server' ) ),
			),
			'edit-cielo_license' => $licenses,
			'cielo_license'    => $licenses,
		);
		foreach ( $map as $key => $topics ) {
			if ( $screen_id === $key || ( 0 === strpos( $key, 'cls-' ) && false !== strpos( $screen_id, $key ) ) ) {
				return $topics;
			}
		}
		return array();
	}

	/** The Help tab at the top right of each Licenses screen. */
	public static function tabs( $screen ) {
		if ( ! self::ours( $screen ) ) {
			return;
		}
		$topics = self::topics( $screen->id );
		if ( ! $topics ) {
			return;
		}
		$html = '<p>' . esc_html__( 'The help guide explains every screen and field in detail. These sections fit this screen:', 'cielo-license-server' ) . '</p><ul>';
		foreach ( $topics as $topic ) {
			$html .= '<li><a href="' . esc_url( self::url( $topic[0] ) ) . '" target="_blank" rel="noopener noreferrer"><strong>' . esc_html( $topic[1] ) . '</strong></a>: ' . esc_html( $topic[2] ) . '</li>';
		}
		$html .= '</ul>';
		$screen->add_help_tab(
			array(
				'id'      => 'cls-help',
				'title'   => __( 'Help guide', 'cielo-license-server' ),
				'content' => $html,
			)
		);
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'More help', 'cielo-license-server' ) . '</strong></p>'
			. '<p><a href="' . esc_url( self::url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'The whole guide', 'cielo-license-server' ) . '</a></p>'
			. '<p><a href="' . esc_url( self::url( '10-troubleshooting' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Troubleshooting', 'cielo-license-server' ) . '</a></p>'
		);
	}
}
