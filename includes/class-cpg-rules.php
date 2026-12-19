<?php
/**
 * Rules storage, resolution and price calculation.
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Data layer for global rules, product rules and settings.
 *
 * A rule is an array:
 *  id                  int      Unique id (shared sequence for global and product rules).
 *  name                string   Display name.
 *  gateways            string[] Payment gateway ids.
 *  type                string   percent_inc | percent_dec | fixed_inc | fixed_dec | fixed_price (product rules only).
 *  amount              string   Numeric string; may be empty for product rules that only use per-variation amounts.
 *  rounding            string   inherit | none | up | down | nearest.
 *  round_step          string   Numeric string used when rounding is not "inherit".
 *  categories          int[]    Global rules only: include these product categories (empty = no include filter).
 *  categories_exclude  int[]    Global rules only: exclude these product categories.
 *  products            int[]    Global rules only: include these product ids (empty = no include filter).
 *  products_exclude    int[]    Global rules only: exclude these product ids.
 *  restrict_visibility bool     Global rules only: hide the rule's gateways unless cart products satisfy the scope.
 *  allow_mixed_cart    bool     Global rules only: when restricting visibility, allow carts that also contain non-matching products (default false).
 *  apply_mode          string   Global rules only: filter (category/product scope) | manual (only products opted in on the product screen).
 *  enabled             bool
 *  scope               string   Added at runtime: global | product.
 *  product_id          int      Added at runtime for product rules: owner (parent) product id.
 */
class CPG_Rules {

	const OPTION_RULES    = 'cpg_global_rules';
	const OPTION_SETTINGS = 'cpg_settings';
	const OPTION_SEQ      = 'cpg_rule_seq';
	const OPTION_INDEX    = 'cpg_product_rule_index';

	const META_RULES              = '_cpg_rules';
	const META_DISABLE_GLOBAL     = '_cpg_disable_global';
	const META_VAR_AMOUNTS        = '_cpg_variation_amounts';
	const META_FORCE_INCLUDE_RULES = '_cpg_force_include_rules';
	const META_FORCE_EXCLUDE_RULES = '_cpg_force_exclude_rules';

	/**
	 * Per-request cache of product rules keyed by product id.
	 *
	 * @var array
	 */
	private static $product_rules_cache = array();

	/**
	 * Per-request cache of global rules.
	 *
	 * @var array|null
	 */
	private static $global_rules_cache = null;

	/**
	 * Adjustment types.
	 *
	 * @param bool $include_fixed_price Whether to include the product-only "fixed price" type.
	 * @return array
	 */
	public static function get_types( $include_fixed_price = false ) {
		$types = array(
			'percent_inc' => __( 'افزایش درصدی', 'custom-price-per-gateway' ),
			'percent_dec' => __( 'کاهش درصدی', 'custom-price-per-gateway' ),
			'fixed_inc'   => __( 'افزایش مبلغ ثابت', 'custom-price-per-gateway' ),
			'fixed_dec'   => __( 'کاهش مبلغ ثابت', 'custom-price-per-gateway' ),
		);
		if ( $include_fixed_price ) {
			$types['fixed_price'] = __( 'قیمت ثابت (قیمت نهایی محصول برای این درگاه)', 'custom-price-per-gateway' );
		}
		return $types;
	}

	/**
	 * Rounding modes.
	 *
	 * @param bool $include_inherit Whether to include "use default settings".
	 * @return array
	 */
	public static function get_rounding_modes( $include_inherit = true ) {
		$modes = array();
		if ( $include_inherit ) {
			$modes['inherit'] = __( 'طبق تنظیمات پیش‌فرض', 'custom-price-per-gateway' );
		}
		$modes['none']    = __( 'بدون رند', 'custom-price-per-gateway' );
		$modes['up']      = __( 'رند رو به بالا', 'custom-price-per-gateway' );
		$modes['down']    = __( 'رند رو به پایین', 'custom-price-per-gateway' );
		$modes['nearest'] = __( 'رند به نزدیک‌ترین', 'custom-price-per-gateway' );
		return $modes;
	}

	/* --------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'rounding_mode'         => 'none',
			'rounding_step'         => '1000',
			'checkout_title_mode'   => 'all',
			'checkout_title_format' => __( 'مبلغ کل سفارش ({total})', 'custom-price-per-gateway' ),
			'auto_display'          => 'none',
			'card_label'            => __( 'مبلغ قابل پرداخت:', 'custom-price-per-gateway' ),
			'gateway_logos'         => array(),
			'gateway_min_amounts'   => array(),
		);
	}

	/**
	 * Minimum order amount required to show a gateway. 0 means no extra limit.
	 *
	 * @param string $gateway_id Gateway id.
	 * @return float
	 */
	public static function gateway_min_amount( $gateway_id ) {
		$amounts = self::get_settings( 'gateway_min_amounts' );
		if ( ! is_array( $amounts ) || ! isset( $amounts[ $gateway_id ] ) || '' === (string) $amounts[ $gateway_id ] ) {
			return 0.0;
		}
		return (float) wc_format_decimal( $amounts[ $gateway_id ] );
	}

	/**
	 * Get settings merged with defaults.
	 *
	 * @param string|null $key Optional single key.
	 * @return mixed
	 */
	public static function get_settings( $key = null ) {
		$settings = get_option( self::OPTION_SETTINGS, array() );
		$settings = wp_parse_args( is_array( $settings ) ? $settings : array(), self::default_settings() );
		if ( null !== $key ) {
			return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
		}
		return $settings;
	}

	/**
	 * Save settings.
	 *
	 * @param array $settings Settings.
	 */
	public static function save_settings( array $settings ) {
		update_option( self::OPTION_SETTINGS, $settings );
	}

	/* --------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Allocate a new unique rule id.
	 *
	 * @return int
	 */
	public static function next_rule_id() {
		$id = (int) get_option( self::OPTION_SEQ, 0 ) + 1;
		update_option( self::OPTION_SEQ, $id, false );
		return $id;
	}

	/**
	 * Normalise a decimal string entered in admin (supports Persian/Arabic digits and separators).
	 *
	 * @param mixed $value Raw value.
	 * @return string Numeric string or ''.
	 */
	public static function clean_number( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		// Persian / Arabic digits and separators.
		$value = str_replace(
			array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '٫', '٬', '،' ),
			array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '.', '', '' ),
			$value
		);
		// Respect the store's price separators, then drop any remaining grouping characters.
		$thousand = function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',';
		$decimal  = function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.';
		if ( '' !== $thousand && $thousand !== $decimal ) {
			$value = str_replace( $thousand, '', $value );
		}
		if ( '' !== $decimal && '.' !== $decimal ) {
			$value = str_replace( $decimal, '.', $value );
		}
		$value = str_replace( array( ',', ' ' ), '', $value );
		// Negative values are not allowed: the rule type decides the direction.
		$value = preg_replace( '/[^0-9.]/', '', $value );
		if ( '' === $value || ! is_numeric( $value ) ) {
			return '';
		}
		return wc_format_decimal( $value );
	}

	/**
	 * Sanitize a rule coming from a form or storage.
	 *
	 * @param array $raw        Raw rule.
	 * @param bool  $is_product Whether this is a product rule.
	 * @return array
	 */
	/**
	 * Sanitize a list of positive integers from form/storage input.
	 *
	 * @param mixed $raw Raw value.
	 * @return int[]
	 */
	public static function sanitize_id_list( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
	}

	/**
	 * Sanitize a rule coming from a form or storage.
	 *
	 * @param array $raw        Raw rule.
	 * @param bool  $is_product Whether this is a product rule.
	 * @return array
	 */
	public static function sanitize_rule( array $raw, $is_product = false ) {
		$types    = self::get_types( $is_product );
		$rounding = self::get_rounding_modes( true );

		$gateways = array();
		if ( ! empty( $raw['gateways'] ) && is_array( $raw['gateways'] ) ) {
			foreach ( $raw['gateways'] as $gateway_id ) {
				$gateway_id = sanitize_text_field( (string) $gateway_id );
				if ( '' !== $gateway_id ) {
					$gateways[] = $gateway_id;
				}
			}
		}

		$rule = array(
			'id'         => isset( $raw['id'] ) ? absint( $raw['id'] ) : 0,
			'name'       => isset( $raw['name'] ) ? sanitize_text_field( (string) $raw['name'] ) : '',
			'gateways'   => array_values( array_unique( $gateways ) ),
			'type'       => ( isset( $raw['type'] ) && isset( $types[ $raw['type'] ] ) ) ? $raw['type'] : 'percent_inc',
			'amount'     => isset( $raw['amount'] ) ? self::clean_number( $raw['amount'] ) : '',
			'rounding'   => ( isset( $raw['rounding'] ) && isset( $rounding[ $raw['rounding'] ] ) ) ? $raw['rounding'] : 'inherit',
			'round_step' => isset( $raw['round_step'] ) ? self::clean_number( $raw['round_step'] ) : '',
			'enabled'    => ! empty( $raw['enabled'] ),
		);

		if ( ! $is_product ) {
			$rule['categories']          = self::sanitize_id_list( isset( $raw['categories'] ) ? $raw['categories'] : array() );
			$rule['categories_exclude']  = self::sanitize_id_list( isset( $raw['categories_exclude'] ) ? $raw['categories_exclude'] : array() );
			$rule['products']            = self::sanitize_id_list( isset( $raw['products'] ) ? $raw['products'] : array() );
			$rule['products_exclude']    = self::sanitize_id_list( isset( $raw['products_exclude'] ) ? $raw['products_exclude'] : array() );
			$rule['restrict_visibility'] = ! empty( $raw['restrict_visibility'] );
			// Only meaningful when visibility is restricted; default is no mixed cart.
			$rule['allow_mixed_cart'] = $rule['restrict_visibility'] && ! empty( $raw['allow_mixed_cart'] );
			$apply_mode               = isset( $raw['apply_mode'] ) ? sanitize_key( (string) $raw['apply_mode'] ) : 'filter';
			$rule['apply_mode']       = ( 'manual' === $apply_mode ) ? 'manual' : 'filter';
		}

		return $rule;
	}

	/* --------------------------------------------------------------------
	 * Global rules
	 * ------------------------------------------------------------------ */

	/**
	 * Get all global rules (in priority order).
	 *
	 * @return array
	 */
	public static function get_global_rules() {
		if ( null === self::$global_rules_cache ) {
			$rules = get_option( self::OPTION_RULES, array() );
			$out   = array();
			if ( is_array( $rules ) ) {
				foreach ( $rules as $rule ) {
					if ( ! is_array( $rule ) ) {
						continue;
					}
					$rule          = self::sanitize_rule( $rule, false );
					$rule['scope'] = 'global';
					$out[]         = $rule;
				}
			}
			self::$global_rules_cache = $out;
		}
		return self::$global_rules_cache;
	}

	/**
	 * Save global rules.
	 *
	 * @param array $rules Rules.
	 */
	public static function save_global_rules( array $rules ) {
		$clean = array();
		foreach ( $rules as $rule ) {
			$rule = self::sanitize_rule( $rule, false );
			if ( ! $rule['id'] ) {
				$rule['id'] = self::next_rule_id();
			}
			$clean[] = $rule;
		}
		update_option( self::OPTION_RULES, $clean );
		self::$global_rules_cache = null;
	}

	/**
	 * Get a global rule by id.
	 *
	 * @param int $id Rule id.
	 * @return array|null
	 */
	public static function get_global_rule( $id ) {
		foreach ( self::get_global_rules() as $rule ) {
			if ( (int) $rule['id'] === (int) $id ) {
				return $rule;
			}
		}
		return null;
	}

	/* --------------------------------------------------------------------
	 * Product rules
	 * ------------------------------------------------------------------ */

	/**
	 * Parent product id for a product/variation.
	 *
	 * @param WC_Product $product Product.
	 * @return int
	 */
	public static function get_owner_id( $product ) {
		if ( $product->is_type( 'variation' ) ) {
			return (int) $product->get_parent_id();
		}
		return (int) $product->get_id();
	}

	/**
	 * Get rules of a (parent) product.
	 *
	 * @param int $product_id Parent product id.
	 * @return array
	 */
	public static function get_product_rules( $product_id ) {
		$product_id = (int) $product_id;
		if ( ! $product_id ) {
			return array();
		}
		if ( ! isset( self::$product_rules_cache[ $product_id ] ) ) {
			$rules = get_post_meta( $product_id, self::META_RULES, true );
			$out   = array();
			if ( is_array( $rules ) ) {
				foreach ( $rules as $rule ) {
					if ( ! is_array( $rule ) ) {
						continue;
					}
					$rule               = self::sanitize_rule( $rule, true );
					$rule['scope']      = 'product';
					$rule['product_id'] = $product_id;
					$out[]              = $rule;
				}
			}
			self::$product_rules_cache[ $product_id ] = $out;
		}
		return self::$product_rules_cache[ $product_id ];
	}

	/**
	 * Clear cached product rules (after saving).
	 *
	 * @param int|null $product_id Product id or null for all.
	 */
	public static function flush_product_cache( $product_id = null ) {
		if ( null === $product_id ) {
			self::$product_rules_cache = array();
		} else {
			unset( self::$product_rules_cache[ (int) $product_id ] );
		}
	}

	/**
	 * Whether global rules are disabled for a product.
	 *
	 * @param int $product_id Parent product id.
	 * @return bool
	 */
	public static function global_disabled_for( $product_id ) {
		return 'yes' === get_post_meta( (int) $product_id, self::META_DISABLE_GLOBAL, true );
	}

	/**
	 * Global rule ids forced to include this product.
	 *
	 * @param int $product_id Parent product id.
	 * @return int[]
	 */
	public static function force_include_rules_for( $product_id ) {
		$ids = get_post_meta( (int) $product_id, self::META_FORCE_INCLUDE_RULES, true );
		return self::sanitize_id_list( is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Global rule ids forced to exclude this product.
	 *
	 * @param int $product_id Parent product id.
	 * @return int[]
	 */
	public static function force_exclude_rules_for( $product_id ) {
		$ids = get_post_meta( (int) $product_id, self::META_FORCE_EXCLUDE_RULES, true );
		return self::sanitize_id_list( is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Products that have this global rule selected on the product screen.
	 *
	 * @param int $rule_id Global rule id.
	 * @return int[]
	 */
	public static function product_ids_forcing_rule( $rule_id ) {
		global $wpdb;

		$rule_id = (int) $rule_id;
		if ( ! $rule_id ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s
					AND p.post_type = 'product'",
				self::META_FORCE_INCLUDE_RULES
			)
		);

		$matched = array();
		foreach ( $rows as $row ) {
			$ids = maybe_unserialize( $row->meta_value );
			$ids = self::sanitize_id_list( is_array( $ids ) ? $ids : array() );
			if ( in_array( $rule_id, $ids, true ) ) {
				$matched[] = (int) $row->post_id;
			}
		}

		rsort( $matched, SORT_NUMERIC );
		return $matched;
	}

	/**
	 * Assign a global rule to one product.
	 *
	 * @param int $rule_id    Global rule id.
	 * @param int $product_id Product or variation id.
	 * @return bool
	 */
	public static function assign_rule_to_product( $rule_id, $product_id ) {
		$rule_id = (int) $rule_id;
		$product = wc_get_product( $product_id );
		if ( ! $rule_id || ! $product instanceof WC_Product ) {
			return false;
		}

		$product_id = self::get_owner_id( $product );
		$ids        = self::force_include_rules_for( $product_id );
		if ( ! in_array( $rule_id, $ids, true ) ) {
			$ids[] = $rule_id;
			update_post_meta( $product_id, self::META_FORCE_INCLUDE_RULES, array_values( array_unique( $ids ) ) );
		}

		$excluded = array_values( array_diff( self::force_exclude_rules_for( $product_id ), array( $rule_id ) ) );
		if ( $excluded ) {
			update_post_meta( $product_id, self::META_FORCE_EXCLUDE_RULES, $excluded );
		} else {
			delete_post_meta( $product_id, self::META_FORCE_EXCLUDE_RULES );
		}

		return true;
	}

	/**
	 * Remove a global rule from one product.
	 *
	 * @param int $rule_id    Global rule id.
	 * @param int $product_id Product or variation id.
	 * @return bool
	 */
	public static function unassign_rule_from_product( $rule_id, $product_id ) {
		$rule_id = (int) $rule_id;
		$product = wc_get_product( $product_id );
		if ( ! $rule_id || ! $product instanceof WC_Product ) {
			return false;
		}

		$product_id = self::get_owner_id( $product );
		$ids        = array_values( array_diff( self::force_include_rules_for( $product_id ), array( $rule_id ) ) );
		if ( $ids ) {
			update_post_meta( $product_id, self::META_FORCE_INCLUDE_RULES, $ids );
		} else {
			delete_post_meta( $product_id, self::META_FORCE_INCLUDE_RULES );
		}

		return true;
	}

	/**
	 * Remove a global rule from every product that selected it.
	 *
	 * @param int $rule_id Global rule id.
	 * @return int Number of products updated.
	 */
	public static function clear_product_assignments( $rule_id ) {
		return self::sync_product_assignments( $rule_id, array() );
	}

	/**
	 * Make the given products the exact set that has this rule selected.
	 *
	 * @param int   $rule_id     Global rule id.
	 * @param int[] $product_ids Parent product ids.
	 * @return int Number of products whose selection changed.
	 */
	public static function sync_product_assignments( $rule_id, array $product_ids ) {
		$rule_id = (int) $rule_id;
		if ( ! $rule_id ) {
			return 0;
		}

		$desired = array();
		foreach ( self::sanitize_id_list( $product_ids ) as $product_id ) {
			$product = wc_get_product( $product_id );
			$desired[] = $product instanceof WC_Product ? self::get_owner_id( $product ) : $product_id;
		}
		$desired = array_values( array_unique( array_filter( $desired ) ) );
		$current = self::product_ids_forcing_rule( $rule_id );
		$changed = 0;

		foreach ( array_diff( $current, $desired ) as $product_id ) {
			$ids = array_values( array_diff( self::force_include_rules_for( $product_id ), array( $rule_id ) ) );
			if ( $ids ) {
				update_post_meta( $product_id, self::META_FORCE_INCLUDE_RULES, $ids );
			} else {
				delete_post_meta( $product_id, self::META_FORCE_INCLUDE_RULES );
			}
			++$changed;
		}

		foreach ( array_diff( $desired, $current ) as $product_id ) {
			$ids   = self::force_include_rules_for( $product_id );
			$ids[] = $rule_id;
			update_post_meta( $product_id, self::META_FORCE_INCLUDE_RULES, array_values( array_unique( $ids ) ) );

			$excluded = array_values( array_diff( self::force_exclude_rules_for( $product_id ), array( $rule_id ) ) );
			if ( $excluded ) {
				update_post_meta( $product_id, self::META_FORCE_EXCLUDE_RULES, $excluded );
			} else {
				delete_post_meta( $product_id, self::META_FORCE_EXCLUDE_RULES );
			}
			++$changed;
		}

		return $changed;
	}

	/**
	 * Category ids of a product including ancestors.
	 *
	 * @param int $product_id Parent product id.
	 * @return int[]
	 */
	public static function product_category_ids( $product_id ) {
		$terms = wc_get_product_cat_ids( (int) $product_id );
		$all   = array();
		foreach ( $terms as $term_id ) {
			$all[] = (int) $term_id;
			foreach ( get_ancestors( $term_id, 'product_cat', 'taxonomy' ) as $ancestor ) {
				$all[] = (int) $ancestor;
			}
		}
		return array_values( array_unique( $all ) );
	}

	/**
	 * Update the rule-id => product-id index for a product.
	 *
	 * @param int   $product_id Product id.
	 * @param int[] $rule_ids   Rule ids now owned by the product.
	 */
	public static function update_index( $product_id, array $rule_ids ) {
		$index = get_option( self::OPTION_INDEX, array() );
		$index = is_array( $index ) ? $index : array();
		foreach ( $index as $rule_id => $owner ) {
			if ( (int) $owner === (int) $product_id ) {
				unset( $index[ $rule_id ] );
			}
		}
		foreach ( $rule_ids as $rule_id ) {
			$index[ (int) $rule_id ] = (int) $product_id;
		}
		update_option( self::OPTION_INDEX, $index, false );
	}

	/**
	 * Get the full product rule index.
	 *
	 * @return array rule_id => product_id
	 */
	public static function get_index() {
		$index = get_option( self::OPTION_INDEX, array() );
		return is_array( $index ) ? $index : array();
	}

	/**
	 * Find any rule (global or product) by id.
	 *
	 * @param int $id Rule id.
	 * @return array|null
	 */
	public static function find_rule( $id ) {
		$id   = (int) $id;
		$rule = self::get_global_rule( $id );
		if ( $rule ) {
			return $rule;
		}
		$index = self::get_index();
		if ( isset( $index[ $id ] ) ) {
			foreach ( self::get_product_rules( $index[ $id ] ) as $product_rule ) {
				if ( (int) $product_rule['id'] === $id ) {
					return $product_rule;
				}
			}
		}
		return null;
	}

	/* --------------------------------------------------------------------
	 * Resolution
	 * ------------------------------------------------------------------ */

	/**
	 * Whether a global rule is limited to products opted in on the product screen.
	 *
	 * @param array $rule Global rule.
	 * @return bool
	 */
	public static function is_manual_rule( array $rule ) {
		return isset( $rule['apply_mode'] ) && 'manual' === $rule['apply_mode'];
	}

	/**
	 * Whether a global rule targets the given (parent) product.
	 *
	 * Order: product force-exclude → manual mode (only product opt-in) →
	 * product force-include → products_exclude → categories_exclude →
	 * include products/categories (empty includes = all).
	 *
	 * @param array $rule       Global rule.
	 * @param int   $product_id Parent product id.
	 * @return bool
	 */
	public static function global_rule_matches_product( array $rule, $product_id ) {
		$product_id = (int) $product_id;
		if ( ! $product_id ) {
			return false;
		}

		$rule_id = isset( $rule['id'] ) ? (int) $rule['id'] : 0;
		if ( $rule_id && in_array( $rule_id, self::force_exclude_rules_for( $product_id ), true ) ) {
			return false;
		}
		if ( self::is_manual_rule( $rule ) ) {
			return $rule_id && in_array( $rule_id, self::force_include_rules_for( $product_id ), true );
		}
		if ( $rule_id && in_array( $rule_id, self::force_include_rules_for( $product_id ), true ) ) {
			return true;
		}

		$products_exclude = isset( $rule['products_exclude'] ) ? self::sanitize_id_list( $rule['products_exclude'] ) : array();
		if ( $products_exclude && in_array( $product_id, $products_exclude, true ) ) {
			return false;
		}

		$product_cats         = self::product_category_ids( $product_id );
		$categories_exclude   = isset( $rule['categories_exclude'] ) ? self::sanitize_id_list( $rule['categories_exclude'] ) : array();
		if ( $categories_exclude && array_intersect( $categories_exclude, $product_cats ) ) {
			return false;
		}

		$products_include    = isset( $rule['products'] ) ? self::sanitize_id_list( $rule['products'] ) : array();
		$categories_include  = isset( $rule['categories'] ) ? self::sanitize_id_list( $rule['categories'] ) : array();
		$has_include_filter  = (bool) $products_include || (bool) $categories_include;

		if ( ! $has_include_filter ) {
			return true;
		}

		if ( $products_include && in_array( $product_id, $products_include, true ) ) {
			return true;
		}
		if ( $categories_include && array_intersect( $categories_include, $product_cats ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether a parent product is covered for a gateway by the given restricting global rules
	 * or by an enabled product-specific rule for that gateway.
	 *
	 * @param int     $product_id   Parent product id.
	 * @param string  $gateway_id   Gateway id.
	 * @param array[] $restricting  Enabled global rules that restrict this gateway.
	 * @return bool
	 */
	public static function product_covers_restricted_gateway( $product_id, $gateway_id, array $restricting ) {
		$product_id = (int) $product_id;
		$gateway_id = (string) $gateway_id;
		if ( ! $product_id || '' === $gateway_id ) {
			return false;
		}

		foreach ( self::get_product_rules( $product_id ) as $product_rule ) {
			if ( $product_rule['enabled'] && in_array( $gateway_id, $product_rule['gateways'], true ) ) {
				return true;
			}
		}

		if ( self::global_disabled_for( $product_id ) ) {
			return false;
		}

		foreach ( $restricting as $rule ) {
			if ( self::global_rule_matches_product( $rule, $product_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether cart/order products satisfy product-scoped visibility for a gateway.
	 * Returns null when the gateway is not under product-scoped visibility control.
	 *
	 * Pricing stays per-product (unchanged). This only decides if the gateway is offered.
	 * Default mixed-cart policy is strict: every cart product must be covered unless every
	 * restricting rule explicitly allows mixed carts.
	 *
	 * @param string $gateway_id  Gateway id.
	 * @param int[]  $product_ids Parent product ids in the cart (or order).
	 * @return bool|null True = show, false = hide, null = no visibility restriction from rules.
	 */
	public static function gateway_visibility_for_products( $gateway_id, array $product_ids ) {
		$gateway_id  = (string) $gateway_id;
		$restricting = array();
		$allow_mixed = true;

		foreach ( self::get_global_rules() as $rule ) {
			if ( ! $rule['enabled'] || empty( $rule['restrict_visibility'] ) ) {
				continue;
			}
			if ( ! in_array( $gateway_id, $rule['gateways'], true ) ) {
				continue;
			}
			$restricting[] = $rule;
			if ( empty( $rule['allow_mixed_cart'] ) ) {
				$allow_mixed = false;
			}
		}

		if ( ! $restricting ) {
			return null;
		}

		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
		if ( ! $product_ids ) {
			return false;
		}

		$matched = 0;
		foreach ( $product_ids as $product_id ) {
			if ( self::product_covers_restricted_gateway( $product_id, $gateway_id, $restricting ) ) {
				++$matched;
			} elseif ( ! $allow_mixed ) {
				return false;
			}
		}

		return $matched > 0;
	}

	/**
	 * Find the rule that applies for a product and payment gateway.
	 * Product rules take precedence over global rules; within each group the first match wins.
	 *
	 * @param WC_Product $product    Product or variation.
	 * @param string     $gateway_id Gateway id.
	 * @return array|null
	 */
	public static function get_rule_for( $product, $gateway_id ) {
		if ( ! $product instanceof WC_Product || '' === (string) $gateway_id ) {
			return null;
		}
		$owner_id = self::get_owner_id( $product );
		$found    = null;

		foreach ( self::get_product_rules( $owner_id ) as $rule ) {
			if ( $rule['enabled'] && in_array( $gateway_id, $rule['gateways'], true ) ) {
				$found = $rule;
				break;
			}
		}

		if ( ! $found && ! self::global_disabled_for( $owner_id ) ) {
			foreach ( self::get_global_rules() as $rule ) {
				if ( $rule['enabled'] && in_array( $gateway_id, $rule['gateways'], true ) && self::global_rule_matches_product( $rule, $owner_id ) ) {
					$found = $rule;
					break;
				}
			}
		}

		/**
		 * Filter the rule applied for a product / gateway pair.
		 *
		 * @param array|null $found      Rule or null.
		 * @param WC_Product $product    Product.
		 * @param string     $gateway_id Gateway id.
		 */
		return apply_filters( 'cpg_rule_for_product', $found, $product, $gateway_id );
	}

	/**
	 * Gateways of a rule that really resolve to this rule for the product
	 * (a product rule or an earlier global rule may take a gateway over).
	 *
	 * @param array      $rule        Rule.
	 * @param WC_Product $product     Product.
	 * @param string[]   $gateway_ids Candidate gateway ids (e.g. enabled gateways).
	 * @return string[]
	 */
	public static function effective_gateways( array $rule, $product, array $gateway_ids ) {
		$out = array();
		foreach ( $rule['gateways'] as $gateway_id ) {
			if ( ! in_array( $gateway_id, $gateway_ids, true ) ) {
				continue;
			}
			$resolved = self::get_rule_for( $product, $gateway_id );
			if ( $resolved && (int) $resolved['id'] === (int) $rule['id'] ) {
				$out[] = $gateway_id;
			}
		}
		return $out;
	}

	/* --------------------------------------------------------------------
	 * Calculation
	 * ------------------------------------------------------------------ */

	/**
	 * Amount to use for a rule and product (variation specific amounts for product rules).
	 *
	 * @param array      $rule    Rule.
	 * @param WC_Product $product Product or variation.
	 * @return string Numeric string or ''.
	 */
	public static function get_amount( array $rule, $product ) {
		$amount = isset( $rule['amount'] ) ? (string) $rule['amount'] : '';
		if ( 'product' === $rule['scope'] && $product instanceof WC_Product && $product->is_type( 'variation' ) ) {
			$overrides = $product->get_meta( self::META_VAR_AMOUNTS, true );
			if ( is_array( $overrides ) && isset( $overrides[ $rule['id'] ] ) && '' !== (string) $overrides[ $rule['id'] ] ) {
				$amount = (string) $overrides[ $rule['id'] ];
			}
		}
		return $amount;
	}

	/**
	 * Apply rounding.
	 *
	 * @param float  $price Price.
	 * @param string $mode  none|up|down|nearest.
	 * @param float  $step  Step (e.g. 1000, 500000).
	 * @return float
	 */
	public static function round_price( $price, $mode, $step ) {
		$step = (float) $step;
		if ( 'none' === $mode || $step <= 0 || $price <= 0 ) {
			return $price;
		}
		// Round the quotient first to avoid float artefacts such as 1150000.0000001.
		$quotient = round( $price / $step, 6 );
		switch ( $mode ) {
			case 'up':
				$quotient = ceil( $quotient );
				break;
			case 'down':
				$quotient = floor( $quotient );
				break;
			default:
				$quotient = round( $quotient );
		}
		$rounded = $quotient * $step;
		// Never turn a paid product into a free one because of rounding.
		if ( $rounded <= 0 ) {
			return $price;
		}
		return $rounded;
	}

	/**
	 * Resolve rounding mode/step for a rule.
	 *
	 * @param array $rule Rule.
	 * @return array [ mode, step ]
	 */
	public static function get_rounding_for( array $rule ) {
		if ( empty( $rule['rounding'] ) || 'inherit' === $rule['rounding'] ) {
			return array( self::get_settings( 'rounding_mode' ), (float) self::get_settings( 'rounding_step' ) );
		}
		return array( $rule['rounding'], (float) $rule['round_step'] );
	}

	/**
	 * Calculate the price of a product under a rule.
	 *
	 * @param array      $rule    Rule.
	 * @param WC_Product $product Product or variation.
	 * @param float|null $base    Base price (defaults to the product's active price).
	 * @return float|null Null when the product has no price or the rule does not change it.
	 */
	public static function calculate( array $rule, $product, $base = null ) {
		if ( null === $base ) {
			$base = $product->get_price();
		}
		if ( '' === $base || null === $base ) {
			return null;
		}
		$base   = (float) $base;
		$amount = self::get_amount( $rule, $product );

		if ( 'fixed_price' === $rule['type'] ) {
			if ( '' === $amount ) {
				return null;
			}
			$price = (float) $amount;
		} else {
			$amount = (float) $amount;
			switch ( $rule['type'] ) {
				case 'percent_dec':
					$price = $base * ( 1 - $amount / 100 );
					break;
				case 'fixed_inc':
					$price = $base + $amount;
					break;
				case 'fixed_dec':
					$price = $base - $amount;
					break;
				case 'percent_inc':
				default:
					$price = $base * ( 1 + $amount / 100 );
			}
			$price = max( 0, $price );

			list( $mode, $step ) = self::get_rounding_for( $rule );
			$price               = self::round_price( $price, $mode, $step );
		}

		$price = (float) wc_format_decimal( $price, wc_get_price_decimals() );

		/**
		 * Filter a calculated gateway price.
		 *
		 * @param float      $price   Calculated price.
		 * @param array      $rule    Rule.
		 * @param WC_Product $product Product.
		 * @param float      $base    Base price.
		 */
		return (float) apply_filters( 'cpg_calculated_price', $price, $rule, $product, $base );
	}

	/**
	 * Short human readable description of the adjustment, e.g. "۱۵٪ افزایش".
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	public static function describe( array $rule ) {
		$amount = '' === $rule['amount'] ? '—' : wc_format_localized_decimal( $rule['amount'] );
		switch ( $rule['type'] ) {
			case 'percent_inc':
				/* translators: %s: percent */
				return sprintf( __( '%s٪ افزایش', 'custom-price-per-gateway' ), $amount );
			case 'percent_dec':
				/* translators: %s: percent */
				return sprintf( __( '%s٪ کاهش', 'custom-price-per-gateway' ), $amount );
			case 'fixed_inc':
				/* translators: %s: amount */
				return sprintf( __( '%s افزایش', 'custom-price-per-gateway' ), '' === $rule['amount'] ? '—' : wp_strip_all_tags( wc_price( $rule['amount'] ) ) );
			case 'fixed_dec':
				/* translators: %s: amount */
				return sprintf( __( '%s کاهش', 'custom-price-per-gateway' ), '' === $rule['amount'] ? '—' : wp_strip_all_tags( wc_price( $rule['amount'] ) ) );
			case 'fixed_price':
				/* translators: %s: amount */
				return sprintf( __( 'قیمت ثابت %s', 'custom-price-per-gateway' ), '' === $rule['amount'] ? __( '(به تفکیک متغیر)', 'custom-price-per-gateway' ) : wp_strip_all_tags( wc_price( $rule['amount'] ) ) );
		}
		return '';
	}
}
