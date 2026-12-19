<?php
/**
 * Cart pricing and checkout integration.
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies gateway prices to the cart on the checkout and shows the order total
 * next to each gateway title.
 */
class CPG_Checkout {

	const SESSION_FLAG = 'cpg_gateway_totals';

	/**
	 * Instance.
	 *
	 * @var CPG_Checkout|null
	 */
	private static $instance = null;

	/**
	 * Base/applied prices of cart product objects, keyed by spl_object_id.
	 *
	 * @var array
	 */
	private $states = array();

	/**
	 * Rules applied during the last calculation, keyed by cart item key.
	 *
	 * @var array
	 */
	private $applied = array();

	/**
	 * Gateway forced while simulating totals for other gateways.
	 *
	 * @var string|null
	 */
	private $forced_gateway = null;

	/**
	 * Simulated order totals keyed by gateway id.
	 *
	 * @var array|null
	 */
	private $totals = null;

	/**
	 * Whether a simulation is running.
	 *
	 * @var bool
	 */
	private $simulating = false;

	/**
	 * Order total without this plugin's gateway price changes.
	 * Used as the purchase amount for gateway visibility.
	 *
	 * @var float|null
	 */
	private $purchase_total = null;

	/**
	 * Whether available gateways are being filtered (re-entry guard).
	 *
	 * @var bool
	 */
	private $filtering_gateways = false;

	/**
	 * Order whose products and coupons decide gateway rules during payment.
	 *
	 * @var WC_Order|null
	 */
	private $enforcement_order = null;

	/**
	 * Whether an unpaid order is being checked or repriced.
	 *
	 * @var bool
	 */
	private $enforcing_order = false;

	/**
	 * Whether the chosen gateway is being replaced because it is below its minimum.
	 *
	 * @var bool
	 */
	private $switching_gateway = false;

	/**
	 * Get instance.
	 *
	 * @return CPG_Checkout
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
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_cart_prices' ), 1000 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'remember_purchase_total' ), 1000 );
		// Register late so title-rewriting gateways (e.g. SnappPay) run before we hide anything.
		add_action( 'woocommerce_init', array( $this, 'register_gateway_visibility_filter' ), 1000 );
		add_filter( 'woocommerce_gateway_title', array( $this, 'filter_gateway_title' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_line_item_meta' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'add_order_meta' ), 10, 1 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'admin_order_info' ) );
		add_action( 'wp', array( $this, 'maybe_reset_session_totals' ), 20 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout_gateway' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'enforce_classic_order' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'enforce_store_api_order' ), 20, 2 );
		add_action( 'woocommerce_before_pay_action', array( $this, 'enforce_pay_action' ), 5, 1 );
		add_action( 'before_woocommerce_pay_form', array( $this, 'prepare_pay_form_order' ), 5, 1 );
		add_action( 'template_redirect', array( $this, 'enforce_receipt_request' ), 5 );
	}

	/**
	 * Hook gateway visibility after other plugins have registered their filters.
	 */
	public function register_gateway_visibility_filter() {
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_available_gateways' ), PHP_INT_MAX );
	}

	/* --------------------------------------------------------------------
	 * Context
	 * ------------------------------------------------------------------ */

	/**
	 * Whether the checkout page uses the block checkout (not supported).
	 *
	 * @return bool
	 */
	private function is_block_checkout() {
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils' ) && method_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils', 'is_checkout_block_default' ) ) {
			return \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default();
		}
		$page_id = wc_get_page_id( 'checkout' );
		return $page_id > 0 && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $page_id );
	}

	/**
	 * Current wc-ajax action, if any.
	 *
	 * @return string
	 */
	private function wc_ajax_action() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
	}

	/**
	 * Whether gateway prices must be applied to the cart right now.
	 * Only the checkout (page render, order review refresh and order processing) uses gateway prices;
	 * the cart page and mini cart keep the normal prices because no gateway is chosen there.
	 *
	 * @return bool
	 */
	public function is_pricing_context() {
		if ( null !== $this->forced_gateway ) {
			return true;
		}

		$context = false;
		if ( is_admin() && ! wp_doing_ajax() ) {
			$context = false;
		} elseif ( $this->is_store_api_request() ) {
			// Store API cart and checkout still create payable orders.
			$context = true;
		} elseif ( defined( 'WOOCOMMERCE_CHECKOUT' ) && WOOCOMMERCE_CHECKOUT && ! $this->is_rest_request() ) {
			// update_order_review and checkout processing (classic checkout).
			$context = true;
		} elseif ( did_action( 'wp' ) && is_checkout() && ! is_wc_endpoint_url() && ! $this->is_block_checkout() ) {
			$context = true;
		}

		/**
		 * Filter whether gateway prices are applied to the cart.
		 *
		 * @param bool $context Whether to apply.
		 */
		return (bool) apply_filters( 'cpg_is_pricing_context', $context );
	}

	/**
	 * Whether this is a REST (Store API) request.
	 *
	 * @return bool
	 */
	private function is_rest_request() {
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * Whether this request is a WooCommerce Store API cart or checkout call.
	 *
	 * @return bool
	 */
	private function is_store_api_request() {
		if ( ! $this->is_rest_request() ) {
			return false;
		}
		$route = '';
		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$route = (string) $GLOBALS['wp']->query_vars['rest_route'];
		} elseif ( isset( $_SERVER['REQUEST_URI'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$route = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		return false !== strpos( $route, '/wc/store' );
	}

	/**
	 * Whether gateway titles should show the order total right now.
	 *
	 * @return bool
	 */
	private function is_title_context() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}
		// Never touch titles while an order is being created: the title is stored on the order.
		if ( did_action( 'woocommerce_before_checkout_process' ) || did_action( 'woocommerce_checkout_process' ) ) {
			return false;
		}
		$wc_ajax = $this->wc_ajax_action();
		if ( '' !== $wc_ajax ) {
			return 'update_order_review' === $wc_ajax;
		}
		if ( wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			return 'woocommerce_update_order_review' === $action;
		}
		return did_action( 'wp' ) && is_checkout() && ! is_wc_endpoint_url() && ! $this->is_block_checkout();
	}

	/**
	 * Gateway used for pricing.
	 *
	 * @return string
	 */
	public function current_gateway() {
		if ( null !== $this->forced_gateway ) {
			return $this->forced_gateway;
		}
		$chosen = ( WC()->session ) ? (string) WC()->session->get( 'chosen_payment_method', '' ) : '';
		if ( '' !== $chosen && $this->gateway_is_currently_available( $chosen ) ) {
			return $chosen;
		}
		// Nothing allowed is chosen yet: WooCommerce pre-selects the first gateway in the list.
		// Skip gateways that are below their minimum or outside the product scope.
		if ( null !== $this->purchase_total || $this->has_restricted_visibility_rules() ) {
			foreach ( CPG_Gateways::enabled_ids() as $gateway_id ) {
				if ( $this->gateway_is_currently_available( $gateway_id ) ) {
					return (string) $gateway_id;
				}
			}
			return '';
		}
		if ( '' !== $chosen ) {
			return $chosen;
		}
		$enabled = CPG_Gateways::enabled_ids();
		return $enabled ? (string) $enabled[0] : '';
	}

	/**
	 * Whether a gateway may be shown for the given purchase amount.
	 * No minimum (or an unknown amount) keeps the gateway on its default rules.
	 *
	 * @param string     $gateway_id Gateway id.
	 * @param float|null $amount     Purchase amount. Null uses the remembered total.
	 * @return bool
	 */
	private function gateway_meets_minimum( $gateway_id, $amount = null ) {
		$min = CPG_Rules::gateway_min_amount( $gateway_id );
		if ( $min <= 0 ) {
			return true;
		}
		if ( null === $amount ) {
			$amount = $this->purchase_total;
		}
		if ( null === $amount ) {
			return true;
		}
		return (float) wc_format_decimal( $amount ) >= (float) wc_format_decimal( $min );
	}

	/**
	 * Purchase amount used to decide gateway visibility.
	 *
	 * @return float|null Null when there is no cart/order to judge yet.
	 */
	private function amount_for_gateway_visibility() {
		$order = $this->order_for_gateway_rules();
		if ( $order instanceof WC_Order ) {
			return $this->order_purchase_amount( $order );
		}
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return null;
		}
		if ( null !== $this->purchase_total ) {
			return (float) $this->purchase_total;
		}
		$total = (float) WC()->cart->get_total( 'edit' );
		// Totals are not ready yet; hiding now would drop every limited gateway.
		if ( $total <= 0 ) {
			return null;
		}
		return $total;
	}

	/**
	 * Remember the order total as it would be without gateway price rules.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function remember_purchase_total( $cart ) {
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}

		$total            = (float) $cart->get_total( 'edit' );
		$applied_subtotal = 0.0;
		$base_subtotal    = 0.0;

		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}
			$product = $item['data'];
			$qty     = isset( $item['quantity'] ) ? (float) $item['quantity'] : 0.0;
			$oid     = spl_object_id( $product );
			$applied = (float) $product->get_price( 'edit' );
			$base    = $applied;
			if ( isset( $this->states[ $oid ] ) && $this->states[ $oid ]['product_id'] === $product->get_id() ) {
				$base    = (float) $this->states[ $oid ]['base'];
				$applied = (float) $this->states[ $oid ]['applied'];
			}
			$applied_subtotal += $applied * $qty;
			$base_subtotal    += $base * $qty;
		}

		if ( $applied_subtotal > 0 && abs( $applied_subtotal - $base_subtotal ) > 0.0000001 ) {
			$shipping = (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax();
			$fees     = (float) $cart->get_fee_total() + (float) $cart->get_fee_tax();
			$products = $total - $shipping - $fees;
			$this->purchase_total = max( 0, ( $products * ( $base_subtotal / $applied_subtotal ) ) + $shipping + $fees );
		} else {
			$this->purchase_total = max( 0, $total );
		}

		$this->maybe_switch_hidden_gateway();
	}

	/**
	 * Whether a gateway may currently be offered (minimum amount + product scope).
	 *
	 * @param string $gateway_id Gateway id.
	 * @return bool
	 */
	private function gateway_is_currently_available( $gateway_id ) {
		$gateway_id = (string) $gateway_id;
		if ( ! $this->gateway_meets_minimum( $gateway_id ) ) {
			return false;
		}
		if ( ! CPG_Coupons::gateway_allowed( $gateway_id ) ) {
			return false;
		}
		if ( ! $this->has_restricted_visibility_rules() ) {
			return true;
		}
		$product_ids = $this->product_ids_for_gateway_visibility();
		if ( null === $product_ids ) {
			return true;
		}
		$visibility = CPG_Rules::gateway_visibility_for_products( $gateway_id, $product_ids );
		return false !== $visibility;
	}

	/**
	 * If the session gateway is hidden (minimum or product scope), calculate again with an allowed one
	 * so the order review matches the gateways the customer can actually pick.
	 */
	private function maybe_switch_hidden_gateway() {
		if ( $this->simulating || $this->switching_gateway || null === $this->purchase_total || ! $this->is_pricing_context() ) {
			return;
		}
		if ( ! WC()->session || ! WC()->cart ) {
			return;
		}

		$chosen = (string) WC()->session->get( 'chosen_payment_method', '' );
		if ( '' === $chosen || $this->gateway_is_currently_available( $chosen ) ) {
			return;
		}

		$fallback = '';
		foreach ( CPG_Gateways::enabled_ids() as $gateway_id ) {
			if ( $this->gateway_is_currently_available( $gateway_id ) ) {
				$fallback = (string) $gateway_id;
				break;
			}
		}

		$this->switching_gateway = true;
		WC()->session->set( 'chosen_payment_method', $fallback );
		WC()->cart->calculate_totals();
		$this->switching_gateway = false;
	}

	/**
	 * Whether the current request is one where payment methods are chosen or charged.
	 *
	 * @return bool
	 */
	private function is_gateway_visibility_context() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}
		// Custom checkouts, Store API and order payment all ask WooCommerce for
		// available gateways outside the classic checkout page. The product and
		// coupon rules have to apply there as well, otherwise a hidden gateway
		// can still be posted.
		return true;
	}

	/**
	 * Whether any gateway has a minimum purchase amount configured.
	 *
	 * @return bool
	 */
	private function has_gateway_min_amounts() {
		$amounts = CPG_Rules::get_settings( 'gateway_min_amounts' );
		if ( ! is_array( $amounts ) || ! $amounts ) {
			return false;
		}
		foreach ( $amounts as $amount ) {
			if ( '' !== (string) $amount && (float) $amount > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether any enabled global rule restricts gateway visibility by product scope.
	 *
	 * @return bool
	 */
	private function has_restricted_visibility_rules() {
		foreach ( CPG_Rules::get_global_rules() as $rule ) {
			if ( $rule['enabled'] && ! empty( $rule['restrict_visibility'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parent product ids currently deciding gateway visibility (cart or order-pay).
	 *
	 * @return int[]|null Null when there is nothing to judge yet.
	 */
	private function product_ids_for_gateway_visibility() {
		$order = $this->order_for_gateway_rules();
		if ( $order instanceof WC_Order ) {
			return $this->product_ids_for_order( $order );
		}

		$request_ids = $this->request_purchase_product_ids();
		if ( null !== $request_ids ) {
			return $request_ids;
		}

		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return null;
		}
		$ids = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}
			$ids[] = CPG_Rules::get_owner_id( $item['data'] );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Order currently deciding gateway rules, if any.
	 *
	 * @return WC_Order|null
	 */
	private function order_for_gateway_rules() {
		if ( $this->enforcement_order instanceof WC_Order ) {
			return $this->enforcement_order;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
			$order    = $order_id ? wc_get_order( $order_id ) : false;
			if ( $order instanceof WC_Order ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Parent product ids on an order.
	 *
	 * @param WC_Order $order Order.
	 * @return int[]
	 */
	private function product_ids_for_order( $order ) {
		$ids = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( $product instanceof WC_Product ) {
				$ids[] = CPG_Rules::get_owner_id( $product );
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Product ids posted by the theme quick-checkout AJAX actions.
	 * Those requests create the order from the posted product, not from the cart.
	 *
	 * @return int[]|null
	 */
	private function request_purchase_product_ids() {
		if ( ! wp_doing_ajax() ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( ! in_array( $action, array( 'qs_calculate_totals', 'qs_process_payment' ), true ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$product_id = isset( $_REQUEST['product_id'] ) ? absint( $_REQUEST['product_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$variation_id = isset( $_REQUEST['variation_id'] ) ? absint( $_REQUEST['variation_id'] ) : 0;
		$product      = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product instanceof WC_Product ) {
			return array();
		}
		return array( CPG_Rules::get_owner_id( $product ) );
	}

	/**
	 * Hide gateways whose minimum purchase amount is not reached, or whose
	 * product-scoped visibility rules are not satisfied by the cart.
	 * Runs last on the available-gateways filter so other plugins can safely
	 * touch their gateway object before we remove it.
	 *
	 * @param array $gateways Available gateways.
	 * @return array
	 */
	public function filter_available_gateways( $gateways ) {
		if ( $this->filtering_gateways || ! is_array( $gateways ) || ! $gateways ) {
			return $gateways;
		}
		$check_min    = $this->has_gateway_min_amounts();
		$check_scope  = $this->has_restricted_visibility_rules();
		$check_coupon = CPG_Coupons::cart_has_gateway_restriction();
		if ( ( ! $check_min && ! $check_scope && ! $check_coupon ) || ! $this->is_gateway_visibility_context() ) {
			return $gateways;
		}

		$this->filtering_gateways = true;
		try {
			$amount      = $check_min ? $this->amount_for_gateway_visibility() : null;
			$product_ids = $check_scope ? $this->product_ids_for_gateway_visibility() : null;

			foreach ( $gateways as $gateway_id => $gateway ) {
				if ( ! is_object( $gateway ) ) {
					continue;
				}
				$gateway_id = (string) $gateway_id;
				if ( $check_min && null !== $amount && ! $this->gateway_meets_minimum( $gateway_id, $amount ) ) {
					unset( $gateways[ $gateway_id ] );
					continue;
				}
				if ( $check_scope && null !== $product_ids ) {
					$visibility = CPG_Rules::gateway_visibility_for_products( $gateway_id, $product_ids );
					if ( false === $visibility ) {
						unset( $gateways[ $gateway_id ] );
						continue;
					}
				}
				if ( $check_coupon && ! CPG_Coupons::gateway_allowed( $gateway_id ) ) {
					unset( $gateways[ $gateway_id ] );
				}
			}
			return $gateways;
		} finally {
			$this->filtering_gateways = false;
		}
	}

	/* --------------------------------------------------------------------
	 * Cart prices
	 * ------------------------------------------------------------------ */

	/**
	 * Apply gateway prices to cart items (hooked late on woocommerce_before_calculate_totals).
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function apply_cart_prices( $cart ) {
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}

		$in_context    = $this->is_pricing_context();
		$gateway       = $in_context ? $this->current_gateway() : '';
		$this->applied = array();

		foreach ( $cart->get_cart() as $key => $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}
			$product = $item['data'];
			$oid     = spl_object_id( $product );
			$current = $product->get_price( 'edit' );
			$state   = isset( $this->states[ $oid ] ) ? $this->states[ $oid ] : null;

			// Use the stored base price only if nobody changed the price since we set it.
			if ( $state && $state['product_id'] === $product->get_id() && (string) $state['applied'] === (string) $current ) {
				$base = $state['base'];
			} else {
				$base  = $current;
				$state = null;
			}

			$rule      = ( '' !== $gateway ) ? CPG_Rules::get_rule_for( $product, $gateway ) : null;
			$new_price = ( $rule && '' !== (string) $base ) ? CPG_Rules::calculate( $rule, $product, (float) $base ) : null;

			if ( null === $new_price ) {
				if ( $state ) {
					$product->set_price( $base );
				}
				unset( $this->states[ $oid ] );
				continue;
			}

			$product->set_price( $new_price );
			$this->states[ $oid ]  = array(
				'product_id' => $product->get_id(),
				'base'       => $base,
				'applied'    => $product->get_price( 'edit' ),
			);
			$this->applied[ $key ] = array(
				'rule_id'   => (int) $rule['id'],
				'rule_name' => $rule['name'],
				'gateway'   => $gateway,
				'base'      => (float) $base,
				'price'     => (float) $new_price,
			);
		}

		// Remember that the totals stored in the session contain gateway prices.
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_FLAG, ! empty( $this->applied ) );
		}
	}

	/**
	 * WooCommerce keeps the last calculated totals in the session. After the customer leaves the
	 * checkout, recalculate them once so the mini cart shows normal prices again.
	 */
	public function maybe_reset_session_totals() {
		if ( is_admin() || wp_doing_ajax() || $this->is_rest_request() || ! WC()->session || ! WC()->cart ) {
			return;
		}
		if ( ! WC()->session->get( self::SESSION_FLAG ) ) {
			return;
		}
		$wc_ajax = $this->wc_ajax_action();
		if ( '' !== $wc_ajax && 'get_refreshed_fragments' !== $wc_ajax ) {
			return;
		}
		if ( '' === $wc_ajax && $this->is_pricing_context() ) {
			return;
		}
		if ( WC()->cart->is_empty() ) {
			WC()->session->set( self::SESSION_FLAG, false );
			return;
		}
		WC()->cart->calculate_totals();
	}

	/**
	 * Names of the rules that affect the cart for a gateway.
	 *
	 * @param string $gateway_id Gateway id.
	 * @return string[]
	 */
	public function cart_rules_for( $gateway_id ) {
		$names = array();
		if ( ! WC()->cart ) {
			return $names;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}
			$rule = CPG_Rules::get_rule_for( $item['data'], $gateway_id );
			if ( $rule ) {
				$names[ $rule['id'] ] = '' !== $rule['name'] ? $rule['name'] : '#' . $rule['id'];
			}
		}
		return array_values( $names );
	}

	/* --------------------------------------------------------------------
	 * Gateway titles
	 * ------------------------------------------------------------------ */

	/**
	 * Append the order total to gateway titles on the checkout.
	 *
	 * @param string $title      Title.
	 * @param string $gateway_id Gateway id.
	 * @return string
	 */
	public function filter_gateway_title( $title, $gateway_id ) {
		if ( $this->simulating || ! $this->is_title_context() ) {
			return $title;
		}
		$mode = CPG_Rules::get_settings( 'checkout_title_mode' );
		if ( 'off' === $mode || ! WC()->cart || WC()->cart->is_empty() ) {
			return $title;
		}
		if ( 'selected' === $mode && $gateway_id !== $this->current_gateway() ) {
			return $title;
		}
		$rule_names = $this->cart_rules_for( $gateway_id );
		if ( ! $rule_names ) {
			return $title;
		}
		$total = $this->get_total_for( $gateway_id );
		if ( null === $total ) {
			return $title;
		}

		$format = (string) CPG_Rules::get_settings( 'checkout_title_format' );
		$text   = strtr(
			esc_html( $format ),
			array(
				'{total}' => wc_price( $total ),
				'{rule}'  => esc_html( implode( '، ', $rule_names ) ),
			)
		);

		return $title . ' <span class="cpg-gateway-total">' . $text . '</span>';
	}

	/**
	 * Order total for a gateway.
	 *
	 * @param string $gateway_id Gateway id.
	 * @return float|null
	 */
	private function get_total_for( $gateway_id ) {
		if ( $gateway_id === $this->current_gateway() ) {
			return (float) WC()->cart->get_total( 'edit' );
		}
		if ( null === $this->totals ) {
			$this->simulate_totals();
		}
		return isset( $this->totals[ $gateway_id ] ) ? $this->totals[ $gateway_id ] : null;
	}

	/**
	 * Calculate the real order total for every other gateway that has a rule, then restore the cart.
	 * Running the full WooCommerce calculation keeps coupons, shipping, fees and taxes exact.
	 */
	private function simulate_totals() {
		$this->totals = array();
		$cart         = WC()->cart;
		$session      = WC()->session;
		if ( ! $cart || ! $session || ! WC()->payment_gateways() ) {
			return;
		}

		$current = $this->current_gateway();
		$targets = array();
		foreach ( array_keys( WC()->payment_gateways()->get_available_payment_gateways() ) as $gateway_id ) {
			$gateway_id = (string) $gateway_id;
			if ( $gateway_id !== $current && $this->cart_rules_for( $gateway_id ) ) {
				$targets[] = $gateway_id;
			}
		}
		if ( ! $targets ) {
			return;
		}

		$original_choice  = $session->get( 'chosen_payment_method' );
		$this->simulating = true;
		try {
			foreach ( $targets as $gateway_id ) {
				$this->forced_gateway = $gateway_id;
				// Also expose the gateway to plugins that add gateway fees.
				$session->set( 'chosen_payment_method', $gateway_id );
				$cart->calculate_totals();
				$this->totals[ $gateway_id ] = (float) $cart->get_total( 'edit' );
			}
		} finally {
			$this->forced_gateway = null;
			$session->set( 'chosen_payment_method', $original_choice );
			$cart->calculate_totals();
			$this->simulating = false;
		}
	}

	/* --------------------------------------------------------------------
	 * Public API for custom checkouts (e.g. theme quick-buy popups that do
	 * not use the WooCommerce checkout form)
	 * ------------------------------------------------------------------ */

	/**
	 * Recalculate the cart as if the given gateway were chosen, run the callback, then restore the cart.
	 *
	 * @param string   $gateway_id Gateway id.
	 * @param callable $callback   Reads the cart totals; its return value is returned.
	 * @return mixed
	 */
	public function run_with_gateway( $gateway_id, callable $callback ) {
		$cart    = WC()->cart;
		$session = WC()->session;
		if ( ! $cart ) {
			return $callback();
		}

		$previous_forced     = $this->forced_gateway;
		$previous_simulating = $this->simulating;
		$previous_choice     = $session ? $session->get( 'chosen_payment_method' ) : null;

		$this->forced_gateway = (string) $gateway_id;
		$this->simulating     = true;
		try {
			if ( $session ) {
				$session->set( 'chosen_payment_method', (string) $gateway_id );
			}
			$cart->calculate_totals();
			return $callback();
		} finally {
			$this->forced_gateway = $previous_forced;
			$this->simulating     = $previous_simulating;
			if ( $session ) {
				$session->set( 'chosen_payment_method', $previous_choice );
			}
			$cart->calculate_totals();
		}
	}

	/**
	 * Set the gateway price on a product object (before adding it to a manually built order).
	 *
	 * @param WC_Product $product    Product or variation.
	 * @param string     $gateway_id Gateway id.
	 * @return array|null Applied rule data, or null when no rule changes the price.
	 */
	public function apply_product_price( $product, $gateway_id ) {
		if ( ! $product instanceof WC_Product ) {
			return null;
		}
		$applied = $this->gateway_amount( $product, $gateway_id, $product->get_price( 'edit' ) );
		if ( $applied ) {
			$product->set_price( $applied['price'] );
		}
		return $applied;
	}

	/**
	 * Gateway-adjusted value of an arbitrary amount of a product (e.g. a reservation deposit).
	 *
	 * @param WC_Product $product    Product or variation.
	 * @param string     $gateway_id Gateway id.
	 * @param mixed      $amount     Amount to adjust.
	 * @return array|null Applied rule data, or null when no rule changes the amount.
	 */
	public function gateway_amount( $product, $gateway_id, $amount ) {
		if ( ! $product instanceof WC_Product || '' === (string) $gateway_id || '' === (string) $amount ) {
			return null;
		}
		$rule = CPG_Rules::get_rule_for( $product, (string) $gateway_id );
		if ( ! $rule ) {
			return null;
		}
		$amount = (float) $amount;

		if ( 'fixed_price' === $rule['type'] ) {
			// A fixed price replaces the full product price, so a partial amount is scaled by the same ratio.
			$base = (float) $product->get_price( 'edit' );
			$full = $base > 0 ? CPG_Rules::calculate( $rule, $product, $base ) : null;
			if ( null === $full ) {
				return null;
			}
			$price = (float) wc_format_decimal( $amount * $full / $base, wc_get_price_decimals() );
		} else {
			$price = CPG_Rules::calculate( $rule, $product, $amount );
			if ( null === $price ) {
				return null;
			}
		}

		return array(
			'rule_id'   => (int) $rule['id'],
			'rule_name' => $rule['name'],
			'gateway'   => (string) $gateway_id,
			'base'      => $amount,
			'price'     => (float) $price,
		);
	}

	/**
	 * Store an applied rule (from apply_product_price) on a manually built order and its line item.
	 *
	 * @param WC_Order              $order   Order.
	 * @param WC_Order_Item_Product $item    Line item.
	 * @param array                 $applied Applied rule data.
	 */
	public function record_applied_rule( $order, $item, array $applied ) {
		if ( $item instanceof WC_Order_Item_Product ) {
			$this->write_item_meta( $item, $applied );
			$item->save();
		}
		if ( $order instanceof WC_Order ) {
			$names = $order->get_meta( '_cpg_applied_rules', true );
			$names = is_array( $names ) ? $names : array();

			$names[ $applied['rule_id'] ] = $applied['rule_name'];
			$order->update_meta_data( '_cpg_applied_rules', $names );
		}
	}

	/**
	 * Checkout script: refresh the order review when the payment method changes.
	 */
	public function enqueue() {
		if ( ! is_checkout() || is_wc_endpoint_url() || $this->is_block_checkout() || ! $this->has_any_rules() ) {
			return;
		}
		wp_enqueue_style( 'cpg-frontend' );
		wp_enqueue_script( 'cpg-checkout', CPG_URL . 'assets/js/checkout.js', array( 'jquery', 'wc-checkout' ), CPG_VERSION, true );
	}

	/**
	 * Whether any enabled rule exists (global) — product rules are checked lazily.
	 *
	 * @return bool
	 */
	private function has_any_rules() {
		foreach ( CPG_Rules::get_global_rules() as $rule ) {
			if ( $rule['enabled'] ) {
				return true;
			}
		}
		return (bool) CPG_Rules::get_index();
	}

	/* --------------------------------------------------------------------
	 * Orders
	 * ------------------------------------------------------------------ */

	/**
	 * Store the applied rule on each order line item.
	 *
	 * @param WC_Order_Item_Product $item          Item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item.
	 */
	public function add_line_item_meta( $item, $cart_item_key, $values ) {
		if ( empty( $this->applied[ $cart_item_key ] ) ) {
			return;
		}
		$this->write_item_meta( $item, $this->applied[ $cart_item_key ] );
	}

	/**
	 * Write applied rule meta on a line item.
	 *
	 * @param WC_Order_Item_Product $item    Item.
	 * @param array                 $applied Applied rule data.
	 */
	private function write_item_meta( $item, array $applied ) {
		$item->add_meta_data( '_cpg_rule_id', $applied['rule_id'], true );
		$item->add_meta_data( '_cpg_rule_name', $applied['rule_name'], true );
		$item->add_meta_data( '_cpg_base_price', $applied['base'], true );
		$item->add_meta_data( '_cpg_gateway_price', $applied['price'], true );
		if ( ! empty( $applied['gateway'] ) ) {
			$item->add_meta_data( '_cpg_gateway', $applied['gateway'], true );
		}
	}

	/**
	 * Store applied rules on the order.
	 *
	 * @param WC_Order $order Order.
	 */
	public function add_order_meta( $order ) {
		if ( ! $this->applied ) {
			return;
		}
		$names = array();
		foreach ( $this->applied as $applied ) {
			$names[ $applied['rule_id'] ] = $applied['rule_name'];
		}
		$order->update_meta_data( '_cpg_applied_rules', $names );
	}

	/**
	 * Show applied rules on the admin order screen.
	 *
	 * @param WC_Order $order Order.
	 */
	public function admin_order_info( $order ) {
		$rules = $order->get_meta( '_cpg_applied_rules', true );
		if ( ! is_array( $rules ) || ! $rules ) {
			return;
		}
		$labels = array();
		foreach ( $rules as $id => $name ) {
			$labels[] = ( '' !== $name ? $name : __( 'بدون نام', 'custom-price-per-gateway' ) ) . ' (#' . (int) $id . ')';
		}
		echo '<p><strong>' . esc_html__( 'قانون قیمت‌گذاری درگاه:', 'custom-price-per-gateway' ) . '</strong><br />' . esc_html( implode( '، ', $labels ) ) . '</p>';
	}

	/* --------------------------------------------------------------------
	 * Payment-time enforcement
	 * ------------------------------------------------------------------ */

	/**
	 * Reject a classic checkout payment method that the cart is not allowed to use.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Validation errors.
	 */
	public function validate_checkout_gateway( $data, $errors ) {
		if ( ! $errors instanceof WP_Error || ! WC()->cart || ! WC()->cart->needs_payment() ) {
			return;
		}
		$gateway_id = isset( $data['payment_method'] ) ? (string) $data['payment_method'] : '';
		if ( '' === $gateway_id ) {
			return;
		}
		$product_ids = $this->product_ids_for_gateway_visibility();
		$codes       = WC()->cart->get_applied_coupons();
		if ( ! $this->gateway_allowed_for_purchase( $gateway_id, is_array( $product_ids ) ? $product_ids : array(), $this->purchase_total, is_array( $codes ) ? $codes : array() ) ) {
			$errors->add( 'payment', $this->gateway_rejected_message() );
		}
	}

	/**
	 * Reprice a classic or custom-checkout order and stop payment when the gateway is not allowed.
	 *
	 * @param int           $order_id    Order id.
	 * @param array         $posted_data Posted checkout data.
	 * @param WC_Order|null $order       Order object.
	 * @throws Exception When the chosen gateway cannot be used for this order.
	 */
	public function enforce_classic_order( $order_id, $posted_data = array(), $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$gateway_id = $order->get_payment_method();
		if ( is_array( $posted_data ) && ! empty( $posted_data['payment_method'] ) ) {
			$gateway_id = (string) $posted_data['payment_method'];
		}
		$result = $this->enforce_order_before_payment( $order, $gateway_id );
		if ( is_wp_error( $result ) ) {
			throw new Exception( $result->get_error_message() );
		}
	}

	/**
	 * Reprice a Store API order before payment.
	 *
	 * @param WC_Order         $order   Order.
	 * @param WP_REST_Request  $request Request.
	 * @throws Exception When the chosen gateway cannot be used for this order.
	 */
	public function enforce_store_api_order( $order, $request = null ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$gateway_id = $order->get_payment_method();
		if ( $request instanceof WP_REST_Request && $request->get_param( 'payment_method' ) ) {
			$gateway_id = (string) $request->get_param( 'payment_method' );
		}
		$result = $this->enforce_order_before_payment( $order, $gateway_id );
		if ( is_wp_error( $result ) ) {
			if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'cpg_gateway_not_allowed', $result->get_error_message(), 400 );
			}
			throw new Exception( $result->get_error_message() );
		}
	}

	/**
	 * Reprice an unpaid order for the gateway posted on the pay form.
	 *
	 * @param WC_Order $order Order.
	 */
	public function enforce_pay_action( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$gateway_id = isset( $_POST['payment_method'] ) ? wc_clean( wp_unslash( $_POST['payment_method'] ) ) : $order->get_payment_method();
		$result     = $this->enforce_order_before_payment( $order, $gateway_id );
		if ( is_wp_error( $result ) ) {
			wc_add_notice( $result->get_error_message(), 'error' );
		}
	}

	/**
	 * Keep the pay-for-order form aligned with the order's current gateway price.
	 *
	 * @param WC_Order $order Order.
	 */
	public function prepare_pay_form_order( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->needs_payment() ) {
			return;
		}
		$gateway_id = $order->get_payment_method();
		if ( '' === $gateway_id ) {
			return;
		}
		if ( $this->gateway_allowed_for_purchase( $gateway_id, $this->product_ids_for_order( $order ), $this->order_purchase_amount( $order ), $order->get_coupon_codes() ) ) {
			$this->reprice_order_for_gateway( $order, $gateway_id );
		}
	}

	/**
	 * Before a gateway receipt charges the order, apply the rule price or block the gateway.
	 * Zarinpal and similar gateways read the order total on this request.
	 */
	public function enforce_receipt_request() {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}
		// The pay-for-order form is handled on submit. This path is the receipt that charges the order.
		if ( isset( $_GET['pay_for_order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$order_id = absint( get_query_var( 'order-pay' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order || ! $order->needs_payment() ) {
			return;
		}
		$order_key = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $order_key || ! hash_equals( $order->get_order_key(), $order_key ) ) {
			return;
		}

		$gateway_id = $order->get_payment_method();
		$result     = $this->enforce_order_before_payment( $order, $gateway_id );
		if ( is_wp_error( $result ) ) {
			wc_add_notice( $result->get_error_message(), 'error' );
			if ( '' !== $gateway_id ) {
				remove_all_actions( 'woocommerce_receipt_' . $gateway_id );
			}
		}
	}

	/**
	 * Make sure an unpaid order uses an allowed gateway and the price that gateway requires.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $gateway_id Gateway id.
	 * @return true|WP_Error
	 */
	public function enforce_order_before_payment( $order, $gateway_id ) {
		if ( ! $order instanceof WC_Order || $this->enforcing_order ) {
			return true;
		}
		if ( ! $order->needs_payment() ) {
			return true;
		}

		$gateway_id = (string) $gateway_id;
		$previous   = $this->enforcement_order;
		$this->enforcement_order = $order;
		$this->enforcing_order   = true;

		try {
			if ( '' === $gateway_id || ! $this->gateway_allowed_for_purchase( $gateway_id, $this->product_ids_for_order( $order ), $this->order_purchase_amount( $order ), $order->get_coupon_codes() ) ) {
				return new WP_Error( 'cpg_gateway_not_allowed', $this->gateway_rejected_message() );
			}
			$this->reprice_order_for_gateway( $order, $gateway_id );
			return true;
		} finally {
			$this->enforcing_order   = false;
			$this->enforcement_order = $previous;
		}
	}

	/**
	 * Whether a gateway may be used for these products, amount and coupons.
	 *
	 * @param string     $gateway_id  Gateway id.
	 * @param int[]      $product_ids Parent product ids.
	 * @param float|null $amount      Purchase amount before gateway price changes.
	 * @param string[]   $coupon_codes Coupon codes.
	 * @return bool
	 */
	private function gateway_allowed_for_purchase( $gateway_id, array $product_ids, $amount, array $coupon_codes ) {
		$gateway_id = (string) $gateway_id;
		if ( '' === $gateway_id ) {
			return false;
		}
		if ( ! $this->gateway_meets_minimum( $gateway_id, $amount ) ) {
			return false;
		}
		if ( ! CPG_Coupons::gateway_allowed_for_codes( $gateway_id, $coupon_codes ) ) {
			return false;
		}
		if ( ! $this->has_restricted_visibility_rules() ) {
			return true;
		}
		if ( ! $product_ids ) {
			return false;
		}
		return false !== CPG_Rules::gateway_visibility_for_products( $gateway_id, $product_ids );
	}

	/**
	 * Customer-facing rejection used when a gateway is posted even though it is not allowed.
	 *
	 * @return string
	 */
	private function gateway_rejected_message() {
		return __( 'این درگاه پرداخت برای محصولات این سفارش قابل استفاده نیست.', 'custom-price-per-gateway' );
	}

	/**
	 * Order amount before this plugin's gateway price changes.
	 *
	 * @param WC_Order $order Order.
	 * @return float
	 */
	private function order_purchase_amount( $order ) {
		$amount = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$qty     = max( 1, (float) $item->get_quantity() );
			$amount += $this->order_item_base_unit( $item, $product ) * $qty;
		}
		$amount += (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
		$amount += (float) $order->get_total_fees();
		return max( 0, $amount );
	}

	/**
	 * Unit amount a gateway rule should be applied to for an order line.
	 * A stored base wins. Otherwise the current line subtotal is the pre-gateway amount,
	 * including a reservation deposit that is only part of the product price.
	 *
	 * @param WC_Order_Item_Product $item    Line item.
	 * @param WC_Product|false      $product Product.
	 * @return float
	 */
	private function order_item_base_unit( $item, $product ) {
		$stored = $item->get_meta( '_cpg_base_price', true );
		if ( '' !== $stored && null !== $stored ) {
			return (float) $stored;
		}
		$qty = max( 1, (float) $item->get_quantity() );
		return (float) $item->get_subtotal() / $qty;
	}

	/**
	 * Set each unpaid line to the price required by the gateway, then recalculate the order.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $gateway_id Gateway id.
	 */
	private function reprice_order_for_gateway( $order, $gateway_id ) {
		$changed = false;
		$names   = array();
		$gateway_id = (string) $gateway_id;

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			$qty       = max( 1, (float) $item->get_quantity() );
			$base_unit = $this->order_item_base_unit( $item, $product );
			$applied   = $this->gateway_amount( $product, $gateway_id, $base_unit );
			$new_unit  = $applied ? (float) $applied['price'] : (float) $base_unit;
			$new_line  = (float) wc_format_decimal( $new_unit * $qty, wc_get_price_decimals() );

			if ( abs( (float) $item->get_subtotal() - $new_line ) > 0.0001 ) {
				$item->set_subtotal( $new_line );
				$item->set_total( $new_line );
				$changed = true;
			}

			$this->replace_item_rule_meta( $item, $applied, $base_unit, $new_unit, $gateway_id );
			if ( $applied ) {
				$names[ $applied['rule_id'] ] = $applied['rule_name'];
			}
			$item->save();
		}

		$previous_names = $order->get_meta( '_cpg_applied_rules', true );
		if ( $names ) {
			$order->update_meta_data( '_cpg_applied_rules', $names );
		} elseif ( $previous_names ) {
			$order->delete_meta_data( '_cpg_applied_rules' );
			$changed = true;
		}

		if ( ! $changed && ! $names && ! $previous_names ) {
			return;
		}

		if ( $order->get_coupon_codes() ) {
			$order->recalculate_coupons();
		}
		$order->calculate_totals( true );
		if ( $changed ) {
			$order->add_order_note( __( 'مبلغ سفارش پیش از پرداخت با قانون درگاه انتخاب‌شده هم‌خوان شد.', 'custom-price-per-gateway' ) );
		}
		$order->save();
	}

	/**
	 * Replace stored rule meta on a line item.
	 *
	 * @param WC_Order_Item_Product $item       Line item.
	 * @param array|null            $applied    Applied rule data.
	 * @param float                 $base_unit  Base unit amount.
	 * @param float                 $new_unit   Unit amount after the rule.
	 * @param string                $gateway_id Gateway id.
	 */
	private function replace_item_rule_meta( $item, $applied, $base_unit, $new_unit, $gateway_id ) {
		foreach ( array( '_cpg_rule_id', '_cpg_rule_name', '_cpg_base_price', '_cpg_gateway_price', '_cpg_gateway' ) as $key ) {
			$item->delete_meta_data( $key );
		}
		if ( ! $applied ) {
			return;
		}
		$applied['base']    = $base_unit;
		$applied['price']   = $new_unit;
		$applied['gateway'] = $gateway_id;
		$this->write_item_meta( $item, $applied );
	}
}
