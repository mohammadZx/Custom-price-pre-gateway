<?php
/**
 * Payment gateway helpers.
 *
 * @package CustomPricePerGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lists gateways and renders their logos.
 */
class CPG_Gateways {

	/**
	 * All registered gateways (enabled or not).
	 *
	 * @return WC_Payment_Gateway[] Keyed by id.
	 */
	public static function all() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return array();
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		return is_array( $gateways ) ? $gateways : array();
	}

	/**
	 * Enabled gateway ids.
	 *
	 * @return string[]
	 */
	public static function enabled_ids() {
		$ids = array();
		foreach ( self::all() as $id => $gateway ) {
			if ( isset( $gateway->enabled ) && 'yes' === $gateway->enabled ) {
				$ids[] = (string) $id;
			}
		}
		return $ids;
	}

	/**
	 * Gateway title (plain text, without our checkout additions).
	 *
	 * @param string $gateway_id Gateway id.
	 * @return string
	 */
	public static function title( $gateway_id ) {
		$gateways = self::all();
		if ( ! isset( $gateways[ $gateway_id ] ) ) {
			return $gateway_id;
		}
		$gateway = $gateways[ $gateway_id ];
		$title   = isset( $gateway->title ) && '' !== $gateway->title ? $gateway->title : $gateway->get_method_title();
		return wp_strip_all_tags( (string) $title );
	}

	/**
	 * Admin label: title + id + status.
	 *
	 * @param WC_Payment_Gateway $gateway Gateway.
	 * @return string
	 */
	public static function admin_label( $gateway ) {
		$title = isset( $gateway->title ) && '' !== $gateway->title ? $gateway->title : $gateway->get_method_title();
		$label = wp_strip_all_tags( (string) $title ) . ' (' . $gateway->id . ')';
		if ( 'yes' !== $gateway->enabled ) {
			$label .= ' — ' . __( 'غیرفعال', 'custom-price-per-gateway' );
		}
		return $label;
	}

	/**
	 * Logo URL for a gateway: custom logo from settings, otherwise the gateway icon.
	 *
	 * @param string $gateway_id Gateway id.
	 * @return string
	 */
	public static function logo_url( $gateway_id ) {
		$logos = CPG_Rules::get_settings( 'gateway_logos' );
		if ( is_array( $logos ) && ! empty( $logos[ $gateway_id ] ) ) {
			$logo = $logos[ $gateway_id ];
			if ( is_numeric( $logo ) ) {
				$url = wp_get_attachment_image_url( (int) $logo, 'thumbnail' );
				if ( $url ) {
					return $url;
				}
			} else {
				return esc_url_raw( $logo );
			}
		}

		$gateways = self::all();
		if ( isset( $gateways[ $gateway_id ] ) ) {
			$gateway = $gateways[ $gateway_id ];
			if ( ! empty( $gateway->icon ) && is_string( $gateway->icon ) ) {
				return $gateway->icon;
			}
			$icon_html = (string) $gateway->get_icon();
			if ( $icon_html && preg_match( '/<img[^>]+src=["\']([^"\']+)["\']/i', $icon_html, $m ) ) {
				return html_entity_decode( $m[1] );
			}
		}
		return '';
	}

	/**
	 * Logo HTML (image, or a text badge when no logo exists).
	 *
	 * @param string $gateway_id Gateway id.
	 * @return string
	 */
	public static function logo_html( $gateway_id ) {
		$title = self::title( $gateway_id );
		$url   = self::logo_url( $gateway_id );
		if ( $url ) {
			$html = sprintf(
				'<span class="cpg-logo" title="%1$s"><img src="%2$s" alt="%1$s" loading="lazy" /></span>',
				esc_attr( $title ),
				esc_url( $url )
			);
		} else {
			$html = sprintf( '<span class="cpg-logo cpg-logo--text" title="%1$s">%1$s</span>', esc_html( $title ) );
		}
		return (string) apply_filters( 'cpg_gateway_logo_html', $html, $gateway_id );
	}
}
