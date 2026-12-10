<?php
/**
 * Plugin Name:       Infopan Rechnung – Invoices for WooCommerce
 * Plugin URI:        https://infopan.de/programme/rechnung/
 * Description:       Creates a PDF invoice for every WooCommerce order: sequential invoice numbers, VAT per rate, invoice attached to the order email, one clean template with your logo.
 * Version:           1.0.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Infopan
 * Author URI:        https://infopan.de/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       infopan-rechnung
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'INFOPAN_RECHNUNG_VERSION', '1.0.2' );
define( 'INFOPAN_RECHNUNG_FILE', __FILE__ );
define( 'INFOPAN_RECHNUNG_PATH', plugin_dir_path( __FILE__ ) );
define( 'INFOPAN_RECHNUNG_URL', plugin_dir_url( __FILE__ ) );

require_once INFOPAN_RECHNUNG_PATH . 'includes/class-infopan-rechnung-installer.php';
require_once INFOPAN_RECHNUNG_PATH . 'includes/class-infopan-rechnung-settings.php';
require_once INFOPAN_RECHNUNG_PATH . 'includes/class-infopan-rechnung-logger.php';
require_once INFOPAN_RECHNUNG_PATH . 'includes/class-infopan-rechnung-storage.php';
require_once INFOPAN_RECHNUNG_PATH . 'includes/class-infopan-rechnung-pdf.php';
require_once INFOPAN_RECHNUNG_PATH . 'includes/class-infopan-rechnung-invoice.php';
require_once INFOPAN_RECHNUNG_PATH . 'includes/class-infopan-rechnung-woocommerce.php';
require_once INFOPAN_RECHNUNG_PATH . 'includes/class-infopan-rechnung-admin.php';

/**
 * Is Infopan Rechnung Pro (a separate plugin) loaded?
 * Pro uses the same invoices, numbers and settings. Only one of the two plugins may create invoices.
 *
 * @return bool
 */
function infopan_rechnung_pro_is_loaded() {
	return defined( 'IMF_VERSION' ) || class_exists( 'Infopan_Muhasebe_Fatura', false );
}

/**
 * Activation: create the tables and default settings. Refuses to run next to Pro.
 */
function infopan_rechnung_activate() {
	if ( infopan_rechnung_pro_is_loaded() ) {
		deactivate_plugins( plugin_basename( INFOPAN_RECHNUNG_FILE ) );
		wp_die(
			esc_html__( 'Infopan Rechnung Pro is active. Pro already uses your invoices, invoice numbers and settings, so the free plugin is not needed at the same time.', 'infopan-rechnung' ),
			esc_html__( 'Plugin not activated', 'infopan-rechnung' ),
			array( 'back_link' => true )
		);
	}
	Infopan_Rechnung_Installer::install();
	update_option( 'infopan_rechnung_flush_rewrite', 1, false );
}
register_activation_hook( __FILE__, 'infopan_rechnung_activate' );

/**
 * Deactivation: only the rewrite rules are refreshed. All data stays.
 */
function infopan_rechnung_deactivate() {
	flush_rewrite_rules( false );
}
register_deactivation_hook( __FILE__, 'infopan_rechnung_deactivate' );

/**
 * WooCommerce feature compatibility (HPOS and block checkout).
 */
function infopan_rechnung_declare_wc_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'infopan_rechnung_declare_wc_compatibility' );

/**
 * Boot. When Pro is loaded, the free plugin stays idle and deactivates itself on the next admin request.
 */
function infopan_rechnung_boot() {
	if ( infopan_rechnung_pro_is_loaded() ) {
		add_action( 'admin_init', 'infopan_rechnung_step_aside_for_pro' );
		return;
	}
	add_action( 'init', array( 'Infopan_Rechnung_Installer', 'maybe_upgrade' ), 5 );
	Infopan_Rechnung_Admin::init();
	if ( class_exists( 'WooCommerce' ) ) {
		Infopan_Rechnung_WooCommerce::init();
	} else {
		add_action( 'admin_notices', 'infopan_rechnung_woocommerce_missing_notice' );
	}
}
add_action( 'plugins_loaded', 'infopan_rechnung_boot', 20 );

/**
 * Pro was activated: deactivate the free plugin (data stays, Pro continues the numbering) and tell the admin once.
 */
function infopan_rechnung_step_aside_for_pro() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	deactivate_plugins( plugin_basename( INFOPAN_RECHNUNG_FILE ), true );
	Infopan_Rechnung_Logger::log( 'system', 0, 'lite_deactivated_for_pro', 'The free plugin was deactivated because Infopan Rechnung Pro is active. Invoices, numbers and settings are kept.' );
	set_transient( 'infopan_rechnung_stepped_aside', 1, 5 * MINUTE_IN_SECONDS );
	add_action( 'admin_notices', 'infopan_rechnung_stepped_aside_notice' );
}

/**
 * Notice after the free plugin was deactivated for Pro.
 */
function infopan_rechnung_stepped_aside_notice() {
	if ( ! get_transient( 'infopan_rechnung_stepped_aside' ) ) {
		return;
	}
	delete_transient( 'infopan_rechnung_stepped_aside' );
	echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Infopan Rechnung Pro is active, so the free plugin “Infopan Rechnung” was deactivated. Your invoices, invoice numbers and settings stay as they are.', 'infopan-rechnung' ) . '</p></div>';
}

/**
 * Notice when WooCommerce is not active.
 */
function infopan_rechnung_woocommerce_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' . esc_html__( 'Infopan Rechnung needs WooCommerce. Please install and activate WooCommerce.', 'infopan-rechnung' ) . '</p></div>';
}
