<?php
/**
 * Product edit screen: product specific rules and variation amounts.
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product data tab "قیمت بر اساس درگاه" + fields in each variation.
 */
class CPG_Product_Admin {

	/**
	 * Instance.
	 *
	 * @var CPG_Product_Admin|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return CPG_Product_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation' ), 10, 2 );
		add_action( 'woocommerce_product_duplicate', array( $this, 'on_duplicate' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'on_delete' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueue assets on the product edit screen.
	 */
	public function enqueue() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}
		wp_enqueue_style( 'cpg-admin', CPG_URL . 'assets/css/admin.css', array(), CPG_VERSION );
		wp_enqueue_script( 'cpg-admin', CPG_URL . 'assets/js/admin.js', array( 'jquery' ), CPG_VERSION, true );
		wp_localize_script( 'cpg-admin', 'cpgAdmin', CPG_Admin::js_strings() );
	}

	/**
	 * Register the product data tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function add_tab( $tabs ) {
		$tabs['cpg_gateway_pricing'] = array(
			'label'    => __( 'قیمت بر اساس درگاه', 'custom-price-per-gateway' ),
			'target'   => 'cpg_gateway_pricing_data',
			'class'    => array(),
			'priority' => 75,
		);
		return $tabs;
	}

	/**
	 * Render one rule row.
	 *
	 * @param string|int $index Row index (or __i__ for the template).
	 * @param array      $rule  Rule.
	 * @return string
	 */
	private function rule_row( $index, array $rule ) {
		$types  = CPG_Rules::get_types( true );
		$modes  = CPG_Rules::get_rounding_modes( true );
		$prefix = 'cpg_rules[' . $index . ']';

		ob_start();
		?>
		<div class="cpg-rule-row">
			<div class="cpg-rule-row__head">
				<strong class="cpg-rule-row__title"><?php echo $rule['id'] ? esc_html( sprintf( /* translators: %d: rule id */ __( 'قانون #%d', 'custom-price-per-gateway' ), $rule['id'] ) ) : esc_html__( 'قانون جدید', 'custom-price-per-gateway' ); ?></strong>
				<?php if ( $rule['id'] ) : ?>
					<?php echo CPG_Admin::shortcode_html( $rule['id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php endif; ?>
				<button type="button" class="button-link button-link-delete cpg-remove-rule"><?php esc_html_e( 'حذف قانون', 'custom-price-per-gateway' ); ?></button>
			</div>
			<input type="hidden" name="<?php echo esc_attr( $prefix ); ?>[id]" value="<?php echo esc_attr( $rule['id'] ); ?>" />
			<p class="form-field">
				<label><?php esc_html_e( 'نام قانون', 'custom-price-per-gateway' ); ?></label>
				<input type="text" class="short" name="<?php echo esc_attr( $prefix ); ?>[name]" value="<?php echo esc_attr( $rule['name'] ); ?>" placeholder="<?php esc_attr_e( 'مثلا: پرداخت اقساطی', 'custom-price-per-gateway' ); ?>" />
			</p>
			<div class="form-field cpg-field-gateways">
				<label><?php esc_html_e( 'درگاه‌ها', 'custom-price-per-gateway' ); ?></label>
				<?php echo CPG_Admin::gateway_checkboxes( $prefix . '[gateways]', $rule['gateways'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
			<p class="form-field">
				<label><?php esc_html_e( 'نوع تغییر قیمت', 'custom-price-per-gateway' ); ?></label>
				<select name="<?php echo esc_attr( $prefix ); ?>[type]" class="cpg-type-select">
					<?php foreach ( $types as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['type'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p class="form-field">
				<label><?php esc_html_e( 'مقدار', 'custom-price-per-gateway' ); ?></label>
				<input type="text" inputmode="decimal" class="short cpg-amount" name="<?php echo esc_attr( $prefix ); ?>[amount]" value="<?php echo esc_attr( wc_format_localized_decimal( $rule['amount'] ) ); ?>" />
				<span class="cpg-amount-unit"></span>
				<span class="description cpg-fixed-price-hint"><?php esc_html_e( 'در محصول متغیر می‌توانید این فیلد را خالی بگذارید و مبلغ هر متغیر را در تنظیمات همان متغیر وارد کنید.', 'custom-price-per-gateway' ); ?></span>
			</p>
			<p class="form-field cpg-field-rounding">
				<label><?php esc_html_e( 'رند کردن', 'custom-price-per-gateway' ); ?></label>
				<select name="<?php echo esc_attr( $prefix ); ?>[rounding]" class="cpg-rounding-select">
					<?php foreach ( $modes as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['rounding'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<span class="cpg-step-wrap">
					<input type="text" inputmode="decimal" class="cpg-step" name="<?php echo esc_attr( $prefix ); ?>[round_step]" value="<?php echo esc_attr( wc_format_localized_decimal( $rule['round_step'] ) ); ?>" placeholder="<?php esc_attr_e( 'مضرب رند، مثلا 1000', 'custom-price-per-gateway' ); ?>" />
				</span>
			</p>
			<p class="form-field">
				<label><?php esc_html_e( 'فعال', 'custom-price-per-gateway' ); ?></label>
				<input type="checkbox" class="checkbox" name="<?php echo esc_attr( $prefix ); ?>[enabled]" value="1" <?php checked( $rule['enabled'] ); ?> />
			</p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render the product data panel.
	 */
	public function render_panel() {
		global $post;
		$product_id = $post ? (int) $post->ID : 0;
		$rules      = CPG_Rules::get_product_rules( $product_id );
		$empty_rule = CPG_Rules::sanitize_rule(
			array(
				'enabled'  => true,
				'rounding' => 'inherit',
			),
			true
		);
		$force_include = CPG_Rules::force_include_rules_for( $product_id );
		$force_exclude = CPG_Rules::force_exclude_rules_for( $product_id );
		$global_rules  = CPG_Rules::get_global_rules();
		$manual_rules  = array();
		$filter_rules  = array();
		foreach ( $global_rules as $global_rule ) {
			if ( CPG_Rules::is_manual_rule( $global_rule ) ) {
				$manual_rules[] = $global_rule;
			} else {
				$filter_rules[] = $global_rule;
			}
		}
		?>
		<div id="cpg_gateway_pricing_data" class="panel woocommerce_options_panel hidden">
			<input type="hidden" name="cpg_rules_present" value="1" />
			<div class="options_group">
				<?php
				woocommerce_wp_checkbox(
					array(
						'id'          => '_cpg_disable_global',
						'label'       => __( 'قوانین کلی', 'custom-price-per-gateway' ),
						'description' => __( 'قوانین کلی درگاه روی این محصول اعمال نشود', 'custom-price-per-gateway' ),
						'value'       => CPG_Rules::global_disabled_for( $product_id ) ? 'yes' : 'no',
					)
				);
				?>
				<p class="cpg-panel-intro description">
					<?php esc_html_e( 'قوانین اختصاصی این محصول بر قوانین کلی همان درگاه اولویت دارند. نوع «قیمت ثابت» یعنی قیمت محصول با آن درگاه دقیقا همین مبلغ باشد. در محصولات متغیر، بعد از ذخیره محصول، در تنظیمات هر متغیر می‌توانید برای هر قانون مقدار جداگانه تعیین کنید.', 'custom-price-per-gateway' ); ?>
				</p>
			</div>
			<div class="options_group cpg-global-membership">
				<?php if ( $manual_rules ) : ?>
					<p class="cpg-panel-intro description">
						<?php esc_html_e( 'قانون کلی را همین‌جا انتخاب کنید. درصد، مبلغ و درگاه از خود قانون خوانده می‌شود؛ اگر بعداً قانون را تغییر دهید، همه محصولاتی که آن را انتخاب کرده‌اند با همان تغییر به‌روز می‌شوند. تا قبل از انتخاب، قانون روی این محصول اعمال نمی‌شود.', 'custom-price-per-gateway' ); ?>
					</p>
					<div class="cpg-manual-rules">
						<?php foreach ( $manual_rules as $global_rule ) : ?>
							<p class="form-field cpg-manual-rule">
								<label for="cpg_manual_rule_<?php echo esc_attr( $global_rule['id'] ); ?>">
									<input type="checkbox" id="cpg_manual_rule_<?php echo esc_attr( $global_rule['id'] ); ?>" name="cpg_manual_rules[]" value="<?php echo esc_attr( $global_rule['id'] ); ?>" <?php checked( in_array( (int) $global_rule['id'], $force_include, true ) ); ?> />
									<?php echo esc_html( sprintf( '#%1$d — %2$s', $global_rule['id'], $global_rule['name'] ? $global_rule['name'] : __( 'بدون نام', 'custom-price-per-gateway' ) ) ); ?>
								</label>
							</p>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php if ( $filter_rules ) : ?>
				<p class="cpg-panel-intro description">
					<?php esc_html_e( 'می‌توانید این محصول را به‌صورت اجباری مشمول یا مستثنی از قوانین کلی کنید. این تنظیم روی فیلتر دسته/محصول خود قانون اولویت دارد. اگر خالی بماند، محدودهٔ تعریف‌شده در خود قانون اعمال می‌شود.', 'custom-price-per-gateway' ); ?>
				</p>
					<p class="form-field">
						<label for="cpg_force_include_rules"><?php esc_html_e( 'مشمول این قوانین کلی', 'custom-price-per-gateway' ); ?></label>
						<select id="cpg_force_include_rules" name="cpg_force_include_rules[]" multiple="multiple" class="wc-enhanced-select" style="width:50%" data-placeholder="<?php esc_attr_e( 'پیش‌فرض قانون', 'custom-price-per-gateway' ); ?>">
							<?php foreach ( $filter_rules as $global_rule ) : ?>
								<option value="<?php echo esc_attr( $global_rule['id'] ); ?>" <?php selected( in_array( (int) $global_rule['id'], $force_include, true ) ); ?>>
									<?php echo esc_html( sprintf( '#%1$d — %2$s', $global_rule['id'], $global_rule['name'] ? $global_rule['name'] : __( 'بدون نام', 'custom-price-per-gateway' ) ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</p>
					<p class="form-field">
						<label for="cpg_force_exclude_rules"><?php esc_html_e( 'مستثنی از این قوانین کلی', 'custom-price-per-gateway' ); ?></label>
						<select id="cpg_force_exclude_rules" name="cpg_force_exclude_rules[]" multiple="multiple" class="wc-enhanced-select" style="width:50%" data-placeholder="<?php esc_attr_e( 'پیش‌فرض قانون', 'custom-price-per-gateway' ); ?>">
							<?php foreach ( $filter_rules as $global_rule ) : ?>
								<option value="<?php echo esc_attr( $global_rule['id'] ); ?>" <?php selected( in_array( (int) $global_rule['id'], $force_exclude, true ) ); ?>>
									<?php echo esc_html( sprintf( '#%1$d — %2$s', $global_rule['id'], $global_rule['name'] ? $global_rule['name'] : __( 'بدون نام', 'custom-price-per-gateway' ) ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</p>
				<?php elseif ( ! $manual_rules ) : ?>
					<p class="description" style="padding:0 12px 12px"><?php esc_html_e( 'هنوز قانون کلی تعریف نشده است.', 'custom-price-per-gateway' ); ?></p>
				<?php endif; ?>
			</div>
			<div class="cpg-product-rules">
				<?php
				foreach ( $rules as $index => $rule ) {
					echo $this->rule_row( $index, $rule ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				?>
			</div>
			<p class="cpg-add-wrap">
				<button type="button" class="button cpg-add-rule"><?php esc_html_e( 'افزودن قانون اختصاصی', 'custom-price-per-gateway' ); ?></button>
			</p>
			<script type="text/html" id="tmpl-cpg-product-rule">
				<?php echo $this->rule_row( '__i__', $empty_rule ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</script>
		</div>
		<?php
	}

	/**
	 * Save product rules.
	 *
	 * @param WC_Product $product Product being saved (nonce already verified by WooCommerce).
	 */
	public function save_product( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['cpg_rules_present'] ) ) {
			return;
		}
		$raw_rules = isset( $_POST['cpg_rules'] ) && is_array( $_POST['cpg_rules'] ) ? wp_unslash( $_POST['cpg_rules'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_rule().
		$product->update_meta_data( CPG_Rules::META_DISABLE_GLOBAL, isset( $_POST['_cpg_disable_global'] ) ? 'yes' : 'no' );

		$force_include = isset( $_POST['cpg_force_include_rules'] ) ? CPG_Rules::sanitize_id_list( wp_unslash( $_POST['cpg_force_include_rules'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$manual_rules  = isset( $_POST['cpg_manual_rules'] ) ? CPG_Rules::sanitize_id_list( wp_unslash( $_POST['cpg_manual_rules'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$force_exclude = isset( $_POST['cpg_force_exclude_rules'] ) ? CPG_Rules::sanitize_id_list( wp_unslash( $_POST['cpg_force_exclude_rules'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable

		$valid_manual_ids = array();
		$valid_filter_ids = array();
		foreach ( CPG_Rules::get_global_rules() as $global_rule ) {
			$rule_id = (int) $global_rule['id'];
			if ( CPG_Rules::is_manual_rule( $global_rule ) ) {
				$valid_manual_ids[] = $rule_id;
			} else {
				$valid_filter_ids[] = $rule_id;
			}
		}
		$force_include = array_values(
			array_unique(
				array_merge(
					array_intersect( $force_include, $valid_filter_ids ),
					array_intersect( $manual_rules, $valid_manual_ids )
				)
			)
		);
		$force_exclude = array_values( array_diff( array_intersect( $force_exclude, $valid_filter_ids ), $force_include ) );

		if ( $force_include ) {
			$product->update_meta_data( CPG_Rules::META_FORCE_INCLUDE_RULES, $force_include );
		} else {
			$product->delete_meta_data( CPG_Rules::META_FORCE_INCLUDE_RULES );
		}
		if ( $force_exclude ) {
			$product->update_meta_data( CPG_Rules::META_FORCE_EXCLUDE_RULES, $force_exclude );
		} else {
			$product->delete_meta_data( CPG_Rules::META_FORCE_EXCLUDE_RULES );
		}

		$existing_ids = array();
		foreach ( CPG_Rules::get_product_rules( $product->get_id() ) as $rule ) {
			$existing_ids[] = (int) $rule['id'];
		}

		$clean = array();
		foreach ( $raw_rules as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$rule = CPG_Rules::sanitize_rule( $raw, true );

			// Skip untouched new rows.
			if ( ! $rule['id'] && '' === $rule['name'] && ! $rule['gateways'] && '' === $rule['amount'] ) {
				continue;
			}
			// Keep an id only if it already belongs to this product.
			if ( ! $rule['id'] || ! in_array( $rule['id'], $existing_ids, true ) ) {
				$rule['id'] = CPG_Rules::next_rule_id();
			}
			if ( '' === $rule['name'] ) {
				/* translators: %d: rule id */
				$rule['name'] = sprintf( __( 'قانون %d', 'custom-price-per-gateway' ), $rule['id'] );
			}
			$clean[] = $rule;
		}

		if ( $clean ) {
			$product->update_meta_data( CPG_Rules::META_RULES, $clean );
		} else {
			$product->delete_meta_data( CPG_Rules::META_RULES );
		}

		CPG_Rules::update_index( $product->get_id(), wp_list_pluck( $clean, 'id' ) );
		CPG_Rules::flush_product_cache( $product->get_id() );
	}

	/**
	 * Fields inside each variation.
	 *
	 * @param int     $loop           Variation index.
	 * @param array   $variation_data Variation data.
	 * @param WP_Post $variation      Variation post.
	 */
	public function render_variation_fields( $loop, $variation_data, $variation ) {
		$rules   = CPG_Rules::get_product_rules( $variation->post_parent );
		$amounts = get_post_meta( $variation->ID, CPG_Rules::META_VAR_AMOUNTS, true );
		$amounts = is_array( $amounts ) ? $amounts : array();
		$types   = CPG_Rules::get_types( true );

		echo '<div class="cpg-variation-fields form-row form-row-full">';
		echo '<h4 class="cpg-variation-title">' . esc_html__( 'قیمت بر اساس درگاه (قوانین اختصاصی این محصول)', 'custom-price-per-gateway' ) . '</h4>';

		if ( ! $rules ) {
			echo '<p class="description">' . esc_html__( 'برای این محصول قانون اختصاصی تعریف نشده است. ابتدا در تب «قیمت بر اساس درگاه» قانون بسازید و محصول را ذخیره کنید.', 'custom-price-per-gateway' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'خالی = استفاده از مقدار خود قانون. برای «قیمت ثابت» مبلغ نهایی این متغیر را وارد کنید.', 'custom-price-per-gateway' ) . '</p>';
			$i = 0;
			foreach ( $rules as $rule ) {
				$unit       = in_array( $rule['type'], array( 'percent_inc', 'percent_dec' ), true ) ? '٪' : html_entity_decode( get_woocommerce_currency_symbol() );
				$type_label = 'fixed_price' === $rule['type'] ? __( 'قیمت ثابت', 'custom-price-per-gateway' ) : $types[ $rule['type'] ];
				woocommerce_wp_text_input(
					array(
						'id'                => 'cpg_var_amounts_' . $loop . '_' . $rule['id'],
						'name'              => 'cpg_var_amounts[' . $loop . '][' . $rule['id'] . ']',
						/* translators: 1: rule name, 2: adjustment type, 3: unit */
						'label'             => sprintf( __( '%1$s — %2$s (%3$s)', 'custom-price-per-gateway' ), $rule['name'], $type_label, $unit ),
						'value'             => isset( $amounts[ $rule['id'] ] ) ? wc_format_localized_decimal( $amounts[ $rule['id'] ] ) : '',
						'placeholder'       => '' !== $rule['amount'] ? wc_format_localized_decimal( $rule['amount'] ) : __( 'مقدار', 'custom-price-per-gateway' ),
						'wrapper_class'     => 'form-row ' . ( 0 === $i % 2 ? 'form-row-first' : 'form-row-last' ),
						'custom_attributes' => array( 'inputmode' => 'decimal' ),
					)
				);
				++$i;
			}
		}
		echo '</div>';
	}

	/**
	 * Save variation amounts.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 * @param int                  $i         Index (nonce already verified by WooCommerce).
	 */
	public function save_variation( $variation, $i ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
		$raw = isset( $_POST['cpg_var_amounts'][ $i ] ) && is_array( $_POST['cpg_var_amounts'][ $i ] ) ? wp_unslash( $_POST['cpg_var_amounts'][ $i ] ) : null;
		if ( null === $raw ) {
			return;
		}
		$clean = array();
		foreach ( $raw as $rule_id => $value ) {
			$value = CPG_Rules::clean_number( $value );
			if ( '' !== $value && absint( $rule_id ) ) {
				$clean[ absint( $rule_id ) ] = $value;
			}
		}
		if ( $clean ) {
			$variation->update_meta_data( CPG_Rules::META_VAR_AMOUNTS, $clean );
		} else {
			$variation->delete_meta_data( CPG_Rules::META_VAR_AMOUNTS );
		}
	}

	/**
	 * Give duplicated products their own rule ids.
	 *
	 * @param WC_Product $duplicate New product.
	 * @param WC_Product $product   Original product.
	 */
	public function on_duplicate( $duplicate, $product ) {
		$rules = $duplicate->get_meta( CPG_Rules::META_RULES, true );
		if ( ! is_array( $rules ) || ! $rules ) {
			return;
		}
		$map = array();
		foreach ( $rules as $i => $rule ) {
			$new_id                   = CPG_Rules::next_rule_id();
			$map[ (int) $rule['id'] ] = $new_id;
			$rules[ $i ]['id']        = $new_id;
		}
		$duplicate->update_meta_data( CPG_Rules::META_RULES, $rules );
		$duplicate->save();

		foreach ( $duplicate->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child ) {
				continue;
			}
			$amounts = $child->get_meta( CPG_Rules::META_VAR_AMOUNTS, true );
			if ( ! is_array( $amounts ) || ! $amounts ) {
				continue;
			}
			$remapped = array();
			foreach ( $amounts as $rule_id => $value ) {
				if ( isset( $map[ (int) $rule_id ] ) ) {
					$remapped[ $map[ (int) $rule_id ] ] = $value;
				}
			}
			$child->update_meta_data( CPG_Rules::META_VAR_AMOUNTS, $remapped );
			$child->save();
		}

		CPG_Rules::update_index( $duplicate->get_id(), array_values( $map ) );
		CPG_Rules::flush_product_cache( $duplicate->get_id() );
	}

	/**
	 * Clean the index when a product is deleted permanently.
	 *
	 * @param int $post_id Post id.
	 */
	public function on_delete( $post_id ) {
		if ( 'product' === get_post_type( $post_id ) ) {
			CPG_Rules::update_index( $post_id, array() );
		}
	}
}
