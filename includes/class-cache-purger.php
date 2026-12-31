<?php
/**
 * Safe multi-plugin cache purge helper with bounded cache purge logs and opt-in hooks.
 * Never throws if no cache plugin is installed.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cache_Purger {

	const LOGS_OPTION_KEY = 'feedvane_cache_logs';
	const MAX_LOGS        = 20;

	/**
	 * Register opt-in cache purge hooks and admin-ajax quick actions.
	 */
	public static function init() {
		add_action( 'wp_ajax_feedvane_purge_cache', array( __CLASS__, 'ajax_purge_cache' ) );
		add_action( 'wp_ajax_feedvane_quick_enable_fixer', array( __CLASS__, 'ajax_quick_enable_fixer' ) );

		$settings = Settings::get();
		if ( isset( $settings['auto_purge_cache'] ) && 'yes' === $settings['auto_purge_cache'] ) {
			add_action( 'woocommerce_update_product', array( __CLASS__, 'purge_product' ), 20, 1 );
			add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'purge_product' ), 20, 1 );
		}
	}

	/**
	 * Detect active WordPress page cache plugins.
	 *
	 * @return array List of human-readable backend names.
	 */
	public static function detect_plugins() {
		$found = array();
		if ( function_exists( 'rocket_clean_domain' ) || function_exists( 'rocket_clean_post' ) ) {
			$found[] = 'WP Rocket';
		}
		if ( has_action( 'litespeed_purge_all' ) || has_action( 'litespeed_purge_post' ) || defined( 'LSCWP_V' ) ) {
			$found[] = 'LiteSpeed Cache';
		}
		if ( function_exists( 'w3tc_flush_all' ) || function_exists( 'w3tc_flush_post' ) ) {
			$found[] = 'W3 Total Cache';
		}
		if ( function_exists( 'wp_cache_post_change' ) || function_exists( 'wp_cache_clear_cache' ) ) {
			$found[] = 'WP Super Cache';
		}
		if ( function_exists( 'wpfc_clear_post_cache_by_id' ) || function_exists( 'wpfc_clear_all_cache' ) ) {
			$found[] = 'WP Fastest Cache';
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			$found[] = 'SG Optimizer';
		}
		return $found;
	}

	/**
	 * Safely purge entire store cache across installed cache plugins.
	 *
	 * @param string $reason Log reason.
	 * @return array Flushed backend names.
	 */
	public static function purge_store( $reason = 'manual' ) {
		$flushed = array();

		try {
			if ( function_exists( 'rocket_clean_domain' ) ) {
				rocket_clean_domain();
				$flushed[] = 'WP Rocket';
			}
			if ( has_action( 'litespeed_purge_all' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party LiteSpeed Cache integration hook.
				do_action( 'litespeed_purge_all' );
				$flushed[] = 'LiteSpeed Cache';
			}
			if ( function_exists( 'w3tc_flush_all' ) ) {
				w3tc_flush_all();
				$flushed[] = 'W3 Total Cache';
			}
			if ( function_exists( 'wp_cache_clear_cache' ) ) {
				wp_cache_clear_cache();
				$flushed[] = 'WP Super Cache';
			}
			if ( function_exists( 'wpfc_clear_all_cache' ) ) {
				wpfc_clear_all_cache();
				$flushed[] = 'WP Fastest Cache';
			}
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
				sg_cachepress_purge_cache();
				$flushed[] = 'SG Optimizer';
			}
		} catch ( \Throwable $e ) {
			self::add_log( 'warning', 'Cache purge error (' . $reason . '): ' . $e->getMessage() );
			return $flushed;
		}

		$msg = ! empty( $flushed )
			? sprintf( 'Purged store cache (%s): %s.', $reason, implode( ', ', $flushed ) )
			: sprintf( 'Cache purge requested (%s); no supported page cache plugin detected.', $reason );
		self::add_log( 'info', $msg );
		Settings::add_log( 'info', $msg );
		return $flushed;
	}

	/**
	 * Safely purge cache for a single product or variation post ID.
	 *
	 * @param int $post_id Product or variation ID.
	 * @return array Flushed backend names.
	 */
	public static function purge_product( $post_id ) {
		$pid     = absint( $post_id );
		$flushed = array();
		if ( $pid <= 0 ) {
			return $flushed;
		}

		try {
			if ( function_exists( 'rocket_clean_post' ) ) {
				rocket_clean_post( $pid );
				$flushed[] = 'WP Rocket';
			}
			if ( has_action( 'litespeed_purge_post' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party LiteSpeed Cache integration hook.
				do_action( 'litespeed_purge_post', $pid );
				$flushed[] = 'LiteSpeed Cache';
			}
			if ( function_exists( 'w3tc_flush_post' ) ) {
				w3tc_flush_post( $pid );
				$flushed[] = 'W3 Total Cache';
			}
			if ( function_exists( 'wp_cache_post_change' ) ) {
				wp_cache_post_change( $pid );
				$flushed[] = 'WP Super Cache';
			}
			if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
				wpfc_clear_post_cache_by_id( $pid );
				$flushed[] = 'WP Fastest Cache';
			}
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
				sg_cachepress_purge_cache( get_permalink( $pid ) );
				$flushed[] = 'SG Optimizer';
			}
		} catch ( \Throwable $e ) {
			self::add_log( 'warning', 'Product cache purge failed for #' . $pid . ': ' . $e->getMessage() );
			return $flushed;
		}

		if ( ! empty( $flushed ) ) {
			self::add_log( 'info', sprintf( 'Purged product #%d via %s.', $pid, implode( ', ', $flushed ) ) );
		}
		return $flushed;
	}

	/**
	 * Append a bounded cache purge log line.
	 *
	 * @param string $level   info|warning|error.
	 * @param string $message Message.
	 */
	public static function add_log( $level, $message ) {
		$logs = get_option( self::LOGS_OPTION_KEY, array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}
		array_unshift(
			$logs,
			array(
				'time'    => gmdate( 'c' ),
				'level'   => sanitize_key( (string) $level ),
				'message' => sanitize_text_field( (string) $message ),
			)
		);
		update_option( self::LOGS_OPTION_KEY, array_slice( $logs, 0, self::MAX_LOGS ), 'no' );
	}

	/**
	 * Return recent cache purge logs.
	 *
	 * @return array
	 */
	public static function get_logs() {
		$logs = get_option( self::LOGS_OPTION_KEY, array() );
		return is_array( $logs ) ? $logs : array();
	}

	/**
	 * AJAX handler for 1-click store cache purge button.
	 */
	public static function ajax_purge_cache() {
		check_ajax_referer( 'feedvane_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'feedvane-for-woocommerce' ) ), 403 );
		}
		$flushed = self::purge_store( 'admin-click' );
		$message = ! empty( $flushed )
			? sprintf(
				/* translators: %s: comma-separated cache plugin names */
				__( 'Cache purged via: %s.', 'feedvane-for-woocommerce' ),
				implode( ', ', $flushed )
			)
			: __( 'No supported page cache plugin detected. If you use Cloudflare/CDN, purge it from your host dashboard.', 'feedvane-for-woocommerce' );
		wp_send_json_success(
			array(
				'flushed' => $flushed,
				'message' => $message,
			)
		);
	}

	/**
	 * AJAX handler for 1-click opt-in variation JSON-LD fixer activation from Tab 4.
	 */
	public static function ajax_quick_enable_fixer() {
		check_ajax_referer( 'feedvane_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'feedvane-for-woocommerce' ) ), 403 );
		}
		$mode  = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'variation';
		$patch = array( 'fix_variation_jsonld' => 'yes' );
		if ( 'dedupe' === $mode || 'both' === $mode ) {
			$patch['dedupe_product_schema'] = 'yes';
		}
		Settings::update( $patch );
		Settings::add_log( 'info', 'Enabled opt-in storefront schema fixer (' . $mode . ').' );
		wp_send_json_success(
			array(
				'message' => __( 'Opt-in Variation JSON-LD Fixer enabled. Purge page cache and re-run Live URL Audit to verify.', 'feedvane-for-woocommerce' ),
			)
		);
	}
}
