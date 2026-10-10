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
		add_filter( 'woocommerce_gateway_title', array( $this, 'filter_gateway_title' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_line_item_meta' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'add_order_meta' ), 10, 1 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'admin_order_info' ) );
		add_action( 'wp', array( $this, 'maybe_reset_session_totals' ), 20 );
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
		if ( '' !== $chosen ) {
			return $chosen;
		}
		// Nothing chosen yet: WooCommerce pre-selects the first gateway in the list.
		// (The checkout script refreshes the totals with the real selection right after load.)
		$enabled = CPG_Gateways::enabled_ids();
		return $enabled ? (string) $enabled[0] : '';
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
		if ( ! $product instanceof WC_Product || '' === (string) $gateway_id ) {
			return null;
		}
		$base = $product->get_price( 'edit' );
		$rule = CPG_Rules::get_rule_for( $product, (string) $gateway_id );
		if ( ! $rule || '' === (string) $base ) {
			return null;
		}
		$price = CPG_Rules::calculate( $rule, $product, (float) $base );
		if ( null === $price ) {
			return null;
		}
		$product->set_price( $price );
		return array(
			'rule_id'   => (int) $rule['id'],
			'rule_name' => $rule['name'],
			'gateway'   => (string) $gateway_id,
			'base'      => (float) $base,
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
}
