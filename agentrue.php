<?php
/**
 * Plugin Name:       Agentrue – Verified AI Agents for WooCommerce
 * Description:       Verify AI shopping agents on your own server with Web Bot Auth and the Visa Trusted Agent Protocol. Label every order, catch forged and replayed requests, let verified agents past CAPTCHA, and see where agents drop off.
 * Plugin URI:        https://getagentrue.com/
 * Version:           0.3.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Ashraf Aqela
 * Author URI:        https://getagentrue.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       agentrue
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'AGENTRUE_VERSION', '0.3.0' );
define( 'AGENTRUE_FILE', __FILE__ );
define( 'AGENTRUE_DIR', plugin_dir_path( __FILE__ ) );
define( 'AGENTRUE_URL', plugin_dir_url( __FILE__ ) );

require_once AGENTRUE_DIR . 'includes/class-settings.php';
require_once AGENTRUE_DIR . 'includes/class-webbotauth.php';
require_once AGENTRUE_DIR . 'includes/class-stats.php';
require_once AGENTRUE_DIR . 'includes/class-gate.php';
require_once AGENTRUE_DIR . 'includes/class-scanner.php';
require_once AGENTRUE_DIR . 'includes/class-feed.php';
require_once AGENTRUE_DIR . 'includes/class-analytics.php';
require_once AGENTRUE_DIR . 'includes/class-admin.php';

// Declare HPOS compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Agentrue requires WooCommerce to be installed and active.', 'agentrue' ) . '</p></div>';
				}
			);
			return;
		}
		Agentrue_Gate::init();
		Agentrue_Feed::init();
		Agentrue_Analytics::init();
		if ( is_admin() ) {
			Agentrue_Admin::init();
		}
	}
);

register_activation_hook(
	__FILE__,
	function () {
		Agentrue_Feed::add_rewrites();
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		flush_rewrite_rules();
	}
);
