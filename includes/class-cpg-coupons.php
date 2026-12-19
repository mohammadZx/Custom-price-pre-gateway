<?php
/**
 * Coupon rules for payment gateway visibility.
 *
 * The setting lives on the coupon itself: when that code is applied at checkout,
 * chosen gateways can be limited to an allow-list or removed by a deny-list.
 * Pricing rules are unchanged.
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Coupon edit screen and checkout visibility helpers.
 */
class CPG_Coupons {

	const META_MODE     = '_cpg_coupon_gateway_mode';
	const META_GATEWAYS = '_cpg_coupon_gateways';

	/**
	 * Instance.
	 *
	 * @var CPG_Coupons|null
	 */
	private static $instance = null;

	/**
	 * Request cache of the merged restriction for the current coupon set.
	 *
	 * @var array|null
	 */
	private static $restriction = null;

	/**
	 * Cache key (applied coupon codes).
	 *
	 * @var string|null
	 */
	private static $restriction_key = null;

	/**
	 * Get instance.
	 *
	 * @return CPG_Coupons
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
		add_filter( 'woocommerce_coupon_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_coupon_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_coupon_options_save', array( $this, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Styles for the coupon data tab.
	 */
	public function enqueue() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'shop_coupon' !== $screen->id ) {
			return;
		}
		wp_enqueue_style( 'cpg-admin', CPG_URL . 'assets/css/admin.css', array(), CPG_VERSION );
	}

	/**
	 * Add a tab on the coupon edit screen.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function add_tab( $tabs ) {
		$tabs['cpg_gateways'] = array(
			'label'  => __( 'درگاه پرداخت', 'custom-price-per-gateway' ),
			'target' => 'cpg_coupon_gateway_data',
			'class'  => array(),
		);
		return $tabs;
	}

	/**
	 * Saved mode for a coupon.
	 *
	 * @param WC_Coupon $coupon Coupon.
	 * @return string ''|allow|deny
	 */
	private function mode_of( $coupon ) {
		$mode = (string) $coupon->get_meta( self::META_MODE, true );
		return in_array( $mode, array( 'allow', 'deny' ), true ) ? $mode : '';
	}

	/**
	 * Saved gateway ids for a coupon.
	 *
	 * @param WC_Coupon $coupon Coupon.
	 * @return string[]
	 */
	private function gateways_of( $coupon ) {
		$ids = $coupon->get_meta( self::META_GATEWAYS, true );
		if ( ! is_array( $ids ) ) {
			return array();
		}
		$clean = array();
		foreach ( $ids as $id ) {
			$id = sanitize_text_field( (string) $id );
			if ( '' !== $id ) {
				$clean[] = $id;
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/**
	 * Coupon data panel.
	 */
	public function render_panel() {
		global $post;
		$coupon   = ( $post && ! empty( $post->ID ) ) ? new WC_Coupon( $post->ID ) : null;
		$mode     = $coupon ? $this->mode_of( $coupon ) : '';
		$selected = $coupon ? $this->gateways_of( $coupon ) : array();
		?>
		<div id="cpg_coupon_gateway_data" class="panel woocommerce_options_panel">
			<div class="options_group">
				<p class="form-field cpg-panel-intro description">
					<?php esc_html_e( 'پیش‌فرض: این کد تخفیف روی نمایش درگاه اثری ندارد. اگر حالتی را انتخاب کنید، فقط وقتی مشتری همین کد را در تسویه‌حساب وارد کرده باشد اعمال می‌شود. قیمت‌گذاری درگاه‌ها مثل قبل، جدا از این تنظیم، محاسبه می‌شود.', 'custom-price-per-gateway' ); ?>
				</p>
				<p class="form-field">
					<label for="cpg_coupon_gateway_mode"><?php esc_html_e( 'نمایش درگاه با این کد', 'custom-price-per-gateway' ); ?></label>
					<select id="cpg_coupon_gateway_mode" name="cpg_coupon_gateway_mode">
						<option value="" <?php selected( $mode, '' ); ?>><?php esc_html_e( 'بدون محدودیت', 'custom-price-per-gateway' ); ?></option>
						<option value="allow" <?php selected( $mode, 'allow' ); ?>><?php esc_html_e( 'فقط درگاه‌های انتخاب‌شده نمایش داده شوند', 'custom-price-per-gateway' ); ?></option>
						<option value="deny" <?php selected( $mode, 'deny' ); ?>><?php esc_html_e( 'درگاه‌های انتخاب‌شده مخفی شوند', 'custom-price-per-gateway' ); ?></option>
					</select>
				</p>
				<div class="form-field cpg-field-gateways">
					<label><?php esc_html_e( 'درگاه‌ها', 'custom-price-per-gateway' ); ?></label>
					<?php echo CPG_Admin::gateway_checkboxes( 'cpg_coupon_gateways', $selected ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
				<p class="form-field description">
					<?php esc_html_e( 'اگر هیچ درگاهی تیک نخورد، کد تخفیف نمایش درگاه را عوض نمی‌کند. چند کد هم‌زمان: حالت «فقط این درگاه‌ها» اشتراک می‌گیرد و حالت «مخفی شوند» روی هم جمع می‌شود.', 'custom-price-per-gateway' ); ?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Save coupon gateway restriction. WooCommerce verifies the coupon nonce before this runs.
	 *
	 * @param int            $post_id Coupon id.
	 * @param WC_Coupon|null $coupon  Coupon object when provided by WooCommerce.
	 */
	public function save( $post_id, $coupon = null ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$mode = isset( $_POST['cpg_coupon_gateway_mode'] ) ? sanitize_key( wp_unslash( $_POST['cpg_coupon_gateway_mode'] ) ) : '';
		if ( ! in_array( $mode, array( 'allow', 'deny' ), true ) ) {
			$mode = '';
		}

		$ids = array();
		if ( isset( $_POST['cpg_coupon_gateways'] ) && is_array( $_POST['cpg_coupon_gateways'] ) ) {
			foreach ( wp_unslash( $_POST['cpg_coupon_gateways'] ) as $gateway_id ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$gateway_id = sanitize_text_field( (string) $gateway_id );
				if ( '' !== $gateway_id ) {
					$ids[] = $gateway_id;
				}
			}
		}
		// phpcs:enable
		$ids = array_values( array_unique( $ids ) );

		if ( $coupon instanceof WC_Coupon ) {
			$coupon->update_meta_data( self::META_MODE, $mode );
			$coupon->update_meta_data( self::META_GATEWAYS, $ids );
			// WooCommerce 8+ saves the coupon before this hook, so persist the meta here.
			$coupon->save();
			return;
		}

		update_post_meta( (int) $post_id, self::META_MODE, $mode );
		update_post_meta( (int) $post_id, self::META_GATEWAYS, $ids );
	}

	/**
	 * Coupon codes currently applied to the checkout cart or the order being paid.
	 *
	 * @return string[]
	 */
	public static function current_codes() {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
			$order    = $order_id ? wc_get_order( $order_id ) : false;
			if ( $order instanceof WC_Order ) {
				$codes = $order->get_coupon_codes();
				return is_array( $codes ) ? array_values( array_filter( array_map( 'strval', $codes ) ) ) : array();
			}
		}

		if ( function_exists( 'WC' ) && WC()->cart ) {
			$codes = WC()->cart->get_applied_coupons();
			return is_array( $codes ) ? array_values( array_filter( array_map( 'strval', $codes ) ) ) : array();
		}

		return array();
	}

	/**
	 * Merged allow/deny lists for the coupons currently applied.
	 * Allow is null when no applied coupon limits the list.
	 *
	 * @return array{allow: ?string[], deny: string[]}
	 */
	public static function current_restriction() {
		$codes = self::current_codes();
		$key   = implode( "\n", $codes );
		if ( self::$restriction_key === $key && is_array( self::$restriction ) ) {
			return self::$restriction;
		}

		self::$restriction_key = $key;
		self::$restriction     = self::restriction_for_codes( $codes );
		return self::$restriction;
	}

	/**
	 * Merged allow/deny lists for a specific set of coupon codes.
	 *
	 * @param string[] $codes Coupon codes.
	 * @return array{allow: ?string[], deny: string[]}
	 */
	public static function restriction_for_codes( array $codes ) {
		$allow = null;
		$deny  = array();

		foreach ( $codes as $code ) {
			$coupon = new WC_Coupon( $code );
			if ( ! $coupon->get_id() ) {
				continue;
			}
			$mode = (string) $coupon->get_meta( self::META_MODE, true );
			$ids  = $coupon->get_meta( self::META_GATEWAYS, true );
			if ( ! is_array( $ids ) ) {
				continue;
			}
			$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ) ) ) );
			if ( ! $ids ) {
				continue;
			}
			if ( 'allow' === $mode ) {
				$allow = null === $allow ? $ids : array_values( array_intersect( $allow, $ids ) );
			} elseif ( 'deny' === $mode ) {
				$deny = array_values( array_unique( array_merge( $deny, $ids ) ) );
			}
		}

		return array(
			'allow' => $allow,
			'deny'  => $deny,
		);
	}

	/**
	 * Whether an applied coupon actually changes gateway visibility.
	 *
	 * @return bool
	 */
	public static function cart_has_gateway_restriction() {
		$restriction = self::current_restriction();
		return null !== $restriction['allow'] || ! empty( $restriction['deny'] );
	}

	/**
	 * Whether a gateway may be shown for the coupons currently applied.
	 * No applied restriction means the gateway stays on its other rules.
	 *
	 * @param string $gateway_id Gateway id.
	 * @return bool
	 */
	public static function gateway_allowed( $gateway_id ) {
		return self::gateway_allowed_for_codes( $gateway_id, self::current_codes() );
	}

	/**
	 * Whether a gateway may be used with the given coupon codes.
	 *
	 * @param string   $gateway_id Gateway id.
	 * @param string[] $codes      Coupon codes.
	 * @return bool
	 */
	public static function gateway_allowed_for_codes( $gateway_id, array $codes ) {
		$gateway_id  = (string) $gateway_id;
		$restriction = ( $codes === self::current_codes() ) ? self::current_restriction() : self::restriction_for_codes( $codes );
		if ( $restriction['deny'] && in_array( $gateway_id, $restriction['deny'], true ) ) {
			return false;
		}
		if ( null !== $restriction['allow'] && ! in_array( $gateway_id, $restriction['allow'], true ) ) {
			return false;
		}
		return true;
	}
}
