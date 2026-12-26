<?php
/**
 * Full official Google Product Taxonomy loader and AJAX fuzzy search.
 *
 * @package FeedMint
 */

namespace FeedMint;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Taxonomy {

	const DATA_FILE = 'data/google-taxonomy.txt';

	/**
	 * Cached parsed entries for the current PHP request.
	 *
	 * @var array|null
	 */
	private static $entries = null;

	/**
	 * Register admin-ajax handler for taxonomy search.
	 */
	public static function init() {
		add_action( 'wp_ajax_feedmint_search_taxonomy', array( __CLASS__, 'ajax_search' ) );
	}

	/**
	 * Load and parse bundled taxonomy-with-ids.en-US.txt file lazily.
	 *
	 * @return array List of entries: array( 'id' => string, 'path' => string, 'label' => string, 'lower' => string ).
	 */
	public static function load_all() {
		if ( null !== self::$entries ) {
			return self::$entries;
		}

		self::$entries = array();
		$file          = FEEDMINT_PLUGIN_DIR . self::DATA_FILE;
		if ( ! is_readable( $file ) ) {
			return self::$entries;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file, 'r' );
		if ( false === $handle ) {
			return self::$entries;
		}

		while ( ( $line = fgets( $handle ) ) !== false ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$trimmed = trim( $line );
			if ( '' === $trimmed || '#' === $trimmed[0] ) {
				continue;
			}
			$pos = strpos( $trimmed, ' - ' );
			if ( false === $pos ) {
				continue;
			}
			$id   = trim( substr( $trimmed, 0, $pos ) );
			$path = trim( substr( $trimmed, $pos + 3 ) );
			if ( '' === $id || '' === $path ) {
				continue;
			}
			self::$entries[] = array(
				'id'    => $id,
				'path'  => $path,
				'label' => $id . ' - ' . $path,
				'lower' => strtolower( $id . ' - ' . $path ),
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return self::$entries;
	}

	/**
	 * Return total number of taxonomy entries loaded.
	 *
	 * @return int
	 */
	public static function count() {
		return count( self::load_all() );
	}

	/**
	 * Fuzzy search taxonomy entries by numeric ID or space-separated path tokens.
	 *
	 * @param string $query Search query.
	 * @param int    $limit Maximum results (default 25).
	 * @return array List of array( 'id' => string, 'path' => string, 'label' => string ).
	 */
	public static function search( $query, $limit = 25 ) {
		$all   = self::load_all();
		$limit = max( 1, min( 50, (int) $limit ) );
		$q     = trim( (string) $query );

		if ( '' === $q ) {
			$out = array();
			foreach ( array_slice( $all, 0, $limit ) as $entry ) {
				$out[] = array(
					'id'    => $entry['id'],
					'path'  => $entry['path'],
					'label' => $entry['label'],
				);
			}
			return $out;
		}

		$is_numeric = ( 1 === preg_match( '/^\d+$/', $q ) );
		$tokens     = preg_split( '/[\s>\/,]+/', strtolower( $q ) );
		$tokens     = is_array( $tokens ) ? array_values( array_filter( $tokens, 'strlen' ) ) : array( strtolower( $q ) );

		$exact_id = array();
		$prefix   = array();
		$partial  = array();

		foreach ( $all as $entry ) {
			if ( $is_numeric ) {
				if ( $entry['id'] === $q ) {
					$exact_id[] = $entry;
				} elseif ( 0 === strpos( $entry['id'], $q ) ) {
					$prefix[] = $entry;
				}
				continue;
			}

			$matched = true;
			foreach ( $tokens as $tok ) {
				if ( false === strpos( $entry['lower'], $tok ) ) {
					$matched = false;
					break;
				}
			}
			if ( ! $matched ) {
				continue;
			}

			$leaf_pos = strrpos( $entry['path'], '>' );
			$leaf     = false !== $leaf_pos ? strtolower( trim( substr( $entry['path'], $leaf_pos + 1 ) ) ) : strtolower( $entry['path'] );
			if ( false !== strpos( $leaf, $tokens[ count( $tokens ) - 1 ] ) ) {
				$prefix[] = $entry;
			} else {
				$partial[] = $entry;
			}

			if ( ( count( $exact_id ) + count( $prefix ) ) >= ( $limit * 4 ) ) {
				// Enough strong matches collected to keep search snappy.
				break;
			}
		}

		$combined = array_merge( $exact_id, $prefix, $partial );
		$results  = array();
		foreach ( array_slice( $combined, 0, $limit ) as $entry ) {
			$results[] = array(
				'id'    => $entry['id'],
				'path'  => $entry['path'],
				'label' => $entry['label'],
			);
		}
		return $results;
	}

	/**
	 * Return plain path strings (backwards-compatibility helper for older callers).
	 *
	 * @param int $limit Max entries to return.
	 * @return array
	 */
	public static function get_paths( $limit = 200 ) {
		$all = self::load_all();
		$out = array();
		foreach ( array_slice( $all, 0, max( 1, (int) $limit ) ) as $entry ) {
			$out[] = $entry['path'];
		}
		return $out;
	}

	/**
	 * Check whether a Google Product Category string maps to Apparel & Accessories.
	 *
	 * @param string $gcat Category ID, path, or "ID - Path" label.
	 * @return bool
	 */
	public static function is_apparel_category( $gcat ) {
		$val = trim( (string) $gcat );
		if ( '' === $val ) {
			return false;
		}
		if ( false !== stripos( $val, 'Apparel & Accessories' ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^(?:166|1604|212|2271|187|5322|5598)\b/', $val ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^(\d+)\s*$/', $val, $m ) ) {
			foreach ( self::load_all() as $entry ) {
				if ( $entry['id'] === $m[1] ) {
					return false !== stripos( $entry['path'], 'Apparel & Accessories' );
				}
			}
		}
		return false;
	}

	/**
	 * Handle admin-ajax taxonomy autocomplete search request.
	 */
	public static function ajax_search() {
		check_ajax_referer( 'feedmint_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'feedmint-for-woocommerce' ) ), 403 );
		}

		$query = isset( $_REQUEST['q'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['q'] ) ) : '';
		$limit = isset( $_REQUEST['limit'] ) ? absint( wp_unslash( $_REQUEST['limit'] ) ) : 25;
		wp_send_json_success(
			array(
				'items' => self::search( $query, $limit > 0 ? $limit : 25 ),
				'total' => self::count(),
			)
		);
	}
}
