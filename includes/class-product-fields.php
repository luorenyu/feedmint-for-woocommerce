<?php
/**
 * Product and variation GMC metadata fields (incl. apparel & EU attrs) and fallback resolution.
 *
 * @package FeedMint
 */

namespace FeedMint;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Product_Fields {

	const META_GTIN                     = '_feedmint_gtin';
	const META_MPN                      = '_feedmint_mpn';
	const META_BRAND                    = '_feedmint_brand';
	const META_CONDITION                = '_feedmint_condition';
	const META_GOOGLE_CATEGORY          = '_feedmint_google_category';
	const META_PRODUCT_TYPE             = '_feedmint_product_type';
	const META_GENDER                   = '_feedmint_gender';
	const META_AGE_GROUP                = '_feedmint_age_group';
	const META_MATERIAL                 = '_feedmint_material';
	const META_PATTERN                  = '_feedmint_pattern';
	const META_UNIT_PRICING_MEASURE     = '_feedmint_unit_pricing_measure';
	const META_UNIT_PRICING_BASE        = '_feedmint_unit_pricing_base_measure';
	const META_MULTIPACK                = '_feedmint_multipack';
	const META_IS_BUNDLE                = '_feedmint_is_bundle';
	const META_VIDEO_LINK               = '_feedmint_video_link';
	const META_CUSTOM_LABEL_0           = '_feedmint_custom_label_0';
	const META_CUSTOM_LABEL_1           = '_feedmint_custom_label_1';
	const META_CUSTOM_LABEL_2           = '_feedmint_custom_label_2';
	const META_CUSTOM_LABEL_3           = '_feedmint_custom_label_3';
	const META_CUSTOM_LABEL_4           = '_feedmint_custom_label_4';
	const META_EXCLUDE                  = '_feedmint_exclude';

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
	 * Return custom label meta key array indexed 0..4.
	 *
	 * @return array
	 */
	public static function custom_label_keys() {
		return array(
			0 => self::META_CUSTOM_LABEL_0,
			1 => self::META_CUSTOM_LABEL_1,
			2 => self::META_CUSTOM_LABEL_2,
			3 => self::META_CUSTOM_LABEL_3,
			4 => self::META_CUSTOM_LABEL_4,
		);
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
			'class'    => array( 'show_if_simple', 'show_if_variable', 'show_if_grouped', 'show_if_bundle', 'show_if_composite' ),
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
				'id'      => self::META_CONDITION,
				'label'   => __( 'Condition', 'feedmint-for-woocommerce' ),
				'options' => array(
					''            => __( 'Use store default', 'feedmint-for-woocommerce' ),
					'new'         => __( 'New', 'feedmint-for-woocommerce' ),
					'refurbished' => __( 'Refurbished', 'feedmint-for-woocommerce' ),
					'used'        => __( 'Used', 'feedmint-for-woocommerce' ),
				),
				'value'   => get_post_meta( $post_id, self::META_CONDITION, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::META_GOOGLE_CATEGORY,
				'label'             => __( 'Google Product Category', 'feedmint-for-woocommerce' ),
				'desc_tip'          => true,
				'description'       => __( 'Search all 5,595 official Google Product Taxonomy entries. Overrides category mapping and store default.', 'feedmint-for-woocommerce' ),
				'value'             => get_post_meta( $post_id, self::META_GOOGLE_CATEGORY, true ),
				'class'             => 'feedmint-tax-input feedmint-tax-wide',
				'custom_attributes' => array(
					'data-feedmint-taxonomy-picker' => '1',
					'autocomplete'                  => 'off',
				),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_PRODUCT_TYPE,
				'label'       => __( 'Product Type (g:product_type)', 'feedmint-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'Optional override. Leave blank to auto-generate WooCommerce primary category breadcrumb (Parent > Child).', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_PRODUCT_TYPE, true ),
			)
		);
		echo '</div>';

		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'      => self::META_GENDER,
				'label'   => __( 'Gender (g:gender)', 'feedmint-for-woocommerce' ),
				'options' => array(
					''       => __( 'Use default / none', 'feedmint-for-woocommerce' ),
					'male'   => __( 'Male', 'feedmint-for-woocommerce' ),
					'female' => __( 'Female', 'feedmint-for-woocommerce' ),
					'unisex' => __( 'Unisex', 'feedmint-for-woocommerce' ),
				),
				'value'   => get_post_meta( $post_id, self::META_GENDER, true ),
			)
		);

		woocommerce_wp_select(
			array(
				'id'      => self::META_AGE_GROUP,
				'label'   => __( 'Age Group (g:age_group)', 'feedmint-for-woocommerce' ),
				'options' => array(
					''        => __( 'Use default / none', 'feedmint-for-woocommerce' ),
					'newborn' => __( 'Newborn', 'feedmint-for-woocommerce' ),
					'infant'  => __( 'Infant', 'feedmint-for-woocommerce' ),
					'toddler' => __( 'Toddler', 'feedmint-for-woocommerce' ),
					'kids'    => __( 'Kids', 'feedmint-for-woocommerce' ),
					'adult'   => __( 'Adult', 'feedmint-for-woocommerce' ),
				),
				'value'   => get_post_meta( $post_id, self::META_AGE_GROUP, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'    => self::META_MATERIAL,
				'label' => __( 'Material (g:material)', 'feedmint-for-woocommerce' ),
				'value' => get_post_meta( $post_id, self::META_MATERIAL, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'    => self::META_PATTERN,
				'label' => __( 'Pattern (g:pattern)', 'feedmint-for-woocommerce' ),
				'value' => get_post_meta( $post_id, self::META_PATTERN, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_UNIT_PRICING_MEASURE,
				'label'       => __( 'Unit Pricing Measure', 'feedmint-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'EU unit pricing, e.g. 750ml or 500g.', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_UNIT_PRICING_MEASURE, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_UNIT_PRICING_BASE,
				'label'       => __( 'Unit Pricing Base Measure', 'feedmint-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'EU unit pricing denominator, e.g. 100ml or 1kg.', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_UNIT_PRICING_BASE, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_MULTIPACK,
				'label'       => __( 'Multipack (g:multipack)', 'feedmint-for-woocommerce' ),
				'type'        => 'number',
				'value'       => get_post_meta( $post_id, self::META_MULTIPACK, true ),
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			)
		);

		woocommerce_wp_select(
			array(
				'id'      => self::META_IS_BUNDLE,
				'label'   => __( 'Is Bundle (g:is_bundle)', 'feedmint-for-woocommerce' ),
				'options' => array(
					''    => __( 'Auto (bundle/composite)', 'feedmint-for-woocommerce' ),
					'yes' => __( 'Yes', 'feedmint-for-woocommerce' ),
					'no'  => __( 'No', 'feedmint-for-woocommerce' ),
				),
				'value'   => get_post_meta( $post_id, self::META_IS_BUNDLE, true ),
			)
		);
		echo '</div>';

		echo '<div class="options_group">';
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

		foreach ( self::custom_label_keys() as $idx => $meta_key ) {
			woocommerce_wp_text_input(
				array(
					'id'    => $meta_key,
					'label' => sprintf(
						/* translators: %d: custom label index 0-4 */
						__( 'Custom Label %d', 'feedmint-for-woocommerce' ),
						$idx
					),
					'value' => get_post_meta( $post_id, $meta_key, true ),
				)
			);
		}

		woocommerce_wp_checkbox(
			array(
				'id'          => self::META_EXCLUDE,
				'label'       => __( 'Exclude from FeedMint Feeds', 'feedmint-for-woocommerce' ),
				'description' => __( 'Omit this product (and its variations) from all FeedMint feeds.', 'feedmint-for-woocommerce' ),
				'value'       => get_post_meta( $post_id, self::META_EXCLUDE, true ),
			)
		);
		echo '</div>';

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

		$ptype = isset( $_POST[ self::META_PRODUCT_TYPE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_PRODUCT_TYPE ] ) ) : '';
		update_post_meta( $post_id, self::META_PRODUCT_TYPE, substr( $ptype, 0, 250 ) );

		$gender = isset( $_POST[ self::META_GENDER ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_GENDER ] ) ) : '';
		update_post_meta( $post_id, self::META_GENDER, in_array( $gender, Settings::VALID_GENDERS, true ) ? $gender : '' );

		$age_group = isset( $_POST[ self::META_AGE_GROUP ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_AGE_GROUP ] ) ) : '';
		update_post_meta( $post_id, self::META_AGE_GROUP, in_array( $age_group, Settings::VALID_AGE_GROUPS, true ) ? $age_group : '' );

		$material = isset( $_POST[ self::META_MATERIAL ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_MATERIAL ] ) ) : '';
		update_post_meta( $post_id, self::META_MATERIAL, substr( $material, 0, 100 ) );

		$pattern = isset( $_POST[ self::META_PATTERN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_PATTERN ] ) ) : '';
		update_post_meta( $post_id, self::META_PATTERN, substr( $pattern, 0, 100 ) );

		$unit_m = isset( $_POST[ self::META_UNIT_PRICING_MEASURE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_UNIT_PRICING_MEASURE ] ) ) : '';
		update_post_meta( $post_id, self::META_UNIT_PRICING_MEASURE, substr( $unit_m, 0, 50 ) );

		$unit_b = isset( $_POST[ self::META_UNIT_PRICING_BASE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_UNIT_PRICING_BASE ] ) ) : '';
		update_post_meta( $post_id, self::META_UNIT_PRICING_BASE, substr( $unit_b, 0, 50 ) );

		$multipack = isset( $_POST[ self::META_MULTIPACK ] ) ? absint( wp_unslash( $_POST[ self::META_MULTIPACK ] ) ) : 0;
		update_post_meta( $post_id, self::META_MULTIPACK, $multipack > 0 ? (string) $multipack : '' );

		$is_bundle = isset( $_POST[ self::META_IS_BUNDLE ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_IS_BUNDLE ] ) ) : '';
		update_post_meta( $post_id, self::META_IS_BUNDLE, in_array( $is_bundle, array( 'yes', 'no' ), true ) ? $is_bundle : '' );

		$video = isset( $_POST[ self::META_VIDEO_LINK ] ) ? esc_url_raw( wp_unslash( $_POST[ self::META_VIDEO_LINK ] ) ) : '';
		update_post_meta( $post_id, self::META_VIDEO_LINK, $video );

		foreach ( self::custom_label_keys() as $meta_key ) {
			$lbl = isset( $_POST[ $meta_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $meta_key ] ) ) : '';
			update_post_meta( $post_id, $meta_key, substr( $lbl, 0, 100 ) );
		}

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

		woocommerce_wp_select(
			array(
				'id'            => self::META_GENDER . '_' . $loop_index,
				'name'          => self::META_GENDER . '[' . $loop_index . ']',
				'label'         => __( 'Gender', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_GENDER, true ),
				'options'       => array(
					''       => __( 'Inherit parent / default', 'feedmint-for-woocommerce' ),
					'male'   => __( 'Male', 'feedmint-for-woocommerce' ),
					'female' => __( 'Female', 'feedmint-for-woocommerce' ),
					'unisex' => __( 'Unisex', 'feedmint-for-woocommerce' ),
				),
				'wrapper_class' => 'form-row form-row-first',
			)
		);

		woocommerce_wp_select(
			array(
				'id'            => self::META_AGE_GROUP . '_' . $loop_index,
				'name'          => self::META_AGE_GROUP . '[' . $loop_index . ']',
				'label'         => __( 'Age Group', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_AGE_GROUP, true ),
				'options'       => array(
					''        => __( 'Inherit parent / default', 'feedmint-for-woocommerce' ),
					'newborn' => __( 'Newborn', 'feedmint-for-woocommerce' ),
					'infant'  => __( 'Infant', 'feedmint-for-woocommerce' ),
					'toddler' => __( 'Toddler', 'feedmint-for-woocommerce' ),
					'kids'    => __( 'Kids', 'feedmint-for-woocommerce' ),
					'adult'   => __( 'Adult', 'feedmint-for-woocommerce' ),
				),
				'wrapper_class' => 'form-row form-row-last',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => self::META_MATERIAL . '_' . $loop_index,
				'name'          => self::META_MATERIAL . '[' . $loop_index . ']',
				'label'         => __( 'Material', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_MATERIAL, true ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => self::META_PATTERN . '_' . $loop_index,
				'name'          => self::META_PATTERN . '[' . $loop_index . ']',
				'label'         => __( 'Pattern', 'feedmint-for-woocommerce' ),
				'value'         => get_post_meta( $variation_id, self::META_PATTERN, true ),
				'wrapper_class' => 'form-row form-row-last',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::META_GOOGLE_CATEGORY . '_' . $loop_index,
				'name'              => self::META_GOOGLE_CATEGORY . '[' . $loop_index . ']',
				'label'             => __( 'Google Product Category Override', 'feedmint-for-woocommerce' ),
				'value'             => get_post_meta( $variation_id, self::META_GOOGLE_CATEGORY, true ),
				'wrapper_class'     => 'form-row form-row-full',
				'class'             => 'feedmint-tax-input',
				'custom_attributes' => array(
					'data-feedmint-taxonomy-picker' => '1',
					'autocomplete'                  => 'off',
				),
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
				'label'         => __( 'Exclude variation from FeedMint feeds', 'feedmint-for-woocommerce' ),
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

		$gender = isset( $_POST[ self::META_GENDER ][ $loop ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_GENDER ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_GENDER, in_array( $gender, Settings::VALID_GENDERS, true ) ? $gender : '' );

		$age_group = isset( $_POST[ self::META_AGE_GROUP ][ $loop ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_AGE_GROUP ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_AGE_GROUP, in_array( $age_group, Settings::VALID_AGE_GROUPS, true ) ? $age_group : '' );

		$material = isset( $_POST[ self::META_MATERIAL ][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_MATERIAL ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_MATERIAL, substr( $material, 0, 100 ) );

		$pattern = isset( $_POST[ self::META_PATTERN ][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_PATTERN ][ $loop ] ) ) : '';
		update_post_meta( $variation_id, self::META_PATTERN, substr( $pattern, 0, 100 ) );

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
	 * Resolve g:gender with parent and global default fallback.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent product.
	 * @param array            $settings Settings.
	 * @return string
	 */
	public static function resolve_gender( $product, $parent, $settings ) {
		$val = sanitize_key( (string) self::resolve_scalar_meta( $product, $parent, self::META_GENDER ) );
		if ( in_array( $val, Settings::VALID_GENDERS, true ) ) {
			return $val;
		}
		$def = isset( $settings['default_gender'] ) ? sanitize_key( (string) $settings['default_gender'] ) : '';
		return in_array( $def, Settings::VALID_GENDERS, true ) ? $def : '';
	}

	/**
	 * Resolve g:age_group with parent and global default fallback.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent product.
	 * @param array            $settings Settings.
	 * @return string
	 */
	public static function resolve_age_group( $product, $parent, $settings ) {
		$val = sanitize_key( (string) self::resolve_scalar_meta( $product, $parent, self::META_AGE_GROUP ) );
		if ( in_array( $val, Settings::VALID_AGE_GROUPS, true ) ) {
			return $val;
		}
		$def = isset( $settings['default_age_group'] ) ? sanitize_key( (string) $settings['default_age_group'] ) : '';
		return in_array( $def, Settings::VALID_AGE_GROUPS, true ) ? $def : '';
	}

	/**
	 * Resolve g:product_type: explicit meta override -> WooCommerce primary category breadcrumb.
	 *
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent product.
	 * @return string
	 */
	public static function resolve_product_type( $product, $parent ) {
		$override = self::resolve_scalar_meta( $product, $parent, self::META_PRODUCT_TYPE );
		if ( '' !== $override ) {
			return $override;
		}
		$source_id = $parent ? (int) $parent->get_id() : (int) $product->get_id();
		$terms     = get_the_terms( $source_id, 'product_cat' );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return '';
		}
		// Pick deepest category term for richest breadcrumb.
		$best_term  = $terms[0];
		$best_depth = -1;
		foreach ( $terms as $term ) {
			if ( ! is_object( $term ) || ! isset( $term->term_id ) ) {
				continue;
			}
			$ancestors = get_ancestors( (int) $term->term_id, 'product_cat', 'taxonomy' );
			$depth     = is_array( $ancestors ) ? count( $ancestors ) : 0;
			if ( $depth > $best_depth ) {
				$best_depth = $depth;
				$best_term  = $term;
			}
		}
		$names     = array();
		$ancestors = get_ancestors( (int) $best_term->term_id, 'product_cat', 'taxonomy' );
		if ( is_array( $ancestors ) && ! empty( $ancestors ) ) {
			foreach ( array_reverse( $ancestors ) as $anc_id ) {
				$anc_term = get_term( (int) $anc_id, 'product_cat' );
				if ( $anc_term && isset( $anc_term->name ) ) {
					$names[] = (string) $anc_term->name;
				}
			}
		}
		if ( isset( $best_term->name ) ) {
			$names[] = (string) $best_term->name;
		}
		return implode( ' > ', array_filter( $names, 'strlen' ) );
	}

	/**
	 * Resolve g:custom_label_0..4 indexed array.
	 *
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent product.
	 * @return array
	 */
	public static function resolve_custom_labels( $product, $parent ) {
		$labels = array();
		foreach ( self::custom_label_keys() as $idx => $meta_key ) {
			$labels[ $idx ] = self::resolve_scalar_meta( $product, $parent, $meta_key );
		}
		return $labels;
	}

	/**
	 * Resolve g:is_bundle ('yes', 'no', or '') with auto-yes for bundle/composite products.
	 *
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent product.
	 * @return string
	 */
	public static function resolve_is_bundle( $product, $parent ) {
		$meta = sanitize_key( (string) self::resolve_scalar_meta( $product, $parent, self::META_IS_BUNDLE ) );
		if ( 'yes' === $meta || 'no' === $meta ) {
			return $meta;
		}
		$target = $parent ? $parent : $product;
		if ( is_object( $target ) && method_exists( $target, 'get_type' ) ) {
			$type = (string) $target->get_type();
			if ( in_array( $type, array( 'bundle', 'composite' ), true ) ) {
				return 'yes';
			}
		}
		return '';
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
