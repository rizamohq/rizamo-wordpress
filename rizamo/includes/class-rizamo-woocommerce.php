<?php
/**
 * WooCommerce: products share when they are published, with their price in the caption.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * What the plugin adds when WooCommerce is active.
 */
class Rizamo_WooCommerce {

	/**
	 * Hooks into WooCommerce.
	 */
	public static function init() {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Tells WooCommerce the plugin works with its order tables: it never reads or writes orders.
	 */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', RIZAMO_FILE, true );
		}
	}

	/**
	 * When a product's sale starts and ends, in the site's time zone, as the editor's date fields give a time.
	 *
	 * @param int $post_id The product's post id.
	 * @return array{start: string, end: string} Empty when the sale has no such date.
	 */
	public static function sale_dates( $post_id ) {
		$dates   = array(
			'start' => '',
			'end'   => '',
		);
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( ! $product ) {
			return $dates;
		}
		$from = $product->get_date_on_sale_from( 'edit' );
		$to   = $product->get_date_on_sale_to( 'edit' );
		if ( $from ) {
			$dates['start'] = $from->date( 'Y-m-d\TH:i:s' );
		}
		if ( $to ) {
			$dates['end'] = $to->date( 'Y-m-d\TH:i:s' );
		}
		return $dates;
	}

	/**
	 * A product's price as plain text: "$15.00", "$15.00 (was $20.00)" on sale, or a range for variable products.
	 *
	 * @param WC_Product $product The product.
	 * @return string
	 */
	public static function price_text( $product ) {
		if ( ! function_exists( 'wc_price' ) || '' === (string) $product->get_price() ) {
			return '';
		}
		if ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) ) {
			return Rizamo_Captions::plain( $product->get_price_html() );
		}
		$now = Rizamo_Captions::plain( wc_price( wc_get_price_to_display( $product ) ) );
		if ( $product->is_on_sale() && '' !== (string) $product->get_regular_price() ) {
			$was = Rizamo_Captions::plain( wc_price( wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) ) ) );
			/* translators: 1: the sale price, 2: the regular price. */
			return sprintf( __( '%1$s (was %2$s)', 'rizamo' ), $now, $was );
		}
		return $now;
	}
}
