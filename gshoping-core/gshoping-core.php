<?php
/**
 * Plugin Name: Gshoping Core
 * Plugin URI: https://github.com/koiralagopalpd/Gshoping
 * Description: Core foundation for the Gshoping Nepal Retail Management System.
 * Version: 0.1.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * WC requires at least: 8.0
 * Text Domain: gshoping
 * Domain Path: /languages
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

define( 'GSHOPING_VERSION', '0.1.0' );
define( 'GSHOPING_FILE', __FILE__ );
define( 'GSHOPING_DIR', plugin_dir_path( __FILE__ ) );
define( 'GSHOPING_URL', plugin_dir_url( __FILE__ ) );
define( 'GSHOPING_DB_VERSION', '23' );

require_once GSHOPING_DIR . 'includes/class-gshoping-installer.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-audit.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-security.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-privacy.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-admin.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-readiness.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-shipping.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-accounting.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-accounting-periods.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-customer-finance.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-bank-reconciliation.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-woocommerce.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-catalogue.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-inventory.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-order-returns.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-suppliers.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-purchases.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-receiving.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-supplier-finance.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-purchase-returns.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-pos.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-pos-returns.php';
require_once GSHOPING_DIR . 'includes/class-gshoping-storefront.php';

/**
 * Activation: install schema and capabilities.
 */
function gshoping_activate() {
	Gshoping_Installer::install();
	Gshoping_Installer::add_capabilities();
}
register_activation_hook( __FILE__, 'gshoping_activate' );

/**
 * Deactivation intentionally preserves all business data and database tables.
 */
function gshoping_deactivate() {
	// No destructive cleanup on deactivation.
}
register_deactivation_hook( __FILE__, 'gshoping_deactivate' );

/**
 * Run safe schema upgrades on later requests.
 */
function gshoping_maybe_upgrade() {
	if ( get_option( 'gshoping_db_version' ) !== GSHOPING_DB_VERSION ) {
		Gshoping_Installer::install();
		Gshoping_Installer::add_capabilities();
	}
}
add_action( 'plugins_loaded', 'gshoping_maybe_upgrade' );
add_action( 'plugins_loaded', array( 'Gshoping_Audit', 'init' ), 1 );
add_action( 'plugins_loaded', array( 'Gshoping_Inventory', 'init' ), 1 );
add_action( 'plugins_loaded', array( 'Gshoping_Security', 'init' ), 1 );
add_action( 'plugins_loaded', array( 'Gshoping_Privacy', 'init' ), 1 );

/**
 * Initialize admin screens.
 */
function gshoping_init_admin() {
	if ( is_admin() ) {
		Gshoping_Admin::init();
		Gshoping_Readiness::init();
		Gshoping_Accounting::init();
		Gshoping_Accounting_Periods::init();
		Gshoping_Customer_Finance::init();
		Gshoping_Bank_Reconciliation::init();
		Gshoping_Suppliers::init();
		Gshoping_Purchases::init();
		Gshoping_Receiving::init();
		Gshoping_Supplier_Finance::init();
		Gshoping_Purchase_Returns::init();
		Gshoping_POS::init();
		Gshoping_POS_Returns::init();
	}
}
add_action( 'plugins_loaded', 'gshoping_init_admin' );

/**
 * Initialize WooCommerce event integration after WooCommerce loads.
 */
function gshoping_init_woocommerce() {
	Gshoping_POS::enable_decimal_quantities();
	Gshoping_WooCommerce::init();
	Gshoping_Order_Returns::init();
	Gshoping_Catalogue::init();
	Gshoping_Storefront::init();
	Gshoping_Shipping::init();
}
add_action( 'plugins_loaded', 'gshoping_init_woocommerce', 20 );
