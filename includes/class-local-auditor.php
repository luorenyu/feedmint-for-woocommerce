<?php
/**
 * Local static GMC pre-flight auditor with bounded wp_options storage.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Local_Auditor {

	const OPTION_KEY        = 'feedvane_last_audit';
	const IN_PROGRESS_KEY   = 'feedvane_audit_in_progress';
	const MAX_STORED_ISSUES = 500;
	const VALID_AVAIL       = array( 'in_stock', 'out_of_stock', 'preorder', 'backorder' );

	/**
	 * Promotional keywords forbidden inside Google Shopping titles.
	 *
	 * @return array
	 */
	private static function promo_patterns() {
		return array(
			'free shipping',
			'50% off',
			'sale now',
			'buy now',
			'limited time',
			'best price',
			'discount',
			'coupon',
			'clearance',
		);
	}

	/**
	 * Initialize an empty in-progress accumulator before batch 0.
	 *
	 * @return array
	 */
	public static function start_run() {
		$state = array(
			'checked'         => 0,
			'score_sum'       => 0.0,
			'critical_skus'   => 0,
			'warning_skus'    => 0,
			'clean_skus'      => 0,
			'critical_count'  => 0,
			'warning_count'   => 0,
			'truncated'       => false,
			'issues'          => array(),
			'generated_at'    => gmdate( 'c' ),
		);
		update_option( self::IN_PROGRESS_KEY, $state, 'no' );
		return $state;
	}

	/**
	 * Audit one normalized feed item array and record issues into the accumulator.
	 *
	 * @param array $item  Normalized item data.
	 * @param array $state Accumulator passed by reference.
	 */
	public static function audit_item( $item, &$state ) {
		$findings = self::evaluate_item( $item );
		$has_crit = false;
		$has_warn = false;

		foreach ( $findings as $finding ) {
			if ( 'critical' === $finding['severity'] ) {
				$has_crit = true;
				$state['critical_count']++;
			} else {
				$has_warn = true;
				$state['warning_count']++;
			}

			if ( count( $state['issues'] ) < self::MAX_STORED_ISSUES ) {
				$state['issues'][] = array(
					'product_id' => isset( $item['edit_id'] ) ? (int) $item['edit_id'] : 0,
					'item_id'    => isset( $item['id'] ) ? (string) $item['id'] : '',
					'title'      => isset( $item['title'] ) ? substr( (string) $item['title'], 0, 100 ) : '',
					'severity'   => $finding['severity'],
					'code'       => $finding['code'],
					'message'    => $finding['message'],
					'hint'       => $finding['hint'],
				);
			} else {
				$state['truncated'] = true;
			}
		}

		$state['checked']++;
		if ( $has_crit ) {
			$state['critical_skus']++;
			// 0.0 credit for Critical SKU.
		} elseif ( $has_warn ) {
			$state['warning_skus']++;
			$state['score_sum'] += 0.7;
		} else {
			$state['clean_skus']++;
			$state['score_sum'] += 1.0;
		}
	}

	/**
	 * Evaluate static GMC rules for a single item.
	 *
	 * @param array $item Normalized item array.
	 * @return array List of finding arrays.
	 */
	public static function evaluate_item( $item ) {
		$findings = array();

		$title         = isset( $item['title'] ) ? (string) $item['title'] : '';
		$description   = isset( $item['description_raw'] ) ? (string) $item['description_raw'] : ( isset( $item['description'] ) ? (string) $item['description'] : '' );
		$link          = isset( $item['link'] ) ? (string) $item['link'] : '';
		$image_link    = isset( $item['image_link'] ) ? (string) $item['image_link'] : '';
		$raw_image     = isset( $item['image_link_original'] ) ? (string) $item['image_link_original'] : $image_link;
		$price         = isset( $item['price_num'] ) ? (float) $item['price_num'] : 0.0;
		$sale_price    = isset( $item['sale_price_num'] ) ? $item['sale_price_num'] : null;
		$currency      = isset( $item['currency'] ) ? trim( (string) $item['currency'] ) : '';
		$availability  = isset( $item['availability'] ) ? (string) $item['availability'] : '';
		$raw_gtin      = isset( $item['raw_gtin'] ) ? (string) $item['raw_gtin'] : '';
		$valid_gtin    = isset( $item['gtin'] ) ? (string) $item['gtin'] : '';
		$brand         = isset( $item['brand'] ) ? trim( (string) $item['brand'] ) : '';
		$mpn           = isset( $item['mpn'] ) ? trim( (string) $item['mpn'] ) : '';
		$id_exists     = isset( $item['identifier_exists'] ) ? (string) $item['identifier_exists'] : 'yes';
		$gcat          = isset( $item['google_product_category'] ) ? trim( (string) $item['google_product_category'] ) : '';

		// Critical checks.
		if ( '' === trim( $title ) || '' === trim( $link ) || 1 !== preg_match( '#^https?://#i', $link ) ) {
			$findings[] = array(
				'severity' => 'critical',
				'code'     => 'MISSING_TITLE_OR_LINK',
				'message'  => __( 'Missing product title or valid http(s) permalink.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Ensure the product is published with a title and valid permalink.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( $price <= 0 ) {
			$findings[] = array(
				'severity' => 'critical',
				'code'     => 'MISSING_PRICE',
				'message'  => __( 'Product price is missing or zero.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Set a regular price greater than 0.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( '' === $currency || 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$findings[] = array(
				'severity' => 'critical',
				'code'     => 'MISSING_CURRENCY',
				'message'  => __( 'Store currency code is missing or invalid ISO-4217.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Verify WooCommerce Currency in General settings.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( '' === trim( $image_link ) || 1 !== preg_match( '#^https?://#i', $image_link ) ) {
			$findings[] = array(
				'severity' => 'critical',
				'code'     => 'MISSING_IMAGE',
				'message'  => __( 'Product image URL is missing or invalid.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Add a featured product image (or variation image).', 'feedvane-for-woocommerce' ),
			);
		}

		if ( '' !== $raw_gtin && ! Gtin::is_valid( $raw_gtin ) ) {
			$findings[] = array(
				'severity' => 'critical',
				'code'     => 'INVALID_GTIN',
				'message'  => sprintf(
					/* translators: %s: raw GTIN string */
					__( 'Invalid GS1 GTIN check digit: %s', 'feedvane-for-woocommerce' ),
					$raw_gtin
				),
				'hint'     => __( 'Correct the barcode to a valid GTIN-8/12/13/14 or clear it if custom-made.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( ! Gtin::identifier_exists( $valid_gtin, $brand, $mpn ) && 'no' !== $id_exists ) {
			$findings[] = array(
				'severity' => 'critical',
				'code'     => 'MISSING_IDENTIFIER_EXISTS',
				'message'  => __( 'Missing GTIN (or brand+MPN) without identifier_exists=no.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Add a valid GTIN, provide both brand and MPN, or let FeedVane emit identifier_exists=no.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( null !== $sale_price && $sale_price > 0 && $price > 0 && (float) $sale_price >= $price ) {
			$findings[] = array(
				'severity' => 'critical',
				'code'     => 'SALE_PRICE_INVALID',
				'message'  => __( 'Sale price must be lower than regular price.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Lower the sale price or remove the invalid sale price.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( ! in_array( $availability, self::VALID_AVAIL, true ) ) {
			$findings[] = array(
				'severity' => 'critical',
				'code'     => 'INVALID_AVAILABILITY',
				'message'  => __( 'Availability value is not a valid GMC enum.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Use in_stock, out_of_stock, preorder, or backorder.', 'feedvane-for-woocommerce' ),
			);
		}

		// Warning checks.
		$title_len = function_exists( 'mb_strlen' ) ? mb_strlen( trim( $title ) ) : strlen( trim( $title ) );
		if ( '' !== trim( $title ) && $title_len < 15 ) {
			$findings[] = array(
				'severity' => 'warning',
				'code'     => 'SHORT_TITLE',
				'message'  => __( 'Title is shorter than 15 characters.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Include brand, product type, and key attributes in the title.', 'feedvane-for-woocommerce' ),
			);
		}

		$letters_only = preg_replace( '/[^A-Za-z]/', '', $title );
		if ( is_string( $letters_only ) && strlen( $letters_only ) >= 10 && $letters_only === strtoupper( $letters_only ) ) {
			$findings[] = array(
				'severity' => 'warning',
				'code'     => 'ALL_CAPS_TITLE',
				'message'  => __( 'Title appears to be ALL CAPS.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Use normal title or sentence casing to comply with GMC editorial policy.', 'feedvane-for-woocommerce' ),
			);
		}

		$lower_title = strtolower( $title );
		foreach ( self::promo_patterns() as $phrase ) {
			if ( false !== strpos( $lower_title, $phrase ) ) {
				$findings[] = array(
					'severity' => 'warning',
					'code'     => 'PROMO_TEXT_IN_TITLE',
					'message'  => sprintf(
						/* translators: %s: promotional phrase */
						__( 'Title contains promotional text: "%s".', 'feedvane-for-woocommerce' ),
						$phrase
					),
					'hint'     => __( 'Remove pricing/shipping claims from product titles.', 'feedvane-for-woocommerce' ),
				);
				break;
			}
		}

		if ( 1 === preg_match( '/\[[a-zA-Z_][a-zA-Z0-9_\-]{1,30}(?:\s[^\]]*)?\]/', $description ) ) {
			$findings[] = array(
				'severity' => 'warning',
				'code'     => 'SHORTCODE_RESIDUAL',
				'message'  => __( 'Description contains unresolved [shortcode] markup.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Replace raw page-builder shortcodes with plain descriptive text.', 'feedvane-for-woocommerce' ),
			);
		}

		$clean_desc     = trim( wp_strip_all_tags( strip_shortcodes( $description ) ) );
		$clean_desc_len = function_exists( 'mb_strlen' ) ? mb_strlen( $clean_desc ) : strlen( $clean_desc );
		if ( $clean_desc_len < 50 ) {
			$findings[] = array(
				'severity' => 'warning',
				'code'     => 'SHORT_DESCRIPTION',
				'message'  => __( 'Description is shorter than 50 characters.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Add at least 1-2 sentences describing material, size, and use case.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( '' !== $raw_image ) {
			$lower_img = strtolower( $raw_image );
			if (
				false !== strpos( $lower_img, '?ver=' ) ||
				false !== strpos( $lower_img, '&ver=' ) ||
				false !== strpos( $lower_img, 'localhost' ) ||
				false !== strpos( $lower_img, '127.0.0.1' ) ||
				1 === preg_match( '#^https?://[^/]*(staging|dev\.|\.local\b)#i', $raw_image )
			) {
				$findings[] = array(
					'severity' => 'warning',
					'code'     => 'IMAGE_QUERY_OR_STAGING',
					'message'  => __( 'Source image URL contains ?ver= query string or staging/localhost host.', 'feedvane-for-woocommerce' ),
					'hint'     => __( 'Ensure images point to clean public production URLs (FeedVane strips same-host ?ver= automatically).', 'feedvane-for-woocommerce' ),
				);
			}
		}

		if ( '' === $gcat ) {
			$findings[] = array(
				'severity' => 'warning',
				'code'     => 'MISSING_GOOGLE_CATEGORY',
				'message'  => __( 'Missing Google Product Category.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Set a default category or map your WooCommerce categories in Feed Setup.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( '' === $brand ) {
			$findings[] = array(
				'severity' => 'warning',
				'code'     => 'MISSING_BRAND',
				'message'  => __( 'Missing brand attribute.', 'feedvane-for-woocommerce' ),
				'hint'     => __( 'Set _feedvane_brand, assign a product_brand term, or configure a default store brand.', 'feedvane-for-woocommerce' ),
			);
		}

		if ( '' !== $gcat && Taxonomy::is_apparel_category( $gcat ) ) {
			$missing_apparel = array();
			if ( '' === trim( (string) ( isset( $item['gender'] ) ? $item['gender'] : '' ) ) ) {
				$missing_apparel[] = 'gender';
			}
			if ( '' === trim( (string) ( isset( $item['age_group'] ) ? $item['age_group'] : '' ) ) ) {
				$missing_apparel[] = 'age_group';
			}
			if ( '' === trim( (string) ( isset( $item['color'] ) ? $item['color'] : '' ) ) ) {
				$missing_apparel[] = 'color';
			}
			if ( '' === trim( (string) ( isset( $item['size'] ) ? $item['size'] : '' ) ) ) {
				$missing_apparel[] = 'size';
			}
			if ( ! empty( $missing_apparel ) ) {
				$findings[] = array(
					'severity' => 'warning',
					'code'     => 'APPAREL_MISSING_REQUIRED_ATTR',
					'message'  => sprintf(
						/* translators: %s: comma-separated missing apparel attribute names */
						__( 'Apparel product is missing recommended GMC attribute(s): %s.', 'feedvane-for-woocommerce' ),
						implode( ', ', $missing_apparel )
					),
					'hint'     => __( 'Fill Gender, Age Group, Color, and Size in Bulk Fixer or the product editor to prevent Apparel disapprovals.', 'feedvane-for-woocommerce' ),
				);
			}
		}

		return $findings;
	}

	/**
	 * Finalize the in-progress accumulator and persist feedvane_last_audit.
	 *
	 * @param array $state Final accumulator state.
	 * @return array Saved report.
	 */
	public static function finalize_run( $state ) {
		$checked = isset( $state['checked'] ) ? (int) $state['checked'] : 0;
		$score   = $checked > 0 ? (int) round( ( (float) $state['score_sum'] / $checked ) * 100 ) : 100;
		$score   = max( 0, min( 100, $score ) );

		$report = array(
			'score'          => $score,
			'checked'        => $checked,
			'clean_skus'     => isset( $state['clean_skus'] ) ? (int) $state['clean_skus'] : 0,
			'warning_skus'   => isset( $state['warning_skus'] ) ? (int) $state['warning_skus'] : 0,
			'critical_skus'  => isset( $state['critical_skus'] ) ? (int) $state['critical_skus'] : 0,
			'critical_count' => isset( $state['critical_count'] ) ? (int) $state['critical_count'] : 0,
			'warning_count'  => isset( $state['warning_count'] ) ? (int) $state['warning_count'] : 0,
			'truncated'      => ! empty( $state['truncated'] ),
			'max_stored'     => self::MAX_STORED_ISSUES,
			'issues'         => isset( $state['issues'] ) && is_array( $state['issues'] ) ? array_slice( $state['issues'], 0, self::MAX_STORED_ISSUES ) : array(),
			'generated_at'   => gmdate( 'c' ),
		);

		update_option( self::OPTION_KEY, $report, 'no' );
		delete_option( self::IN_PROGRESS_KEY );
		return $report;
	}

	/**
	 * Load the most recent local static pre-flight audit report.
	 *
	 * @return array|null
	 */
	public static function get_last_report() {
		$report = get_option( self::OPTION_KEY, null );
		return is_array( $report ) ? $report : null;
	}
}
