<?php
/**
 * Product and variation GMC metadata fields and fallback resolution.
 *
 * @package FeedMint
 */

namespace FeedMint;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Product_Fields {

	const META_GTIN            = '_feedmint_gtin';
	const META_MPN             = '_feedmint_mpn';
	const META_BRAND           = '_feedmint_brand';
	const META_CONDITION       = '_feedmint_condition';
	const META_GOOGLE_CATEGORY = '_feedmint_google_category';
	const META_VIDEO_LINK      = '_feedmint_video_link';
	const META_CUSTOM_LABEL_0  = '_feedmint_custom_label_0';
	const META_EXCLUDE         = '_feedmint_exclude';

	/**
	 * Register WooCommerce product editor and variation hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_product_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_meta' ), 10, 1 );

		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation_meta' ), 10, 2 );
	}

	/**
	 * Add FeedMint GMC tab to WooCommerce product data metabox.
	 *
	 * @param array $tabs Existing tabs.
	 * @return array
	 */
	public static function add_product_tab( $tabs ) {
		$tabs['feedmint_gmc'] = array(
			'label'    => __( 'FeedMint GMC', 'feedmint-for-woocommerce' ),
			'target'   => 'feedmint_gmc_product_data',
			'class'    => array( 'show_if_simple', 'show_if_variable' ),
			'priority' => 65,
		);
		return $tabs;
	}

	/**
	 * Render product-level GMC fields.
	 */
	public static function render_product_panel() {
		global $post;
		if ( ! $post || ! isset( $post->ID ) ) {
			return;
		}
		$post_id = (int) $post->ID;

		echo '<div id="feedmint_gmc_product_data" class="panel woocommerce_options_panel">';
		wp_nonce_field( 'feedmint_save_product_meta', '_feedmint_product_nonce' );

		echo '<div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'          => self::META_GTIN,
				'label'       => __( 'GTIN / UPC / EAN', 'feedmint-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'Validated with GS1 mod-10 check digit (8, 12, 13, or 14 digits). Falls back to WooCommerce 9.2+ global unique ID when empty.', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_GTIN, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_MPN,
				'label'       => __( 'MPN', 'feedmint-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'Manufacturer Part Number. Falls back to SKU when enabled in FeedMint settings.', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_MPN, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_BRAND,
				'label'       => __( 'Brand', 'feedmint-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'Falls back to WooCommerce product_brand taxonomy term, then store default brand.', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_BRAND, true ),
			)
		);

		woocommerce_wp_select(
			array(
				'id'          => self::META_CONDITION,
				'label'       => __( 'Condition', 'feedmint-for-woocommerce' ),
				'options'     => array(
					''            => __( 'Use store default', 'feedmint-for-woocommerce' ),
					'new'         => __( 'New', 'feedmint-for-woocommerce' ),
					'refurbished' => __( 'Refurbished', 'feedmint-for-woocommerce' ),
					'used'        => __( 'Used', 'feedmint-for-woocommerce' ),
				),
				'value'       => get_post_meta( $post_id, self::META_CONDITION, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::META_GOOGLE_CATEGORY,
				'label'             => __( 'Google Product Category', 'feedmint-for-woocommerce' ),
				'desc_tip'          => true,
				'description'       => __( 'Overrides category mapping and store default Google Product Category.', 'feedmint-for-woocommerce' ),
				'value'             => get_post_meta( $post_id, self::META_GOOGLE_CATEGORY, true ),
				'custom_attributes' => array(
					'list' => 'feedmint_product_taxonomy_list',
				),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_VIDEO_LINK,
				'label'       => __( 'Video Link (g:video_link)', 'feedmint-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'Optional public URL to a product video.', 'feedmint-for-woocommerce' ),
				'type'        => 'url',
				'value'       => get_post_meta( $post_id, self::META_VIDEO_LINK, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_CUSTOM_LABEL_0,
				'label'       => __( 'Custom Label 0', 'feedmint-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'Optional g:custom_label_0 value for Google Shopping campaign grouping.', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_CUSTOM_LABEL_0, true ),
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => self::META_EXCLUDE,
				'label'       => __( 'Exclude from FeedMint XML', 'feedmint-for-woocommerce' ),
				'description' => __( 'Omit this product (and its variations) from the Google Shopping feed.', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_EXCLUDE, true ),
			)
		);
		echo '</div>';

		$taxonomy = Settings::get_bundled_taxonomy();
		if ( ! empty( $taxonomy ) ) {
			echo '<datalist id="feedmint_product_taxonomy_list">';
			foreach ( $taxonomy as $term ) {
				echo '<option value="' . esc_attr( $term ) . '"></option>';
			}
			echo '</datalist>';
		}

		echo '</div>';
	}

	/**
	 * Save product-level GMC fields.
	 *
	 * @param int $post_id Product ID.
	 */
	public static function save_product_meta( $post_id ) {
		if ( ! isset( $_POST['_feedmint_product_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['_feedmint_product_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'feedmint_save_product_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$raw_gtin = isset( $_POST[ self::META_GTIN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_GTIN ] ) ) : '';
		update_post_meta( $post_id, self::META_GTIN, Gtin::sanitize( $raw_gtin ) );

		$mpn = isset( $_POST[ self::META_MPN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_MPN ] ) ) : '';
		update_post_meta( $post_id, self::META_MPN, $mpn );

		$brand = isset( $_POST[ self::META_BRAND ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_BRAND ] ) ) : '';
		update_post_meta( $post_id, self::META_BRAND, $brand );

		$condition = isset( $_POST[ self::META_CONDITION ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_CONDITION ] ) ) : '';
		if ( '' !== $condition && ! in_array( $condition, Settings::VALID_CONDITIONS, true ) ) {
			$condition = '';
		}
		update_post_meta( $post_id, self::META_CONDITION, $condition );

		$gcat = isset( $_POST[ self::META_GOOGLE_CATEGORY ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_GOOGLE_CATEGORY ] ) ) : '';
		update_post_meta( $post_id, self::META_GOOGLE_CATEGORY, $gcat );

		$video = isset( $_POST[ self::META_VIDEO_LINK ] ) ? esc_url_raw( wp_unslash( $_POST[ self::META_VIDEO_LINK ] ) ) : '';
		update_post_meta( $post_id, self::META_VIDEO_LINK, $video );

		$label0 = isset( $_POST[ self::META_CUSTOM_LABEL_0 ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_CUSTOM_LABEL_0 ] ) ) : '';
		update_post_meta( $post_id, self::META_CUSTOM_LABEL_0, substr( $label0, 0, 100 ) );

		$exclude = isset( $_POST[ self::META_EXCLUDE ] ) ? 'yes' : 'no';
		update_post_meta( $post_id, self::META_EXCLUDE, $exclude );
	}

	/**
	 * Render variation-level GMC fields.
	 *
	 * @param int      $loop           Variation loop index.
	 * @param array    $variation_data Variation meta.
	 * @param \WP_Post $variation      Variation post object.
	 */
	public static function render_variation_fields( $loop, $variation_data, $variation ) {
		if ( ! $variation || ! isset( $variation->ID ) ) {
			return;
		}
		$variation_id = (int) $variation->ID;
		$loop_index   = (int) $loop;

		echo '<div class="feedmint-variation-fields">';
		echo '<p><strong>' . esc_html__( 'FeedMint GMC Fields', 'feedmint-for-woocommerce' ) . '</strong></p>';
		wp_nonce_field( 'feedmint_save_variation_meta_' . $variation_id, '_feedmint_variation_nonce[' . $loop_index . ']' );

		woocommerce_wp_text_input(
			array(
				'id'            => self::META_GTIN . '_' . $loop_index,
				'name'          => self::META_GTIN . '[' . $loop_index . ']',
				'label'         => __( 'GTIN / UPC / EAN', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_GTIN, true ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => self::META_MPN . '_' . $loop_index,
				'name'          => self::META_MPN . '[' . $loop_index . ']',
				'label'         => __( 'MPN', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_MPN, true ),
				'wrapper_class' => 'form-row form-row-last',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => self::META_BRAND . '_' . $loop_index,
				'name'          => self::META_BRAND . '[' . $loop_index . ']',
				'label'         => __( 'Brand Override', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_BRAND, true ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);

		woocommerce_wp_select(
			array(
				'id'            => self::META_CONDITION . '_' . $loop_index,
				'name'          => self::META_CONDITION . '[' . $loop_index . ']',
				'label'         => __( 'Condition', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_CONDITION, true ),
				'options'       => array(
					''            => __( 'Inherit parent / default', 'feedmint-for-woocommerce' ),
					'new'         => __( 'New', 'feedmint-for-woocommerce' ),
					'refurbished' => __( 'Refurbished', 'feedmint-for-woocommerce' ),
					'used'        => __( 'Used', 'feedmint-for-woocommerce' ),
				),
				'wrapper_class' => 'form-row form-row-last',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => self::META_GOOGLE_CATEGORY . '_' . $loop_index,
				'name'          => self::META_GOOGLE_CATEGORY . '[' . $loop_index . ']',
				'label'         => __( 'Google Product Category Override', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_GOOGLE_CATEGORY, true ),
				'wrapper_class' => 'form-row form-row-full',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => self::META_VIDEO_LINK . '_' . $loop_index,
				'name'          => self::META_VIDEO_LINK . '[' . $loop_index . ']',
				'label'         => __( 'Video Link (g:video_link)', 'feedmint-for-woocommerce' ),
				'type'          => 'url',
				'value'         => get_post_meta( $variation_id, self::META_VIDEO_LINK, true ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => self::META_CUSTOM_LABEL_0 . '_' . $loop_index,
				'name'          => self::META_CUSTOM_LABEL_0 . '[' . $loop_index . ']',
				'label'         => __( 'Custom Label 0', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_CUSTOM_LABEL_0, true ),
				'wrapper_class' => 'form-row form-row-last',
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'            => self::META_EXCLUDE . '_' . $loop_index,
				'name'          => self::META_EXCLUDE . '[' . $loop_index . ']',
				'label'         => __( 'Exclude variation from FeedMint XML', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_EXCLUDE, true ),
				'wrapper_class' => 'form-row form-row-full',
			)
		);
		echo '</div>';
	}

	/**
	 * Save variation-level GMC fields.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $loop         Loop index.
	 */
	public static function save_variation_meta( $variation_id, $loop ) {
		if ( ! isset( $_POST['_feedmint_variation_nonce'][ $loop ] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['_feedmint_variation_nonce'][ $loop ] ) );
		if ( ! wp_verify_nonce( $nonce, 'feedmint_save_variation_meta_' . $variation_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $variation_id ) ) {
			return;
		}

		$raw_gtin = isset( $_POST[ self::META_GTIN ][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_GTIN ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_GTIN, Gtin::sanitize( $raw_gtin ) );

		$mpn = isset( $_POST[ self::META_MPN ][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_MPN ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_MPN, $mpn );

		$brand = isset( $_POST[ self::META_BRAND ][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_BRAND ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_BRAND, $brand );

		$condition = isset( $_POST[ self::META_CONDITION ][ $loop ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_CONDITION ][ $loop ] ) ) : '';
		if ( '' !== $condition && ! in_array( $condition, Settings::VALID_CONDITIONS, true ) ) {
			$condition = '';
		}
		update_post_meta( $variation_id, self::META_CONDITION, $condition );

		$gcat = isset( $_POST[ self::META_GOOGLE_CATEGORY ][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_GOOGLE_CATEGORY ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_GOOGLE_CATEGORY, $gcat );

		$video = isset( $_POST[ self::META_VIDEO_LINK ][ $loop ] ) ? esc_url_raw( wp_unslash( $_POST[ self::META_VIDEO_LINK ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_VIDEO_LINK, $video );

		$label0 = isset( $_POST[ self::META_CUSTOM_LABEL_0 ][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_CUSTOM_LABEL_0 ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_CUSTOM_LABEL_0, substr( $label0, 0, 100 ) );

		$exclude = isset( $_POST[ self::META_EXCLUDE ][ $loop ] ) ? 'yes' : 'no';
		update_post_meta( $variation_id, self::META_EXCLUDE, $exclude );
	}

	/**
	 * Check whether a product or variation is excluded from the feed.
	 *
	 * @param \WC_Product      $product Product or variation object.
	 * @param \WC_Product|null $parent  Parent variable product if applicable.
	 * @return bool
	 */
	public static function is_excluded( $product, $parent = null ) {
		if ( 'yes' === get_post_meta( $product->get_id(), self::META_EXCLUDE, true ) ) {
			return true;
		}
		if ( $parent && 'yes' === get_post_meta( $parent->get_id(), self::META_EXCLUDE, true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Resolve raw GTIN (before GS1 check) with WC 9.2+ _global_unique_id fallback.
	 *
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent product.
	 * @return string
	 */
	public static function resolve_raw_gtin( $product, $parent = null ) {
		$val = Gtin::sanitize( (string) get_post_meta( $product->get_id(), self::META_GTIN, true ) );
		if ( '' !== $val ) {
			return $val;
		}

		// WC 9.2+ native global_unique_id field.
		if ( method_exists( $product, 'get_global_unique_id' ) ) {
			$native = Gtin::sanitize( (string) $product->get_global_unique_id() );
			if ( '' !== $native ) {
				return $native;
			}
		}
		$meta_uid = Gtin::sanitize( (string) get_post_meta( $product->get_id(), '_global_unique_id', true ) );
		if ( '' !== $meta_uid ) {
			return $meta_uid;
		}

		if ( $parent ) {
			$parent_val = Gtin::sanitize( (string) get_post_meta( $parent->get_id(), self::META_GTIN, true ) );
			if ( '' !== $parent_val ) {
				return $parent_val;
			}
			if ( method_exists( $parent, 'get_global_unique_id' ) ) {
				$parent_native = Gtin::sanitize( (string) $parent->get_global_unique_id() );
				if ( '' !== $parent_native ) {
					return $parent_native;
				}
			}
			$parent_uid = Gtin::sanitize( (string) get_post_meta( $parent->get_id(), '_global_unique_id', true ) );
			if ( '' !== $parent_uid ) {
				return $parent_uid;
			}
		}

		return '';
	}

	/**
	 * Resolve MPN with optional fallback to SKU.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent product.
	 * @param array            $settings Plugin settings.
	 * @return string
	 */
	public static function resolve_mpn( $product, $parent, $settings ) {
		$val = trim( (string) get_post_meta( $product->get_id(), self::META_MPN, true ) );
		if ( '' !== $val ) {
			return $val;
		}
		if ( $parent ) {
			$pval = trim( (string) get_post_meta( $parent->get_id(), self::META_MPN, true ) );
			if ( '' !== $pval ) {
				return $pval;
			}
		}
		if ( isset( $settings['mpn_fallback_sku'] ) && 'yes' === $settings['mpn_fallback_sku'] ) {
			$sku = trim( (string) $product->get_sku() );
			if ( '' !== $sku ) {
				return $sku;
			}
			if ( $parent ) {
				$psku = trim( (string) $parent->get_sku() );
				if ( '' !== $psku ) {
					return $psku;
				}
			}
		}
		return '';
	}

	/**
	 * Resolve Brand: product meta -> WC core product_brand taxonomy -> store default.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent product.
	 * @param array            $settings Plugin settings.
	 * @return string
	 */
	public static function resolve_brand( $product, $parent, $settings ) {
		$val = trim( (string) get_post_meta( $product->get_id(), self::META_BRAND, true ) );
		if ( '' !== $val ) {
			return $val;
		}
		if ( $parent ) {
			$pval = trim( (string) get_post_meta( $parent->get_id(), self::META_BRAND, true ) );
			if ( '' !== $pval ) {
				return $pval;
			}
		}

		$tax_target_id = $parent ? $parent->get_id() : $product->get_id();
		if ( taxonomy_exists( 'product_brand' ) ) {
			$terms = get_the_terms( $tax_target_id, 'product_brand' );
			if ( is_array( $terms ) && ! empty( $terms ) && isset( $terms[0]->name ) ) {
				$name = trim( (string) $terms[0]->name );
				if ( '' !== $name ) {
					return $name;
				}
			}
		}

		return isset( $settings['default_brand'] ) ? trim( (string) $settings['default_brand'] ) : '';
	}

	/**
	 * Resolve condition: variation -> parent -> store default.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent product.
	 * @param array            $settings Plugin settings.
	 * @return string
	 */
	public static function resolve_condition( $product, $parent, $settings ) {
		$val = trim( (string) get_post_meta( $product->get_id(), self::META_CONDITION, true ) );
		if ( in_array( $val, Settings::VALID_CONDITIONS, true ) ) {
			return $val;
		}
		if ( $parent ) {
			$pval = trim( (string) get_post_meta( $parent->get_id(), self::META_CONDITION, true ) );
			if ( in_array( $pval, Settings::VALID_CONDITIONS, true ) ) {
				return $pval;
			}
		}
		$default = isset( $settings['default_condition'] ) ? (string) $settings['default_condition'] : 'new';
		return in_array( $default, Settings::VALID_CONDITIONS, true ) ? $default : 'new';
	}

	/**
	 * Resolve Google Product Category: product override -> category map -> store default.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent product.
	 * @param array            $settings Plugin settings.
	 * @return string
	 */
	public static function resolve_google_category( $product, $parent, $settings ) {
		$val = trim( (string) get_post_meta( $product->get_id(), self::META_GOOGLE_CATEGORY, true ) );
		if ( '' !== $val ) {
			return $val;
		}
		if ( $parent ) {
			$pval = trim( (string) get_post_meta( $parent->get_id(), self::META_GOOGLE_CATEGORY, true ) );
			if ( '' !== $pval ) {
				return $pval;
			}
		}

		$cat_map = isset( $settings['category_map'] ) && is_array( $settings['category_map'] ) ? $settings['category_map'] : array();
		if ( ! empty( $cat_map ) ) {
			$cat_source_id = $parent ? $parent->get_id() : $product->get_id();
			$term_ids      = wc_get_product_term_ids( $cat_source_id, 'product_cat' );
			if ( is_array( $term_ids ) ) {
				foreach ( $term_ids as $tid ) {
					if ( isset( $cat_map[ $tid ] ) && '' !== trim( (string) $cat_map[ $tid ] ) ) {
						return trim( (string) $cat_map[ $tid ] );
					}
				}
			}
		}

		return isset( $settings['default_google_category'] ) ? trim( (string) $settings['default_google_category'] ) : '';
	}

	/**
	 * Resolve scalar optional meta with parent fallback.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent product.
	 * @param string           $meta_key Meta key.
	 * @return string
	 */
	public static function resolve_scalar_meta( $product, $parent, $meta_key ) {
		$val = trim( (string) get_post_meta( $product->get_id(), $meta_key, true ) );
		if ( '' !== $val ) {
			return $val;
		}
		if ( $parent ) {
			return trim( (string) get_post_meta( $parent->get_id(), $meta_key, true ) );
		}
		return '';
	}
}
