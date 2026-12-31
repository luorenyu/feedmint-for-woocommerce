<?php
/**
 * Strictly opt-in storefront structured data fixer & SEO duplicate schema deduplicator.
 * Disabled by default. Filters WooCommerce's structured data PHP arrays directly
 * (outputs zero wp_head/wp_footer HTML, zero CSS/JS assets, and zero raw script tags).
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Storefront_Fixer {

	/**
	 * Register WooCommerce structured data filters only when explicitly enabled.
	 */
	public static function init() {
		$settings = Settings::get();
		if ( 'yes' !== $settings['fix_variation_jsonld'] && 'yes' !== $settings['dedupe_product_schema'] ) {
			return;
		}

		add_filter( 'woocommerce_structured_data_product', array( __CLASS__, 'filter_product_schema' ), 20, 2 );
		add_filter( 'woocommerce_structured_data_product_offer', array( __CLASS__, 'filter_product_offer' ), 20, 2 );
	}

	/**
	 * Detect whether Yoast SEO or Rank Math is active and outputting Product schema.
	 *
	 * @return string SEO plugin label or empty string.
	 */
	public static function detect_seo_schema_provider() {
		$provider = '';
		if ( class_exists( 'WPSEO_Options' ) || defined( 'WPSEO_VERSION' ) || has_filter( 'wpseo_json_ld_output' ) ) {
			$provider = 'Yoast SEO';
		} elseif ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) || has_filter( 'rank_math/json_ld' ) ) {
			$provider = 'Rank Math';
		}
		return (string) apply_filters( 'feedvane_seo_product_schema_active', $provider );
	}

	/**
	 * Collect `?attribute_*` query parameters from request or provided map.
	 *
	 * @param array|null $override Optional attribute map for programmatic calls/tests.
	 * @return array
	 */
	private static function extract_request_attributes( $override = null ) {
		$source = is_array( $override ) ? $override : $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$attrs  = array();
		foreach ( $source as $key => $val ) {
			$clean_key = strtolower( (string) $key );
			if ( 0 !== strpos( $clean_key, 'attribute_' ) ) {
				continue;
			}
			$clean_val = is_array( $override ) ? sanitize_text_field( (string) $val ) : sanitize_text_field( wp_unslash( (string) $val ) );
			if ( '' !== $clean_val ) {
				$attrs[ $clean_key ] = $clean_val;
			}
		}
		return $attrs;
	}

	/**
	 * Find matching WC_Product_Variation for a variable product and attribute params.
	 *
	 * @param \WC_Product $product Variable product.
	 * @param array       $attrs   Map of attribute_* => value.
	 * @return \WC_Product_Variation|null
	 */
	public static function resolve_variation_from_attributes( $product, $attrs ) {
		if ( ! $product || ! is_object( $product ) || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'variable' ) ) {
			return null;
		}
		if ( empty( $attrs ) || ! is_array( $attrs ) ) {
			return null;
		}

		if ( class_exists( '\WC_Data_Store' ) ) {
			$data_store   = \WC_Data_Store::load( 'product' );
			$variation_id = $data_store->find_matching_product_variation( $product, $attrs );
			if ( $variation_id ) {
				$variation = wc_get_product( (int) $variation_id );
				if ( $variation && is_object( $variation ) ) {
					return $variation;
				}
			}
		}

		// Case-insensitive attribute fallback for custom product attributes.
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( (int) $child_id );
			if ( ! $variation || ! is_object( $variation ) || 'publish' !== $variation->get_status() ) {
				continue;
			}
			$var_attrs = $variation->get_attributes();
			$matched   = true;
			foreach ( $attrs as $req_k => $req_v ) {
				$bare_k = substr( $req_k, 10 );
				$found  = null;
				if ( isset( $var_attrs[ $bare_k ] ) ) {
					$found = (string) $var_attrs[ $bare_k ];
				}
				if ( null === $found || ( '' !== $found && strtolower( $found ) !== strtolower( $req_v ) ) ) {
					$matched = false;
					break;
				}
			}
			if ( $matched ) {
				return $variation;
			}
		}
		return null;
	}

	/**
	 * Map GS1 GTIN string length to schema.org property name.
	 *
	 * @param string $valid_gtin GS1-validated digits.
	 * @return string
	 */
	private static function gtin_schema_key( $valid_gtin ) {
		$len = strlen( $valid_gtin );
		if ( 8 === $len ) {
			return 'gtin8';
		}
		if ( 12 === $len ) {
			return 'gtin12';
		}
		if ( 13 === $len ) {
			return 'gtin13';
		}
		if ( 14 === $len ) {
			return 'gtin14';
		}
		return 'gtin';
	}

	/**
	 * Filter WooCommerce Product structured data array.
	 *
	 * @param array       $markup         Product schema markup.
	 * @param \WC_Product $product        Product object.
	 * @param array|null  $attr_override  Optional attributes override for unit tests.
	 * @param bool        $force_enable   Optional override for unit tests.
	 * @return array
	 */
	public static function filter_product_schema( $markup, $product, $attr_override = null, $force_enable = false ) {
		if ( ! is_array( $markup ) ) {
			return $markup;
		}
		$settings = Settings::get();

		if ( ( $force_enable || 'yes' === $settings['dedupe_product_schema'] ) && '' !== self::detect_seo_schema_provider() ) {
			// Suppress duplicate WooCommerce Product schema when Yoast/Rank Math owns it.
			return array();
		}

		if ( ! $force_enable && 'yes' !== $settings['fix_variation_jsonld'] ) {
			return $markup;
		}

		$attrs     = self::extract_request_attributes( $attr_override );
		$variation = self::resolve_variation_from_attributes( $product, $attrs );
		if ( ! $variation ) {
			return $markup;
		}

		$price    = wc_get_price_to_display( $variation );
		$currency = get_woocommerce_currency();
		$avail    = 'in_stock' === Feed_Generator::map_stock_status( $variation->get_stock_status() )
			? 'https://schema.org/InStock'
			: ( 'backorder' === Feed_Generator::map_stock_status( $variation->get_stock_status() ) ? 'https://schema.org/BackOrder' : 'https://schema.org/OutOfStock' );
		$sku      = trim( (string) $variation->get_sku() );
		$raw_gtin = Product_Fields::resolve_raw_gtin( $variation, $product );
		$gtin     = Gtin::is_valid( $raw_gtin ) ? $raw_gtin : '';
		$var_url  = (string) $variation->get_permalink();

		if ( '' !== $sku ) {
			$markup['sku'] = $sku;
		}
		if ( '' !== $gtin ) {
			$markup[ self::gtin_schema_key( $gtin ) ] = $gtin;
			$markup['gtin']                           = $gtin;
		}
		if ( '' !== $var_url ) {
			$markup['url'] = $var_url;
		}
		if ( is_numeric( $price ) && (float) $price > 0 ) {
			$formatted_price  = number_format( (float) $price, 2, '.', '' );
			$markup['offers'] = array(
				array(
					'@type'         => 'Offer',
					'price'         => $formatted_price,
					'priceCurrency' => $currency,
					'availability'  => $avail,
					'url'           => '' !== $var_url ? $var_url : ( isset( $markup['url'] ) ? $markup['url'] : '' ),
				),
			);
		}

		return $markup;
	}

	/**
	 * Filter WooCommerce individual Offer schema array when variation query params are present.
	 *
	 * @param array       $markup        Offer schema markup.
	 * @param \WC_Product $product       Product object.
	 * @param array|null  $attr_override Optional attributes override for unit tests.
	 * @param bool        $force_enable  Optional override for unit tests.
	 * @return array
	 */
	public static function filter_product_offer( $markup, $product, $attr_override = null, $force_enable = false ) {
		if ( ! is_array( $markup ) ) {
			return $markup;
		}
		$settings = Settings::get();
		if ( ! $force_enable && 'yes' !== $settings['fix_variation_jsonld'] ) {
			return $markup;
		}

		$attrs     = self::extract_request_attributes( $attr_override );
		$variation = self::resolve_variation_from_attributes( $product, $attrs );
		if ( ! $variation ) {
			return $markup;
		}

		$price = wc_get_price_to_display( $variation );
		if ( is_numeric( $price ) && (float) $price > 0 ) {
			$formatted               = number_format( (float) $price, 2, '.', '' );
			$markup['@type']         = 'Offer';
			$markup['price']         = $formatted;
			$markup['priceCurrency'] = get_woocommerce_currency();
			unset( $markup['lowPrice'], $markup['highPrice'], $markup['offerCount'] );
		}
		$status                 = Feed_Generator::map_stock_status( $variation->get_stock_status() );
		$markup['availability'] = 'in_stock' === $status
			? 'https://schema.org/InStock'
			: ( 'backorder' === $status ? 'https://schema.org/BackOrder' : 'https://schema.org/OutOfStock' );

		return $markup;
	}
}
