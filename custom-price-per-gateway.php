<?php
/**
 * Plugin Name:       قیمت‌گذاری بر اساس درگاه پرداخت (Custom Price per Gateway)
 * Description:       تغییر مبلغ محصولات بر اساس درگاه پرداخت انتخاب‌شده؛ قوانین کلی و اختصاصی هر محصول (سازگار با محصولات متغیر)، رند کردن مبالغ، شورت‌کد کارت قیمت، نمایش مبلغ کل سفارش کنار عنوان درگاه و نمایش درگاه فقط از یک حداقل مبلغ خرید.
 * Version:           1.3.2
 * Author:            mohammadZx
 * Text Domain:       custom-price-per-gateway
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 6.0
 * WC tested up to:   10.9
 * License:           GPL-2.0-or-later
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

define( 'CPG_VERSION', '1.3.2' );
define( 'CPG_FILE', __FILE__ );
define( 'CPG_PATH', plugin_dir_path( __FILE__ ) );
define( 'CPG_URL', plugin_dir_url( __FILE__ ) );

require_once CPG_PATH . 'includes/class-cpg-rules.php';
require_once CPG_PATH . 'includes/class-cpg-gateways.php';
require_once CPG_PATH . 'includes/class-cpg-checkout.php';
require_once CPG_PATH . 'includes/class-cpg-shortcodes.php';
require_once CPG_PATH . 'includes/class-cpg-admin.php';
require_once CPG_PATH . 'includes/class-cpg-product-admin.php';
require_once CPG_PATH . 'includes/class-cpg-coupons.php';

/**
 * Declare compatibility with WooCommerce features.
 * The classic (shortcode) checkout is required; the block checkout does not
 * re-calculate totals when the payment method changes.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CPG_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CPG_FILE, false );
		}
	}
);

/**
 * Boot the plugin once WooCommerce is loaded.
 */
function cpg_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'افزونه «قیمت‌گذاری بر اساس درگاه پرداخت» برای کار کردن به ووکامرس نیاز دارد.', 'custom-price-per-gateway' ) . '</p></div>';
			}
		);
		return;
	}

	CPG_Checkout::instance();
	CPG_Shortcodes::instance();
	CPG_Coupons::instance();

	if ( is_admin() ) {
		CPG_Admin::instance();
		CPG_Product_Admin::instance();
	}
}
add_action( 'plugins_loaded', 'cpg_init', 20 );

/**
 * Settings link on the plugins screen.
 */
add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		$url = admin_url( 'admin.php?page=' . CPG_Admin::PAGE_SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'قوانین و تنظیمات', 'custom-price-per-gateway' ) . '</a>' );
		return $links;
	}
);
