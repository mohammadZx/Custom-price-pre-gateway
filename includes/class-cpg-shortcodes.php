<?php
/**
 * Price card shortcodes.
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * [cpg_price_card id="5"]  – card of one rule (name, gateway logos, calculated price).
 * [cpg_price_cards]        – cards of every rule that applies to the product.
 */
class CPG_Shortcodes {

	/**
	 * Instance.
	 *
	 * @var CPG_Shortcodes|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return CPG_Shortcodes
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
		add_shortcode( 'cpg_price_card', array( $this, 'card_shortcode' ) );
		add_shortcode( 'cpg_price_cards', array( $this, 'cards_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ), 5 );
		add_action( 'wp', array( $this, 'setup_auto_display' ) );
	}

	/**
	 * Register front-end assets (enqueued only when a card is rendered).
	 */
	public function register_assets() {
		wp_register_style( 'cpg-frontend', CPG_URL . 'assets/css/frontend.css', array(), CPG_VERSION );
		wp_register_script( 'cpg-cards', CPG_URL . 'assets/js/cards.js', array( 'jquery' ), CPG_VERSION, true );
	}

	/**
	 * Hook the automatic display of cards on single product pages.
	 */
	public function setup_auto_display() {
		$positions = array(
			'after_price'       => array( 'woocommerce_single_product_summary', 15 ),
			'after_add_to_cart' => array( 'woocommerce_single_product_summary', 35 ),
			'after_summary'     => array( 'woocommerce_after_single_product_summary', 5 ),
		);
		$position  = CPG_Rules::get_settings( 'auto_display' );
		if ( isset( $positions[ $position ] ) ) {
			add_action(
				$positions[ $position ][0],
				function () {
					echo $this->cards_shortcode( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				},
				$positions[ $position ][1]
			);
		}
	}

	/**
	 * Resolve the product for a shortcode.
	 *
	 * @param mixed $product_attr Product id attribute.
	 * @return WC_Product|null
	 */
	private function resolve_product( $product_attr ) {
		if ( ! empty( $product_attr ) ) {
			$product = wc_get_product( absint( $product_attr ) );
			return $product ? $product : null;
		}
		global $product;
		if ( $product instanceof WC_Product ) {
			return $product;
		}
		$post_id = get_the_ID();
		if ( $post_id ) {
			$found = wc_get_product( $post_id );
			return $found ? $found : null;
		}
		return null;
	}

	/**
	 * Message visible to shop managers only.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	private function admin_message( $message ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return '';
		}
		return '<div class="cpg-card cpg-card--notice">' . esc_html( $message ) . '</div>';
	}

	/**
	 * Normalise shortcode attributes shared by both shortcodes.
	 *
	 * @param array  $atts Attributes.
	 * @param string $tag  Shortcode tag.
	 * @return array
	 */
	private function parse_atts( $atts, $tag ) {
		return shortcode_atts(
			array(
				'id'           => '',
				'rule'         => '',
				'product'      => '',
				'show_regular' => 'no',
				'show_change'  => 'no',
				'label'        => CPG_Rules::get_settings( 'card_label' ),
			),
			is_array( $atts ) ? $atts : array(),
			$tag
		);
	}

	/**
	 * [cpg_price_card id="RULE_ID" product="PRODUCT_ID" show_regular="yes" show_change="yes" label="..."]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public function card_shortcode( $atts ) {
		$atts    = $this->parse_atts( $atts, 'cpg_price_card' );
		$rule_id = absint( '' !== $atts['id'] ? $atts['id'] : $atts['rule'] );
		$rule    = $rule_id ? CPG_Rules::find_rule( $rule_id ) : null;

		if ( ! $rule ) {
			/* translators: %d: rule id */
			return $this->admin_message( sprintf( __( 'قانون قیمت‌گذاری با شناسه %d پیدا نشد.', 'custom-price-per-gateway' ), $rule_id ) );
		}
		if ( ! $rule['enabled'] ) {
			return '';
		}

		if ( 'product' === $rule['scope'] ) {
			// A product rule always belongs to its own product (or one of its variations).
			$product = $this->resolve_product( $atts['product'] );
			if ( ! $product || CPG_Rules::get_owner_id( $product ) !== (int) $rule['product_id'] ) {
				$product = wc_get_product( $rule['product_id'] );
			}
		} else {
			$product = $this->resolve_product( $atts['product'] );
		}

		if ( ! $product ) {
			return $this->admin_message( __( 'محصولی برای نمایش کارت پیدا نشد؛ شورت‌کد را در صفحه محصول قرار دهید یا ویژگی product را مشخص کنید.', 'custom-price-per-gateway' ) );
		}

		if ( 'global' === $rule['scope'] ) {
			$owner_id = CPG_Rules::get_owner_id( $product );
			if ( CPG_Rules::global_disabled_for( $owner_id ) || ! CPG_Rules::global_rule_matches_product( $rule, $owner_id ) ) {
				return '';
			}
		}

		return $this->render_card( $rule, $product, $atts );
	}

	/**
	 * [cpg_price_cards product="PRODUCT_ID"] – every rule that applies to the product.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public function cards_shortcode( $atts ) {
		$atts    = $this->parse_atts( $atts, 'cpg_price_cards' );
		$product = $this->resolve_product( $atts['product'] );
		if ( ! $product ) {
			return '';
		}

		$html = '';
		foreach ( $this->applicable_rules( $product ) as $rule ) {
			$html .= $this->render_card( $rule, $product, $atts );
		}
		return '' === $html ? '' : '<div class="cpg-cards">' . $html . '</div>';
	}

	/**
	 * Rules that apply to a product for at least one enabled gateway (product rules first).
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public function applicable_rules( $product ) {
		$found = array();
		foreach ( CPG_Gateways::enabled_ids() as $gateway_id ) {
			$rule = CPG_Rules::get_rule_for( $product, $gateway_id );
			if ( $rule ) {
				$found[ $rule['id'] ] = $rule;
			}
		}

		$ordered = array();
		$owner   = CPG_Rules::get_owner_id( $product );
		foreach ( array_merge( CPG_Rules::get_product_rules( $owner ), CPG_Rules::get_global_rules() ) as $rule ) {
			if ( isset( $found[ $rule['id'] ] ) ) {
				$ordered[ $rule['id'] ] = $found[ $rule['id'] ];
				unset( $found[ $rule['id'] ] );
			}
		}
		// Rules injected through the cpg_rule_for_product filter.
		foreach ( $found as $id => $rule ) {
			$ordered[ $id ] = $rule;
		}
		return array_values( $ordered );
	}

	/**
	 * Price of a product under a rule (raw value, before tax display).
	 *
	 * @param array      $rule    Rule.
	 * @param WC_Product $product Product.
	 * @return float|null
	 */
	private function rule_price( array $rule, $product ) {
		$base = $product->get_price();
		if ( '' === $base || null === $base ) {
			return null;
		}
		$price = CPG_Rules::calculate( $rule, $product, (float) $base );
		return null === $price ? (float) $base : $price;
	}

	/**
	 * Build price data for the card.
	 *
	 * @param array      $rule    Rule.
	 * @param WC_Product $product Product.
	 * @return array|null { html, regular_html, variations }
	 */
	private function price_data( array $rule, $product ) {
		if ( $product->is_type( 'variable' ) ) {
			$variations = array();
			$prices     = array();
			$regulars   = array();
			foreach ( $product->get_visible_children() as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( ! $variation || ! $variation->is_purchasable() ) {
					continue;
				}
				$price = $this->rule_price( $rule, $variation );
				if ( null === $price ) {
					continue;
				}
				$display = (float) wc_get_price_to_display( $variation, array( 'price' => $price ) );
				$regular = (float) wc_get_price_to_display( $variation );

				$prices[]                = $display;
				$regulars[]              = $regular;
				$variations[ $child_id ] = array(
					'price'   => wc_price( $display ),
					'regular' => wc_price( $regular ),
				);
			}
			if ( ! $prices ) {
				return null;
			}
			return array(
				'html'         => $this->range_html( $prices ),
				'regular_html' => $this->range_html( $regulars ),
				'variations'   => $variations,
			);
		}

		$price = $this->rule_price( $rule, $product );
		if ( null === $price ) {
			return null;
		}
		return array(
			'html'         => wc_price( wc_get_price_to_display( $product, array( 'price' => $price ) ) ),
			'regular_html' => wc_price( wc_get_price_to_display( $product ) ),
			'variations'   => array(),
		);
	}

	/**
	 * Price or price range HTML.
	 *
	 * @param float[] $prices Prices.
	 * @return string
	 */
	private function range_html( array $prices ) {
		$min = min( $prices );
		$max = max( $prices );
		return $min === $max ? wc_price( $min ) : wc_format_price_range( $min, $max );
	}

	/**
	 * Render a card.
	 *
	 * @param array      $rule    Rule.
	 * @param WC_Product $product Product.
	 * @param array      $atts    Attributes.
	 * @return string
	 */
	public function render_card( array $rule, $product, array $atts ) {
		$gateways = CPG_Rules::effective_gateways( $rule, $product, CPG_Gateways::enabled_ids() );
		if ( ! $gateways ) {
			return $this->admin_message(
				/* translators: %s: rule name */
				sprintf( __( 'قانون «%s» برای این محصول یا درگاه‌های فعال اعمال نمی‌شود.', 'custom-price-per-gateway' ), $rule['name'] )
			);
		}

		$data = $this->price_data( $rule, $product );
		if ( ! $data ) {
			return '';
		}

		wp_enqueue_style( 'cpg-frontend' );
		if ( $data['variations'] ) {
			wp_enqueue_script( 'cpg-cards' );
		}

		$logos = '';
		foreach ( $gateways as $gateway_id ) {
			$logos .= CPG_Gateways::logo_html( $gateway_id );
		}

		$show_regular = wc_string_to_bool( $atts['show_regular'] );
		$show_change  = wc_string_to_bool( $atts['show_change'] );

		$variations_attr = $data['variations'] ? ' data-variations="' . esc_attr( wp_json_encode( $data['variations'] ) ) . '"' : '';

		ob_start();
		?>
		<div class="cpg-card" data-rule-id="<?php echo esc_attr( $rule['id'] ); ?>" data-product-id="<?php echo esc_attr( CPG_Rules::get_owner_id( $product ) ); ?>"<?php echo $variations_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>>
			<div class="cpg-card__head">
				<span class="cpg-card__name"><?php echo esc_html( $rule['name'] ); ?></span>
				<?php if ( $show_change ) : ?>
					<span class="cpg-card__change"><?php echo esc_html( CPG_Rules::describe( $rule ) ); ?></span>
				<?php endif; ?>
			</div>
			<div class="cpg-card__logos"><?php echo wp_kses_post( $logos ); ?></div>
			<div class="cpg-card__price">
				<?php if ( '' !== (string) $atts['label'] ) : ?>
					<span class="cpg-card__label"><?php echo esc_html( $atts['label'] ); ?></span>
				<?php endif; ?>
				<span class="cpg-card__amount"><?php echo wp_kses_post( $data['html'] ); ?></span>
			</div>
			<?php if ( $show_regular ) : ?>
				<div class="cpg-card__regular">
					<span><?php esc_html_e( 'قیمت عادی:', 'custom-price-per-gateway' ); ?></span>
					<span class="cpg-card__regular-amount"><?php echo wp_kses_post( $data['regular_html'] ); ?></span>
				</div>
			<?php endif; ?>
		</div>
		<?php
		$html = (string) ob_get_clean();

		/**
		 * Filter the card HTML.
		 *
		 * @param string     $html    HTML.
		 * @param array      $rule    Rule.
		 * @param WC_Product $product Product.
		 * @param array      $atts    Attributes.
		 */
		return apply_filters( 'cpg_price_card_html', $html, $rule, $product, $atts );
	}
}
