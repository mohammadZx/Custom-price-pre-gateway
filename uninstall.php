<?php
/**
 * Uninstall: remove plugin options and meta.
 *
 * @package CustomPricePerGateway
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cpg_global_rules' );
delete_option( 'cpg_settings' );
delete_option( 'cpg_rule_seq' );
delete_option( 'cpg_product_rule_index' );

delete_post_meta_by_key( '_cpg_rules' );
delete_post_meta_by_key( '_cpg_disable_global' );
delete_post_meta_by_key( '_cpg_variation_amounts' );
delete_post_meta_by_key( '_cpg_force_include_rules' );
delete_post_meta_by_key( '_cpg_force_exclude_rules' );
delete_post_meta_by_key( '_cpg_coupon_gateway_mode' );
delete_post_meta_by_key( '_cpg_coupon_gateways' );
