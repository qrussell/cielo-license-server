<?php
/**
 * The plugin's own work: a private list of widgets, a shortcode, and one premium feature.
 *
 * @package Acme_Widgets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Acme_Widgets {

	const TYPE = 'acme_widgets_item';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_notices', array( __CLASS__, 'export_button' ) );
		add_action( 'admin_post_acme_widgets_export', array( __CLASS__, 'download' ) );
	}

	/* ---------- Core: always works, with or without a license ---------- */

	public static function register() {
		register_post_type(
			self::TYPE,
			array(
				'label'        => __( 'Widgets', 'acme-widgets' ),
				'public'       => false,
				'show_ui'      => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-screenoptions',
				'supports'     => array( 'title', 'editor' ),
			)
		);
		add_shortcode( 'acme_widgets', array( __CLASS__, 'shortcode' ) );
	}

	/** Every published widget, oldest first. */
	public static function items() {
		return get_posts(
			array(
				'post_type'      => self::TYPE,
				'posts_per_page' => 500,
				'orderby'        => 'date',
				'order'          => 'ASC',
			)
		);
	}

	public static function shortcode() {
		$html = '';
		foreach ( self::items() as $item ) {
			$html .= '<li>' . esc_html( get_the_title( $item ) ) . '</li>';
		}
		return '' === $html ? '' : '<ul class="acme-widgets">' . $html . '</ul>';
	}

	/* ---------- Premium: CSV export ---------- */

	/**
	 * May this site export? The store decides; the answer is saved and signed, so asking
	 * makes no request. Ask every time and never keep the answer.
	 */
	public static function can_export() {
		return cielo_license_allowed( 'acme-widgets', 'export-csv' );
	}

	/** Where it is shown. */
	public static function export_button() {
		$screen = get_current_screen();
		if ( ! $screen || 'edit-' . self::TYPE !== $screen->id || ! current_user_can( 'manage_options' ) || ! self::can_export() ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=acme_widgets_export' ), 'acme_widgets_export' );
		echo '<div class="notice notice-info"><p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Export as CSV', 'acme-widgets' ) . '</a></p></div>';
	}

	/** Where it runs, from the button. */
	public static function download() {
		check_admin_referer( 'acme_widgets_export' );
		if ( ! current_user_can( 'manage_options' ) || ! self::can_export() ) {
			wp_die( esc_html__( 'You can\'t export here.', 'acme-widgets' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="acme-widgets.csv"' );
		echo self::csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A CSV file; csv() quotes each cell.
		exit;
	}

	/** Where it runs, over REST. */
	public static function routes() {
		register_rest_route(
			'acme-widgets/v1',
			'/export',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' ) && self::can_export();
				},
				'callback'            => function () {
					return rest_ensure_response( array( 'csv' => self::csv() ) );
				},
			)
		);
	}

	private static function csv() {
		$csv = "title,date\r\n";
		foreach ( self::items() as $item ) {
			$csv .= self::cell( $item->post_title ) . ',' . self::cell( $item->post_date_gmt ) . "\r\n";
		}
		return $csv;
	}

	/** One quoted cell; a leading ' keeps spreadsheets from running a formula. */
	private static function cell( $text ) {
		$text = preg_match( '/^[=+\-@\t\r]/', $text ) ? "'" . $text : $text;
		return '"' . str_replace( '"', '""', $text ) . '"';
	}
}
