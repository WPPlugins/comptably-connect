<?php
/**
 * Plugin Name:       Comptably Connect
 * Description:       Connect WordPress to Comptably: list your products, take orders as quotes or invoices, and push WooCommerce orders to your accounting.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Comptably
 * Author URI:        https://www.comptably.ma
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       comptably-connect
 */

defined( 'ABSPATH' ) || exit;

define( 'CMPT_VERSION', '1.0.0' );
define( 'CMPT_FILE', __FILE__ );
define( 'CMPT_DIR', plugin_dir_path( __FILE__ ) );
define( 'CMPT_URL', plugin_dir_url( __FILE__ ) );

require_once CMPT_DIR . 'includes/class-settings.php';
require_once CMPT_DIR . 'includes/class-client.php';
require_once CMPT_DIR . 'includes/class-products.php';
require_once CMPT_DIR . 'includes/class-orders.php';
require_once CMPT_DIR . 'includes/class-shop.php';
require_once CMPT_DIR . 'includes/class-dashboard.php';
require_once CMPT_DIR . 'includes/class-woocommerce.php';

add_action(
	'plugins_loaded',
	function () {
		CMPT_Settings::init();
		CMPT_Products::init();
		CMPT_Orders::init();
		CMPT_Shop::init();
		CMPT_Dashboard::init();
		CMPT_WooCommerce::init();
	}
);

register_activation_hook(
	__FILE__,
	function () {
		set_transient( 'cmpt_welcome_redirect', 1, 60 );
	}
);

add_action(
	'admin_init',
	function () {
		if ( ! get_transient( 'cmpt_welcome_redirect' ) ) {
			return;
		}
		delete_transient( 'cmpt_welcome_redirect' );
		// Not on bulk activation, not for people who cannot configure it.
		if ( wp_doing_ajax() || isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=comptably-connect&welcome=1' ) );
		exit;
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=comptably-connect' ) ) . '">' . esc_html__( 'Settings', 'comptably-connect' ) . '</a>' );
		return $links;
	}
);
