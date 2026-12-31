<?php
/**
 * Multi-feed profile manager (Google Shopping RSS 2.0, Meta XML, Merchant TSV).
 * Preserves the original primary feed (`id: default`) at google-shopping-<12-hex>.xml.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Feeds {

	const OPTION_KEY        = 'feedvane_feeds';
	const RUN_STATES_OPTION = 'feedvane_feed_run_states';
	const ACTIVE_RUNS_KEY   = 'feedvane_active_runs';
	const VALID_FORMATS     = array( 'google_rss', 'meta_xml', 'merchant_tsv' );
	const VALID_SLOTS       = array( '', '0', '1', '2', '3', '4' );

	/**
	 * Default filename prefix and extension for each channel format.
	 *
	 * @param string $format Channel format key.
	 * @return array array( 'prefix' => string, 'ext' => string ).
	 */
	public static function format_meta( $format ) {
		if ( 'meta_xml' === $format ) {
			return array(
				'prefix' => 'meta-catalog-',
				'ext'    => '.xml',
				'label'  => __( 'Meta / Facebook / Instagram XML', 'feedvane-for-woocommerce' ),
			);
		}
		if ( 'merchant_tsv' === $format ) {
			return array(
				'prefix' => 'merchant-feed-',
				'ext'    => '.tsv',
				'label'  => __( 'Google / Merchant TSV', 'feedvane-for-woocommerce' ),
			);
		}
		return array(
			'prefix' => 'google-shopping-',
			'ext'    => '.xml',
			'label'  => __( 'Google Shopping RSS 2.0 XML', 'feedvane-for-woocommerce' ),
		);
	}

	/**
	 * Generate a unique unguessable filename for a channel format.
	 *
	 * @param string $format Format key.
	 * @return string
	 */
	public static function generate_filename( $format ) {
		$meta = self::format_meta( $format );
		return $meta['prefix'] . Settings::random_hex( 6 ) . $meta['ext'];
	}

	/**
	 * Return default rules structure.
	 *
	 * @param string $exclude_oos Legacy exclude_out_of_stock flag.
	 * @return array
	 */
	public static function default_rules( $exclude_oos = 'no' ) {
		return array(
			'exclude_categories'    => array(),
			'exclude_tags'          => array(),
			'min_price'             => '',
			'max_price'             => '',
			'exclude_out_of_stock'  => ( 'yes' === $exclude_oos ) ? 'yes' : 'no',
			'exclude_missing_image' => 'no',
		);
	}

	/**
	 * Return default title optimizer structure.
	 *
	 * @return array
	 */
	public static function default_title_optimizer() {
		return array(
			'template'     => '{title}',
			'dedupe_brand' => 'yes',
			'strip_promo'  => 'no',
			'fix_all_caps' => 'no',
		);
	}

	/**
	 * Return default auto custom label rule structure.
	 *
	 * @return array
	 */
	public static function default_auto_labels() {
		return array(
			'price_tier_slot'     => '',
			'high_ticket_min'     => 100,
			'mid_tier_min'        => 35,
			'on_sale_slot'        => '',
			'low_stock_slot'      => '',
			'low_stock_threshold' => 5,
		);
	}

	/**
	 * Build normalized profile array from partial input.
	 *
	 * @param array $raw      Raw profile input.
	 * @param array $fallback Base profile to merge onto.
	 * @return array
	 */
	public static function normalize_profile( $raw, $fallback = array() ) {
		$base = array_merge(
			array(
				'id'                       => 'default',
				'name'                     => __( 'Primary Google Shopping Feed', 'feedvane-for-woocommerce' ),
				'format'                   => 'google_rss',
				'filename'                 => '',
				'enabled'                  => 'yes',
				'target_language'          => '',
				'target_currency'          => '',
				'include_grouped_children' => 'no',
				'shipping_rule'            => '',
				'rules'                    => self::default_rules(),
				'title_optimizer'          => self::default_title_optimizer(),
				'auto_labels'              => self::default_auto_labels(),
			),
			is_array( $fallback ) ? $fallback : array()
		);

		$profile = $base;
		if ( isset( $raw['id'] ) && '' !== sanitize_key( (string) $raw['id'] ) ) {
			$profile['id'] = sanitize_key( (string) $raw['id'] );
		}
		if ( isset( $raw['name'] ) ) {
			$name            = sanitize_text_field( (string) $raw['name'] );
			$profile['name'] = '' !== $name ? substr( $name, 0, 100 ) : $base['name'];
		}
		if ( isset( $raw['format'] ) ) {
			$fmt               = sanitize_key( (string) $raw['format'] );
			$profile['format'] = in_array( $fmt, self::VALID_FORMATS, true ) ? $fmt : 'google_rss';
		}
		if ( 'default' === $profile['id'] ) {
			$settings            = Settings::get();
			$profile['format']   = 'google_rss';
			$profile['filename'] = basename( (string) $settings['feed_filename'] );
			$profile['enabled']  = $settings['feed_enabled'];
		} else {
			if ( isset( $raw['filename'] ) && '' !== trim( (string) $raw['filename'] ) ) {
				$profile['filename'] = basename( (string) $raw['filename'] );
			}
			if ( ! self::is_valid_filename( $profile['filename'], $profile['format'] ) ) {
				$profile['filename'] = self::generate_filename( $profile['format'] );
			}
			if ( array_key_exists( 'enabled', $raw ) ) {
				$profile['enabled'] = ( 'yes' === $raw['enabled'] ) ? 'yes' : 'no';
			}
		}

		if ( array_key_exists( 'target_language', $raw ) ) {
			$lang                       = preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $raw['target_language'] );
			$profile['target_language'] = is_string( $lang ) ? substr( $lang, 0, 20 ) : '';
		}
		if ( array_key_exists( 'target_currency', $raw ) ) {
			$curr                       = strtoupper( preg_replace( '/[^a-zA-Z]/', '', (string) $raw['target_currency'] ) );
			$profile['target_currency'] = ( is_string( $curr ) && 3 === strlen( $curr ) ) ? $curr : '';
		}
		if ( array_key_exists( 'include_grouped_children', $raw ) ) {
			$profile['include_grouped_children'] = ( 'yes' === $raw['include_grouped_children'] ) ? 'yes' : 'no';
		}
		if ( array_key_exists( 'shipping_rule', $raw ) ) {
			$profile['shipping_rule'] = Settings::sanitize_shipping_rule( (string) $raw['shipping_rule'] );
		}

		// Rules.
		$base_rules = array_merge( self::default_rules(), is_array( $base['rules'] ) ? $base['rules'] : array() );
		$in_rules   = isset( $raw['rules'] ) && is_array( $raw['rules'] ) ? $raw['rules'] : array();
		if ( array_key_exists( 'exclude_categories', $in_rules ) ) {
			$cats = is_array( $in_rules['exclude_categories'] ) ? $in_rules['exclude_categories'] : explode( ',', (string) $in_rules['exclude_categories'] );
			$cats = array_values( array_unique( array_filter( array_map( 'absint', $cats ) ) ) );
			$base_rules['exclude_categories'] = $cats;
		}
		if ( array_key_exists( 'exclude_tags', $in_rules ) ) {
			$tags = is_array( $in_rules['exclude_tags'] ) ? $in_rules['exclude_tags'] : explode( ',', (string) $in_rules['exclude_tags'] );
			$clean_tags = array();
			foreach ( $tags as $t ) {
				$s = sanitize_text_field( trim( (string) $t ) );
				if ( '' !== $s ) {
					$clean_tags[] = $s;
				}
			}
			$base_rules['exclude_tags'] = array_values( array_unique( $clean_tags ) );
		}
		if ( array_key_exists( 'min_price', $in_rules ) ) {
			$mp                      = trim( (string) $in_rules['min_price'] );
			$base_rules['min_price'] = ( '' !== $mp && is_numeric( $mp ) && (float) $mp >= 0 ) ? (string) round( (float) $mp, 2 ) : '';
		}
		if ( array_key_exists( 'max_price', $in_rules ) ) {
			$xp                      = trim( (string) $in_rules['max_price'] );
			$base_rules['max_price'] = ( '' !== $xp && is_numeric( $xp ) && (float) $xp >= 0 ) ? (string) round( (float) $xp, 2 ) : '';
		}
		if ( array_key_exists( 'exclude_out_of_stock', $in_rules ) ) {
			$base_rules['exclude_out_of_stock'] = ( 'yes' === $in_rules['exclude_out_of_stock'] ) ? 'yes' : 'no';
		}
		if ( array_key_exists( 'exclude_missing_image', $in_rules ) ) {
			$base_rules['exclude_missing_image'] = ( 'yes' === $in_rules['exclude_missing_image'] ) ? 'yes' : 'no';
		}
		$profile['rules'] = $base_rules;

		// Title optimizer.
		$base_title = array_merge( self::default_title_optimizer(), is_array( $base['title_optimizer'] ) ? $base['title_optimizer'] : array() );
		$in_title   = isset( $raw['title_optimizer'] ) && is_array( $raw['title_optimizer'] ) ? $raw['title_optimizer'] : array();
		if ( array_key_exists( 'template', $in_title ) ) {
			$tpl                    = sanitize_text_field( (string) $in_title['template'] );
			$base_title['template'] = '' !== trim( $tpl ) ? substr( $tpl, 0, 200 ) : '{title}';
		}
		if ( array_key_exists( 'dedupe_brand', $in_title ) ) {
			$base_title['dedupe_brand'] = ( 'yes' === $in_title['dedupe_brand'] ) ? 'yes' : 'no';
		}
		if ( array_key_exists( 'strip_promo', $in_title ) ) {
			$base_title['strip_promo'] = ( 'yes' === $in_title['strip_promo'] ) ? 'yes' : 'no';
		}
		if ( array_key_exists( 'fix_all_caps', $in_title ) ) {
			$base_title['fix_all_caps'] = ( 'yes' === $in_title['fix_all_caps'] ) ? 'yes' : 'no';
		}
		$profile['title_optimizer'] = $base_title;

		// Auto custom labels.
		$base_lbl = array_merge( self::default_auto_labels(), is_array( $base['auto_labels'] ) ? $base['auto_labels'] : array() );
		$in_lbl   = isset( $raw['auto_labels'] ) && is_array( $raw['auto_labels'] ) ? $raw['auto_labels'] : array();
		foreach ( array( 'price_tier_slot', 'on_sale_slot', 'low_stock_slot' ) as $slot_key ) {
			if ( array_key_exists( $slot_key, $in_lbl ) ) {
				$val                    = trim( (string) $in_lbl[ $slot_key ] );
				$base_lbl[ $slot_key ]  = in_array( $val, self::VALID_SLOTS, true ) ? $val : '';
			}
		}
		if ( array_key_exists( 'high_ticket_min', $in_lbl ) ) {
			$base_lbl['high_ticket_min'] = is_numeric( $in_lbl['high_ticket_min'] ) ? max( 0, round( (float) $in_lbl['high_ticket_min'], 2 ) ) : 100;
		}
		if ( array_key_exists( 'mid_tier_min', $in_lbl ) ) {
			$base_lbl['mid_tier_min'] = is_numeric( $in_lbl['mid_tier_min'] ) ? max( 0, round( (float) $in_lbl['mid_tier_min'], 2 ) ) : 35;
		}
		if ( array_key_exists( 'low_stock_threshold', $in_lbl ) ) {
			$base_lbl['low_stock_threshold'] = max( 0, absint( $in_lbl['low_stock_threshold'] ) );
		}
		$profile['auto_labels'] = $base_lbl;

		return $profile;
	}

	/**
	 * Check filename strictly matches expected format pattern.
	 *
	 * @param string $filename Filename without directory.
	 * @param string $format   Channel format.
	 * @return bool
	 */
	public static function is_valid_filename( $filename, $format ) {
		$name = basename( (string) $filename );
		if ( 'meta_xml' === $format ) {
			return 1 === preg_match( '/^meta-catalog-[a-f0-9]{12}\.xml$/', $name );
		}
		if ( 'merchant_tsv' === $format ) {
			return 1 === preg_match( '/^merchant-feed-[a-f0-9]{12}\.tsv$/', $name );
		}
		return 1 === preg_match( '/^google-shopping-[a-f0-9]{12}\.xml$/', $name );
	}

	/**
	 * Return all feed profiles keyed by ID, always ensuring 'default' exists and mirrors Settings.
	 *
	 * @return array
	 */
	public static function get_all() {
		$settings = Settings::get();
		$stored   = get_option( self::OPTION_KEY, null );
		$feeds    = is_array( $stored ) ? $stored : array();

		$default_seed = array(
			'id'            => 'default',
			'name'          => __( 'Primary Google Shopping Feed', 'feedvane-for-woocommerce' ),
			'format'        => 'google_rss',
			'filename'      => basename( (string) $settings['feed_filename'] ),
			'enabled'       => $settings['feed_enabled'],
			'shipping_rule' => isset( $settings['default_shipping_rule'] ) ? (string) $settings['default_shipping_rule'] : '',
			'rules'         => self::default_rules( $settings['exclude_out_of_stock'] ),
		);

		$out = array();
		if ( isset( $feeds['default'] ) && is_array( $feeds['default'] ) ) {
			$out['default'] = self::normalize_profile(
				array(
					'id'       => 'default',
					'format'   => 'google_rss',
					'filename' => basename( (string) $settings['feed_filename'] ),
					'enabled'  => $settings['feed_enabled'],
				),
				$feeds['default']
			);
		} else {
			$out['default'] = self::normalize_profile( $default_seed );
		}

		foreach ( $feeds as $id => $raw ) {
			if ( 'default' === $id || ! is_array( $raw ) ) {
				continue;
			}
			$clean_id         = sanitize_key( (string) $id );
			$raw['id']        = $clean_id;
			$out[ $clean_id ] = self::normalize_profile( $raw );
		}

		if ( null === $stored ) {
			add_option( self::OPTION_KEY, $out, '', 'no' );
		}

		return $out;
	}

	/**
	 * Fetch one feed profile by ID (falls back to 'default').
	 *
	 * @param string $feed_id Profile ID.
	 * @return array
	 */
	public static function get( $feed_id = 'default' ) {
		$all = self::get_all();
		$key = sanitize_key( (string) $feed_id );
		if ( isset( $all[ $key ] ) ) {
			return $all[ $key ];
		}
		return $all['default'];
	}

	/**
	 * Create a new feed profile.
	 *
	 * @param array $input Profile attributes.
	 * @return array Newly created profile.
	 */
	public static function create( $input ) {
		$all    = self::get_all();
		$format = isset( $input['format'] ) ? sanitize_key( (string) $input['format'] ) : 'google_rss';
		if ( ! in_array( $format, self::VALID_FORMATS, true ) ) {
			$format = 'google_rss';
		}

		$id             = 'feed_' . Settings::random_hex( 4 );
		$input['id']    = $id;
		$input['format'] = $format;
		if ( empty( $input['filename'] ) ) {
			$input['filename'] = self::generate_filename( $format );
		}

		$profile    = self::normalize_profile( $input );
		$all[ $id ] = $profile;
		update_option( self::OPTION_KEY, $all, 'no' );
		Settings::add_log( 'info', 'Created feed profile ' . $profile['name'] . ' (' . $profile['format'] . ').' );
		return $profile;
	}

	/**
	 * Update an existing feed profile.
	 *
	 * @param string $feed_id Profile ID.
	 * @param array  $input   Updated attributes.
	 * @return array Updated profile.
	 */
	public static function update( $feed_id, $input ) {
		$all = self::get_all();
		$key = sanitize_key( (string) $feed_id );
		if ( ! isset( $all[ $key ] ) ) {
			$key = 'default';
		}

		$existing    = $all[ $key ];
		$input['id'] = $key;
		$updated     = self::normalize_profile( $input, $existing );

		if ( 'default' === $key ) {
			// Keep Settings in sync for v1.1.0 backwards compatibility.
			$settings_patch = array();
			if ( array_key_exists( 'enabled', $input ) ) {
				$settings_patch['feed_enabled'] = $updated['enabled'];
			}
			if ( isset( $input['rules'] ) && is_array( $input['rules'] ) && array_key_exists( 'exclude_out_of_stock', $input['rules'] ) ) {
				$settings_patch['exclude_out_of_stock'] = $updated['rules']['exclude_out_of_stock'];
			}
			if ( array_key_exists( 'shipping_rule', $input ) ) {
				$settings_patch['default_shipping_rule'] = $updated['shipping_rule'];
			}
			if ( ! empty( $settings_patch ) ) {
				Settings::update( $settings_patch );
			}
		} elseif ( $existing['format'] !== $updated['format'] ) {
			$old_path            = self::get_file_path( $existing );
			$updated['filename'] = self::generate_filename( $updated['format'] );
			if ( $old_path && is_file( $old_path ) ) {
				wp_delete_file( $old_path );
			}
		}

		$all[ $key ] = $updated;
		update_option( self::OPTION_KEY, $all, 'no' );
		return $updated;
	}

	/**
	 * Clone an existing feed profile with a fresh filename and ID.
	 *
	 * @param string $source_id Source profile ID.
	 * @return array Cloned profile.
	 */
	public static function clone_profile( $source_id ) {
		$source = self::get( $source_id );
		$clone  = $source;
		unset( $clone['id'], $clone['filename'] );
		$clone['name'] = $source['name'] . ' (Copy)';
		return self::create( $clone );
	}

	/**
	 * Delete a non-default feed profile and its generated file.
	 *
	 * @param string $feed_id Profile ID.
	 * @return bool True if deleted.
	 */
	public static function delete( $feed_id ) {
		$key = sanitize_key( (string) $feed_id );
		if ( '' === $key || 'default' === $key ) {
			return false;
		}
		$all = self::get_all();
		if ( ! isset( $all[ $key ] ) ) {
			return false;
		}
		$path = self::get_file_path( $all[ $key ] );
		if ( $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
		unset( $all[ $key ] );
		update_option( self::OPTION_KEY, $all, 'no' );

		$states = get_option( self::RUN_STATES_OPTION, array() );
		if ( is_array( $states ) && isset( $states[ $key ] ) ) {
			unset( $states[ $key ] );
			update_option( self::RUN_STATES_OPTION, $states, 'no' );
		}
		Settings::add_log( 'info', 'Deleted feed profile ' . $key . '.' );
		return true;
	}

	/**
	 * Regenerate a profile filename and remove its old file.
	 *
	 * @param string $feed_id Profile ID.
	 * @return string New filename.
	 */
	public static function regenerate_filename( $feed_id = 'default' ) {
		$key = sanitize_key( (string) $feed_id );
		if ( 'default' === $key ) {
			$filename = Settings::regenerate_feed_filename();
			$all      = self::get_all();
			$all['default']['filename'] = $filename;
			update_option( self::OPTION_KEY, $all, 'no' );
			return $filename;
		}

		$all = self::get_all();
		if ( ! isset( $all[ $key ] ) ) {
			return Settings::regenerate_feed_filename();
		}
		$old_path                = self::get_file_path( $all[ $key ] );
		$new_filename            = self::generate_filename( $all[ $key ]['format'] );
		$all[ $key ]['filename'] = $new_filename;
		update_option( self::OPTION_KEY, $all, 'no' );

		if ( $old_path && is_file( $old_path ) ) {
			wp_delete_file( $old_path );
		}
		Settings::add_log( 'info', 'Regenerated filename for feed ' . $key . ': ' . $new_filename );
		return $new_filename;
	}

	/**
	 * Return absolute file path for a feed profile.
	 *
	 * @param array|string $profile_or_id Profile array or ID.
	 * @return string
	 */
	public static function get_file_path( $profile_or_id = 'default' ) {
		$profile = is_array( $profile_or_id ) ? $profile_or_id : self::get( $profile_or_id );
		if ( ! isset( $profile['id'] ) || 'default' === $profile['id'] ) {
			return Settings::get_feed_file_path();
		}
		$filename = basename( (string) $profile['filename'] );
		if ( ! self::is_valid_filename( $filename, $profile['format'] ) ) {
			$filename = self::generate_filename( $profile['format'] );
		}
		return trailingslashit( Settings::get_uploads_dir() ) . $filename;
	}

	/**
	 * Return public URL for a feed profile.
	 *
	 * @param array|string $profile_or_id Profile array or ID.
	 * @return string
	 */
	public static function get_file_url( $profile_or_id = 'default' ) {
		$profile = is_array( $profile_or_id ) ? $profile_or_id : self::get( $profile_or_id );
		if ( ! isset( $profile['id'] ) || 'default' === $profile['id'] ) {
			return Settings::get_feed_url();
		}
		$uploads  = wp_upload_dir();
		$baseurl  = isset( $uploads['baseurl'] ) ? $uploads['baseurl'] : '';
		$filename = basename( (string) $profile['filename'] );
		return trailingslashit( $baseurl ) . 'feedvane-for-woocommerce/' . rawurlencode( $filename );
	}

	/**
	 * Get run state for a specific feed profile.
	 *
	 * @param string $feed_id Profile ID.
	 * @return array
	 */
	public static function get_run_state( $feed_id = 'default' ) {
		$key = sanitize_key( (string) $feed_id );
		if ( 'default' === $key ) {
			$legacy = get_option( Feed_Generator::RUN_STATE_OPTION, array() );
			if ( is_array( $legacy ) && ! empty( $legacy ) ) {
				return $legacy;
			}
		}
		$states = get_option( self::RUN_STATES_OPTION, array() );
		if ( is_array( $states ) && isset( $states[ $key ] ) && is_array( $states[ $key ] ) ) {
			return $states[ $key ];
		}
		return array();
	}

	/**
	 * Persist run state for a specific feed profile (and mirror 'default' to legacy option).
	 *
	 * @param string $feed_id Profile ID.
	 * @param array  $state   Run state.
	 */
	public static function set_run_state( $feed_id, $state ) {
		$key = sanitize_key( (string) $feed_id );
		if ( '' === $key ) {
			$key = 'default';
		}
		$states = get_option( self::RUN_STATES_OPTION, array() );
		if ( ! is_array( $states ) ) {
			$states = array();
		}
		$states[ $key ] = $state;
		update_option( self::RUN_STATES_OPTION, $states, 'no' );

		if ( 'default' === $key ) {
			update_option( Feed_Generator::RUN_STATE_OPTION, $state, 'no' );
		}
	}

	/**
	 * Track active run_id -> feed_id map so Action Scheduler keeps its 2-arg signature.
	 *
	 * @param string $run_id  Run ID.
	 * @param string $feed_id Feed profile ID.
	 */
	public static function register_active_run( $run_id, $feed_id ) {
		$map = get_option( self::ACTIVE_RUNS_KEY, array() );
		if ( ! is_array( $map ) ) {
			$map = array();
		}
		$map[ (string) $run_id ] = sanitize_key( (string) $feed_id );
		if ( count( $map ) > 20 ) {
			$map = array_slice( $map, -20, 20, true );
		}
		update_option( self::ACTIVE_RUNS_KEY, $map, 'no' );
	}

	/**
	 * Resolve which feed profile owns a run_id.
	 *
	 * @param string $run_id Run ID.
	 * @return string
	 */
	public static function resolve_feed_id_for_run( $run_id ) {
		$map = get_option( self::ACTIVE_RUNS_KEY, array() );
		if ( is_array( $map ) && isset( $map[ (string) $run_id ] ) ) {
			return sanitize_key( (string) $map[ (string) $run_id ] );
		}
		return 'default';
	}

	/**
	 * Remove run_id mapping after completion or failure.
	 *
	 * @param string $run_id Run ID.
	 */
	public static function clear_active_run( $run_id ) {
		$map = get_option( self::ACTIVE_RUNS_KEY, array() );
		if ( is_array( $map ) && isset( $map[ (string) $run_id ] ) ) {
			unset( $map[ (string) $run_id ] );
			update_option( self::ACTIVE_RUNS_KEY, $map, 'no' );
		}
	}
}
