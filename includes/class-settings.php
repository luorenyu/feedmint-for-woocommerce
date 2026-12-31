<?php
/**
 * Plugin settings, token generation, uploads path, and bounded logging.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {

	const OPTION_KEY        = 'feedvane_settings';
	const LOGS_OPTION_KEY   = 'feedvane_logs';
	const MAX_LOG_ENTRIES   = 20;
	const VALID_SCHEDULES   = array( 'hourly', 'twicedaily', 'daily', 'manual' );
	const VALID_CONDITIONS  = array( 'new', 'refurbished', 'used' );
	const VALID_GENDERS     = array( 'male', 'female', 'unisex' );
	const VALID_AGE_GROUPS  = array( 'newborn', 'infant', 'toddler', 'kids', 'adult' );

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
			'default_gender'          => '',
			'default_age_group'       => '',
			'default_shipping_rule'   => '',
			'category_map'            => array(),
			'mpn_fallback_sku'        => 'yes',
			'exclude_out_of_stock'    => 'no',
			'fix_variation_jsonld'    => 'no',
			'dedupe_product_schema'   => 'no',
			'auto_purge_cache'        => 'no',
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
				'default_gender'          => '',
				'default_age_group'       => '',
				'default_shipping_rule'   => '',
				'category_map'            => array(),
				'mpn_fallback_sku'        => 'yes',
				'exclude_out_of_stock'    => 'no',
				'fix_variation_jsonld'    => 'no',
				'dedupe_product_schema'   => 'no',
				'auto_purge_cache'        => 'no',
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

		if ( array_key_exists( 'default_gender', $input ) ) {
			$gender                 = sanitize_key( (string) $input['default_gender'] );
			$next['default_gender'] = in_array( $gender, self::VALID_GENDERS, true ) ? $gender : '';
		}

		if ( array_key_exists( 'default_age_group', $input ) ) {
			$age_group                 = sanitize_key( (string) $input['default_age_group'] );
			$next['default_age_group'] = in_array( $age_group, self::VALID_AGE_GROUPS, true ) ? $age_group : '';
		}

		if ( array_key_exists( 'default_shipping_rule', $input ) ) {
			$next['default_shipping_rule'] = self::sanitize_shipping_rule( (string) $input['default_shipping_rule'] );
		}

		if ( array_key_exists( 'fix_variation_jsonld', $input ) ) {
			$next['fix_variation_jsonld'] = ( 'yes' === $input['fix_variation_jsonld'] ) ? 'yes' : 'no';
		}

		if ( array_key_exists( 'dedupe_product_schema', $input ) ) {
			$next['dedupe_product_schema'] = ( 'yes' === $input['dedupe_product_schema'] ) ? 'yes' : 'no';
		}

		if ( array_key_exists( 'auto_purge_cache', $input ) ) {
			$next['auto_purge_cache'] = ( 'yes' === $input['auto_purge_cache'] ) ? 'yes' : 'no';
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
	 * Return the absolute path to wp-content/uploads/feedvane-for-woocommerce (without trailing slash).
	 *
	 * @return string
	 */
	public static function get_uploads_dir() {
		$uploads = wp_upload_dir();
		$basedir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		return trailingslashit( $basedir ) . 'feedvane-for-woocommerce';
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
		return trailingslashit( $baseurl ) . 'feedvane-for-woocommerce/' . rawurlencode( $filename );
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
	 * Sanitize flat shipping rule string in format `CC:Service:Price [CURR]` (e.g. `US:Standard:4.99`).
	 *
	 * @param string $raw Raw rule input.
	 * @return string Clean rule string or empty if invalid/empty.
	 */
	public static function sanitize_shipping_rule( $raw ) {
		$trimmed = trim( sanitize_text_field( (string) $raw ) );
		if ( '' === $trimmed ) {
			return '';
		}
		$parts = array_map( 'trim', explode( ':', $trimmed, 3 ) );
		if ( count( $parts ) < 3 ) {
			return '';
		}
		$country = strtoupper( preg_replace( '/[^a-zA-Z]/', '', $parts[0] ) );
		$service = substr( sanitize_text_field( $parts[1] ), 0, 80 );
		if ( 2 !== strlen( $country ) || '' === $service ) {
			return '';
		}
		if ( 1 !== preg_match( '/^(\d+(?:\.\d{1,2})?)(?:\s+([A-Za-z]{3}))?$/', $parts[2], $m ) ) {
			return '';
		}
		$price = number_format( (float) $m[1], 2, '.', '' );
		$curr  = isset( $m[2] ) && '' !== $m[2] ? ' ' . strtoupper( $m[2] ) : '';
		return $country . ':' . $service . ':' . $price . $curr;
	}

	/**
	 * Parse flat shipping rule string into structured array.
	 *
	 * @param string $rule     Sanitized rule string.
	 * @param string $currency Fallback ISO-4217 currency.
	 * @return array|null
	 */
	public static function parse_shipping_rule( $rule, $currency = 'USD' ) {
		$clean = self::sanitize_shipping_rule( $rule );
		if ( '' === $clean ) {
			return null;
		}
		$parts = array_map( 'trim', explode( ':', $clean, 3 ) );
		if ( 1 !== preg_match( '/^(\d+(?:\.\d{1,2})?)(?:\s+([A-Z]{3}))?$/', $parts[2], $m ) ) {
			return null;
		}
		$curr = ! empty( $m[2] ) ? $m[2] : strtoupper( (string) $currency );
		return array(
			'country' => $parts[0],
			'service' => $parts[1],
			'price'   => number_format( (float) $m[1], 2, '.', '' ) . ' ' . $curr,
		);
	}

	/**
	 * Load bundled offline Google Product Taxonomy strings (delegates to Taxonomy loader).
	 *
	 * @return array
	 */
	public static function get_bundled_taxonomy() {
		return Taxonomy::get_paths( 250 );
	}
}
