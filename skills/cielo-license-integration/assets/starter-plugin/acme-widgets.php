<?php
/**
 * Plugin Name:       Acme Widgets
 * Description:       A list of widgets with a shortcode to show them. Premium: export the list as CSV.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Acme
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       acme-widgets
 * Update URI:        https://shop.example.com/acme-widgets
 *
 * @package Acme_Widgets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ACME_WIDGETS_VERSION', '1.0.0' );
define( 'ACME_WIDGETS_FILE', __FILE__ );

// Licenses and updates: the SDK reads cielo-license.json next to this file.
require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_register( __FILE__ );

require_once __DIR__ . '/includes/class-acme-widgets.php';
Acme_Widgets::init();
