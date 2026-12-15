<?php
/**
 * Optional "Shopify product ID" and "Shopify variant ID" fields on the
 * product edit screen, for products that SKU or URL matching cannot find.
 *
 * @package AJSB
 */

defined( 'ABSPATH' ) || exit;

class AJSB_Product_Fields {

	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 10, 2 );
	}

	public static function product_fields() {
		global $product_object;

		if ( ! $product_object instanceof WC_Product ) {
			return;
		}

		echo '<div class="options_group">';

		woocommerce_wp_text_input(
			array(
				'id'          => 'ajsb_shopify_product_id',
				'label'       => __( 'Shopify product ID', 'ajsb-shopify-to-woo-price-sync' ),
				'value'       => $product_object->get_meta( AJSB_Sync::META_PRODUCT_ID, true, 'edit' ),
				'desc_tip'    => true,
				'description' => __( 'Optional. Links this product to a Shopify product for the manual price sync. Use the number in the Shopify admin URL (…/products/123456789).', 'ajsb-shopify-to-woo-price-sync' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => 'ajsb_shopify_variant_id',
				'label'         => __( 'Shopify variant ID', 'ajsb-shopify-to-woo-price-sync' ),
				'value'         => $product_object->get_meta( AJSB_Sync::META_VARIANT_ID, true, 'edit' ),
				'wrapper_class' => 'show_if_simple show_if_external',
				'desc_tip'      => true,
				'description'   => __( 'Optional. The exact Shopify variant whose price this product takes. Leave empty to use the first variant.', 'ajsb-shopify-to-woo-price-sync' ),
			)
		);

		echo '</div>';
	}

	public static function save_product( WC_Product $product ) {
		// WooCommerce has already verified the product edit nonce at this point.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['ajsb_shopify_product_id'] ) ) {
			self::set_meta( $product, AJSB_Sync::META_PRODUCT_ID, wp_unslash( $_POST['ajsb_shopify_product_id'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		if ( isset( $_POST['ajsb_shopify_variant_id'] ) && ! $product->is_type( 'variable' ) ) {
			self::set_meta( $product, AJSB_Sync::META_VARIANT_ID, wp_unslash( $_POST['ajsb_shopify_variant_id'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		// phpcs:enable
	}

	public static function variation_field( $loop, $variation_data, $variation ) {
		woocommerce_wp_text_input(
			array(
				'id'            => "ajsb_shopify_variant_id_{$loop}",
				'name'          => "ajsb_shopify_variant_id[{$loop}]",
				'label'         => __( 'Shopify variant ID (optional)', 'ajsb-shopify-to-woo-price-sync' ),
				'value'         => get_post_meta( $variation->ID, AJSB_Sync::META_VARIANT_ID, true ),
				'wrapper_class' => 'form-row form-row-full',
				'desc_tip'      => true,
				'description'   => __( 'Links this variation to a Shopify variant for the manual price sync.', 'ajsb-shopify-to-woo-price-sync' ),
			)
		);
	}

	public static function save_variation( WC_Product_Variation $variation, $i ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['ajsb_shopify_variant_id'][ $i ] ) ) {
			self::set_meta( $variation, AJSB_Sync::META_VARIANT_ID, wp_unslash( $_POST['ajsb_shopify_variant_id'][ $i ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		// phpcs:enable
	}

	/**
	 * Accept "123", "gid://shopify/ProductVariant/123" or an admin URL; keep the number.
	 */
	private static function set_meta( WC_Product $product, $key, $raw ) {
		$raw = sanitize_text_field( (string) $raw );
		$id  = preg_match( '/(\d+)\s*$/', $raw, $m ) ? $m[1] : '';

		if ( '' === $id ) {
			$product->delete_meta_data( $key );
		} else {
			$product->update_meta_data( $key, $id );
		}
	}
}
