<?php
/**
 * Admin page: global rules and settings.
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > قیمت بر اساس درگاه.
 */
class CPG_Admin {

	const PAGE_SLUG = 'cpg-gateway-pricing';

	/**
	 * Instance.
	 *
	 * @var CPG_Admin|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return CPG_Admin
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
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_filter( 'woocommerce_screen_ids', array( $this, 'screen_ids' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_cpg_save_rule', array( $this, 'handle_save_rule' ) );
		add_action( 'admin_post_cpg_rule_action', array( $this, 'handle_rule_action' ) );
		add_action( 'admin_post_cpg_rule_product', array( $this, 'handle_rule_product' ) );
		add_action( 'admin_post_cpg_save_settings', array( $this, 'handle_save_settings' ) );
	}

	/**
	 * Screen id of our page.
	 *
	 * @return string
	 */
	public static function screen_id() {
		return 'woocommerce_page_' . self::PAGE_SLUG;
	}

	/**
	 * Page URL.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Register submenu.
	 */
	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'قیمت‌گذاری بر اساس درگاه پرداخت', 'custom-price-per-gateway' ),
			__( 'قیمت بر اساس درگاه', 'custom-price-per-gateway' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Let WooCommerce load its admin assets (select2, tooltips) on our page.
	 *
	 * @param array $ids Screen ids.
	 * @return array
	 */
	public function screen_ids( $ids ) {
		$ids[] = self::screen_id();
		return $ids;
	}

	/**
	 * Enqueue assets.
	 */
	public function enqueue() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::screen_id() !== $screen->id ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style( 'cpg-admin', CPG_URL . 'assets/css/admin.css', array(), CPG_VERSION );
		wp_enqueue_script( 'selectWoo' );
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_script( 'cpg-admin', CPG_URL . 'assets/js/admin.js', array( 'jquery', 'selectWoo', 'wc-enhanced-select' ), CPG_VERSION, true );
		wp_localize_script( 'cpg-admin', 'cpgAdmin', self::js_strings() );

		// Ensure AJAX product search has nonce/params even if WC assets loaded partially.
		if ( ! wp_script_is( 'wc-enhanced-select', 'done' ) && ! wp_scripts()->get_data( 'wc-enhanced-select', 'data' ) ) {
			wp_localize_script(
				'wc-enhanced-select',
				'wc_enhanced_select_params',
				array(
					'i18n_no_matches'           => _x( 'No matches found', 'enhanced select', 'woocommerce' ),
					'i18n_ajax_error'           => _x( 'Loading failed', 'enhanced select', 'woocommerce' ),
					'i18n_input_too_short_1'    => _x( 'Please enter 1 or more characters', 'enhanced select', 'woocommerce' ),
					'i18n_input_too_short_n'    => _x( 'Please enter %qty% or more characters', 'enhanced select', 'woocommerce' ),
					'i18n_input_too_long_1'     => _x( 'Please delete 1 character', 'enhanced select', 'woocommerce' ),
					'i18n_input_too_long_n'     => _x( 'Please delete %qty% characters', 'enhanced select', 'woocommerce' ),
					'i18n_selection_too_long_1' => _x( 'You can only select 1 item', 'enhanced select', 'woocommerce' ),
					'i18n_selection_too_long_n' => _x( 'You can only select %qty% items', 'enhanced select', 'woocommerce' ),
					'i18n_load_more'            => _x( 'Loading more results&hellip;', 'enhanced select', 'woocommerce' ),
					'i18n_searching'            => _x( 'Searching&hellip;', 'enhanced select', 'woocommerce' ),
					'ajax_url'                 => admin_url( 'admin-ajax.php' ),
					'search_products_nonce'    => wp_create_nonce( 'search-products' ),
					'search_customers_nonce'   => wp_create_nonce( 'search-customers' ),
					'search_categories_nonce'  => wp_create_nonce( 'search-categories' ),
					'search_pages_nonce'       => wp_create_nonce( 'search-pages' ),
				)
			);
		}
	}

	/**
	 * Strings for admin.js.
	 *
	 * @return array
	 */
	public static function js_strings() {
		return array(
			'currency'      => html_entity_decode( get_woocommerce_currency_symbol() ),
			'percent'       => '٪',
			'confirmRemove' => __( 'این قانون حذف شود؟', 'custom-price-per-gateway' ),
			'confirmClear'  => __( 'این قانون از همه محصولاتی که آن را انتخاب کرده‌اند برداشته شود؟ خود قانون حذف نمی‌شود.', 'custom-price-per-gateway' ),
			'chooseLogo'    => __( 'انتخاب لوگوی درگاه', 'custom-price-per-gateway' ),
			'useLogo'       => __( 'استفاده از این تصویر', 'custom-price-per-gateway' ),
		);
	}

	/* --------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Render the page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'rules';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		// phpcs:enable

		$tabs = array(
			'rules'    => __( 'قوانین کلی', 'custom-price-per-gateway' ),
			'products' => __( 'قوانین محصولات', 'custom-price-per-gateway' ),
			'settings' => __( 'تنظیمات', 'custom-price-per-gateway' ),
			'help'     => __( 'راهنما و شورت‌کد', 'custom-price-per-gateway' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'rules';
		}

		echo '<div class="wrap cpg-wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'قیمت‌گذاری بر اساس درگاه پرداخت', 'custom-price-per-gateway' ) . '</h1>';
		if ( 'rules' === $tab && 'edit' !== $action ) {
			echo ' <a href="' . esc_url( self::url( array( 'action' => 'edit' ) ) ) . '" class="page-title-action">' . esc_html__( 'افزودن قانون', 'custom-price-per-gateway' ) . '</a>';
		}
		echo '<hr class="wp-header-end" />';

		$this->render_notices();

		echo '<nav class="nav-tab-wrapper woo-nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
				esc_url( self::url( array( 'tab' => $key ) ) ),
				$key === $tab ? 'nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		switch ( $tab ) {
			case 'products':
				$this->render_product_rules();
				break;
			case 'settings':
				$this->render_settings();
				break;
			case 'help':
				$this->render_help();
				break;
			default:
				if ( 'edit' === $action ) {
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$rule_id = isset( $_GET['rule'] ) ? absint( $_GET['rule'] ) : 0;
					$this->render_rule_form( $rule_id );
				} else {
					$this->render_rules_list();
				}
		}

		echo '</div>';
	}

	/**
	 * Notices after redirects.
	 */
	private function render_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code     = isset( $_GET['cpg_msg'] ) ? sanitize_key( wp_unslash( $_GET['cpg_msg'] ) ) : '';
		$messages = array(
			'saved'    => array( 'success', __( 'قانون ذخیره شد.', 'custom-price-per-gateway' ) ),
			'deleted'  => array( 'success', __( 'قانون حذف شد.', 'custom-price-per-gateway' ) ),
			'toggled'  => array( 'success', __( 'وضعیت قانون تغییر کرد.', 'custom-price-per-gateway' ) ),
			'moved'    => array( 'success', __( 'ترتیب قوانین به‌روزرسانی شد.', 'custom-price-per-gateway' ) ),
			'settings' => array( 'success', __( 'تنظیمات ذخیره شد.', 'custom-price-per-gateway' ) ),
			'notfound'        => array( 'error', __( 'قانون پیدا نشد.', 'custom-price-per-gateway' ) ),
			'cleared'         => array( 'success', __( 'انتخاب این قانون از محصولات برداشته شد.', 'custom-price-per-gateway' ) ),
			'product_added'   => array( 'success', __( 'محصول به این قانون اضافه شد.', 'custom-price-per-gateway' ) ),
			'product_removed' => array( 'success', __( 'محصول از این قانون برداشته شد.', 'custom-price-per-gateway' ) ),
			'product_exists'  => array( 'info', __( 'این محصول از قبل مشمول این قانون است.', 'custom-price-per-gateway' ) ),
			'product_missing' => array( 'error', __( 'محصول پیدا نشد.', 'custom-price-per-gateway' ) ),
		);
		if ( isset( $messages[ $code ] ) ) {
			$message = $messages[ $code ][1];
			if ( 'cleared' === $code ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$count   = isset( $_GET['cpg_count'] ) ? absint( $_GET['cpg_count'] ) : 0;
				$message = sprintf(
					/* translators: %d: number of products */
					_n( 'این قانون از %d محصول برداشته شد. خود قانون باقی است.', 'این قانون از %d محصول برداشته شد. خود قانون باقی است.', $count, 'custom-price-per-gateway' ),
					$count
				);
			}
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $code ][0] ), esc_html( $message ) );
		}

		if ( $this->is_block_checkout() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'صفحه تسویه‌حساب شما از بلوک «تسویه‌حساب» استفاده می‌کند. این افزونه با تسویه‌حساب کلاسیک کار می‌کند؛ محتوای صفحه تسویه‌حساب را با شورت‌کد [woocommerce_checkout] جایگزین کنید.', 'custom-price-per-gateway' ) . '</p></div>';
		}
	}

	/**
	 * Whether the checkout page uses the checkout block.
	 *
	 * @return bool
	 */
	private function is_block_checkout() {
		$page_id = wc_get_page_id( 'checkout' );
		return $page_id > 0 && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $page_id );
	}

	/**
	 * Gateway names of a rule.
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	private function gateway_names( array $rule ) {
		$names = array();
		foreach ( $rule['gateways'] as $gateway_id ) {
			$names[] = CPG_Gateways::title( $gateway_id );
		}
		return $names ? implode( '، ', $names ) : '—';
	}

	/**
	 * Rounding description of a rule.
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	private function rounding_label( array $rule ) {
		$modes = CPG_Rules::get_rounding_modes( true );
		if ( 'inherit' === $rule['rounding'] ) {
			return $modes['inherit'];
		}
		$label = isset( $modes[ $rule['rounding'] ] ) ? $modes[ $rule['rounding'] ] : '';
		if ( 'none' !== $rule['rounding'] && '' !== $rule['round_step'] ) {
			$label .= ' — ' . wc_format_localized_decimal( $rule['round_step'] );
		}
		return $label;
	}

	/**
	 * Shortcode markup for a rule.
	 *
	 * @param int $rule_id Rule id.
	 * @return string
	 */
	public static function shortcode_html( $rule_id ) {
		$code = '[cpg_price_card id="' . (int) $rule_id . '"]';
		return '<code class="cpg-shortcode" title="' . esc_attr__( 'برای کپی کلیک کنید', 'custom-price-per-gateway' ) . '">' . esc_html( $code ) . '</code>';
	}

	/**
	 * List of global rules.
	 */
	private function render_rules_list() {
		$rules = CPG_Rules::get_global_rules();
		$types = CPG_Rules::get_types( false );

		echo '<p class="description">' . esc_html__( 'قوانین کلی روی همه محصولات اعمال می‌شوند مگر اینکه با دسته/محصول شامل یا مستثنی محدود شده باشند، یا حالت «فقط انتخاب دستی در محصول» برایشان فعال باشد. اگر محصولی برای همان درگاه قانون اختصاصی داشته باشد، قانون محصول اولویت دارد. اگر یک درگاه در چند قانون فعال آمده باشد، قانونی که بالاتر است اعمال می‌شود. درگاه‌ها و محصولاتی که در هیچ قانونی نیستند با قیمت عادی محاسبه می‌شوند.', 'custom-price-per-gateway' ) . '</p>';

		$this->render_overlap_warning( $rules );

		echo '<table class="widefat striped cpg-table"><thead><tr>';
		$headings = array(
			__( 'شناسه', 'custom-price-per-gateway' ),
			__( 'نام قانون', 'custom-price-per-gateway' ),
			__( 'درگاه‌ها', 'custom-price-per-gateway' ),
			__( 'تغییر قیمت', 'custom-price-per-gateway' ),
			__( 'رند', 'custom-price-per-gateway' ),
			__( 'محدوده', 'custom-price-per-gateway' ),
			__( 'وضعیت', 'custom-price-per-gateway' ),
			__( 'شورت‌کد', 'custom-price-per-gateway' ),
			__( 'عملیات', 'custom-price-per-gateway' ),
		);
		foreach ( $headings as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		if ( ! $rules ) {
			echo '<tr><td colspan="9">' . esc_html__( 'هنوز قانونی تعریف نشده است.', 'custom-price-per-gateway' ) . ' <a href="' . esc_url( self::url( array( 'action' => 'edit' ) ) ) . '">' . esc_html__( 'افزودن اولین قانون', 'custom-price-per-gateway' ) . '</a></td></tr>';
		}

		$count = count( $rules );
		foreach ( $rules as $position => $rule ) {
			$id    = (int) $rule['id'];
			$scope = $this->scope_label( $rule );

			$edit_url = self::url(
				array(
					'action' => 'edit',
					'rule'   => $id,
				)
			);

			echo '<tr>';
			echo '<td>' . esc_html( $id ) . '</td>';
			echo '<td><strong><a href="' . esc_url( $edit_url ) . '">' . esc_html( $rule['name'] ) . '</a></strong></td>';
			echo '<td>' . esc_html( $this->gateway_names( $rule ) ) . '</td>';
			echo '<td>' . esc_html( CPG_Rules::describe( $rule ) ) . '<br /><span class="description">' . esc_html( isset( $types[ $rule['type'] ] ) ? $types[ $rule['type'] ] : '' ) . '</span></td>';
			echo '<td>' . esc_html( $this->rounding_label( $rule ) ) . '</td>';
			echo '<td>' . esc_html( $scope ) . '</td>';
			echo '<td>' . ( $rule['enabled'] ? '<span class="cpg-status cpg-status--on">' . esc_html__( 'فعال', 'custom-price-per-gateway' ) . '</span>' : '<span class="cpg-status cpg-status--off">' . esc_html__( 'غیرفعال', 'custom-price-per-gateway' ) . '</span>' ) . '</td>';
			echo '<td>' . self::shortcode_html( $id ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td class="cpg-actions">';
			echo '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'ویرایش', 'custom-price-per-gateway' ) . '</a> | ';
			echo '<a href="' . esc_url( $this->action_url( 'toggle', $id ) ) . '">' . ( $rule['enabled'] ? esc_html__( 'غیرفعال‌سازی', 'custom-price-per-gateway' ) : esc_html__( 'فعال‌سازی', 'custom-price-per-gateway' ) ) . '</a>';
			if ( $position > 0 ) {
				echo ' | <a href="' . esc_url( $this->action_url( 'up', $id ) ) . '" title="' . esc_attr__( 'اولویت بالاتر', 'custom-price-per-gateway' ) . '">&#8593;</a>';
			}
			if ( $position < $count - 1 ) {
				echo ' | <a href="' . esc_url( $this->action_url( 'down', $id ) ) . '" title="' . esc_attr__( 'اولویت پایین‌تر', 'custom-price-per-gateway' ) . '">&#8595;</a>';
			}
			echo ' | <a class="cpg-delete" href="' . esc_url( $this->action_url( 'delete', $id ) ) . '">' . esc_html__( 'حذف', 'custom-price-per-gateway' ) . '</a>';
			echo '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Human-readable scope summary for a global rule.
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	private function scope_label( array $rule ) {
		$parts = array();

		if ( CPG_Rules::is_manual_rule( $rule ) ) {
			$parts[] = __( 'فقط محصولات انتخاب‌شده در صفحه محصول', 'custom-price-per-gateway' );
			if ( ! empty( $rule['restrict_visibility'] ) ) {
				$parts[] = ! empty( $rule['allow_mixed_cart'] )
					? __( 'نمایش درگاه: حداقل یک محصول مشمول', 'custom-price-per-gateway' )
					: __( 'نمایش درگاه: همه محصولات سبد مشمول', 'custom-price-per-gateway' );
			}
			return implode( ' | ', $parts );
		}

		if ( ! empty( $rule['categories'] ) ) {
			$names = array();
			foreach ( $rule['categories'] as $term_id ) {
				$term = get_term( $term_id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			if ( $names ) {
				/* translators: %s: category names */
				$parts[] = sprintf( __( 'دسته: %s', 'custom-price-per-gateway' ), implode( '، ', $names ) );
			}
		}
		if ( ! empty( $rule['categories_exclude'] ) ) {
			$names = array();
			foreach ( $rule['categories_exclude'] as $term_id ) {
				$term = get_term( $term_id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			if ( $names ) {
				/* translators: %s: category names */
				$parts[] = sprintf( __( 'به‌جز دسته: %s', 'custom-price-per-gateway' ), implode( '، ', $names ) );
			}
		}
		if ( ! empty( $rule['products'] ) ) {
			/* translators: %d: product count */
			$parts[] = sprintf( _n( '%d محصول', '%d محصول', count( $rule['products'] ), 'custom-price-per-gateway' ), count( $rule['products'] ) );
		}
		if ( ! empty( $rule['products_exclude'] ) ) {
			/* translators: %d: product count */
			$parts[] = sprintf( __( 'به‌جز %d محصول', 'custom-price-per-gateway' ), count( $rule['products_exclude'] ) );
		}
		if ( ! empty( $rule['restrict_visibility'] ) ) {
			$parts[] = ! empty( $rule['allow_mixed_cart'] )
				? __( 'نمایش درگاه: حداقل یک محصول مشمول', 'custom-price-per-gateway' )
				: __( 'نمایش درگاه: همه محصولات سبد مشمول', 'custom-price-per-gateway' );
		}

		return $parts ? implode( ' | ', $parts ) : __( 'همه محصولات', 'custom-price-per-gateway' );
	}

	/**
	 * Category multi-select markup.
	 *
	 * @param string $id          Field id.
	 * @param string $name        Field name (with []).
	 * @param int[]  $selected    Selected term ids.
	 * @param string $placeholder Placeholder.
	 * @return string
	 */
	private function category_select( $id, $name, array $selected, $placeholder ) {
		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		$html = sprintf(
			'<select id="%1$s" name="%2$s" multiple="multiple" class="wc-enhanced-select" style="min-width:25em" data-placeholder="%3$s">',
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $placeholder )
		);
		if ( is_array( $categories ) ) {
			foreach ( $categories as $term ) {
				$html .= sprintf(
					'<option value="%1$d" %2$s>%3$s</option>',
					(int) $term->term_id,
					selected( in_array( (int) $term->term_id, $selected, true ), true, false ),
					esc_html( $term->name )
				);
			}
		}
		$html .= '</select>';
		return $html;
	}

	/**
	 * Product ajax search select markup.
	 *
	 * @param string $id       Field id.
	 * @param string $name     Field name.
	 * @param int[]  $selected Selected product ids.
	 * @param bool   $multiple Whether multiple products can be selected.
	 * @return string
	 */
	private function product_select( $id, $name, array $selected, $multiple = true ) {
		$html = sprintf(
			'<select id="%1$s" class="wc-product-search" %2$s style="width:50%%" name="%3$s" data-placeholder="%4$s" data-action="woocommerce_json_search_products" data-allow_clear="true" data-minimum_input_length="1">',
			esc_attr( $id ),
			$multiple ? 'multiple="multiple"' : '',
			esc_attr( $name ),
			esc_attr__( 'جستجوی محصولات…', 'custom-price-per-gateway' )
		);
		if ( ! $multiple ) {
			$html .= '<option value=""></option>';
		}
		foreach ( $selected as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}
			$html .= sprintf(
				'<option value="%1$d" selected="selected">%2$s</option>',
				(int) $product_id,
				esc_html( rawurldecode( wp_strip_all_tags( $product->get_formatted_name() ) ) )
			);
		}
		$html .= '</select>';
		return $html;
	}

	/**
	 * Warn when a gateway appears in more than one enabled global rule.
	 *
	 * @param array $rules Rules.
	 */
	private function render_overlap_warning( array $rules ) {
		$seen    = array();
		$overlap = array();
		foreach ( $rules as $rule ) {
			if ( ! $rule['enabled'] ) {
				continue;
			}
			foreach ( $rule['gateways'] as $gateway_id ) {
				if ( isset( $seen[ $gateway_id ] ) ) {
					$overlap[ $gateway_id ] = CPG_Gateways::title( $gateway_id );
				}
				$seen[ $gateway_id ] = true;
			}
		}
		if ( $overlap ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: gateway names */
					__( 'درگاه‌های «%s» در بیش از یک قانون فعال آمده‌اند؛ برای هر محصول اولین قانون منطبق (بالاترین در جدول) اعمال می‌شود.', 'custom-price-per-gateway' ),
					implode( '، ', $overlap )
				)
			) . '</p></div>';
		}
	}

	/**
	 * Signed URL for a list action.
	 *
	 * @param string $task    Action.
	 * @param int    $rule_id Rule id.
	 * @return string
	 */
	private function action_url( $task, $rule_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'cpg_rule_action',
					'do'     => $task,
					'rule'   => (int) $rule_id,
				),
				admin_url( 'admin-post.php' )
			),
			'cpg_rule_action_' . (int) $rule_id
		);
	}

	/**
	 * Gateway checkboxes.
	 *
	 * @param string   $name     Field name (without []).
	 * @param string[] $selected Selected ids.
	 * @return string
	 */
	public static function gateway_checkboxes( $name, array $selected ) {
		$gateways = CPG_Gateways::all();
		if ( ! $gateways ) {
			return '<em>' . esc_html__( 'هیچ درگاه پرداختی یافت نشد.', 'custom-price-per-gateway' ) . '</em>';
		}
		$html = '<ul class="cpg-checks">';
		foreach ( $gateways as $id => $gateway ) {
			$html .= sprintf(
				'<li><label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label></li>',
				esc_attr( $name ),
				esc_attr( $id ),
				checked( in_array( (string) $id, $selected, true ), true, false ),
				esc_html( CPG_Gateways::admin_label( $gateway ) )
			);
		}
		// Keep gateways that are no longer registered (e.g. plugin deactivated) so they are not lost on save.
		foreach ( $selected as $id ) {
			if ( ! isset( $gateways[ $id ] ) ) {
				$html .= sprintf(
					'<li><label><input type="checkbox" name="%1$s[]" value="%2$s" checked="checked" /> %3$s</label></li>',
					esc_attr( $name ),
					esc_attr( $id ),
					/* translators: %s: gateway id */
					esc_html( sprintf( __( '%s (درگاه در دسترس نیست)', 'custom-price-per-gateway' ), $id ) )
				);
			}
		}
		$html .= '</ul>';
		return $html;
	}

	/**
	 * Add / edit form for a global rule.
	 *
	 * @param int $rule_id Rule id (0 = new).
	 */
	private function render_rule_form( $rule_id ) {
		$rule = $rule_id ? CPG_Rules::get_global_rule( $rule_id ) : null;
		if ( $rule_id && ! $rule ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'قانون پیدا نشد.', 'custom-price-per-gateway' ) . '</p></div>';
			return;
		}
		if ( ! $rule ) {
			$rule = CPG_Rules::sanitize_rule(
				array(
					'enabled'  => true,
					'type'     => 'percent_inc',
					'rounding' => 'inherit',
				),
				false
			);
		}

		$types         = CPG_Rules::get_types( false );
		$modes         = CPG_Rules::get_rounding_modes( true );
		$manual_scope  = CPG_Rules::is_manual_rule( $rule );
		$filter_style  = $manual_scope ? ' style="display:none"' : '';
		?>
		<h2><?php echo $rule_id ? esc_html__( 'ویرایش قانون', 'custom-price-per-gateway' ) : esc_html__( 'قانون جدید', 'custom-price-per-gateway' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cpg-rule-form">
			<input type="hidden" name="action" value="cpg_save_rule" />
			<input type="hidden" name="rule[id]" value="<?php echo esc_attr( $rule_id ); ?>" />
			<?php wp_nonce_field( 'cpg_save_rule' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="cpg-rule-name"><?php esc_html_e( 'نام قانون', 'custom-price-per-gateway' ); ?></label></th>
					<td><input type="text" id="cpg-rule-name" name="rule[name]" class="regular-text" value="<?php echo esc_attr( $rule['name'] ); ?>" required />
						<p class="description"><?php esc_html_e( 'این نام در کارت شورت‌کد و مدیریت سفارش نمایش داده می‌شود؛ مثلا «پرداخت اقساطی».', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'درگاه‌های پرداخت', 'custom-price-per-gateway' ); ?></th>
					<td><?php echo self::gateway_checkboxes( 'rule[gateways]', $rule['gateways'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<p class="description"><?php esc_html_e( 'اگر مشتری یکی از این درگاه‌ها را برای پرداخت انتخاب کند، قیمت محصولات طبق این قانون تغییر می‌کند.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="cpg-rule-type"><?php esc_html_e( 'نوع تغییر قیمت', 'custom-price-per-gateway' ); ?></label></th>
					<td><select id="cpg-rule-type" name="rule[type]" class="cpg-type-select">
						<?php foreach ( $types as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['type'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></td>
				</tr>
				<tr>
					<th scope="row"><label for="cpg-rule-amount"><?php esc_html_e( 'مقدار', 'custom-price-per-gateway' ); ?></label></th>
					<td><input type="text" inputmode="decimal" id="cpg-rule-amount" name="rule[amount]" class="small-text cpg-amount" value="<?php echo esc_attr( wc_format_localized_decimal( $rule['amount'] ) ); ?>" required />
						<span class="cpg-amount-unit"></span>
						<p class="description"><?php esc_html_e( 'برای حالت درصدی عدد درصد (مثلا 15) و برای حالت ثابت مبلغ (به واحد پول فروشگاه) را وارد کنید.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="cpg-rule-rounding"><?php esc_html_e( 'رند کردن', 'custom-price-per-gateway' ); ?></label></th>
					<td><select id="cpg-rule-rounding" name="rule[rounding]" class="cpg-rounding-select">
						<?php foreach ( $modes as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['rounding'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="cpg-step-wrap">
						<label><?php esc_html_e( 'مضرب رند:', 'custom-price-per-gateway' ); ?>
						<input type="text" inputmode="decimal" name="rule[round_step]" class="regular-text cpg-step" style="width:10em" value="<?php echo esc_attr( wc_format_localized_decimal( $rule['round_step'] ) ); ?>" placeholder="500000" /></label>
					</span>
					<p class="description"><?php esc_html_e( 'مثال: با «رند رو به بالا» و مضرب 500000، مبلغ 1,150,000 به 1,500,000 تبدیل می‌شود. رند روی قیمت هر واحد محصول اعمال می‌شود.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'محدوده اعمال', 'custom-price-per-gateway' ); ?></th>
					<td>
						<label style="display:block;margin-bottom:6px">
							<input type="radio" name="rule[apply_mode]" value="filter" class="cpg-apply-mode" <?php checked( ! CPG_Rules::is_manual_rule( $rule ) ); ?> />
							<?php esc_html_e( 'طبق فیلتر دسته و محصول', 'custom-price-per-gateway' ); ?>
						</label>
						<label style="display:block">
							<input type="radio" name="rule[apply_mode]" value="manual" class="cpg-apply-mode" <?php checked( CPG_Rules::is_manual_rule( $rule ) ); ?> />
							<?php esc_html_e( 'فقط انتخاب دستی در صفحه محصول', 'custom-price-per-gateway' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'در حالت دستی، قانون فعال است اما به‌صورت پیش‌فرض روی هیچ محصولی اعمال نمی‌شود. محصول را می‌توان از تب «قیمت بر اساس درگاه» همان محصول، یا از فهرست پایین همین صفحه انتخاب کرد.', 'custom-price-per-gateway' ); ?></p>
					</td>
				</tr>
				<tr class="cpg-scope-filter-fields"<?php echo $filter_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<th scope="row"><label for="cpg-rule-cats"><?php esc_html_e( 'دسته‌های شامل', 'custom-price-per-gateway' ); ?></label></th>
					<td><?php echo $this->category_select( 'cpg-rule-cats', 'rule[categories][]', $rule['categories'], __( 'همه دسته‌ها', 'custom-price-per-gateway' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<p class="description"><?php esc_html_e( 'خالی = محدود به دسته خاصی نباشد. زیردسته‌های دسته انتخاب‌شده هم شامل می‌شوند. اگر هم دسته و هم محصول شامل پر باشد، محصولی که در هر کدام باشد مشمول می‌شود.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr class="cpg-scope-filter-fields"<?php echo $filter_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<th scope="row"><label for="cpg-rule-cats-exclude"><?php esc_html_e( 'دسته‌های مستثنی', 'custom-price-per-gateway' ); ?></label></th>
					<td><?php echo $this->category_select( 'cpg-rule-cats-exclude', 'rule[categories_exclude][]', $rule['categories_exclude'], __( 'بدون استثنا', 'custom-price-per-gateway' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<p class="description"><?php esc_html_e( 'محصولات این دسته‌ها (و زیردسته‌هایشان) مشمول قانون نمی‌شوند.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr class="cpg-scope-filter-fields"<?php echo $filter_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<th scope="row"><label for="cpg-rule-products"><?php esc_html_e( 'محصولات شامل', 'custom-price-per-gateway' ); ?></label></th>
					<td><?php echo $this->product_select( 'cpg-rule-products', 'rule[products][]', $rule['products'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<p class="description"><?php esc_html_e( 'خالی = محدود به محصول خاصی نباشد. می‌توانید چند محصول را جستجو و انتخاب کنید.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr class="cpg-scope-filter-fields"<?php echo $filter_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<th scope="row"><label for="cpg-rule-products-exclude"><?php esc_html_e( 'محصولات مستثنی', 'custom-price-per-gateway' ); ?></label></th>
					<td><?php echo $this->product_select( 'cpg-rule-products-exclude', 'rule[products_exclude][]', $rule['products_exclude'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<p class="description"><?php esc_html_e( 'این محصولات حتی اگر در دستهٔ شامل باشند هم مشمول قانون نمی‌شوند.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'نمایش درگاه', 'custom-price-per-gateway' ); ?></th>
					<td>
						<label><input type="checkbox" name="rule[restrict_visibility]" value="1" class="cpg-restrict-visibility" <?php checked( ! empty( $rule['restrict_visibility'] ) ); ?> /> <?php esc_html_e( 'نمایش این درگاه در تسویه‌حساب را به محصولات مشمول این قانون محدود کن', 'custom-price-per-gateway' ); ?></label>
						<p class="description"><?php esc_html_e( 'بدون این گزینه، درگاه مثل قبل همیشه نمایش داده می‌شود و فقط قیمت محصولات مشمول طبق قانون تغییر می‌کند.', 'custom-price-per-gateway' ); ?></p>
						<p class="cpg-mixed-cart-wrap" style="<?php echo empty( $rule['restrict_visibility'] ) ? 'display:none' : ''; ?>">
							<label><input type="checkbox" name="rule[allow_mixed_cart]" value="1" <?php checked( ! empty( $rule['allow_mixed_cart'] ) ); ?> /> <?php esc_html_e( 'اگر سبد ترکیبی باشد (بعضی محصولات مشمول، بعضی نه) باز هم درگاه نمایش داده شود', 'custom-price-per-gateway' ); ?></label>
							<span class="description" style="display:block;margin-top:4px"><?php esc_html_e( 'پیش‌فرض: خیر — یعنی همهٔ محصولات سبد باید مشمول باشند تا درگاه دیده شود. قیمت‌گذاری همچنان محصول‌به‌محصول است؛ فقط محصولات مشمول تغییر قیمت می‌گیرند.', 'custom-price-per-gateway' ); ?></span>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'وضعیت', 'custom-price-per-gateway' ); ?></th>
					<td><label><input type="checkbox" name="rule[enabled]" value="1" <?php checked( $rule['enabled'] ); ?> /> <?php esc_html_e( 'قانون فعال باشد', 'custom-price-per-gateway' ); ?></label></td>
				</tr>
				<?php if ( $rule_id ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'شورت‌کد', 'custom-price-per-gateway' ); ?></th>
					<td><?php echo self::shortcode_html( $rule_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<p class="description"><?php esc_html_e( 'در صفحه محصول قرار دهید (یا ویژگی product="شناسه محصول" را اضافه کنید). فقط روی محصولاتی که مشمول این قانون هستند نمایش داده می‌شود.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<?php endif; ?>
			</table>
			<?php submit_button( __( 'ذخیره قانون', 'custom-price-per-gateway' ) ); ?>
			<a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'بازگشت به فهرست قوانین', 'custom-price-per-gateway' ); ?></a>
		</form>
		<?php
		$this->render_manual_products_manager( $rule_id, $manual_scope );
	}

	/**
	 * Assigned-product manager for a manual rule.
	 *
	 * Kept outside the rule form so search, paging, add and remove can use their own requests.
	 *
	 * @param int  $rule_id      Rule id (0 = unsaved).
	 * @param bool $manual_scope Whether the rule is currently in manual mode.
	 */
	private function render_manual_products_manager( $rule_id, $manual_scope ) {
		$style = $manual_scope ? '' : ' style="display:none"';
		echo '<div class="cpg-manual-products"' . $style . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<h2>' . esc_html__( 'محصولات این قانون', 'custom-price-per-gateway' ) . '</h2>';

		$rule = $rule_id ? CPG_Rules::get_global_rule( $rule_id ) : null;
		if ( ! $rule_id || ! $rule || ! CPG_Rules::is_manual_rule( $rule ) ) {
			echo '<p class="description">' . esc_html__( 'ابتدا قانون را با حالت انتخاب دستی ذخیره کنید؛ بعد از آن می‌توانید محصول اضافه یا حذف کنید. فهرست محصولات مشمول صفحه‌بندی می‌شود و همه با هم داخل یک فیلد بارگذاری نمی‌شوند.', 'custom-price-per-gateway' ) . '</p>';
			echo '</div>';
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$search   = isset( $_GET['cpg_ps'] ) ? sanitize_text_field( wp_unslash( $_GET['cpg_ps'] ) ) : '';
		$page     = isset( $_GET['cpg_pp'] ) ? max( 1, absint( $_GET['cpg_pp'] ) ) : 1;
		// phpcs:enable
		$per_page = 20;
		$all_ids  = CPG_Rules::product_ids_forcing_rule( $rule_id );
		$ids      = $this->filter_assigned_product_ids( $all_ids, $search );
		$total    = count( $ids );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( $page, $pages );
		$slice    = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );

		echo '<p class="description">';
		echo esc_html(
			sprintf(
				/* translators: %d: number of products */
				_n( 'الان %d محصول این قانون را دارد. درصد و مبلغ از خود قانون خوانده می‌شود.', 'الان %d محصول این قانون را دارد. درصد و مبلغ از خود قانون خوانده می‌شود.', count( $all_ids ), 'custom-price-per-gateway' ),
				count( $all_ids )
			)
		);
		echo '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cpg-manual-add">';
		echo '<input type="hidden" name="action" value="cpg_rule_product" />';
		echo '<input type="hidden" name="do" value="add" />';
		echo '<input type="hidden" name="rule" value="' . esc_attr( $rule_id ) . '" />';
		wp_nonce_field( 'cpg_rule_product_' . $rule_id );
		echo $this->product_select( 'cpg-rule-add-product', 'product_id', array(), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		submit_button( __( 'افزودن محصول', 'custom-price-per-gateway' ), 'secondary', 'submit', false );
		echo '</form>';

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="cpg-manual-search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '" />';
		echo '<input type="hidden" name="action" value="edit" />';
		echo '<input type="hidden" name="rule" value="' . esc_attr( $rule_id ) . '" />';
		echo '<label class="screen-reader-text" for="cpg-assigned-search">' . esc_html__( 'جستجو در محصولات مشمول', 'custom-price-per-gateway' ) . '</label>';
		echo '<input type="search" id="cpg-assigned-search" name="cpg_ps" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'جستجو در محصولات مشمول…', 'custom-price-per-gateway' ) . '" />';
		submit_button( __( 'جستجو', 'custom-price-per-gateway' ), 'secondary', '', false );
		if ( '' !== $search ) {
			echo ' <a href="' . esc_url( self::url( array( 'action' => 'edit', 'rule' => $rule_id ) ) ) . '">' . esc_html__( 'پاک کردن جستجو', 'custom-price-per-gateway' ) . '</a>';
		}
		echo '</form>';

		echo '<table class="widefat striped cpg-table cpg-assigned-table"><thead><tr>';
		echo '<th>' . esc_html__( 'محصول', 'custom-price-per-gateway' ) . '</th>';
		echo '<th>' . esc_html__( 'شناسه', 'custom-price-per-gateway' ) . '</th>';
		echo '<th>' . esc_html__( 'عملیات', 'custom-price-per-gateway' ) . '</th>';
		echo '</tr></thead><tbody>';

		if ( ! $slice ) {
			echo '<tr><td colspan="3">' . esc_html( $search ? __( 'محصول مشمولی با این جستجو پیدا نشد.', 'custom-price-per-gateway' ) : __( 'هنوز محصولی این قانون را ندارد.', 'custom-price-per-gateway' ) ) . '</td></tr>';
		}

		foreach ( $slice as $product_id ) {
			$product = wc_get_product( $product_id );
			$name    = $product ? $product->get_name() : sprintf( /* translators: %d: product id */ __( 'محصول #%d', 'custom-price-per-gateway' ), $product_id );
			$edit    = get_edit_post_link( $product_id );
			echo '<tr>';
			echo '<td>';
			if ( $edit ) {
				echo '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>';
			} else {
				echo esc_html( $name );
			}
			echo '</td>';
			echo '<td>' . esc_html( $product_id ) . '</td>';
			echo '<td><a href="' . esc_url( $this->product_action_url( 'remove', $rule_id, $product_id, $search, $page ) ) . '">' . esc_html__( 'برداشتن', 'custom-price-per-gateway' ) . '</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'      => esc_url_raw(
							add_query_arg(
								array(
									'page'   => self::PAGE_SLUG,
									'action' => 'edit',
									'rule'   => $rule_id,
									'cpg_ps' => $search,
									'cpg_pp' => '%#%',
								),
								admin_url( 'admin.php' )
							)
						),
						'format'    => '',
						'current'   => $page,
						'total'     => $pages,
						'prev_text' => '&laquo;',
						'next_text' => '&raquo;',
					)
				)
			);
			echo '</div></div>';
		}

		echo '<p><a class="button cpg-clear-assignments" href="' . esc_url( $this->action_url( 'clear', $rule_id ) ) . '">' . esc_html__( 'برداشتن از همه محصولات', 'custom-price-per-gateway' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Filter assigned product ids by name or id.
	 *
	 * @param int[]  $ids    Assigned product ids.
	 * @param string $search Search text.
	 * @return int[]
	 */
	private function filter_assigned_product_ids( array $ids, $search ) {
		$search = trim( (string) $search );
		if ( '' === $search || ! $ids ) {
			return $ids;
		}

		$found = get_posts(
			array(
				'post_type'              => 'product',
				'post_status'            => 'any',
				'post__in'               => $ids,
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'post__in',
				's'                      => $search,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$found = array_map( 'intval', $found );

		if ( ctype_digit( $search ) ) {
			$search_id = absint( $search );
			if ( in_array( $search_id, $ids, true ) && ! in_array( $search_id, $found, true ) ) {
				array_unshift( $found, $search_id );
			}
		}

		return $found;
	}

	/**
	 * Signed URL for adding or removing one assigned product.
	 *
	 * @param string $task       add|remove.
	 * @param int    $rule_id    Rule id.
	 * @param int    $product_id Product id.
	 * @param string $search     Current search.
	 * @param int    $page       Current page.
	 * @return string
	 */
	private function product_action_url( $task, $rule_id, $product_id, $search, $page ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'cpg_rule_product',
					'do'      => $task,
					'rule'    => (int) $rule_id,
					'product' => (int) $product_id,
					'cpg_ps'  => $search,
					'cpg_pp'  => (int) $page,
				),
				admin_url( 'admin-post.php' )
			),
			'cpg_rule_product_' . (int) $rule_id
		);
	}

	/**
	 * Read-only list of product rules.
	 */
	private function render_product_rules() {
		$index = CPG_Rules::get_index();
		$rows  = array();
		foreach ( array_unique( array_values( $index ) ) as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}
			foreach ( CPG_Rules::get_product_rules( $product_id ) as $rule ) {
				$rows[] = array( $rule, $product );
			}
		}

		echo '<p class="description">' . esc_html__( 'قوانین اختصاصی در صفحه ویرایش هر محصول، تب «قیمت بر اساس درگاه» تعریف می‌شوند و بر قوانین کلی همان درگاه اولویت دارند. برای محصولات متغیر می‌توانید در تنظیمات هر متغیر مقدار جداگانه تعیین کنید.', 'custom-price-per-gateway' ) . '</p>';
		echo '<table class="widefat striped cpg-table"><thead><tr>';
		$headings = array(
			__( 'شناسه', 'custom-price-per-gateway' ),
			__( 'نام قانون', 'custom-price-per-gateway' ),
			__( 'محصول', 'custom-price-per-gateway' ),
			__( 'درگاه‌ها', 'custom-price-per-gateway' ),
			__( 'تغییر قیمت', 'custom-price-per-gateway' ),
			__( 'وضعیت', 'custom-price-per-gateway' ),
			__( 'شورت‌کد', 'custom-price-per-gateway' ),
		);
		foreach ( $headings as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">' . esc_html__( 'هیچ محصولی قانون اختصاصی ندارد.', 'custom-price-per-gateway' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			list( $rule, $product ) = $row;
			echo '<tr>';
			echo '<td>' . esc_html( $rule['id'] ) . '</td>';
			echo '<td>' . esc_html( $rule['name'] ) . '</td>';
			echo '<td><a href="' . esc_url( get_edit_post_link( $product->get_id() ) ) . '">' . esc_html( $product->get_name() ) . '</a></td>';
			echo '<td>' . esc_html( $this->gateway_names( $rule ) ) . '</td>';
			echo '<td>' . esc_html( CPG_Rules::describe( $rule ) ) . '</td>';
			echo '<td>' . ( $rule['enabled'] ? esc_html__( 'فعال', 'custom-price-per-gateway' ) : esc_html__( 'غیرفعال', 'custom-price-per-gateway' ) ) . '</td>';
			echo '<td>' . self::shortcode_html( $rule['id'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Settings form.
	 */
	private function render_settings() {
		$settings = CPG_Rules::get_settings();
		$modes    = CPG_Rules::get_rounding_modes( false );
		$logos    = is_array( $settings['gateway_logos'] ) ? $settings['gateway_logos'] : array();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cpg_save_settings" />
			<?php wp_nonce_field( 'cpg_save_settings' ); ?>

			<h2><?php esc_html_e( 'رند کردن پیش‌فرض', 'custom-price-per-gateway' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="cpg-rounding-mode"><?php esc_html_e( 'حالت رند', 'custom-price-per-gateway' ); ?></label></th>
					<td><select id="cpg-rounding-mode" name="cpg[rounding_mode]">
						<?php foreach ( $modes as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $settings['rounding_mode'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'برای قوانینی که رند آن‌ها «طبق تنظیمات پیش‌فرض» است استفاده می‌شود. قیمت ثابت (در قوانین محصول) رند نمی‌شود.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="cpg-rounding-step"><?php esc_html_e( 'مضرب رند', 'custom-price-per-gateway' ); ?></label></th>
					<td><input type="text" inputmode="decimal" id="cpg-rounding-step" name="cpg[rounding_step]" class="regular-text" value="<?php echo esc_attr( wc_format_localized_decimal( $settings['rounding_step'] ) ); ?>" />
					<p class="description"><?php esc_html_e( 'مثال: 1000 = رند به هزار؛ 500000 = رند به مضرب پانصد هزار.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'صفحه پرداخت', 'custom-price-per-gateway' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="cpg-title-mode"><?php esc_html_e( 'نمایش مبلغ کل کنار عنوان درگاه', 'custom-price-per-gateway' ); ?></label></th>
					<td><select id="cpg-title-mode" name="cpg[checkout_title_mode]">
						<option value="all" <?php selected( $settings['checkout_title_mode'], 'all' ); ?>><?php esc_html_e( 'برای همه درگاه‌هایی که قانون دارند', 'custom-price-per-gateway' ); ?></option>
						<option value="selected" <?php selected( $settings['checkout_title_mode'], 'selected' ); ?>><?php esc_html_e( 'فقط برای درگاه انتخاب‌شده', 'custom-price-per-gateway' ); ?></option>
						<option value="off" <?php selected( $settings['checkout_title_mode'], 'off' ); ?>><?php esc_html_e( 'نمایش داده نشود', 'custom-price-per-gateway' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'مبلغ هر درگاه با محاسبه کامل سبد (کوپن، حمل‌ونقل، مالیات و کارمزد) به‌دست می‌آید.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="cpg-title-format"><?php esc_html_e( 'متن کنار عنوان', 'custom-price-per-gateway' ); ?></label></th>
					<td><input type="text" id="cpg-title-format" name="cpg[checkout_title_format]" class="regular-text" value="<?php echo esc_attr( $settings['checkout_title_format'] ); ?>" />
					<p class="description"><?php esc_html_e( 'متغیرها: {total} = مبلغ کل سفارش با این درگاه، {rule} = نام قانون.', 'custom-price-per-gateway' ); ?></p></td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'شرایط نمایش درگاه', 'custom-price-per-gateway' ); ?></h2>
			<p class="description"><?php esc_html_e( 'برای هر درگاه می‌توانید حداقل مبلغ خرید تعیین کنید. درگاه فقط وقتی در تسویه‌حساب نشان داده می‌شود که مبلغ سفارش — با قیمت عادی محصولات و با احتساب تخفیف، حمل‌ونقل و مالیات — حداقل به این مقدار برسد. تغییر قیمت خود این افزونه در این مقایسه حساب نمی‌شود تا نمایش درگاه با عوض شدن روش پرداخت جابه‌جا نشود. خالی = نمایش طبق قوانین پیش‌فرض ووکامرس.', 'custom-price-per-gateway' ); ?></p>
			<table class="form-table" role="presentation">
				<?php
				$mins = is_array( $settings['gateway_min_amounts'] ) ? $settings['gateway_min_amounts'] : array();
				foreach ( CPG_Gateways::all() as $gateway_id => $gateway ) :
					$min_value = isset( $mins[ $gateway_id ] ) ? (string) $mins[ $gateway_id ] : '';
					?>
					<tr>
						<th scope="row"><label for="cpg-min-<?php echo esc_attr( $gateway_id ); ?>"><?php echo esc_html( CPG_Gateways::admin_label( $gateway ) ); ?></label></th>
						<td>
							<input type="text" inputmode="decimal" id="cpg-min-<?php echo esc_attr( $gateway_id ); ?>" class="regular-text" name="cpg[gateway_min_amounts][<?php echo esc_attr( $gateway_id ); ?>]" value="<?php echo esc_attr( '' !== $min_value ? wc_format_localized_decimal( $min_value ) : '' ); ?>" placeholder="<?php esc_attr_e( 'مثلا 7000000', 'custom-price-per-gateway' ); ?>" />
							<span class="cpg-amount-unit"><?php echo wp_kses_post( get_woocommerce_currency_symbol() ); ?></span>
							<p class="description"><?php esc_html_e( 'حداقل مبلغ خرید برای نمایش این درگاه. خالی بگذارید تا همیشه (طبق تنظیم خود درگاه) نمایش داده شود.', 'custom-price-per-gateway' ); ?></p>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>

			<h2><?php esc_html_e( 'کارت قیمت', 'custom-price-per-gateway' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="cpg-card-label"><?php esc_html_e( 'برچسب مبلغ در کارت', 'custom-price-per-gateway' ); ?></label></th>
					<td><input type="text" id="cpg-card-label" name="cpg[card_label]" class="regular-text" value="<?php echo esc_attr( $settings['card_label'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="cpg-auto-display"><?php esc_html_e( 'نمایش خودکار کارت‌ها در صفحه محصول', 'custom-price-per-gateway' ); ?></label></th>
					<td><select id="cpg-auto-display" name="cpg[auto_display]">
						<option value="none" <?php selected( $settings['auto_display'], 'none' ); ?>><?php esc_html_e( 'خیر (فقط با شورت‌کد)', 'custom-price-per-gateway' ); ?></option>
						<option value="after_price" <?php selected( $settings['auto_display'], 'after_price' ); ?>><?php esc_html_e( 'بعد از قیمت محصول', 'custom-price-per-gateway' ); ?></option>
						<option value="after_add_to_cart" <?php selected( $settings['auto_display'], 'after_add_to_cart' ); ?>><?php esc_html_e( 'بعد از دکمه افزودن به سبد', 'custom-price-per-gateway' ); ?></option>
						<option value="after_summary" <?php selected( $settings['auto_display'], 'after_summary' ); ?>><?php esc_html_e( 'بعد از خلاصه محصول', 'custom-price-per-gateway' ); ?></option>
					</select></td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'لوگوی درگاه‌ها', 'custom-price-per-gateway' ); ?></h2>
			<p class="description"><?php esc_html_e( 'اگر لوگویی انتخاب نشود، آیکن خود درگاه (در صورت وجود) و در غیر این صورت نام درگاه نمایش داده می‌شود.', 'custom-price-per-gateway' ); ?></p>
			<table class="form-table cpg-logos" role="presentation">
				<?php foreach ( CPG_Gateways::all() as $gateway_id => $gateway ) : ?>
					<?php $value = isset( $logos[ $gateway_id ] ) ? (string) $logos[ $gateway_id ] : ''; ?>
					<tr>
						<th scope="row"><?php echo esc_html( CPG_Gateways::admin_label( $gateway ) ); ?></th>
						<td class="cpg-logo-field">
							<span class="cpg-logo-preview"><?php echo CPG_Gateways::logo_html( $gateway_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
							<input type="url" class="regular-text cpg-logo-url" name="cpg[gateway_logos][<?php echo esc_attr( $gateway_id ); ?>]" value="<?php echo esc_attr( is_numeric( $value ) ? (string) wp_get_attachment_image_url( (int) $value, 'thumbnail' ) : $value ); ?>" placeholder="https://" />
							<button type="button" class="button cpg-logo-pick"><?php esc_html_e( 'انتخاب از رسانه', 'custom-price-per-gateway' ); ?></button>
							<button type="button" class="button-link cpg-logo-clear"><?php esc_html_e( 'حذف', 'custom-price-per-gateway' ); ?></button>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>

			<?php submit_button( __( 'ذخیره تنظیمات', 'custom-price-per-gateway' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Help tab.
	 */
	private function render_help() {
		?>
		<div class="cpg-help">
			<h2><?php esc_html_e( 'شورت‌کدها', 'custom-price-per-gateway' ); ?></h2>
			<p><code>[cpg_price_card id="5"]</code> — <?php esc_html_e( 'کارت یک قانون: نام قانون، لوگوی درگاه‌ها و مبلغ محاسبه‌شده محصول با آن قانون. در محصول متغیر با انتخاب متغیر، مبلغ همان متغیر نمایش داده می‌شود.', 'custom-price-per-gateway' ); ?></p>
			<p><code>[cpg_price_cards]</code> — <?php esc_html_e( 'کارت همه قوانینی که روی محصول فعلی اعمال می‌شوند.', 'custom-price-per-gateway' ); ?></p>
			<h3><?php esc_html_e( 'ویژگی‌های اختیاری', 'custom-price-per-gateway' ); ?></h3>
			<ul class="ul-disc">
				<li><code>product="123"</code> — <?php esc_html_e( 'شناسه محصول (اگر شورت‌کد بیرون از صفحه محصول است).', 'custom-price-per-gateway' ); ?></li>
				<li><code>show_regular="yes"</code> — <?php esc_html_e( 'نمایش قیمت عادی محصول زیر مبلغ قانون.', 'custom-price-per-gateway' ); ?></li>
				<li><code>show_change="yes"</code> — <?php esc_html_e( 'نمایش میزان تغییر (مثلا «15٪ افزایش») کنار نام قانون.', 'custom-price-per-gateway' ); ?></li>
				<li><code>label="..."</code> — <?php esc_html_e( 'تغییر برچسب مبلغ در همین کارت.', 'custom-price-per-gateway' ); ?></li>
			</ul>
			<h2><?php esc_html_e( 'ترتیب اعمال قوانین', 'custom-price-per-gateway' ); ?></h2>
			<ol>
				<li><?php esc_html_e( 'قانون اختصاصی محصول برای درگاه انتخاب‌شده (اولین قانون فعال منطبق).', 'custom-price-per-gateway' ); ?></li>
				<li><?php esc_html_e( 'در غیر این صورت اولین قانون کلی فعال که شامل آن درگاه باشد و محصول مشمول محدودهٔ آن قانون باشد (مگر اینکه قوانین کلی برای محصول غیرفعال شده باشد).', 'custom-price-per-gateway' ); ?></li>
				<li><?php esc_html_e( 'در غیر این صورت قیمت عادی محصول.', 'custom-price-per-gateway' ); ?></li>
			</ol>
			<h2><?php esc_html_e( 'محدودهٔ محصولات قانون کلی', 'custom-price-per-gateway' ); ?></h2>
			<p><?php esc_html_e( 'برای هر قانون کلی می‌توانید دسته‌ها و محصولات شامل/مستثنی تعریف کنید. خالی بودن فیلدهای شامل یعنی همه محصولات (با احتساب استثناها). در صفحه ویرایش هر محصول هم می‌توانید همان قانون را به‌صورت اجباری «شامل» یا «مستثنی» کنید؛ این تنظیم روی فیلترهای دسته/محصول قانون اولویت دارد. شورت‌کد کارت فقط وقتی محصول مشمول قانون باشد نمایش داده می‌شود.', 'custom-price-per-gateway' ); ?></p>
			<p><?php esc_html_e( 'اگر حالت «فقط انتخاب دستی در صفحه محصول» را انتخاب کنید، قانون فعال می‌ماند ولی روی هیچ محصولی اعمال نمی‌شود تا ادمین آن را انتخاب کند. انتخاب هم از تب «قیمت بر اساس درگاه» خود محصول ممکن است و هم از فهرست صفحه‌بندی‌شده پایین صفحه قانون. این حالت برای وقتی مناسب است که قانون باید فقط روی چند محصول مشخص باشد.', 'custom-price-per-gateway' ); ?></p>
			<p><?php esc_html_e( 'تغییر قیمت فقط در صفحه تسویه‌حساب (بعد از انتخاب درگاه) اعمال می‌شود؛ در سبد خرید قیمت عادی نمایش داده می‌شود. با عوض کردن درگاه، جدول سفارش و مبلغ کل خودکار به‌روزرسانی می‌شود.', 'custom-price-per-gateway' ); ?></p>
			<h2><?php esc_html_e( 'نمایش مشروط درگاه', 'custom-price-per-gateway' ); ?></h2>
			<p><?php esc_html_e( 'در تب تنظیمات، بخش «شرایط نمایش درگاه»، برای هر درگاه یک حداقل مبلغ خرید می‌توان گذاشت. مثلاً اگر ۷۰۰۰۰۰۰ وارد شود، آن درگاه فقط برای سفارش‌های حداقل هفت میلیون تومان نمایش داده می‌شود. خالی بودن فیلد یعنی درگاه مثل قبل، طبق قوانین خود ووکامرس، نمایش داده شود.', 'custom-price-per-gateway' ); ?></p>
			<p><?php esc_html_e( 'علاوه بر آن، روی خود قانون می‌توانید نمایش درگاه را به محصولات مشمول محدود کنید. در این حالت پیش‌فرض این است که سبد ترکیبی (بعضی مشمول، بعضی نه) درگاه را نشان ندهد؛ می‌توانید اجازهٔ سبد ترکیبی را جداگانه فعال کنید. قیمت‌گذاری همیشه محصول‌به‌محصول است و برای محصولات غیرمشمول قیمت عادی می‌ماند.', 'custom-price-per-gateway' ); ?></p>
			<h2><?php esc_html_e( 'کد تخفیف و درگاه', 'custom-price-per-gateway' ); ?></h2>
			<p><?php esc_html_e( 'در صفحه ویرایش هر کد تخفیف، تب «درگاه پرداخت» مشخص می‌کند با وارد شدن آن کد کدام درگاه‌ها دیده شوند. پیش‌فرض «بدون محدودیت» است. می‌توان فقط چند درگاه را مجاز کرد یا چند درگاه را مخفی کرد. این تنظیم قیمت را عوض نمی‌کند؛ فقط نمایش درگاه در تسویه‌حساب را، وقتی همان کد اعمال شده باشد، محدود می‌کند.', 'custom-price-per-gateway' ); ?></p>
		</div>
		<?php
	}

	/* --------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------ */

	/**
	 * Redirect back to the page.
	 *
	 * @param array $args Query args.
	 */
	private function redirect( array $args ) {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Save a global rule.
	 */
	public function handle_save_rule() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'دسترسی غیرمجاز.', 'custom-price-per-gateway' ) );
		}
		check_admin_referer( 'cpg_save_rule' );

		$raw  = isset( $_POST['rule'] ) && is_array( $_POST['rule'] ) ? wp_unslash( $_POST['rule'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_rule().
		$rule = CPG_Rules::sanitize_rule( $raw, false );
		if ( '' === $rule['amount'] ) {
			$rule['amount'] = '0';
		}

		$rules    = CPG_Rules::get_global_rules();
		$position = null;
		if ( $rule['id'] ) {
			foreach ( $rules as $i => $existing ) {
				if ( (int) $existing['id'] === $rule['id'] ) {
					$position = $i;
					break;
				}
			}
			if ( null === $position ) {
				$this->redirect( array( 'cpg_msg' => 'notfound' ) );
			}
		} else {
			$rule['id'] = CPG_Rules::next_rule_id();
		}

		if ( '' === $rule['name'] ) {
			/* translators: %d: rule id */
			$rule['name'] = sprintf( __( 'قانون %d', 'custom-price-per-gateway' ), $rule['id'] );
		}

		if ( null === $position ) {
			$rules[] = $rule;
		} else {
			$rules[ $position ] = $rule;
		}

		CPG_Rules::save_global_rules( $rules );
		$this->redirect(
			array(
				'action'  => 'edit',
				'rule'    => $rule['id'],
				'cpg_msg' => 'saved',
			)
		);
	}

	/**
	 * Delete / toggle / move a global rule.
	 */
	public function handle_rule_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'دسترسی غیرمجاز.', 'custom-price-per-gateway' ) );
		}
		$rule_id = isset( $_GET['rule'] ) ? absint( $_GET['rule'] ) : 0;
		check_admin_referer( 'cpg_rule_action_' . $rule_id );
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';

		$rules    = CPG_Rules::get_global_rules();
		$position = null;
		foreach ( $rules as $i => $rule ) {
			if ( (int) $rule['id'] === $rule_id ) {
				$position = $i;
				break;
			}
		}
		if ( null === $position ) {
			$this->redirect( array( 'cpg_msg' => 'notfound' ) );
		}

		$msg = 'saved';
		switch ( $do ) {
			case 'delete':
				array_splice( $rules, $position, 1 );
				$msg = 'deleted';
				break;
			case 'toggle':
				$rules[ $position ]['enabled'] = ! $rules[ $position ]['enabled'];
				$msg                           = 'toggled';
				break;
			case 'up':
			case 'down':
				$target = 'up' === $do ? $position - 1 : $position + 1;
				if ( isset( $rules[ $target ] ) ) {
					$tmp                = $rules[ $target ];
					$rules[ $target ]   = $rules[ $position ];
					$rules[ $position ] = $tmp;
				}
				$msg = 'moved';
				break;
			case 'clear':
				$cleared = CPG_Rules::clear_product_assignments( $rule_id );
				$this->redirect(
					array(
						'action'    => 'edit',
						'rule'      => $rule_id,
						'cpg_msg'   => 'cleared',
						'cpg_count' => $cleared,
					)
				);
				break;
		}

		CPG_Rules::save_global_rules( $rules );
		$this->redirect( array( 'cpg_msg' => $msg ) );
	}

	/**
	 * Add or remove one product on a manual rule.
	 */
	public function handle_rule_product() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'دسترسی غیرمجاز.', 'custom-price-per-gateway' ) );
		}

		$rule_id = isset( $_REQUEST['rule'] ) ? absint( $_REQUEST['rule'] ) : 0;
		check_admin_referer( 'cpg_rule_product_' . $rule_id );

		$rule = CPG_Rules::get_global_rule( $rule_id );
		if ( ! $rule || ! CPG_Rules::is_manual_rule( $rule ) ) {
			$this->redirect( array( 'cpg_msg' => 'notfound' ) );
		}

		$do         = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$product_id = isset( $_REQUEST['product_id'] ) ? absint( $_REQUEST['product_id'] ) : 0;
		if ( ! $product_id && isset( $_REQUEST['product'] ) ) {
			$product_id = absint( $_REQUEST['product'] );
		}
		$search = isset( $_REQUEST['cpg_ps'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['cpg_ps'] ) ) : '';
		$page   = isset( $_REQUEST['cpg_pp'] ) ? max( 1, absint( $_REQUEST['cpg_pp'] ) ) : 1;

		$redirect = array(
			'action' => 'edit',
			'rule'   => $rule_id,
		);
		if ( '' !== $search ) {
			$redirect['cpg_ps'] = $search;
		}

		if ( ! $product_id || ! wc_get_product( $product_id ) ) {
			$redirect['cpg_msg'] = 'product_missing';
			$this->redirect( $redirect );
		}

		if ( 'add' === $do ) {
			$owner_id = CPG_Rules::get_owner_id( wc_get_product( $product_id ) );
			$already  = in_array( $rule_id, CPG_Rules::force_include_rules_for( $owner_id ), true );
			CPG_Rules::assign_rule_to_product( $rule_id, $product_id );
			$redirect['cpg_msg'] = $already ? 'product_exists' : 'product_added';
			$this->redirect( $redirect );
		}

		if ( 'remove' === $do ) {
			CPG_Rules::unassign_rule_from_product( $rule_id, $product_id );
			$redirect['cpg_msg'] = 'product_removed';
			$redirect['cpg_pp']  = $page;
			$this->redirect( $redirect );
		}

		$this->redirect( $redirect );
	}

	/**
	 * Save settings.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'دسترسی غیرمجاز.', 'custom-price-per-gateway' ) );
		}
		check_admin_referer( 'cpg_save_settings' );

		$raw      = isset( $_POST['cpg'] ) && is_array( $_POST['cpg'] ) ? wp_unslash( $_POST['cpg'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
		$defaults = CPG_Rules::default_settings();
		$modes    = CPG_Rules::get_rounding_modes( false );
		$settings = array();

		$settings['rounding_mode'] = ( isset( $raw['rounding_mode'] ) && isset( $modes[ $raw['rounding_mode'] ] ) ) ? $raw['rounding_mode'] : 'none';
		$settings['rounding_step'] = isset( $raw['rounding_step'] ) ? CPG_Rules::clean_number( $raw['rounding_step'] ) : '';

		$settings['checkout_title_mode']   = ( isset( $raw['checkout_title_mode'] ) && in_array( $raw['checkout_title_mode'], array( 'all', 'selected', 'off' ), true ) ) ? $raw['checkout_title_mode'] : 'all';
		$settings['checkout_title_format'] = isset( $raw['checkout_title_format'] ) ? sanitize_text_field( $raw['checkout_title_format'] ) : $defaults['checkout_title_format'];
		if ( '' === $settings['checkout_title_format'] ) {
			$settings['checkout_title_format'] = $defaults['checkout_title_format'];
		}

		$settings['card_label']   = isset( $raw['card_label'] ) ? sanitize_text_field( $raw['card_label'] ) : $defaults['card_label'];
		$settings['auto_display'] = ( isset( $raw['auto_display'] ) && in_array( $raw['auto_display'], array( 'none', 'after_price', 'after_add_to_cart', 'after_summary' ), true ) ) ? $raw['auto_display'] : 'none';

		$logos = array();
		if ( ! empty( $raw['gateway_logos'] ) && is_array( $raw['gateway_logos'] ) ) {
			foreach ( $raw['gateway_logos'] as $gateway_id => $url ) {
				$url = esc_url_raw( trim( (string) $url ) );
				if ( '' !== $url ) {
					$logos[ sanitize_text_field( (string) $gateway_id ) ] = $url;
				}
			}
		}
		$settings['gateway_logos'] = $logos;

		$posted_mins = ( ! empty( $raw['gateway_min_amounts'] ) && is_array( $raw['gateway_min_amounts'] ) ) ? $raw['gateway_min_amounts'] : array();
		$known_ids   = array_map( 'strval', array_keys( CPG_Gateways::all() ) );
		$mins        = array();
		foreach ( $known_ids as $gateway_id ) {
			if ( ! isset( $posted_mins[ $gateway_id ] ) ) {
				continue;
			}
			$amount = CPG_Rules::clean_number( $posted_mins[ $gateway_id ] );
			if ( '' !== $amount && (float) $amount > 0 ) {
				$mins[ $gateway_id ] = $amount;
			}
		}
		$stored_mins = CPG_Rules::get_settings( 'gateway_min_amounts' );
		if ( is_array( $stored_mins ) ) {
			foreach ( $stored_mins as $gateway_id => $amount ) {
				$gateway_id = sanitize_text_field( (string) $gateway_id );
				if ( '' === $gateway_id || in_array( $gateway_id, $known_ids, true ) ) {
					continue;
				}
				$amount = CPG_Rules::clean_number( $amount );
				if ( '' !== $amount && (float) $amount > 0 ) {
					$mins[ $gateway_id ] = $amount;
				}
			}
		}
		$settings['gateway_min_amounts'] = $mins;

		CPG_Rules::save_settings( $settings );
		$this->redirect(
			array(
				'tab'     => 'settings',
				'cpg_msg' => 'settings',
			)
		);
	}
}
