<?php
/**
 * Plugin Name:       Pirkoo
 * Description:       Manage, monitor and report on all your WooCommerce stores from one dashboard, with your team.
 * Version:           0.17.2
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            tvarkom
 * Plugin URI:        https://pirkoo.com
 * Author URI:        https://tvarkom.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pirkoo
 * Domain Path:       /languages
 *
 * @package Pirkoo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PIRKOO_VERSION', '0.17.1' );
define( 'PIRKOO_FILE', __FILE__ );
define( 'PIRKOO_OPTION', 'pirkoo' );
define( 'PIRKOO_LOCK', 'pirkoo_scan_lock' );

// Overridable in wp-config.php, e.g. for testing against a local app.
if ( ! defined( 'PIRKOO_APP_URL' ) ) {
	define( 'PIRKOO_APP_URL', 'https://app.pirkoo.com' );
}

require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/connect.php';
require_once __DIR__ . '/includes/white-label.php';
require_once __DIR__ . '/includes/relay.php';
require_once __DIR__ . '/includes/sync.php';
require_once __DIR__ . '/includes/manage.php';
require_once __DIR__ . '/includes/content.php';
require_once __DIR__ . '/includes/menus.php';
require_once __DIR__ . '/includes/orders.php';
require_once __DIR__ . '/includes/customer.php';
require_once __DIR__ . '/includes/coupons.php';
require_once __DIR__ . '/includes/products.php';
require_once __DIR__ . '/includes/record.php';
require_once __DIR__ . '/includes/backup.php';
require_once __DIR__ . '/includes/backup-files.php';
require_once __DIR__ . '/includes/restore.php';
require_once __DIR__ . '/includes/restore-site.php';
require_once __DIR__ . '/includes/restore-full.php';
require_once __DIR__ . '/includes/business.php';
require_once __DIR__ . '/includes/funnel.php';
require_once __DIR__ . '/includes/metrics.php';
require_once __DIR__ . '/includes/detailed.php';
require_once __DIR__ . '/includes/site-health.php';
require_once __DIR__ . '/includes/server-checks.php';
require_once __DIR__ . '/includes/wordpress-checks.php';
require_once __DIR__ . '/includes/class-pirkoo-profiler.php';
require_once __DIR__ . '/includes/profile.php';
require_once __DIR__ . '/includes/profile-report.php';
require_once __DIR__ . '/includes/profile-request.php';

// Every hook the plugin registers. The plugin has no screen (0.3.0): it connects the store to
// app.pirkoo.com from a link on the Plugins screen, and answers the app's signed requests
// (includes/connect.php). Nothing is collected or sent before the store is connected.

// The checkout profiler registers its own hooks, and only on a scan's own checkout request
// (includes/profile.php); every other request returns after one header check.
pirkoo_profile_maybe_start();
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'pirkoo_plugin_action_links' );
add_filter( 'allowed_redirect_hosts', 'pirkoo_allowed_redirect_hosts' );
add_action( 'admin_post_pirkoo_connect', 'pirkoo_handle_connect' );
add_action( 'admin_post_pirkoo_disconnect', 'pirkoo_handle_disconnect' );
add_action( 'admin_menu', 'pirkoo_connect_menu' ); // The Connect to Pirkoo page the app opens (0.9.0).

// White label (includes/white-label.php): the name, description and author the managing company
// set at app.pirkoo.com, or the plugin hidden, on the Plugins screen and Dashboard → Updates.
add_filter( 'all_plugins', 'pirkoo_white_label_plugins' );
add_filter( 'plugin_row_meta', 'pirkoo_white_label_row_meta', 10, 2 );
add_filter( 'plugin_row_meta', 'pirkoo_paid_service_row_meta', 10, 2 );
add_action( 'admin_footer-update-core.php', 'pirkoo_white_label_updates_screen' );

// Relay mode (includes/relay.php), for a store whose firewall blocks the app's requests: the app's
// proof and poke on the home page, finishing the connection, and collecting every 5 minutes.
// After init: a poke's collection may schedule steps (Action Scheduler starts at init 1) and use WooCommerce.
add_action( 'wp_loaded', 'pirkoo_relay_front', 0 );
add_action( 'admin_post_pirkoo_relay', 'pirkoo_handle_relay' );
// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- A 5-minute schedule, used only by a store in relay mode.
add_filter( 'cron_schedules', 'pirkoo_relay_schedules' );
add_action( PIRKOO_RELAY_HOOK, 'pirkoo_relay_collect' );
add_action( 'admin_init', 'pirkoo_relay_schedule' );
register_deactivation_hook( __FILE__, 'pirkoo_relay_deactivate' );

// Content slots (includes/content.php): the [pirkoo_slot] shortcode and, with Elementor Pro, the
// "Pirkoo slot" dynamic tags; the app changes them through POST /pirkoo/v1/content.
add_shortcode( 'pirkoo_slot', 'pirkoo_slot_shortcode' );
add_action( 'elementor/dynamic_tags/register', 'pirkoo_register_elementor_tags' );

add_action( 'admin_notices', 'pirkoo_admin_notices' );
add_action( 'admin_init', 'pirkoo_privacy_policy_content' );
add_action( 'admin_init', 'pirkoo_upgrade' );
add_action( 'init', 'pirkoo_load_textdomain' );
add_action( 'rest_api_init', 'pirkoo_register_routes' );
add_filter( 'rest_authentication_errors', 'pirkoo_rest_allow_own_routes', PHP_INT_MAX );

// Shop activity counters (includes/funnel.php): the table on activation, or on the first admin page
// after an update; daily totals of add-to-cart, checkout loads and orders, kept 35 days.
register_activation_hook( __FILE__, 'pirkoo_funnel_install' );
add_action( 'admin_init', 'pirkoo_funnel_install' );
add_action( 'woocommerce_add_to_cart', 'pirkoo_funnel_add_to_cart' );
add_action( 'template_redirect', 'pirkoo_funnel_checkout_view' );
add_action( 'woocommerce_checkout_order_processed', 'pirkoo_funnel_order' );
add_action( 'woocommerce_store_api_checkout_order_processed', 'pirkoo_funnel_order' );
