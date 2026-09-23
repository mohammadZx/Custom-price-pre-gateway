<?php
/**
 * WooCommerce Checkout block (Store API) integration.
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes the gateway prices work in the Checkout block:
 *  - blocks-checkout.js tags the block's Store API requests and tells the server which gateway is selected;
 *  - the cart response carries the order total of each gateway (shown next to the gateway titles);
 *  - placing the order always prices the cart with the payment method of the order itself.
 */
class CPG_Blocks {

	const NAMESPACE_KEY = 'cpg';

	/**
	 * Instance.
	 *
	 * @var CPG_Blocks|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return CPG_Blocks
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
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->register_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api' ) );
		}
		add_filter( 'rest_request_before_callbacks', array( $this, 'capture_request_gateway' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'update_order_meta' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Register the Store API cart extension (update callback + extra cart data).
	 */
	public function register_store_api() {
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => self::NAMESPACE_KEY,
					'callback'  => array( $this, 'update_callback' ),
				)
			);
		}

		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) && class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema' ) ) {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
					'namespace'       => self::NAMESPACE_KEY,
					'data_callback'   => array( $this, 'cart_data' ),
					'schema_callback' => array( $this, 'cart_schema' ),
					'schema_type'     => ARRAY_A,
				)
			);
		}
	}

	/**
	 * Called by `wc.blocksCheckout.extensionCartUpdate()` when the customer selects a payment method.
	 * The Store API recalculates the cart right after this callback.
	 *
	 * @param array $data Data sent by the script.
	 */
	public function update_callback( $data ) {
		$gateway_id = isset( $data['payment_method'] ) && is_scalar( $data['payment_method'] ) ? sanitize_text_field( (string) $data['payment_method'] ) : '';
		$gateways   = CPG_Gateways::all();
		if ( '' === $gateway_id || ! isset( $gateways[ $gateway_id ] ) ) {
			return;
		}
		if ( WC()->session ) {
			WC()->session->set( 'chosen_payment_method', $gateway_id );
		}
		CPG_Checkout::instance()->set_request_gateway( $gateway_id );
	}

	/**
	 * Extra data added to the Store API cart response.
	 *
	 * @return array
	 */
	public function cart_data() {
		$checkout = CPG_Checkout::instance();
		if ( ! $checkout->is_pricing_context() ) {
			return array(
				'gateway' => '',
				'labels'  => array(),
			);
		}
		return array(
			'gateway' => $checkout->current_gateway(),
			'labels'  => $checkout->gateway_labels(),
		);
	}

	/**
	 * Schema of the extra cart data.
	 *
	 * @return array
	 */
	public function cart_schema() {
		return array(
			'gateway' => array(
				'description' => __( 'Payment gateway used to price this cart.', 'custom-price-per-gateway' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'labels'  => array(
				'description' => __( 'Order total text for each payment gateway.', 'custom-price-per-gateway' ),
				'type'        => array( 'object', 'array' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * Placing (POST) or updating (PUT/PATCH) the block checkout order: price the cart with the
	 * payment method sent in the request, whatever was selected before. This keeps the order total
	 * tied to the gateway that really receives the payment.
	 *
	 * @param mixed           $response Response.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function capture_request_gateway( $response, $handler, $request ) {
		if ( ! $request instanceof WP_REST_Request || ! preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', $request->get_route() ) ) {
			return $response;
		}
		$method = $request->get_method();
		if ( 'POST' === $method ) {
			$gateway_id = is_scalar( $request->get_param( 'payment_method' ) ) ? sanitize_text_field( (string) $request->get_param( 'payment_method' ) ) : '';
			CPG_Checkout::instance()->set_request_gateway( $gateway_id );
		} elseif ( in_array( $method, array( 'PUT', 'PATCH' ), true ) ) {
			$gateway_id = is_scalar( $request->get_param( 'payment_method' ) ) ? sanitize_text_field( (string) $request->get_param( 'payment_method' ) ) : '';
			if ( '' !== $gateway_id ) {
				CPG_Checkout::instance()->set_request_gateway( $gateway_id );
			}
		}
		return $response;
	}

	/**
	 * Store the applied rules on block checkout orders.
	 *
	 * @param WC_Order $order Order.
	 */
	public function update_order_meta( $order ) {
		CPG_Checkout::instance()->add_order_meta( $order );
	}

	/**
	 * Load the script on the Checkout block page.
	 */
	public function enqueue() {
		if ( ! is_checkout() || is_wc_endpoint_url() ) {
			return;
		}
		$checkout = CPG_Checkout::instance();
		if ( ! $checkout->is_block_checkout() && ! has_block( 'woocommerce/checkout' ) ) {
			return;
		}
		if ( ! $checkout->has_any_rules() ) {
			return;
		}
		wp_enqueue_style( 'cpg-frontend' );
		// In the header so the request middleware is in place before the block sends its first request.
		wp_enqueue_script( 'cpg-blocks-checkout', CPG_URL . 'assets/js/blocks-checkout.js', array( 'wp-data', 'wp-api-fetch' ), CPG_VERSION, false );
	}
}
