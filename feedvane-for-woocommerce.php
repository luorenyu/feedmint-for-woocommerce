<?php
/**
 * Plugin Name:       FeedVane for WooCommerce
 * Plugin URI:        https://github.com/luorenyu/feedvane-for-woocommerce
 * Description:       Boringly reliable Google Shopping RSS 2.0 XML feeds for WooCommerce with HPOS support, Action Scheduler atomic builds, GS1 GTIN validation, and local pre-flight auditing. Optional opt-in cloud live price-mismatch check.
 * Version:           1.2.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 * Requires Plugins:  woocommerce
 * Author:            XianyuHouse
 * Author URI:        https://xianyuhouse.site
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       feedvane-for-woocommerce
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FEEDVANE_VERSION', '1.2.2' );
define( 'FEEDVANE_PLUGIN_FILE', __FILE__ );
define( 'FEEDVANE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FEEDVANE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Declare WooCommerce HPOS (Custom Order Tables) compatibility early.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}
);

require_once FEEDVANE_PLUGIN_DIR . 'includes/class-gtin.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-taxonomy.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-settings.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-feeds.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-i18n-currency.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-product-fields.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-local-auditor.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-feed-generator.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-storefront-fixer.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-cache-purger.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-bulk-fixer.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-cloud-bridge.php';
require_once FEEDVANE_PLUGIN_DIR . 'includes/class-admin.php';

/**
 * Bootstrap plugin after plugins are loaded.
 * Returns gracefully when WooCommerce is inactive without posting global admin notices.
 */
function bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	Settings::init();
	Taxonomy::init();
	Product_Fields::init();
	Feed_Generator::init();
	Storefront_Fixer::init();
	Cache_Purger::init();
	Cloud_Bridge::init();

	if ( is_admin() ) {
		Bulk_Fixer::init();
		Admin::init();
	}
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\bootstrap' );

/**
 * Activation routine: seed defaults, create uploads folder, and register recurring Action Scheduler job.
 */
function on_activate() {
	Settings::ensure_defaults();
	Settings::ensure_uploads_dir();

	if ( function_exists( 'as_next_scheduled_action' ) && class_exists( 'WooCommerce' ) ) {
		Feed_Generator::sync_recurring_schedule();
	}
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\on_activate' );

/**
 * Deactivation routine: unschedule background actions without deleting user data or live feed.
 */
function on_deactivate() {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( Feed_Generator::HOOK_BATCH, array(), Feed_Generator::ACTION_GROUP );
		as_unschedule_all_actions( Feed_Generator::HOOK_SCHEDULED_START, array(), Feed_Generator::ACTION_GROUP );
	}
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\on_deactivate' );
