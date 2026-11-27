<?php
/**
 * Plugin Name:       Sparko Warehouse
 * Plugin URI:        https://github.com/s-alihashemi/sparko-warehouse
 * Description:       Multi-warehouse inventory & double-entry ledger management plugin for WordPress with stocktake, Kardex reports, optional RTL/Jalali mode, and WooCommerce SKU sync.
 * Version:           1.4.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Ali Hashemi
 * Author URI:        https://github.com/s-alihashemi
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sparko-warehouse
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SPARKO_WH_VERSION', '1.4.0' );
define( 'SPARKO_WH_DB_VERSION', '1.4.0' );
define( 'SPARKO_WH_FILE', __FILE__ );
define( 'SPARKO_WH_DIR', plugin_dir_path( __FILE__ ) );
define( 'SPARKO_WH_URL', plugin_dir_url( __FILE__ ) );

require_once SPARKO_WH_DIR . 'includes/class-sparko-db.php';
require_once SPARKO_WH_DIR . 'includes/class-sparko-jalali.php';
require_once SPARKO_WH_DIR . 'includes/class-sparko-roles.php';
require_once SPARKO_WH_DIR . 'includes/class-sparko-inventory.php';
require_once SPARKO_WH_DIR . 'includes/class-sparko-woocommerce.php';
require_once SPARKO_WH_DIR . 'includes/class-sparko-admin.php';

/**
 * Main plugin coordinator singleton.
 */
final class Sparko_Warehouse_Plugin {

	/** @var Sparko_Warehouse_Plugin|null */
	private static ?Sparko_Warehouse_Plugin $instance = null;

	public Sparko_WH_DB $db;
	public Sparko_WH_Inventory $inventory;
	public Sparko_WH_Admin $admin;
	public Sparko_WH_WooCommerce $woocommerce;

	public static function instance(): Sparko_Warehouse_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->db          = new Sparko_WH_DB();
		$this->inventory   = new Sparko_WH_Inventory( $this->db );
		$this->woocommerce = new Sparko_WH_WooCommerce( $this->inventory );
		$this->admin       = new Sparko_WH_Admin( $this->inventory );

		add_action( 'plugins_loaded', array( $this, 'on_plugins_loaded' ) );
	}

	public function on_plugins_loaded(): void {
		load_plugin_textdomain( 'sparko-warehouse', false, dirname( plugin_basename( SPARKO_WH_FILE ) ) . '/languages' );

		if ( get_option( 'sparko_wh_db_version' ) !== SPARKO_WH_DB_VERSION ) {
			$this->db->install_or_upgrade();
		}

		$this->admin->register_hooks();
		$this->woocommerce->register_hooks();
	}

	public static function activate(): void {
		$db = new Sparko_WH_DB();
		$db->install_or_upgrade();
		Sparko_WH_Roles::register_roles_and_caps();
		$db->seed_defaults();
	}

	public static function deactivate(): void {
		// Preserve warehouse ledger data on deactivation; cleanup happens only in uninstall.php if opted in.
		flush_rewrite_rules();
	}
}

register_activation_hook( __FILE__, array( 'Sparko_Warehouse_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Sparko_Warehouse_Plugin', 'deactivate' ) );

Sparko_Warehouse_Plugin::instance();
