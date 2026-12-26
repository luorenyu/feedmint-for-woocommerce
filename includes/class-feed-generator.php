<?php
/**
 * Action Scheduler chunked atomic Google Shopping RSS 2.0 XML generator.
 *
 * @package FeedMint
 */

namespace FeedMint;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Feed_Generator {

	const BATCH_SIZE           = 100;
	const HOOK_BATCH           = 'feedmint_generate_feed_batch';
	const HOOK_SCHEDULED_START = 'feedmint_scheduled_feed_start';
	const ACTION_GROUP         = 'feedmint';
	const RUN_STATE_OPTION     = 'feedmint_run_state';
	const MAX_TITLE_LEN        = 150;
	const MAX_DESC_LEN         = 5000;
	const MAX_EXTRA_IMAGES     = 5;

	/**
	 * Active minimum product ID cursor for scoped posts_where filtering.
	 *
	 * @var int
	 */
	private static $cursor_min_id = 0;

	/**
	 * Register Action Scheduler hooks.
	 */
	public static function init() {
		add_action( self::HOOK_SCHEDULED_START, array( __CLASS__, 'start_async_build' ) );
		add_action( self::HOOK_BATCH, array( __CLASS__, 'process_batch' ), 10, 2 );
	}

	/**
	 * Scoped posts_where filter advancing ID-cursor pagination safely.
	 *
	 * @param string $where Existing WHERE clause.
	 * @return string
	 */
	public static function filter_posts_where_after_id( $where ) {
		global $wpdb;
		if ( self::$cursor_min_id > 0 && isset( $wpdb->posts ) ) {
			$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", self::$cursor_min_id );
		}
		return $where;
	}

	/**
	 * Sync recurring Action Scheduler job with saved schedule preference.
	 */
	public static function sync_recurring_schedule() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		as_unschedule_all_actions( self::HOOK_SCHEDULED_START, array(), self::ACTION_GROUP );

		$settings = Settings::get();
		if ( 'yes' !== $settings['feed_enabled'] || 'manual' === $settings['schedule'] ) {
			return;
		}

		$intervals = array(
			'hourly'     => HOUR_IN_SECONDS,
			'twicedaily' => 12 * HOUR_IN_SECONDS,
			'daily'      => DAY_IN_SECONDS,
		);
		$interval  = isset( $intervals[ $settings['schedule'] ] ) ? $intervals[ $settings['schedule'] ] : DAY_IN_SECONDS;

		as_schedule_recurring_action( time() + $interval, $interval, self::HOOK_SCHEDULED_START, array(), self::ACTION_GROUP );
	}

	/**
	 * Smart manual build trigger: synchronous for small catalogs (<= 100 published products),
	 * Action Scheduler background queue for larger catalogs when available.
	 *
	 * @return array Array containing mode ('sync'|'async') and result/state payload.
	 */
	public static function start_manual_build() {
		$counts    = wp_count_posts( 'product' );
		$published = ( is_object( $counts ) && isset( $counts->publish ) ) ? (int) $counts->publish : 0;

		if ( $published > self::BATCH_SIZE && function_exists( 'as_enqueue_async_action' ) ) {
			$state = self::start_async_build( true );
			return array(
				'mode'  => 'async',
				'state' => $state,
			);
		}

		$res = self::run_sync_build();
		return array(
			'mode'   => 'sync',
			'result' => $res,
		);
	}

	/**
	 * Start a new async Action Scheduler chunked build (falls back to sync if AS missing).
	 *
	 * @param bool $force Whether to run even when scheduled feed_enabled toggle is off.
	 * @return array Run state metadata.
	 */
	public static function start_async_build( $force = false ) {
		$settings = Settings::get();
		if ( ! $force && 'yes' !== $settings['feed_enabled'] ) {
			return array( 'status' => 'disabled' );
		}

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return self::run_sync_build();
		}

		$state = self::initialize_tmp_run();
		if ( 'error' === $state['status'] ) {
			return $state;
		}

		as_unschedule_all_actions( self::HOOK_BATCH, array(), self::ACTION_GROUP );
		as_enqueue_async_action( self::HOOK_BATCH, array( $state['run_id'], 0 ), self::ACTION_GROUP );
		Settings::add_log( 'info', 'Queued async XML build run ' . $state['run_id'] . '.' );

		return $state;
	}

	/**
	 * Execute a complete synchronous build (for CLI, tests, or small catalogs).
	 *
	 * @return array Final run state.
	 */
	public static function run_sync_build() {
		$state = self::initialize_tmp_run();
		if ( 'error' === $state['status'] ) {
			return $state;
		}

		$last_product_id = 0;
		$guard           = 0;
		while ( $guard < 5000 ) {
			$result = self::process_batch( $state['run_id'], $last_product_id, true );
			$guard++;
			if ( ! is_array( $result ) || 'running' !== $result['status'] ) {
				return is_array( $result ) ? $result : self::get_run_state();
			}
			$last_product_id = isset( $result['last_product_id'] ) ? (int) $result['last_product_id'] : 0;
		}

		return self::get_run_state();
	}

	/**
	 * Create temp file, write XML header and verification comment, seed run state.
	 *
	 * @return array
	 */
	public static function initialize_tmp_run() {
		Settings::ensure_uploads_dir();
		$live_path = Settings::get_feed_file_path();
		$run_id    = Settings::random_hex( 6 );
		$tmp_path  = $live_path . '.tmp.' . $run_id;

		$verify_token = Settings::get_effective_verify_token();
		$safe_token   = preg_replace( '/[^a-zA-Z0-9_\-]/', '', $verify_token );
		$store_name   = self::clean_xml_text( get_bloginfo( 'name' ), self::MAX_TITLE_LEN );
		$store_url    = self::clean_xml_text( home_url( '/' ), 500 );
		$store_desc   = self::clean_xml_text( get_bloginfo( 'description' ), 300 );

		$header  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$header .= '<!-- feedmint-verify:' . $safe_token . ' -->' . "\n";
		$header .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
		$header .= "<channel>\n";
		$header .= '<title>' . self::xml_escape( $store_name ) . "</title>\n";
		$header .= '<link>' . self::xml_escape( $store_url ) . "</link>\n";
		$header .= '<description>' . self::xml_escape( '' !== $store_desc ? $store_desc : 'Google Shopping product feed generated by FeedMint for WooCommerce' ) . "</description>\n";

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = @file_put_contents( $tmp_path, $header, LOCK_EX );
		if ( false === $written ) {
			$msg = 'Failed to create temporary feed file.';
			Settings::add_log( 'error', $msg );
			$error_state = array(
				'status'     => 'error',
				'run_id'     => $run_id,
				'error'      => $msg,
				'updated_at' => gmdate( 'c' ),
			);
			update_option( self::RUN_STATE_OPTION, $error_state, 'no' );
			return $error_state;
		}

		Local_Auditor::start_run();

		$state = array(
			'status'          => 'running',
			'run_id'          => $run_id,
			'tmp_path'        => $tmp_path,
			'live_path'       => $live_path,
			'last_product_id' => 0,
			'parent_count'    => 0,
			'item_count'      => 0,
			'started_at'      => gmdate( 'c' ),
			'updated_at'      => gmdate( 'c' ),
		);
		update_option( self::RUN_STATE_OPTION, $state, 'no' );
		return $state;
	}

	/**
	 * Process one batch of 100 parent products using stable ID-cursor pagination.
	 *
	 * @param string $run_id          Active run ID.
	 * @param int    $last_product_id Exclusive lower-bound product ID cursor (0 starts from beginning).
	 * @param bool   $sync            Whether running synchronously.
	 * @return array Updated run state.
	 */
	public static function process_batch( $run_id, $last_product_id = 0, $sync = false ) {
		$state = self::get_run_state();
		if ( empty( $state['run_id'] ) || $state['run_id'] !== $run_id || 'running' !== $state['status'] ) {
			return $state;
		}

		$tmp_path = isset( $state['tmp_path'] ) ? (string) $state['tmp_path'] : '';
		if ( '' === $tmp_path || ! file_exists( $tmp_path ) ) {
			return self::fail_run( $state, 'Temporary XML file disappeared before completion.' );
		}

		$settings    = Settings::get();
		$audit_state = get_option( Local_Auditor::IN_PROGRESS_KEY, array() );
		if ( ! is_array( $audit_state ) || ! isset( $audit_state['issues'] ) ) {
			$audit_state = Local_Auditor::start_run();
		}

		$cursor = max( 0, (int) $last_product_id );
		if ( 0 === $cursor && ! empty( $state['last_product_id'] ) ) {
			$cursor = (int) $state['last_product_id'];
		}

		// Do NOT pass 'visibility' => 'catalog' because wc_get_products excludes 'visible'.
		// Use scoped posts_where ID cursor so concurrent edits cannot shift batch pages.
		self::$cursor_min_id = $cursor;
		add_filter( 'posts_where', array( __CLASS__, 'filter_posts_where_after_id' ), 10, 1 );
		try {
			$products = wc_get_products(
				array(
					'status'           => 'publish',
					'type'             => array( 'simple', 'variable' ),
					'limit'            => self::BATCH_SIZE,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => false,
				)
			);
		} finally {
			remove_filter( 'posts_where', array( __CLASS__, 'filter_posts_where_after_id' ), 10 );
			self::$cursor_min_id = 0;
		}

		$chunk_xml = '';
		$emitted   = 0;
		$max_id    = $cursor;

		if ( is_array( $products ) && ! empty( $products ) ) {
			foreach ( $products as $product ) {
				if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
					continue;
				}
				$pid = (int) $product->get_id();
				if ( $pid > $max_id ) {
					$max_id = $pid;
				}

				if ( ! method_exists( $product, 'get_catalog_visibility' ) ) {
					continue;
				}
				if ( ! in_array( $product->get_catalog_visibility(), array( 'visible', 'catalog' ), true ) ) {
					continue;
				}
				if ( Product_Fields::is_excluded( $product ) ) {
					continue;
				}

				$items = self::build_items_for_product( $product, $settings );
				foreach ( $items as $item ) {
					$chunk_xml .= self::render_item_xml( $item );
					Local_Auditor::audit_item( $item, $audit_state );
					$emitted++;
				}
			}

			if ( '' !== $chunk_xml ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$appended = @file_put_contents( $tmp_path, $chunk_xml, FILE_APPEND | LOCK_EX );
				if ( false === $appended ) {
					return self::fail_run( $state, 'Failed appending XML batch to temporary file.' );
				}
			}

			update_option( Local_Auditor::IN_PROGRESS_KEY, $audit_state, 'no' );

			$batch_count              = count( $products );
			$state['parent_count']    = (int) $state['parent_count'] + $batch_count;
			$state['item_count']      = (int) $state['item_count'] + $emitted;
			$state['last_product_id'] = $max_id;
			$state['updated_at']      = gmdate( 'c' );

			if ( $batch_count === self::BATCH_SIZE && $max_id > $cursor ) {
				update_option( self::RUN_STATE_OPTION, $state, 'no' );
				if ( ! $sync && function_exists( 'as_enqueue_async_action' ) ) {
					as_enqueue_async_action( self::HOOK_BATCH, array( $run_id, $max_id ), self::ACTION_GROUP );
				}
				return $state;
			}
		}

		// Final batch reached: close XML, validate well-formedness, and atomic swap.
		$footer = "</channel>\n</rss>\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $tmp_path, $footer, FILE_APPEND | LOCK_EX ) ) {
			return self::fail_run( $state, 'Failed writing XML footer.' );
		}

		if ( ! self::validate_xml_file( $tmp_path ) ) {
			return self::fail_run( $state, 'Generated XML failed well-formedness verification; live feed kept intact.' );
		}

		$live_path = (string) $state['live_path'];
		if ( ! self::atomic_swap( $tmp_path, $live_path ) ) {
			return self::fail_run( $state, 'Atomic swap failed; previous live feed kept intact.' );
		}

		$audit_report = Local_Auditor::finalize_run( $audit_state );
		$file_size    = file_exists( $live_path ) ? (int) filesize( $live_path ) : 0;

		$done_state = array(
			'status'          => 'completed',
			'run_id'          => $run_id,
			'live_path'       => $live_path,
			'last_product_id' => $max_id,
			'parent_count'    => (int) $state['parent_count'],
			'item_count'      => (int) $state['item_count'],
			'file_size'       => $file_size,
			'score'           => isset( $audit_report['score'] ) ? (int) $audit_report['score'] : 100,
			'completed_at'    => gmdate( 'c' ),
			'updated_at'      => gmdate( 'c' ),
		);
		update_option( self::RUN_STATE_OPTION, $done_state, 'no' );
		Settings::add_log(
			'info',
			sprintf(
				'Completed feed build %s: %d items, %d bytes, score %d/100.',
				$run_id,
				$done_state['item_count'],
				$file_size,
				$done_state['score']
			)
		);
		return $done_state;
	}

	/**
	 * Build normalized feed item arrays for a simple or variable WooCommerce product.
	 *
	 * @param \WC_Product $product  Product object.
	 * @param array       $settings Plugin settings.
	 * @return array List of normalized items.
	 */
	public static function build_items_for_product( $product, $settings ) {
		$items = array();
		if ( $product->is_type( 'variable' ) ) {
			$children = $product->get_children();
			if ( ! is_array( $children ) ) {
				return $items;
			}
			foreach ( $children as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( ! $variation || ! is_object( $variation ) ) {
					continue;
				}
				if ( 'publish' !== $variation->get_status() ) {
					continue;
				}
				if ( Product_Fields::is_excluded( $variation, $product ) ) {
					continue;
				}
				$item = self::normalize_single_item( $variation, $product, $settings );
				if ( null !== $item ) {
					$items[] = $item;
				}
			}
			return $items;
		}

		$single = self::normalize_single_item( $product, null, $settings );
		if ( null !== $single ) {
			$items[] = $single;
		}
		return $items;
	}

	/**
	 * Normalize a single product or variation into an XML/audit data structure.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent variable product if variation.
	 * @param array            $settings Plugin settings.
	 * @return array|null Null if omitted by settings (e.g. exclude_out_of_stock).
	 */
	public static function normalize_single_item( $product, $parent, $settings ) {
		$availability = self::map_stock_status( $product->get_stock_status() );
		if ( isset( $settings['exclude_out_of_stock'] ) && 'yes' === $settings['exclude_out_of_stock'] && 'out_of_stock' === $availability ) {
			return null;
		}

		$currency = get_woocommerce_currency();
		$tax_reg  = $product->get_regular_price();
		$tax_sale = $product->get_sale_price();

		$price_display = ( '' !== $tax_reg ) ? wc_get_price_to_display( $product, array( 'price' => $tax_reg ) ) : wc_get_price_to_display( $product );
		$price_num     = is_numeric( $price_display ) ? round( (float) $price_display, 2 ) : 0.0;

		// Emit sale_price ONLY while product is actively on sale (never expired or future scheduled sales).
		$sale_num       = null;
		$effective_date = '';
		if ( $product->is_on_sale() && '' !== $tax_sale ) {
			$sale_display = wc_get_price_to_display( $product, array( 'price' => $tax_sale ) );
			if ( is_numeric( $sale_display ) ) {
				$candidate = round( (float) $sale_display, 2 );
				if ( $candidate > 0 && $candidate < $price_num ) {
					$sale_num = $candidate;
					$from     = $product->get_date_on_sale_from();
					$to       = $product->get_date_on_sale_to();
					if ( $from && $to ) {
						$effective_date = $from->date( 'c' ) . '/' . $to->date( 'c' );
					}
				}
			}
		}

		$raw_title = $product->get_name();
		if ( $parent && '' === trim( (string) $raw_title ) ) {
			$raw_title = $parent->get_name();
		}
		$title = self::clean_xml_text( $raw_title, self::MAX_TITLE_LEN );

		$raw_desc = $product->get_description();
		if ( '' === trim( (string) $raw_desc ) && $parent ) {
			$raw_desc = $parent->get_description();
		}
		if ( '' === trim( (string) $raw_desc ) ) {
			$raw_desc = $product->get_short_description();
		}
		if ( '' === trim( (string) $raw_desc ) && $parent ) {
			$raw_desc = $parent->get_short_description();
		}
		$description = self::clean_xml_text( $raw_desc, self::MAX_DESC_LEN );

		$link = (string) $product->get_permalink();

		$image_id = $product->get_image_id();
		if ( ! $image_id && $parent ) {
			$image_id = $parent->get_image_id();
		}
		$raw_image_url = $image_id ? (string) wp_get_attachment_image_url( $image_id, 'full' ) : '';
		$image_url     = self::strip_same_host_ver_query( $raw_image_url );

		// Up to 5 additional gallery images (deduplicated against main image).
		$gallery_ids = method_exists( $product, 'get_gallery_image_ids' ) ? $product->get_gallery_image_ids() : array();
		if ( empty( $gallery_ids ) && $parent && method_exists( $parent, 'get_gallery_image_ids' ) ) {
			$gallery_ids = $parent->get_gallery_image_ids();
		}
		$additional_images = array();
		$seen_images       = array();
		if ( '' !== $image_url ) {
			$seen_images[ $image_url ] = true;
		}
		if ( is_array( $gallery_ids ) ) {
			foreach ( $gallery_ids as $gid ) {
				if ( count( $additional_images ) >= self::MAX_EXTRA_IMAGES ) {
					break;
				}
				$g_url = wp_get_attachment_image_url( (int) $gid, 'full' );
				if ( ! $g_url ) {
					continue;
				}
				$clean_g_url = self::strip_same_host_ver_query( (string) $g_url );
				if ( '' !== $clean_g_url && ! isset( $seen_images[ $clean_g_url ] ) ) {
					$additional_images[]         = $clean_g_url;
					$seen_images[ $clean_g_url ] = true;
				}
			}
		}

		// Shipping weight formatted for GMC (normalize lbs -> lb).
		$raw_weight = method_exists( $product, 'get_weight' ) ? $product->get_weight() : '';
		if ( ( '' === $raw_weight || null === $raw_weight || (float) $raw_weight <= 0 ) && $parent && method_exists( $parent, 'get_weight' ) ) {
			$raw_weight = $parent->get_weight();
		}
		$shipping_weight = '';
		if ( is_numeric( $raw_weight ) && (float) $raw_weight > 0 ) {
			$unit = strtolower( (string) get_option( 'woocommerce_weight_unit', 'kg' ) );
			if ( 'lbs' === $unit ) {
				$unit = 'lb';
			}
			if ( ! in_array( $unit, array( 'kg', 'g', 'lb', 'oz' ), true ) ) {
				$unit = 'kg';
			}
			$formatted_w     = rtrim( rtrim( number_format( (float) $raw_weight, 4, '.', '' ), '0' ), '.' );
			$shipping_weight = $formatted_w . ' ' . $unit;
		}

		$raw_gtin   = Product_Fields::resolve_raw_gtin( $product, $parent );
		$valid_gtin = Gtin::is_valid( $raw_gtin ) ? $raw_gtin : '';
		$brand      = self::clean_xml_text( Product_Fields::resolve_brand( $product, $parent, $settings ), 70 );
		$mpn        = self::clean_xml_text( Product_Fields::resolve_mpn( $product, $parent, $settings ), 70 );
		$condition  = Product_Fields::resolve_condition( $product, $parent, $settings );
		$gcat       = self::clean_xml_text( Product_Fields::resolve_google_category( $product, $parent, $settings ), 250 );
		$video_link = Product_Fields::resolve_scalar_meta( $product, $parent, Product_Fields::META_VIDEO_LINK );
		$label_0    = self::clean_xml_text( Product_Fields::resolve_scalar_meta( $product, $parent, Product_Fields::META_CUSTOM_LABEL_0 ), 100 );

		$id_exists = Gtin::identifier_exists( $valid_gtin, $brand, $mpn ) ? 'yes' : 'no';

		$color = '';
		$size  = '';
		if ( $parent && method_exists( $product, 'get_attributes' ) ) {
			$attrs = $product->get_attributes();
			if ( is_array( $attrs ) ) {
				foreach ( $attrs as $key => $value ) {
					$k = strtolower( (string) $key );
					if ( false !== strpos( $k, 'color' ) || false !== strpos( $k, 'colour' ) ) {
						$color = self::resolve_attribute_label( (string) $key, (string) $value );
					} elseif ( false !== strpos( $k, 'size' ) ) {
						$size = self::resolve_attribute_label( (string) $key, (string) $value );
					}
				}
			}
		}

		$item_id = (string) $product->get_id();
		$edit_id = $parent ? (int) $parent->get_id() : (int) $product->get_id();

		return array(
			'id'                        => $item_id,
			'edit_id'                   => $edit_id,
			'item_group_id'             => $parent ? (string) $parent->get_id() : '',
			'title'                     => $title,
			'description'               => $description,
			'description_raw'           => (string) $raw_desc,
			'link'                      => $link,
			'image_link'                => $image_url,
			'image_link_original'       => $raw_image_url,
			'additional_image_links'    => $additional_images,
			'shipping_weight'           => $shipping_weight,
			'availability'              => $availability,
			'price_num'                 => $price_num,
			'price'                     => number_format( $price_num, 2, '.', '' ) . ' ' . $currency,
			'sale_price_num'            => $sale_num,
			'sale_price'                => ( null !== $sale_num && $sale_num > 0 && $sale_num < $price_num ) ? number_format( $sale_num, 2, '.', '' ) . ' ' . $currency : '',
			'sale_price_effective_date' => $effective_date,
			'currency'                  => $currency,
			'condition'                 => $condition,
			'raw_gtin'                  => $raw_gtin,
			'gtin'                      => $valid_gtin,
			'brand'                     => $brand,
			'mpn'                       => $mpn,
			'identifier_exists'         => $id_exists,
			'google_product_category'   => $gcat,
			'video_link'                => $video_link,
			'custom_label_0'            => $label_0,
			'color'                     => $color,
			'size'                      => $size,
		);
	}

	/**
	 * Resolve human-readable taxonomy term name for variation attributes when available.
	 *
	 * @param string $attr_key Attribute key (e.g. 'pa_color', 'attribute_pa_color', 'color').
	 * @param string $raw_val  Raw slug or custom attribute value.
	 * @return string
	 */
	public static function resolve_attribute_label( $attr_key, $raw_val ) {
		$val = trim( $raw_val );
		if ( '' === $val ) {
			return '';
		}
		$taxonomy = $attr_key;
		if ( 0 === strpos( $taxonomy, 'attribute_' ) ) {
			$taxonomy = substr( $taxonomy, 10 );
		}
		if ( function_exists( 'taxonomy_exists' ) && function_exists( 'get_term_by' ) ) {
			$candidates = array( $taxonomy );
			if ( 0 !== strpos( $taxonomy, 'pa_' ) ) {
				$candidates[] = 'pa_' . $taxonomy;
			}
			foreach ( $candidates as $tax_name ) {
				if ( taxonomy_exists( $tax_name ) ) {
					$term = get_term_by( 'slug', $val, $tax_name );
					if ( $term && isset( $term->name ) && '' !== trim( (string) $term->name ) ) {
						return self::clean_xml_text( (string) $term->name, 100 );
					}
				}
			}
		}
		return self::clean_xml_text( $val, 100 );
	}

	/**
	 * Render one RSS <item> block cleanly. Never emits empty <g:gtin/> or invalid V2 nested tags.
	 *
	 * @param array $item Normalized item array.
	 * @return string
	 */
	public static function render_item_xml( $item ) {
		$xml  = "<item>\n";
		$xml .= '  <g:id>' . self::xml_escape( $item['id'] ) . "</g:id>\n";
		if ( ! empty( $item['item_group_id'] ) ) {
			$xml .= '  <g:item_group_id>' . self::xml_escape( $item['item_group_id'] ) . "</g:item_group_id>\n";
		}
		$xml .= '  <g:title>' . self::xml_escape( $item['title'] ) . "</g:title>\n";
		$xml .= '  <g:description>' . self::xml_escape( $item['description'] ) . "</g:description>\n";
		$xml .= '  <g:link>' . self::xml_escape( $item['link'] ) . "</g:link>\n";
		if ( ! empty( $item['image_link'] ) ) {
			$xml .= '  <g:image_link>' . self::xml_escape( $item['image_link'] ) . "</g:image_link>\n";
		}
		if ( ! empty( $item['additional_image_links'] ) && is_array( $item['additional_image_links'] ) ) {
			foreach ( array_slice( $item['additional_image_links'], 0, self::MAX_EXTRA_IMAGES ) as $extra_img ) {
				$xml .= '  <g:additional_image_link>' . self::xml_escape( $extra_img ) . "</g:additional_image_link>\n";
			}
		}
		$xml .= '  <g:availability>' . self::xml_escape( $item['availability'] ) . "</g:availability>\n";
		$xml .= '  <g:price>' . self::xml_escape( $item['price'] ) . "</g:price>\n";
		if ( ! empty( $item['sale_price'] ) ) {
			$xml .= '  <g:sale_price>' . self::xml_escape( $item['sale_price'] ) . "</g:sale_price>\n";
			if ( ! empty( $item['sale_price_effective_date'] ) ) {
				$xml .= '  <g:sale_price_effective_date>' . self::xml_escape( $item['sale_price_effective_date'] ) . "</g:sale_price_effective_date>\n";
			}
		}
		$xml .= '  <g:condition>' . self::xml_escape( $item['condition'] ) . "</g:condition>\n";
		if ( ! empty( $item['gtin'] ) ) {
			$xml .= '  <g:gtin>' . self::xml_escape( $item['gtin'] ) . "</g:gtin>\n";
		}
		if ( ! empty( $item['brand'] ) ) {
			$xml .= '  <g:brand>' . self::xml_escape( $item['brand'] ) . "</g:brand>\n";
		}
		if ( ! empty( $item['mpn'] ) ) {
			$xml .= '  <g:mpn>' . self::xml_escape( $item['mpn'] ) . "</g:mpn>\n";
		}
		if ( 'no' === $item['identifier_exists'] ) {
			$xml .= "  <g:identifier_exists>no</g:identifier_exists>\n";
		}
		if ( ! empty( $item['google_product_category'] ) ) {
			$xml .= '  <g:google_product_category>' . self::xml_escape( $item['google_product_category'] ) . "</g:google_product_category>\n";
		}
		if ( ! empty( $item['color'] ) ) {
			$xml .= '  <g:color>' . self::xml_escape( $item['color'] ) . "</g:color>\n";
		}
		if ( ! empty( $item['size'] ) ) {
			$xml .= '  <g:size>' . self::xml_escape( $item['size'] ) . "</g:size>\n";
		}
		if ( ! empty( $item['shipping_weight'] ) ) {
			$xml .= '  <g:shipping_weight>' . self::xml_escape( $item['shipping_weight'] ) . "</g:shipping_weight>\n";
		}
		if ( ! empty( $item['video_link'] ) && 1 === preg_match( '#^https?://#i', $item['video_link'] ) ) {
			$xml .= '  <g:video_link>' . self::xml_escape( $item['video_link'] ) . "</g:video_link>\n";
		}
		if ( ! empty( $item['custom_label_0'] ) ) {
			$xml .= '  <g:custom_label_0>' . self::xml_escape( $item['custom_label_0'] ) . "</g:custom_label_0>\n";
		}
		$xml .= "</item>\n";
		return $xml;
	}

	/**
	 * Map WooCommerce stock status to Google Shopping availability enum.
	 *
	 * @param string $status WooCommerce stock status.
	 * @return string
	 */
	public static function map_stock_status( $status ) {
		if ( 'outofstock' === $status ) {
			return 'out_of_stock';
		}
		if ( 'onbackorder' === $status ) {
			return 'backorder';
		}
		return 'in_stock';
	}

	/**
	 * Strip shortcodes, HTML, invalid XML 1.0 chars, normalize whitespace, and truncate.
	 *
	 * @param string $raw     Raw text/HTML.
	 * @param int    $max_len Maximum character count.
	 * @return string
	 */
	public static function clean_xml_text( $raw, $max_len ) {
		$text = (string) $raw;
		$text = preg_replace( '#</?(p|br|div|li|h[1-6])[^>]*>#i', ' ', $text );
		$text = strip_shortcodes( (string) $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Strip characters invalid in XML 1.0.
		$text = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]+/u', '', $text );
		$text = preg_replace( '/\s+/u', ' ', (string) $text );
		$text = trim( (string) $text );

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $text, 'UTF-8' ) > $max_len ) {
				$text = mb_substr( $text, 0, $max_len, 'UTF-8' );
			}
		} elseif ( strlen( $text ) > $max_len ) {
			$text = substr( $text, 0, $max_len );
		}
		return $text;
	}

	/**
	 * Remove ?ver=... query parameters from same-host upload image URLs.
	 *
	 * @param string $url Image URL.
	 * @return string
	 */
	public static function strip_same_host_ver_query( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$parsed_img  = wp_parse_url( $url );
		$parsed_home = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parsed_img ) || ! isset( $parsed_img['query'] ) || '' === $parsed_img['query'] ) {
			return $url;
		}
		$img_host  = isset( $parsed_img['host'] ) ? strtolower( $parsed_img['host'] ) : '';
		$home_host = isset( $parsed_home['host'] ) ? strtolower( $parsed_home['host'] ) : '';
		if ( '' === $img_host || $img_host !== $home_host ) {
			return $url;
		}
		return remove_query_arg( 'ver', $url );
	}

	/**
	 * Escape XML element content.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function xml_escape( $value ) {
		return htmlspecialchars( (string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Verify generated XML file is non-empty, ends properly, and parses cleanly with XMLReader.
	 *
	 * @param string $path Absolute path to temp XML file.
	 * @return bool
	 */
	public static function validate_xml_file( $path ) {
		if ( ! file_exists( $path ) || (int) filesize( $path ) < 50 ) {
			return false;
		}
		if ( class_exists( 'XMLReader' ) ) {
			$reader   = new \XMLReader();
			$prev_err = libxml_use_internal_errors( true );
			libxml_clear_errors();
			$opened = $reader->open( $path, 'UTF-8', LIBXML_NONET );
			if ( ! $opened ) {
				libxml_use_internal_errors( $prev_err );
				return false;
			}
			$ok = true;
			while ( $reader->read() ) {
				// Stream entire document to catch malformed tags.
				if ( libxml_get_last_error() ) {
					$ok = false;
					break;
				}
			}
			$reader->close();
			if ( libxml_get_last_error() ) {
				$ok = false;
			}
			libxml_clear_errors();
			libxml_use_internal_errors( $prev_err );
			return $ok;
		}

		// Fallback footer check if XMLReader extension is disabled.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$tail = file_get_contents( $path, false, null, max( 0, (int) filesize( $path ) - 64 ) );
		return is_string( $tail ) && false !== strpos( $tail, '</rss>' );
	}

	/**
	 * Atomically replace live feed file with verified temporary XML file.
	 *
	 * @param string $tmp_path  Source temp path.
	 * @param string $live_path Destination live path.
	 * @return bool
	 */
	private static function atomic_swap( $tmp_path, $live_path ) {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( $wp_filesystem && method_exists( $wp_filesystem, 'move' ) ) {
			$moved = $wp_filesystem->move( $tmp_path, $live_path, true );
			if ( $moved ) {
				return true;
			}
		}
		// Direct POSIX atomic rename fallback (especially for WP-CLI / direct filesystem setups).
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		return @rename( $tmp_path, $live_path );
	}

	/**
	 * Mark run failed, remove temp file, and preserve existing live XML feed untouched.
	 *
	 * @param array  $state   Current run state.
	 * @param string $message Error message.
	 * @return array
	 */
	private static function fail_run( $state, $message ) {
		if ( ! empty( $state['tmp_path'] ) && file_exists( $state['tmp_path'] ) ) {
			wp_delete_file( $state['tmp_path'] );
		}
		delete_option( Local_Auditor::IN_PROGRESS_KEY );
		Settings::add_log( 'error', $message );

		$failed = array(
			'status'          => 'error',
			'run_id'          => isset( $state['run_id'] ) ? (string) $state['run_id'] : '',
			'error'           => $message,
			'last_product_id' => isset( $state['last_product_id'] ) ? (int) $state['last_product_id'] : 0,
			'parent_count'    => isset( $state['parent_count'] ) ? (int) $state['parent_count'] : 0,
			'item_count'      => isset( $state['item_count'] ) ? (int) $state['item_count'] : 0,
			'updated_at'      => gmdate( 'c' ),
		);
		update_option( self::RUN_STATE_OPTION, $failed, 'no' );
		return $failed;
	}

	/**
	 * Fetch last/current generation run state.
	 *
	 * @return array
	 */
	public static function get_run_state() {
		$state = get_option( self::RUN_STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}
}
