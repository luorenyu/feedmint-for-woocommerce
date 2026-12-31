<?php
/**
 * Action Scheduler chunked atomic multi-channel feed generator.
 * Supports Google Shopping RSS 2.0 XML, Meta Catalog XML, and Google/Merchant TSV
 * with ID-cursor pagination, IF/THEN rules, Title Optimizer, auto custom labels,
 * grouped/bundle/composite products, and try/finally i18n/currency isolation.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Feed_Generator {

	const BATCH_SIZE           = 100;
	const HOOK_BATCH           = 'feedvane_generate_feed_batch';
	const HOOK_SCHEDULED_START = 'feedvane_scheduled_feed_start';
	const ACTION_GROUP         = 'feedvane';
	const RUN_STATE_OPTION     = 'feedvane_run_state';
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
	 * Promotional phrases eligible for stripping by the Title Optimizer.
	 *
	 * @return array
	 */
	public static function promo_phrases() {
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
	 * Register Action Scheduler hooks and AJAX rule preview handler.
	 */
	public static function init() {
		add_action( self::HOOK_SCHEDULED_START, array( __CLASS__, 'start_scheduled_builds' ) );
		add_action( self::HOOK_BATCH, array( __CLASS__, 'process_batch' ), 10, 2 );
		add_action( 'wp_ajax_feedvane_preview_rules', array( __CLASS__, 'ajax_preview_rules' ) );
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
	 * Rebuild all enabled feed profiles from recurring schedule hook.
	 */
	public static function start_scheduled_builds() {
		$feeds = Feeds::get_all();
		foreach ( $feeds as $feed_id => $profile ) {
			if ( isset( $profile['enabled'] ) && 'yes' === $profile['enabled'] ) {
				self::start_async_build( false, $feed_id );
			}
		}
	}

	/**
	 * Smart manual build trigger: synchronous for small catalogs (<= 100 published products),
	 * Action Scheduler background queue for larger catalogs when available.
	 *
	 * @param string $feed_id Feed profile ID.
	 * @return array Array containing mode ('sync'|'async') and result/state payload.
	 */
	public static function start_manual_build( $feed_id = 'default' ) {
		$counts    = wp_count_posts( 'product' );
		$published = ( is_object( $counts ) && isset( $counts->publish ) ) ? (int) $counts->publish : 0;

		if ( $published > self::BATCH_SIZE && function_exists( 'as_enqueue_async_action' ) ) {
			$state = self::start_async_build( true, $feed_id );
			return array(
				'mode'  => 'async',
				'state' => $state,
			);
		}

		$res = self::run_sync_build( $feed_id );
		return array(
			'mode'   => 'sync',
			'result' => $res,
		);
	}

	/**
	 * Start a new async Action Scheduler chunked build (falls back to sync if AS missing).
	 * Preserves 2-arg Action Scheduler signature array( $run_id, 0 ).
	 *
	 * @param bool   $force   Whether to run even when scheduled feed_enabled toggle is off.
	 * @param string $feed_id Feed profile ID.
	 * @return array Run state metadata.
	 */
	public static function start_async_build( $force = false, $feed_id = 'default' ) {
		$profile = Feeds::get( $feed_id );
		if ( ! $force && 'yes' !== $profile['enabled'] ) {
			return array( 'status' => 'disabled' );
		}

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return self::run_sync_build( $profile['id'] );
		}

		$state = self::initialize_tmp_run( $profile['id'] );
		if ( 'error' === $state['status'] ) {
			return $state;
		}

		as_unschedule_all_actions( self::HOOK_BATCH, array(), self::ACTION_GROUP );
		as_enqueue_async_action( self::HOOK_BATCH, array( $state['run_id'], 0 ), self::ACTION_GROUP );
		Settings::add_log( 'info', 'Queued async build run ' . $state['run_id'] . ' for feed ' . $profile['id'] . '.' );

		return $state;
	}

	/**
	 * Execute a complete synchronous build (for CLI, tests, or small catalogs).
	 *
	 * @param string $feed_id Feed profile ID.
	 * @return array Final run state.
	 */
	public static function run_sync_build( $feed_id = 'default' ) {
		$profile = Feeds::get( $feed_id );
		$state   = self::initialize_tmp_run( $profile['id'] );
		if ( 'error' === $state['status'] ) {
			return $state;
		}

		$last_product_id = 0;
		$guard           = 0;
		while ( $guard < 5000 ) {
			$result = self::process_batch( $state['run_id'], $last_product_id, true );
			$guard++;
			if ( ! is_array( $result ) || 'running' !== $result['status'] ) {
				return is_array( $result ) ? $result : Feeds::get_run_state( $profile['id'] );
			}
			$last_product_id = isset( $result['last_product_id'] ) ? (int) $result['last_product_id'] : 0;
		}

		return Feeds::get_run_state( $profile['id'] );
	}

	/**
	 * TSV header columns in deterministic order.
	 *
	 * @return array
	 */
	public static function tsv_columns() {
		return array(
			'id',
			'item_group_id',
			'title',
			'description',
			'link',
			'image_link',
			'additional_image_link',
			'availability',
			'price',
			'sale_price',
			'sale_price_effective_date',
			'condition',
			'gtin',
			'brand',
			'mpn',
			'identifier_exists',
			'google_product_category',
			'product_type',
			'gender',
			'age_group',
			'color',
			'size',
			'material',
			'pattern',
			'shipping_weight',
			'unit_pricing_measure',
			'unit_pricing_base_measure',
			'multipack',
			'is_bundle',
			'video_link',
			'custom_label_0',
			'custom_label_1',
			'custom_label_2',
			'custom_label_3',
			'custom_label_4',
			'shipping',
		);
	}

	/**
	 * Create temp file, write format header, and seed run state.
	 *
	 * @param string $feed_id Feed profile ID.
	 * @return array
	 */
	public static function initialize_tmp_run( $feed_id = 'default' ) {
		Settings::ensure_uploads_dir();
		$profile   = Feeds::get( $feed_id );
		$live_path = Feeds::get_file_path( $profile );
		$run_id    = Settings::random_hex( 6 );
		$tmp_path  = $live_path . '.tmp.' . $run_id;
		$format    = $profile['format'];

		if ( 'merchant_tsv' === $format ) {
			$header = implode( "\t", self::tsv_columns() ) . "\n";
		} else {
			$verify_token = Settings::get_effective_verify_token();
			$safe_token   = preg_replace( '/[^a-zA-Z0-9_\-]/', '', $verify_token );
			$store_name   = self::clean_xml_text( get_bloginfo( 'name' ), self::MAX_TITLE_LEN );
			$store_url    = self::clean_xml_text( home_url( '/' ), 500 );
			$store_desc   = self::clean_xml_text( get_bloginfo( 'description' ), 300 );
			$default_desc = 'meta_xml' === $format
				? 'Meta Commerce Catalog product feed generated by FeedVane for WooCommerce'
				: 'Google Shopping product feed generated by FeedVane for WooCommerce';

			$header  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
			$header .= '<!-- feedvane-verify:' . $safe_token . ' -->' . "\n";
			$header .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
			$header .= "<channel>\n";
			$header .= '<title>' . self::xml_escape( $store_name ) . "</title>\n";
			$header .= '<link>' . self::xml_escape( $store_url ) . "</link>\n";
			$header .= '<description>' . self::xml_escape( '' !== $store_desc ? $store_desc : $default_desc ) . "</description>\n";
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = @file_put_contents( $tmp_path, $header, LOCK_EX );
		if ( false === $written ) {
			$msg = 'Failed to create temporary feed file.';
			Settings::add_log( 'error', $msg );
			$error_state = array(
				'status'     => 'error',
				'run_id'     => $run_id,
				'feed_id'    => $profile['id'],
				'format'     => $format,
				'error'      => $msg,
				'updated_at' => gmdate( 'c' ),
			);
			Feeds::set_run_state( $profile['id'], $error_state );
			return $error_state;
		}

		if ( 'default' === $profile['id'] ) {
			Local_Auditor::start_run();
		}

		Feeds::register_active_run( $run_id, $profile['id'] );

		$state = array(
			'status'          => 'running',
			'run_id'          => $run_id,
			'feed_id'         => $profile['id'],
			'format'          => $format,
			'tmp_path'        => $tmp_path,
			'live_path'       => $live_path,
			'last_product_id' => 0,
			'parent_count'    => 0,
			'item_count'      => 0,
			'emitted_ids'     => array(),
			'started_at'      => gmdate( 'c' ),
			'updated_at'      => gmdate( 'c' ),
		);
		Feeds::set_run_state( $profile['id'], $state );
		return $state;
	}

	/**
	 * Process one batch of 100 parent products using stable ID-cursor pagination
	 * inside a try/finally isolated language & currency context.
	 *
	 * @param string $run_id          Active run ID.
	 * @param int    $last_product_id Exclusive lower-bound product ID cursor (0 starts from beginning).
	 * @param bool   $sync            Whether running synchronously.
	 * @return array Updated run state.
	 */
	public static function process_batch( $run_id, $last_product_id = 0, $sync = false ) {
		$feed_id = Feeds::resolve_feed_id_for_run( $run_id );
		$state   = Feeds::get_run_state( $feed_id );
		if ( empty( $state['run_id'] ) || $state['run_id'] !== $run_id || 'running' !== $state['status'] ) {
			return $state;
		}

		$tmp_path = isset( $state['tmp_path'] ) ? (string) $state['tmp_path'] : '';
		if ( '' === $tmp_path || ! file_exists( $tmp_path ) ) {
			return self::fail_run( $state, 'Temporary feed file disappeared before completion.' );
		}

		$profile     = Feeds::get( $feed_id );
		$settings    = Settings::get();
		$is_default  = ( 'default' === $profile['id'] );
		$audit_state = array();
		if ( $is_default ) {
			$audit_state = get_option( Local_Auditor::IN_PROGRESS_KEY, array() );
			if ( ! is_array( $audit_state ) || ! isset( $audit_state['issues'] ) ) {
				$audit_state = Local_Auditor::start_run();
			}
		}

		$cursor = max( 0, (int) $last_product_id );
		if ( 0 === $cursor && ! empty( $state['last_product_id'] ) ) {
			$cursor = (int) $state['last_product_id'];
		}

		$emitted_ids = isset( $state['emitted_ids'] ) && is_array( $state['emitted_ids'] ) ? $state['emitted_ids'] : array();
		$batch_res   = I18n_Currency::run_in_context(
			$profile['target_language'],
			$profile['target_currency'],
			function ( $ctx ) use ( $cursor, $profile, $settings, $is_default, &$audit_state, &$emitted_ids ) {
				self::$cursor_min_id = $cursor;
				add_filter( 'posts_where', array( __CLASS__, 'filter_posts_where_after_id' ), 10, 1 );
				try {
					$products = wc_get_products(
						array(
							'status'           => 'publish',
							'type'             => array( 'simple', 'variable', 'grouped', 'bundle', 'composite' ),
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

				$chunk_out = '';
				$emitted   = 0;
				$max_id    = $cursor;
				$count     = is_array( $products ) ? count( $products ) : 0;

				if ( $count > 0 ) {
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
						if ( self::is_password_protected_product( $product ) ) {
							continue;
						}
						if ( Product_Fields::is_excluded( $product ) ) {
							continue;
						}

						$items = self::build_items_for_product( $product, $settings, $profile, $ctx );
						foreach ( $items as $item ) {
							$key = (string) $item['id'];
							if ( isset( $emitted_ids[ $key ] ) ) {
								continue;
							}
							$emitted_ids[ $key ] = true;

							if ( 'merchant_tsv' === $profile['format'] ) {
								$chunk_out .= self::render_item_tsv( $item );
							} elseif ( 'meta_xml' === $profile['format'] ) {
								$chunk_out .= self::render_item_meta_xml( $item );
							} else {
								$chunk_out .= self::render_item_xml( $item );
							}

							if ( $is_default ) {
								Local_Auditor::audit_item( $item, $audit_state );
							}
							$emitted++;
						}
					}
				}

				return array(
					'chunk_out' => $chunk_out,
					'emitted'   => $emitted,
					'max_id'    => $max_id,
					'count'     => $count,
				);
			}
		);

		$batch_count = (int) $batch_res['count'];
		$max_id      = (int) $batch_res['max_id'];
		$emitted     = (int) $batch_res['emitted'];
		$chunk_out   = (string) $batch_res['chunk_out'];

		if ( $batch_count > 0 ) {
			if ( '' !== $chunk_out ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$appended = @file_put_contents( $tmp_path, $chunk_out, FILE_APPEND | LOCK_EX );
				if ( false === $appended ) {
					return self::fail_run( $state, 'Failed appending feed batch to temporary file.' );
				}
			}

			if ( $is_default ) {
				update_option( Local_Auditor::IN_PROGRESS_KEY, $audit_state, 'no' );
			}

			$state['parent_count']    = (int) $state['parent_count'] + $batch_count;
			$state['item_count']      = (int) $state['item_count'] + $emitted;
			$state['last_product_id'] = $max_id;
			$state['emitted_ids']     = $emitted_ids;
			$state['updated_at']      = gmdate( 'c' );

			if ( $batch_count === self::BATCH_SIZE && $max_id > $cursor ) {
				Feeds::set_run_state( $profile['id'], $state );
				if ( ! $sync && function_exists( 'as_enqueue_async_action' ) ) {
					as_enqueue_async_action( self::HOOK_BATCH, array( $run_id, $max_id ), self::ACTION_GROUP );
				}
				return $state;
			}
		}

		if ( 'merchant_tsv' !== $profile['format'] ) {
			$footer = "</channel>\n</rss>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === @file_put_contents( $tmp_path, $footer, FILE_APPEND | LOCK_EX ) ) {
				return self::fail_run( $state, 'Failed writing XML footer.' );
			}
			if ( ! self::validate_xml_file( $tmp_path ) ) {
				return self::fail_run( $state, 'Generated XML failed well-formedness verification; live feed kept intact.' );
			}
		} elseif ( ! self::validate_tsv_file( $tmp_path ) ) {
			return self::fail_run( $state, 'Generated TSV failed format verification; live feed kept intact.' );
		}

		$live_path = (string) $state['live_path'];
		if ( ! self::atomic_swap( $tmp_path, $live_path ) ) {
			return self::fail_run( $state, 'Atomic swap failed; previous live feed kept intact.' );
		}

		$score = null;
		if ( $is_default ) {
			$audit_report = Local_Auditor::finalize_run( $audit_state );
			$score        = isset( $audit_report['score'] ) ? (int) $audit_report['score'] : 100;
		}
		Feeds::clear_active_run( $run_id );

		$file_size  = file_exists( $live_path ) ? (int) filesize( $live_path ) : 0;
		$done_state = array(
			'status'          => 'completed',
			'run_id'          => $run_id,
			'feed_id'         => $profile['id'],
			'format'          => $profile['format'],
			'live_path'       => $live_path,
			'last_product_id' => $max_id,
			'parent_count'    => (int) $state['parent_count'],
			'item_count'      => (int) $state['item_count'],
			'file_size'       => $file_size,
			'score'           => $score,
			'currency'        => ! empty( $profile['target_currency'] ) ? $profile['target_currency'] : get_woocommerce_currency(),
			'language'        => ! empty( $profile['target_language'] ) ? $profile['target_language'] : I18n_Currency::current_language(),
			'completed_at'    => gmdate( 'c' ),
			'updated_at'      => gmdate( 'c' ),
		);
		Feeds::set_run_state( $profile['id'], $done_state );
		Settings::add_log(
			'info',
			sprintf(
				'Completed feed build %s (%s/%s): %d items, %d bytes.',
				$run_id,
				$profile['id'],
				$profile['format'],
				$done_state['item_count'],
				$file_size
			)
		);
		return $done_state;
	}

	/**
	 * Determine whether a product or its parent post is password-protected.
	 * Password-protected items must never leak into public feeds, previews, or audits.
	 *
	 * @param \WC_Product $product Product or variation object.
	 * @return bool
	 */
	public static function is_password_protected_product( $product ) {
		if ( ! $product || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return false;
		}
		$pid = (int) $product->get_id();
		if ( $pid > 0 && '' !== (string) get_post_field( 'post_password', $pid ) ) {
			return true;
		}
		if ( method_exists( $product, 'get_parent_id' ) ) {
			$parent_id = (int) $product->get_parent_id();
			if ( $parent_id > 0 && '' !== (string) get_post_field( 'post_password', $parent_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build normalized feed item arrays for simple, variable, grouped, bundle, or composite products.
	 *
	 * @param \WC_Product $product  Product object.
	 * @param array       $settings Global plugin settings.
	 * @param array|null  $profile  Feed profile (defaults to 'default').
	 * @param array|null  $ctx      I18n/currency context.
	 * @return array List of normalized items.
	 */
	public static function build_items_for_product( $product, $settings, $profile = null, $ctx = null ) {
		if ( null === $profile ) {
			$profile = Feeds::get( 'default' );
		}
		$items = array();

		if ( self::is_password_protected_product( $product ) ) {
			return $items;
		}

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
				if ( self::is_password_protected_product( $variation ) ) {
					continue;
				}
				if ( Product_Fields::is_excluded( $variation, $product ) ) {
					continue;
				}
				$item = self::normalize_single_item( $variation, $product, $settings, $profile, $ctx );
				if ( null !== $item ) {
					$items[] = $item;
				}
			}
			return $items;
		}

		if ( $product->is_type( 'grouped' ) ) {
			if ( empty( $profile['include_grouped_children'] ) || 'yes' !== $profile['include_grouped_children'] ) {
				return $items;
			}
			$children = $product->get_children();
			if ( is_array( $children ) ) {
				foreach ( $children as $child_id ) {
					$child = wc_get_product( (int) $child_id );
					if ( ! $child || ! is_object( $child ) || 'publish' !== $child->get_status() ) {
						continue;
					}
					if ( self::is_password_protected_product( $child ) ) {
						continue;
					}
					if ( Product_Fields::is_excluded( $child, $product ) ) {
						continue;
					}
					$sub_items = self::build_items_for_product( $child, $settings, $profile, $ctx );
					foreach ( $sub_items as $si ) {
						$items[] = $si;
					}
				}
			}
			return $items;
		}

		$single = self::normalize_single_item( $product, null, $settings, $profile, $ctx );
		if ( null !== $single ) {
			$items[] = $single;
		}
		return $items;
	}

	/**
	 * Evaluate per-feed IF/THEN exclusion rules against a normalized item.
	 *
	 * @param array            $item    Normalized item.
	 * @param \WC_Product      $product Product object.
	 * @param \WC_Product|null $parent  Parent product.
	 * @param array            $profile Feed profile.
	 * @return string Exclusion reason or empty string if included.
	 */
	public static function evaluate_exclusion_reason( $item, $product, $parent, $profile ) {
		$rules = isset( $profile['rules'] ) && is_array( $profile['rules'] ) ? $profile['rules'] : array();
		if ( ! empty( $rules['exclude_out_of_stock'] ) && 'yes' === $rules['exclude_out_of_stock'] && 'out_of_stock' === $item['availability'] ) {
			return 'Excluded: out of stock.';
		}
		if ( ! empty( $rules['exclude_missing_image'] ) && 'yes' === $rules['exclude_missing_image'] && '' === trim( (string) $item['image_link'] ) ) {
			return 'Excluded: missing product image.';
		}
		if ( isset( $rules['min_price'] ) && '' !== $rules['min_price'] && is_numeric( $rules['min_price'] ) ) {
			$eff_price = ( null !== $item['sale_price_num'] ) ? (float) $item['sale_price_num'] : (float) $item['price_num'];
			if ( $eff_price < (float) $rules['min_price'] ) {
				return 'Excluded: below min price (' . $rules['min_price'] . ').';
			}
		}
		if ( isset( $rules['max_price'] ) && '' !== $rules['max_price'] && is_numeric( $rules['max_price'] ) ) {
			$eff_price = ( null !== $item['sale_price_num'] ) ? (float) $item['sale_price_num'] : (float) $item['price_num'];
			if ( $eff_price > (float) $rules['max_price'] ) {
				return 'Excluded: above max price (' . $rules['max_price'] . ').';
			}
		}

		$source_id = $parent ? (int) $parent->get_id() : (int) $product->get_id();
		if ( ! empty( $rules['exclude_categories'] ) && is_array( $rules['exclude_categories'] ) ) {
			$term_ids = wc_get_product_term_ids( $source_id, 'product_cat' );
			if ( is_array( $term_ids ) && array_intersect( array_map( 'absint', $rules['exclude_categories'] ), array_map( 'absint', $term_ids ) ) ) {
				return 'Excluded: matched excluded category.';
			}
		}
		if ( ! empty( $rules['exclude_tags'] ) && is_array( $rules['exclude_tags'] ) ) {
			$tag_terms = get_the_terms( $source_id, 'product_tag' );
			if ( is_array( $tag_terms ) ) {
				$want = array_map( 'strtolower', $rules['exclude_tags'] );
				foreach ( $tag_terms as $tt ) {
					if ( in_array( strtolower( (string) $tt->slug ), $want, true ) || in_array( (string) $tt->term_id, $want, true ) ) {
						return 'Excluded: matched excluded tag (' . $tt->slug . ').';
					}
				}
			}
		}
		return '';
	}

	/**
	 * Apply Title Optimizer template, brand deduplication, promo stripping, and ALL CAPS fix.
	 *
	 * @param string $raw_title Raw title.
	 * @param array  $tokens    brand, color, size, sku values.
	 * @param array  $optimizer Profile title_optimizer config.
	 * @return string Optimized title trimmed to 150 chars.
	 */
	public static function optimize_title( $raw_title, $tokens, $optimizer ) {
		$title = self::clean_xml_text( $raw_title, self::MAX_TITLE_LEN );
		$opt   = array_merge( Feeds::default_title_optimizer(), is_array( $optimizer ) ? $optimizer : array() );

		if ( 'yes' === $opt['strip_promo'] ) {
			foreach ( self::promo_phrases() as $phrase ) {
				$pattern = '/(?:\s*[\-\|:]\s*)?' . preg_quote( $phrase, '/' ) . '(?:\s*[\-\|:]\s*)?/i';
				$title   = (string) preg_replace( $pattern, ' ', $title );
			}
			$title = trim( (string) preg_replace( '/\s{2,}/', ' ', $title ), " \t\n\r\0\x0B-|:" );
		}

		if ( 'yes' === $opt['fix_all_caps'] ) {
			$letters = preg_replace( '/[^A-Za-z]/', '', $title );
			if ( is_string( $letters ) && strlen( $letters ) >= 6 && $letters === strtoupper( $letters ) ) {
				$title = function_exists( 'mb_convert_case' )
					? mb_convert_case( strtolower( $title ), MB_CASE_TITLE, 'UTF-8' )
					: ucwords( strtolower( $title ) );
			}
		}

		$brand = isset( $tokens['brand'] ) ? trim( (string) $tokens['brand'] ) : '';
		$color = isset( $tokens['color'] ) ? trim( (string) $tokens['color'] ) : '';
		$size  = isset( $tokens['size'] ) ? trim( (string) $tokens['size'] ) : '';
		$sku   = isset( $tokens['sku'] ) ? trim( (string) $tokens['sku'] ) : '';

		$template = trim( (string) $opt['template'] );
		if ( '' === $template ) {
			$template = '{title}';
		}

		// Smart brand deduplication when template includes {brand} and title already contains brand.
		if ( 'yes' === $opt['dedupe_brand'] && '' !== $brand && false !== strpos( $template, '{brand}' ) && false !== stripos( $title, $brand ) ) {
			$brand = '';
		}

		$replacements = array(
			'{title}' => $title,
			'{brand}' => $brand,
			'{color}' => ( '' !== $color && false === stripos( $title, $color ) ) ? $color : '',
			'{size}'  => ( '' !== $size && false === stripos( $title, $size ) ) ? $size : '',
			'{sku}'   => ( '' !== $sku && false === stripos( $title, $sku ) ) ? $sku : '',
		);
		$built = strtr( $template, $replacements );
		$built = (string) preg_replace( '/\s{2,}/', ' ', $built );
		$built = trim( $built, " \t\n\r\0\x0B-|,/" );
		return self::clean_xml_text( '' !== $built ? $built : $title, self::MAX_TITLE_LEN );
	}

	/**
	 * Apply automatic custom label rules into empty slots (manual product labels take priority).
	 *
	 * @param array       $labels      Existing custom labels indexed 0..4.
	 * @param float       $eff_price   Effective price in feed currency.
	 * @param bool        $is_on_sale  Whether product has active sale price.
	 * @param \WC_Product $product     Product object.
	 * @param array       $auto_config Profile auto_labels config.
	 * @return array Custom labels indexed 0..4.
	 */
	public static function apply_auto_labels( $labels, $eff_price, $is_on_sale, $product, $auto_config ) {
		$cfg = array_merge( Feeds::default_auto_labels(), is_array( $auto_config ) ? $auto_config : array() );

		$pt_slot = (string) $cfg['price_tier_slot'];
		if ( '' !== $pt_slot && isset( $labels[ (int) $pt_slot ] ) && '' === $labels[ (int) $pt_slot ] ) {
			$high = (float) $cfg['high_ticket_min'];
			$mid  = (float) $cfg['mid_tier_min'];
			if ( $eff_price >= $high ) {
				$labels[ (int) $pt_slot ] = 'high-ticket';
			} elseif ( $eff_price >= $mid ) {
				$labels[ (int) $pt_slot ] = 'mid-tier';
			} else {
				$labels[ (int) $pt_slot ] = 'entry';
			}
		}

		$sale_slot = (string) $cfg['on_sale_slot'];
		if ( '' !== $sale_slot && $is_on_sale && isset( $labels[ (int) $sale_slot ] ) && '' === $labels[ (int) $sale_slot ] ) {
			$labels[ (int) $sale_slot ] = 'on-sale';
		}

		$low_slot = (string) $cfg['low_stock_slot'];
		if ( '' !== $low_slot && isset( $labels[ (int) $low_slot ] ) && '' === $labels[ (int) $low_slot ] ) {
			$managing  = method_exists( $product, 'managing_stock' ) && $product->managing_stock();
			$stock_qty = method_exists( $product, 'get_stock_quantity' ) ? $product->get_stock_quantity() : null;
			$threshold = (int) $cfg['low_stock_threshold'];
			if ( $managing && null !== $stock_qty && (int) $stock_qty > 0 && (int) $stock_qty <= $threshold ) {
				$labels[ (int) $low_slot ] = 'low-stock';
			}
		}

		return $labels;
	}

	/**
	 * Normalize a single product or variation into an XML/TSV/audit data structure.
	 *
	 * @param \WC_Product      $product  Product or variation.
	 * @param \WC_Product|null $parent   Parent variable product if variation.
	 * @param array            $settings Global settings.
	 * @param array|null       $profile  Feed profile (defaults to 'default').
	 * @param array|null       $ctx      I18n/currency context.
	 * @return array|null Null if omitted by rules/settings.
	 */
	public static function normalize_single_item( $product, $parent, $settings, $profile = null, $ctx = null ) {
		if ( null === $profile ) {
			$profile = Feeds::get( 'default' );
		}
		if ( self::is_password_protected_product( $product ) || ( $parent && self::is_password_protected_product( $parent ) ) ) {
			return null;
		}
		$ignore_exclusions = is_array( $profile ) && ! empty( $profile['_preview_mode'] );

		$availability  = self::map_stock_status( $product->get_stock_status() );
		$base_currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'USD';
		$target_curr   = ( is_array( $ctx ) && ! empty( $ctx['currency'] ) ) ? strtoupper( (string) $ctx['currency'] ) : ( ! empty( $profile['target_currency'] ) ? strtoupper( (string) $profile['target_currency'] ) : $base_currency );
		if ( 3 !== strlen( $target_curr ) ) {
			$target_curr = $base_currency;
		}

		$tax_reg       = $product->get_regular_price();
		$tax_sale      = $product->get_sale_price();
		$price_display = ( '' !== $tax_reg ) ? wc_get_price_to_display( $product, array( 'price' => $tax_reg ) ) : wc_get_price_to_display( $product );
		$price_num     = is_numeric( $price_display ) ? I18n_Currency::convert_price( (float) $price_display, $target_curr, $base_currency ) : 0.0;

		// Emit sale_price ONLY while product is actively on sale (never expired or future scheduled sales).
		$sale_num       = null;
		$effective_date = '';
		if ( $product->is_on_sale() && '' !== $tax_sale ) {
			$sale_display = wc_get_price_to_display( $product, array( 'price' => $tax_sale ) );
			if ( is_numeric( $sale_display ) ) {
				$candidate = I18n_Currency::convert_price( (float) $sale_display, $target_curr, $base_currency );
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
		$raw_title_clean = self::clean_xml_text( $raw_title, self::MAX_TITLE_LEN );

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
		$ptype      = self::clean_xml_text( Product_Fields::resolve_product_type( $product, $parent ), 250 );
		$gender     = Product_Fields::resolve_gender( $product, $parent, $settings );
		$age_group  = Product_Fields::resolve_age_group( $product, $parent, $settings );
		$material   = self::clean_xml_text( Product_Fields::resolve_scalar_meta( $product, $parent, Product_Fields::META_MATERIAL ), 100 );
		$pattern    = self::clean_xml_text( Product_Fields::resolve_scalar_meta( $product, $parent, Product_Fields::META_PATTERN ), 100 );
		$unit_m     = self::clean_xml_text( Product_Fields::resolve_scalar_meta( $product, $parent, Product_Fields::META_UNIT_PRICING_MEASURE ), 50 );
		$unit_b     = self::clean_xml_text( Product_Fields::resolve_scalar_meta( $product, $parent, Product_Fields::META_UNIT_PRICING_BASE ), 50 );
		$multipack  = Product_Fields::resolve_scalar_meta( $product, $parent, Product_Fields::META_MULTIPACK );
		$is_bundle  = Product_Fields::resolve_is_bundle( $product, $parent );
		$video_link = Product_Fields::resolve_scalar_meta( $product, $parent, Product_Fields::META_VIDEO_LINK );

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

		$title_opt = isset( $profile['title_optimizer'] ) ? $profile['title_optimizer'] : array();
		$title     = self::optimize_title(
			$raw_title_clean,
			array(
				'brand' => $brand,
				'color' => $color,
				'size'  => $size,
				'sku'   => (string) $product->get_sku(),
			),
			$title_opt
		);

		$labels    = Product_Fields::resolve_custom_labels( $product, $parent );
		$eff_price = ( null !== $sale_num ) ? $sale_num : $price_num;
		$labels    = self::apply_auto_labels(
			$labels,
			$eff_price,
			null !== $sale_num,
			$product,
			isset( $profile['auto_labels'] ) ? $profile['auto_labels'] : array()
		);
		for ( $li = 0; $li <= 4; $li++ ) {
			$labels[ $li ] = self::clean_xml_text( isset( $labels[ $li ] ) ? $labels[ $li ] : '', 100 );
		}

		$shipping_rule_raw = ! empty( $profile['shipping_rule'] ) ? (string) $profile['shipping_rule'] : ( isset( $settings['default_shipping_rule'] ) ? (string) $settings['default_shipping_rule'] : '' );
		$shipping          = Settings::parse_shipping_rule( $shipping_rule_raw, $target_curr );
		$id_exists         = Gtin::identifier_exists( $valid_gtin, $brand, $mpn ) ? 'yes' : 'no';

		$item = array(
			'id'                        => (string) $product->get_id(),
			'edit_id'                   => $parent ? (int) $parent->get_id() : (int) $product->get_id(),
			'item_group_id'             => $parent ? (string) $parent->get_id() : '',
			'title'                     => $title,
			'title_before'              => $raw_title_clean,
			'description'               => $description,
			'description_raw'           => (string) $raw_desc,
			'link'                      => $link,
			'image_link'                => $image_url,
			'image_link_original'       => $raw_image_url,
			'additional_image_links'    => $additional_images,
			'shipping_weight'           => $shipping_weight,
			'availability'              => $availability,
			'price_num'                 => $price_num,
			'price'                     => number_format( $price_num, 2, '.', '' ) . ' ' . $target_curr,
			'sale_price_num'            => $sale_num,
			'sale_price'                => ( null !== $sale_num && $sale_num > 0 && $sale_num < $price_num ) ? number_format( $sale_num, 2, '.', '' ) . ' ' . $target_curr : '',
			'sale_price_effective_date' => $effective_date,
			'currency'                  => $target_curr,
			'condition'                 => $condition,
			'raw_gtin'                  => $raw_gtin,
			'gtin'                      => $valid_gtin,
			'brand'                     => $brand,
			'mpn'                       => $mpn,
			'identifier_exists'         => $id_exists,
			'google_product_category'   => $gcat,
			'product_type'              => $ptype,
			'gender'                    => $gender,
			'age_group'                 => $age_group,
			'material'                  => $material,
			'pattern'                   => $pattern,
			'unit_pricing_measure'      => $unit_m,
			'unit_pricing_base_measure' => $unit_b,
			'multipack'                 => $multipack,
			'is_bundle'                 => $is_bundle,
			'shipping'                  => $shipping,
			'video_link'                => $video_link,
			'custom_label_0'            => $labels[0],
			'custom_label_1'            => $labels[1],
			'custom_label_2'            => $labels[2],
			'custom_label_3'            => $labels[3],
			'custom_label_4'            => $labels[4],
			'color'                     => $color,
			'size'                      => $size,
		);

		if ( ! $ignore_exclusions ) {
			// Legacy global out-of-stock toggle fallback when profile didn't explicitly disable it.
			$profile_oos = isset( $profile['rules']['exclude_out_of_stock'] ) ? $profile['rules']['exclude_out_of_stock'] : ( isset( $settings['exclude_out_of_stock'] ) ? $settings['exclude_out_of_stock'] : 'no' );
			if ( 'yes' === $profile_oos && 'out_of_stock' === $availability ) {
				return null;
			}
			$reason = self::evaluate_exclusion_reason( $item, $product, $parent, $profile );
			if ( '' !== $reason ) {
				return null;
			}
		} else {
			$item['exclude_reason'] = self::evaluate_exclusion_reason( $item, $product, $parent, $profile );
		}

		return $item;
	}

	/**
	 * Resolve human-readable taxonomy term name for variation attributes when available.
	 *
	 * @param string $attr_key Attribute key.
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
	 * Append shared optional XML attribute elements.
	 *
	 * @param array $item Normalized item.
	 * @return string
	 */
	private static function render_common_optional_xml( $item ) {
		$xml = '';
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
		if ( ! empty( $item['product_type'] ) ) {
			$xml .= '  <g:product_type>' . self::xml_escape( $item['product_type'] ) . "</g:product_type>\n";
		}
		if ( ! empty( $item['gender'] ) ) {
			$xml .= '  <g:gender>' . self::xml_escape( $item['gender'] ) . "</g:gender>\n";
		}
		if ( ! empty( $item['age_group'] ) ) {
			$xml .= '  <g:age_group>' . self::xml_escape( $item['age_group'] ) . "</g:age_group>\n";
		}
		if ( ! empty( $item['color'] ) ) {
			$xml .= '  <g:color>' . self::xml_escape( $item['color'] ) . "</g:color>\n";
		}
		if ( ! empty( $item['size'] ) ) {
			$xml .= '  <g:size>' . self::xml_escape( $item['size'] ) . "</g:size>\n";
		}
		if ( ! empty( $item['material'] ) ) {
			$xml .= '  <g:material>' . self::xml_escape( $item['material'] ) . "</g:material>\n";
		}
		if ( ! empty( $item['pattern'] ) ) {
			$xml .= '  <g:pattern>' . self::xml_escape( $item['pattern'] ) . "</g:pattern>\n";
		}
		if ( ! empty( $item['shipping_weight'] ) ) {
			$xml .= '  <g:shipping_weight>' . self::xml_escape( $item['shipping_weight'] ) . "</g:shipping_weight>\n";
		}
		if ( ! empty( $item['unit_pricing_measure'] ) ) {
			$xml .= '  <g:unit_pricing_measure>' . self::xml_escape( $item['unit_pricing_measure'] ) . "</g:unit_pricing_measure>\n";
		}
		if ( ! empty( $item['unit_pricing_base_measure'] ) ) {
			$xml .= '  <g:unit_pricing_base_measure>' . self::xml_escape( $item['unit_pricing_base_measure'] ) . "</g:unit_pricing_base_measure>\n";
		}
		if ( ! empty( $item['multipack'] ) ) {
			$xml .= '  <g:multipack>' . self::xml_escape( $item['multipack'] ) . "</g:multipack>\n";
		}
		if ( 'yes' === $item['is_bundle'] || 'no' === $item['is_bundle'] ) {
			$xml .= '  <g:is_bundle>' . self::xml_escape( $item['is_bundle'] ) . "</g:is_bundle>\n";
		}
		if ( ! empty( $item['video_link'] ) && 1 === preg_match( '#^https?://#i', $item['video_link'] ) ) {
			$xml .= '  <g:video_link>' . self::xml_escape( $item['video_link'] ) . "</g:video_link>\n";
		}
		for ( $li = 0; $li <= 4; $li++ ) {
			$lkey = 'custom_label_' . $li;
			if ( ! empty( $item[ $lkey ] ) ) {
				$xml .= '  <g:' . $lkey . '>' . self::xml_escape( $item[ $lkey ] ) . '</g:' . $lkey . ">\n";
			}
		}
		if ( ! empty( $item['shipping'] ) && is_array( $item['shipping'] ) ) {
			$xml .= "  <g:shipping>\n";
			$xml .= '    <g:country>' . self::xml_escape( $item['shipping']['country'] ) . "</g:country>\n";
			$xml .= '    <g:service>' . self::xml_escape( $item['shipping']['service'] ) . "</g:service>\n";
			$xml .= '    <g:price>' . self::xml_escape( $item['shipping']['price'] ) . "</g:price>\n";
			$xml .= "  </g:shipping>\n";
		}
		return $xml;
	}

	/**
	 * Render one Google Shopping RSS <item> block cleanly.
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
		$xml .= self::render_common_optional_xml( $item );
		$xml .= "</item>\n";
		return $xml;
	}

	/**
	 * Render one Meta / Facebook / Instagram Commerce XML <item> block.
	 *
	 * @param array $item Normalized item array.
	 * @return string
	 */
	public static function render_item_meta_xml( $item ) {
		$meta_avail = 'in stock';
		if ( 'out_of_stock' === $item['availability'] ) {
			$meta_avail = 'out of stock';
		} elseif ( 'backorder' === $item['availability'] ) {
			$meta_avail = 'available for order';
		}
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
		$xml .= '  <g:availability>' . self::xml_escape( $meta_avail ) . "</g:availability>\n";
		$xml .= '  <g:price>' . self::xml_escape( $item['price'] ) . "</g:price>\n";
		if ( ! empty( $item['sale_price'] ) ) {
			$xml .= '  <g:sale_price>' . self::xml_escape( $item['sale_price'] ) . "</g:sale_price>\n";
			if ( ! empty( $item['sale_price_effective_date'] ) ) {
				$xml .= '  <g:sale_price_effective_date>' . self::xml_escape( $item['sale_price_effective_date'] ) . "</g:sale_price_effective_date>\n";
			}
		}
		$xml .= '  <g:condition>' . self::xml_escape( $item['condition'] ) . "</g:condition>\n";
		$xml .= self::render_common_optional_xml( $item );
		$xml .= "</item>\n";
		return $xml;
	}

	/**
	 * Render one TSV row safely escaping tabs and line breaks.
	 *
	 * @param array $item Normalized item array.
	 * @return string
	 */
	public static function render_item_tsv( $item ) {
		$shipping_str = '';
		if ( ! empty( $item['shipping'] ) && is_array( $item['shipping'] ) ) {
			$shipping_str = $item['shipping']['country'] . ':' . $item['shipping']['service'] . ':' . $item['shipping']['price'];
		}
		$extra = ( ! empty( $item['additional_image_links'] ) && is_array( $item['additional_image_links'] ) )
			? implode( ',', array_slice( $item['additional_image_links'], 0, self::MAX_EXTRA_IMAGES ) )
			: '';

		$row = array(
			$item['id'],
			$item['item_group_id'],
			$item['title'],
			$item['description'],
			$item['link'],
			$item['image_link'],
			$extra,
			$item['availability'],
			$item['price'],
			$item['sale_price'],
			$item['sale_price_effective_date'],
			$item['condition'],
			$item['gtin'],
			$item['brand'],
			$item['mpn'],
			$item['identifier_exists'],
			$item['google_product_category'],
			$item['product_type'],
			$item['gender'],
			$item['age_group'],
			$item['color'],
			$item['size'],
			$item['material'],
			$item['pattern'],
			$item['shipping_weight'],
			$item['unit_pricing_measure'],
			$item['unit_pricing_base_measure'],
			$item['multipack'],
			$item['is_bundle'],
			$item['video_link'],
			$item['custom_label_0'],
			$item['custom_label_1'],
			$item['custom_label_2'],
			$item['custom_label_3'],
			$item['custom_label_4'],
			$shipping_str,
		);

		$clean = array();
		foreach ( $row as $val ) {
			$s       = str_replace( array( "\t", "\r", "\n" ), ' ', (string) $val );
			$clean[] = trim( $s );
		}
		return implode( "\t", $clean ) . "\n";
	}

	/**
	 * AJAX endpoint previewing IF/THEN rules, Title Optimizer, and auto custom labels on 3 real products.
	 */
	public static function ajax_preview_rules() {
		check_ajax_referer( 'feedvane_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'feedvane-for-woocommerce' ) ), 403 );
		}

		$feed_id = isset( $_POST['feed_id'] ) ? sanitize_key( wp_unslash( $_POST['feed_id'] ) ) : 'default';
		$base    = Feeds::get( $feed_id );
		$raw_in  = array(
			'rules'           => array(
				'exclude_categories'    => isset( $_POST['exclude_categories'] ) ? sanitize_text_field( wp_unslash( $_POST['exclude_categories'] ) ) : '',
				'exclude_tags'          => isset( $_POST['exclude_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['exclude_tags'] ) ) : '',
				'min_price'             => isset( $_POST['min_price'] ) ? sanitize_text_field( wp_unslash( $_POST['min_price'] ) ) : '',
				'max_price'             => isset( $_POST['max_price'] ) ? sanitize_text_field( wp_unslash( $_POST['max_price'] ) ) : '',
				'exclude_out_of_stock'  => ! empty( $_POST['exclude_out_of_stock'] ) ? 'yes' : 'no',
				'exclude_missing_image' => ! empty( $_POST['exclude_missing_image'] ) ? 'yes' : 'no',
			),
			'title_optimizer' => array(
				'template'     => isset( $_POST['title_template'] ) ? sanitize_text_field( wp_unslash( $_POST['title_template'] ) ) : '{title}',
				'dedupe_brand' => ! empty( $_POST['dedupe_brand'] ) ? 'yes' : 'no',
				'strip_promo'  => ! empty( $_POST['strip_promo'] ) ? 'yes' : 'no',
				'fix_all_caps' => ! empty( $_POST['fix_all_caps'] ) ? 'yes' : 'no',
			),
			'auto_labels'     => array(
				'price_tier_slot'     => isset( $_POST['price_tier_slot'] ) ? sanitize_text_field( wp_unslash( $_POST['price_tier_slot'] ) ) : '',
				'high_ticket_min'     => isset( $_POST['high_ticket_min'] ) ? sanitize_text_field( wp_unslash( $_POST['high_ticket_min'] ) ) : '100',
				'mid_tier_min'        => isset( $_POST['mid_tier_min'] ) ? sanitize_text_field( wp_unslash( $_POST['mid_tier_min'] ) ) : '35',
				'on_sale_slot'        => isset( $_POST['on_sale_slot'] ) ? sanitize_text_field( wp_unslash( $_POST['on_sale_slot'] ) ) : '',
				'low_stock_slot'      => isset( $_POST['low_stock_slot'] ) ? sanitize_text_field( wp_unslash( $_POST['low_stock_slot'] ) ) : '',
				'low_stock_threshold' => isset( $_POST['low_stock_threshold'] ) ? sanitize_text_field( wp_unslash( $_POST['low_stock_threshold'] ) ) : '5',
			),
		);
		$preview_profile                  = Feeds::normalize_profile( $raw_in, $base );
		$preview_profile['_preview_mode'] = true;

		$settings = Settings::get();
		$products = wc_get_products(
			array(
				'status'  => 'publish',
				'type'    => array( 'simple', 'variable', 'bundle', 'composite' ),
				'limit'   => 12,
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		$rows = array();
		foreach ( $products as $p ) {
			if ( count( $rows ) >= 3 ) {
				break;
			}
			if ( ! is_object( $p ) || self::is_password_protected_product( $p ) ) {
				continue;
			}
			$items = self::build_items_for_product( $p, $settings, $preview_profile );
			if ( empty( $items ) ) {
				continue;
			}
			$item   = $items[0];
			$labels = array();
			for ( $i = 0; $i <= 4; $i++ ) {
				if ( ! empty( $item[ 'custom_label_' . $i ] ) ) {
					$labels[ 'custom_label_' . $i ] = $item[ 'custom_label_' . $i ];
				}
			}
			$rows[] = array(
				'id'            => $item['id'],
				'titleBefore'   => $item['title_before'],
				'titleAfter'    => $item['title'],
				'price'         => ! empty( $item['sale_price'] ) ? $item['sale_price'] : $item['price'],
				'customLabels'  => $labels,
				'excluded'      => ! empty( $item['exclude_reason'] ),
				'excludeReason' => isset( $item['exclude_reason'] ) ? $item['exclude_reason'] : '',
			);
		}

		wp_send_json_success( array( 'items' => $rows ) );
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

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$tail = file_get_contents( $path, false, null, max( 0, (int) filesize( $path ) - 64 ) );
		return is_string( $tail ) && false !== strpos( $tail, '</rss>' );
	}

	/**
	 * Verify generated TSV file has a valid header and matching column counts.
	 *
	 * @param string $path Absolute path to temp TSV file.
	 * @return bool
	 */
	public static function validate_tsv_file( $path ) {
		if ( ! file_exists( $path ) || (int) filesize( $path ) < 20 ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'r' );
		if ( false === $handle ) {
			return false;
		}
		$header = fgets( $handle );
		if ( false === $header ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return false;
		}
		$expected_cols = count( self::tsv_columns() );
		$ok            = ( substr_count( $header, "\t" ) + 1 ) === $expected_cols;
		$checked       = 0;
		while ( $ok && $checked < 50 && ( $line = fgets( $handle ) ) !== false ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( '' === trim( $line ) ) {
				continue;
			}
			if ( ( substr_count( $line, "\t" ) + 1 ) !== $expected_cols ) {
				$ok = false;
			}
			$checked++;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return $ok;
	}

	/**
	 * Atomically replace live feed file with verified temporary file.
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		return @rename( $tmp_path, $live_path );
	}

	/**
	 * Mark run failed, remove temp file, and preserve existing live feed untouched.
	 *
	 * @param array  $state   Current run state.
	 * @param string $message Error message.
	 * @return array
	 */
	private static function fail_run( $state, $message ) {
		if ( ! empty( $state['tmp_path'] ) && file_exists( $state['tmp_path'] ) ) {
			wp_delete_file( $state['tmp_path'] );
		}
		$feed_id = isset( $state['feed_id'] ) ? (string) $state['feed_id'] : 'default';
		if ( 'default' === $feed_id ) {
			delete_option( Local_Auditor::IN_PROGRESS_KEY );
		}
		if ( ! empty( $state['run_id'] ) ) {
			Feeds::clear_active_run( (string) $state['run_id'] );
		}
		Settings::add_log( 'error', $message );

		$failed = array(
			'status'          => 'error',
			'run_id'          => isset( $state['run_id'] ) ? (string) $state['run_id'] : '',
			'feed_id'         => $feed_id,
			'format'          => isset( $state['format'] ) ? (string) $state['format'] : 'google_rss',
			'error'           => $message,
			'last_product_id' => isset( $state['last_product_id'] ) ? (int) $state['last_product_id'] : 0,
			'parent_count'    => isset( $state['parent_count'] ) ? (int) $state['parent_count'] : 0,
			'item_count'      => isset( $state['item_count'] ) ? (int) $state['item_count'] : 0,
			'updated_at'      => gmdate( 'c' ),
		);
		Feeds::set_run_state( $feed_id, $failed );
		return $failed;
	}

	/**
	 * Fetch last/current generation run state for the default feed (or specified profile).
	 *
	 * @param string $feed_id Feed profile ID.
	 * @return array
	 */
	public static function get_run_state( $feed_id = 'default' ) {
		return Feeds::get_run_state( $feed_id );
	}
}
