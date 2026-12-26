<?php
/**
 * Plugin settings, token generation, uploads path, and bounded logging.
 *
 * @package FeedMint
 */

namespace FeedMint;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {

	const OPTION_KEY        = 'feedmint_settings';
	const LOGS_OPTION_KEY   = 'feedmint_logs';
	const MAX_LOG_ENTRIES   = 20;
	const VALID_SCHEDULES   = array( 'hourly', 'twicedaily', 'daily', 'manual' );
	const VALID_CONDITIONS  = array( 'new', 'refurbished', 'used' );

	/**
	 * Register any needed hooks (none currently required globally).
	 */
	public static function init() {
		// Ensure defaults exist without overwriting user preferences.
		if ( false === get_option( self::OPTION_KEY, false ) ) {
			self::ensure_defaults();
		}
	}

	/**
	 * Generate cryptographically secure lowercase hex string.
	 *
	 * @param int $byte_length Number of random bytes.
	 * @return string
	 */
	public static function random_hex( $byte_length ) {
		try {
			return bin2hex( random_bytes( (int) $byte_length ) );
		} catch ( \Exception $e ) {
			return strtolower( wp_generate_password( (int) $byte_length * 2, false, false ) );
		}
	}

	/**
	 * Return default settings array.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'feed_enabled'            => 'yes',
			'feed_filename'           => 'google-shopping-' . self::random_hex( 6 ) . '.xml',
			'site_token'              => self::random_hex( 16 ),
			'custom_verify_token'     => '',
			'schedule'                => 'daily',
			'default_brand'           => '',
			'default_condition'       => 'new',
			'default_google_category' => '',
			'category_map'            => array(),
			'mpn_fallback_sku'        => 'yes',
			'exclude_out_of_stock'    => 'no',
			'cloud_store_token'       => '',
		);
	}

	/**
	 * Ensure option exists with defaults and stable random filename/site_token.
	 *
	 * @return array
	 */
	public static function ensure_defaults() {
		$existing = get_option( self::OPTION_KEY, null );
		if ( is_array( $existing ) ) {
			$changed = false;
			if ( empty( $existing['feed_filename'] ) ) {
				$existing['feed_filename'] = 'google-shopping-' . self::random_hex( 6 ) . '.xml';
				$changed                   = true;
			}
			if ( empty( $existing['site_token'] ) ) {
				$existing['site_token'] = self::random_hex( 16 );
				$changed                = true;
			}
			$defaults = array_merge( self::defaults(), $existing );
			if ( $changed ) {
				update_option( self::OPTION_KEY, $defaults, 'no' );
			}
			return $defaults;
		}

		$defaults = self::defaults();
		add_option( self::OPTION_KEY, $defaults, '', 'no' );
		return $defaults;
	}

	/**
	 * Fetch merged plugin settings.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION_KEY, null );
		if ( ! is_array( $saved ) ) {
			return self::ensure_defaults();
		}
		return array_merge(
			array(
				'feed_enabled'            => 'yes',
				'feed_filename'           => '',
				'site_token'              => '',
				'custom_verify_token'     => '',
				'schedule'                => 'daily',
				'default_brand'           => '',
				'default_condition'       => 'new',
				'default_google_category' => '',
				'category_map'            => array(),
				'mpn_fallback_sku'        => 'yes',
				'exclude_out_of_stock'    => 'no',
				'cloud_store_token'       => '',
			),
			$saved
		);
	}

	/**
	 * Sanitize and persist settings updates.
	 *
	 * @param array $input Raw settings input (already unslashed).
	 * @return array Updated settings array.
	 */
	public static function update( $input ) {
		$current = self::get();
		$next    = $current;

		if ( array_key_exists( 'feed_enabled', $input ) ) {
			$next['feed_enabled'] = ( 'yes' === $input['feed_enabled'] ) ? 'yes' : 'no';
		}

		if ( array_key_exists( 'schedule', $input ) ) {
			$schedule         = sanitize_key( (string) $input['schedule'] );
			$next['schedule'] = in_array( $schedule, self::VALID_SCHEDULES, true ) ? $schedule : 'daily';
		}

		if ( array_key_exists( 'default_brand', $input ) ) {
			$next['default_brand'] = sanitize_text_field( (string) $input['default_brand'] );
		}

		if ( array_key_exists( 'default_condition', $input ) ) {
			$condition                 = sanitize_key( (string) $input['default_condition'] );
			$next['default_condition'] = in_array( $condition, self::VALID_CONDITIONS, true ) ? $condition : 'new';
		}

		if ( array_key_exists( 'default_google_category', $input ) ) {
			$next['default_google_category'] = sanitize_text_field( (string) $input['default_google_category'] );
		}

		if ( array_key_exists( 'category_map', $input ) && is_array( $input['category_map'] ) ) {
			$clean_map = array();
			foreach ( $input['category_map'] as $term_id => $gcat ) {
				$tid = absint( $term_id );
				$val = sanitize_text_field( (string) $gcat );
				if ( $tid > 0 && '' !== $val ) {
					$clean_map[ $tid ] = $val;
				}
			}
			$next['category_map'] = $clean_map;
		}

		if ( array_key_exists( 'mpn_fallback_sku', $input ) ) {
			$next['mpn_fallback_sku'] = ( 'yes' === $input['mpn_fallback_sku'] ) ? 'yes' : 'no';
		}

		if ( array_key_exists( 'exclude_out_of_stock', $input ) ) {
			$next['exclude_out_of_stock'] = ( 'yes' === $input['exclude_out_of_stock'] ) ? 'yes' : 'no';
		}

		if ( array_key_exists( 'custom_verify_token', $input ) ) {
			$tok                         = preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $input['custom_verify_token'] );
			$next['custom_verify_token'] = is_string( $tok ) ? substr( $tok, 0, 128 ) : '';
		}

		if ( array_key_exists( 'cloud_store_token', $input ) ) {
			$stok                      = preg_replace( '/[^a-zA-Z0-9_\-\.]/', '', (string) $input['cloud_store_token'] );
			$next['cloud_store_token'] = is_string( $stok ) ? substr( $stok, 0, 256 ) : '';
		}

		update_option( self::OPTION_KEY, $next, 'no' );
		return $next;
	}

	/**
	 * Regenerate the unguessable XML filename and remove the old file safely.
	 *
	 * @return string New filename.
	 */
	public static function regenerate_feed_filename() {
		$current  = self::get();
		$old_file = self::get_feed_file_path();

		$current['feed_filename'] = 'google-shopping-' . self::random_hex( 6 ) . '.xml';
		update_option( self::OPTION_KEY, $current, 'no' );

		if ( $old_file && is_file( $old_file ) ) {
			wp_delete_file( $old_file );
		}

		self::add_log( 'info', 'Regenerated feed filename: ' . $current['feed_filename'] );
		return $current['feed_filename'];
	}

	/**
	 * Return the active verification token printed in the XML header comment.
	 *
	 * @return string
	 */
	public static function get_effective_verify_token() {
		$settings = self::get();
		if ( '' !== trim( (string) $settings['custom_verify_token'] ) ) {
			return trim( (string) $settings['custom_verify_token'] );
		}
		if ( '' === trim( (string) $settings['site_token'] ) ) {
			$settings = self::ensure_defaults();
		}
		return (string) $settings['site_token'];
	}

	/**
	 * Return the absolute path to wp-content/uploads/feedmint (without trailing slash).
	 *
	 * @return string
	 */
	public static function get_uploads_dir() {
		$uploads = wp_upload_dir();
		$basedir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		return trailingslashit( $basedir ) . 'feedmint';
	}

	/**
	 * Ensure the uploads directory exists with a minimal index.php guard.
	 *
	 * @return string Absolute directory path.
	 */
	public static function ensure_uploads_dir() {
		$dir = self::get_uploads_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$index_file = trailingslashit( $dir ) . 'index.php';
		if ( is_dir( $dir ) && ! file_exists( $index_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
		}
		return $dir;
	}

	/**
	 * Return sanitized absolute path to the live XML feed file.
	 *
	 * @return string
	 */
	public static function get_feed_file_path() {
		$settings = self::get();
		$filename = basename( (string) $settings['feed_filename'] );
		if ( '' === $filename || 1 !== preg_match( '/^google-shopping-[a-f0-9]{12}\.xml$/', $filename ) ) {
			$settings = self::ensure_defaults();
			$filename = basename( (string) $settings['feed_filename'] );
		}
		return trailingslashit( self::get_uploads_dir() ) . $filename;
	}

	/**
	 * Return public URL to the live XML feed file.
	 *
	 * @return string
	 */
	public static function get_feed_url() {
		$uploads  = wp_upload_dir();
		$baseurl  = isset( $uploads['baseurl'] ) ? $uploads['baseurl'] : '';
		$settings = self::get();
		$filename = basename( (string) $settings['feed_filename'] );
		return trailingslashit( $baseurl ) . 'feedmint/' . rawurlencode( $filename );
	}

	/**
	 * Append a concise log line (retaining only the last 20 entries).
	 *
	 * @param string $level   info|warning|error.
	 * @param string $message Log text.
	 */
	public static function add_log( $level, $message ) {
		$allowed = array( 'info', 'warning', 'error' );
		$lvl     = in_array( $level, $allowed, true ) ? $level : 'info';
		$logs    = get_option( self::LOGS_OPTION_KEY, array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}

		array_unshift(
			$logs,
			array(
				'time'    => gmdate( 'c' ),
				'level'   => $lvl,
				'message' => sanitize_text_field( (string) $message ),
			)
		);

		$logs = array_slice( $logs, 0, self::MAX_LOG_ENTRIES );
		update_option( self::LOGS_OPTION_KEY, $logs, 'no' );
	}

	/**
	 * Fetch recent logs.
	 *
	 * @return array
	 */
	public static function get_logs() {
		$logs = get_option( self::LOGS_OPTION_KEY, array() );
		return is_array( $logs ) ? $logs : array();
	}

	/**
	 * Load bundled offline Google Product Taxonomy strings.
	 *
	 * @return array
	 */
	public static function get_bundled_taxonomy() {
		$path = FEEDMINT_PLUGIN_DIR . 'data/google-taxonomy.json';
		if ( ! is_readable( $path ) ) {
			return array();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = file_get_contents( $path );
		if ( false === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}
}
