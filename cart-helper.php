<?php
/**
 * Plugin Name:       Cart Helper – Abandoned Cart Recovery for WooCommerce
 * Description:       Email reminders about abandoned carts and unpaid orders in WooCommerce, with a link to finish the purchase.
 * Version:           1.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            MakeOnce
 * Text Domain:       cart-helper
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * WC requires at least: 8.9
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

define( 'CART_HELPER_VERSION', '1.1.0' );
define( 'CART_HELPER_FILE', __FILE__ );
define( 'CART_HELPER_DIR', plugin_dir_path( __FILE__ ) );
define( 'CART_HELPER_URL', plugin_dir_url( __FILE__ ) );

// Zgodność z HPOS (wtyczka nie sięga do wp_posts, więc deklaruje wsparcie obu trybów).
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CART_HELPER_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CART_HELPER_FILE, true );
		}
	}
);

foreach ( array( 'status', 'logger', 'settings', 'guard', 'installer', 'repository', 'optouts', 'consent-state', 'messages', 'retention', 'privacy', 'capture', 'capture-blocks', 'exit-popup', 'abandonment', 'cart-lines', 'email-template', 'mailer', 'restore', 'pending', 'email-admin', 'analytics', 'analytics-admin', 'dashboard', 'carts-admin', 'settings-admin', 'diagnostics', 'admin-ui', 'plugin' ) as $cart_helper_class_file ) {
	require_once CART_HELPER_DIR . 'includes/class-' . $cart_helper_class_file . '.php';
}
unset( $cart_helper_class_file );

// Tabele powstają przy aktywacji (także bez WooCommerce). Deaktywacja niczego nie kasuje.
register_activation_hook( CART_HELPER_FILE, array( Installer::class, 'activate' ) );
register_deactivation_hook( CART_HELPER_FILE, array( Installer::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ), 20 );
