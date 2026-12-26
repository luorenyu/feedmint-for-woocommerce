<?php
/**
 * Context-isolated multi-language and multi-currency feed engine.
 * Auto-detects WPML, Polylang, TranslatePress, WCML, CURCY, FOX (WOOCS), and Aelia.
 * Guarantees try/finally restoration so cross-feed currency/language bleed cannot occur.
 *
 * @package FeedMint
 */

namespace FeedMint;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class I18n_Currency {

	/**
	 * Detect installed i18n and multi-currency plugins.
	 *
	 * @return array
	 */
	public static function detect_environment() {
		$i18n_plugins = array();
		if ( defined( 'ICL_SITEPRESS_VERSION' ) || has_action( 'wpml_switch_language' ) ) {
			$i18n_plugins[] = 'WPML';
		}
		if ( function_exists( 'pll_current_language' ) || function_exists( 'pll_languages_list' ) ) {
			$i18n_plugins[] = 'Polylang';
		}
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			$i18n_plugins[] = 'TranslatePress';
		}

		$currency_plugins = array();
		if ( class_exists( 'woocommerce_wpml' ) || has_filter( 'wcml_raw_price_amount' ) ) {
			$currency_plugins[] = 'WCML';
		}
		if ( class_exists( 'WOOMULTI_CURRENCY_Data' ) || class_exists( 'WOOMULTI_CURRENCY_F_Data' ) ) {
			$currency_plugins[] = 'CURCY';
		}
		if ( isset( $GLOBALS['WOOCS'] ) && is_object( $GLOBALS['WOOCS'] ) ) {
			$currency_plugins[] = 'FOX (WOOCS)';
		}
		if ( class_exists( 'WC_Aelia_CurrencySwitcher' ) || has_filter( 'wc_aelia_cs_convert' ) ) {
			$currency_plugins[] = 'Aelia Currency Switcher';
		}

		$base_currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'USD';
		$base_language = self::current_language();

		return array(
			'i18n_plugins'     => $i18n_plugins,
			'currency_plugins' => $currency_plugins,
			'base_language'    => $base_language,
			'base_currency'    => $base_currency,
			'languages'        => self::available_languages( $base_language ),
			'currencies'       => self::available_currencies( $base_currency ),
		);
	}

	/**
	 * Determine current language code.
	 *
	 * @return string
	 */
	public static function current_language() {
		if ( has_filter( 'wpml_current_language' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party WPML integration hook.
			$lang = apply_filters( 'wpml_current_language', null );
			if ( is_string( $lang ) && '' !== $lang ) {
				return $lang;
			}
		}
		if ( function_exists( 'pll_current_language' ) ) {
			$lang = pll_current_language( 'slug' );
			if ( is_string( $lang ) && '' !== $lang ) {
				return $lang;
			}
		}
		return substr( (string) get_locale(), 0, 2 );
	}

	/**
	 * Return list of available language codes for feed selector.
	 *
	 * @param string $base_language Store base language.
	 * @return array
	 */
	private static function available_languages( $base_language ) {
		$langs = array();
		if ( '' !== $base_language ) {
			$langs[] = $base_language;
		}
		if ( has_filter( 'wpml_active_languages' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party WPML integration hook.
			$wpml_langs = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
			if ( is_array( $wpml_langs ) ) {
				foreach ( $wpml_langs as $code => $info ) {
					$langs[] = (string) $code;
				}
			}
		} elseif ( function_exists( 'pll_languages_list' ) ) {
			$pll_langs = pll_languages_list( array( 'fields' => 'slug' ) );
			if ( is_array( $pll_langs ) ) {
				foreach ( $pll_langs as $code ) {
					$langs[] = (string) $code;
				}
			}
		}
		return array_values( array_unique( array_filter( $langs, 'strlen' ) ) );
	}

	/**
	 * Return list of available ISO-4217 currencies.
	 *
	 * @param string $base_currency Store base currency.
	 * @return array
	 */
	private static function available_currencies( $base_currency ) {
		$currencies = array( $base_currency );
		if ( isset( $GLOBALS['WOOCS'] ) && is_object( $GLOBALS['WOOCS'] ) && method_exists( $GLOBALS['WOOCS'], 'get_currencies' ) ) {
			$list = $GLOBALS['WOOCS']->get_currencies();
			if ( is_array( $list ) ) {
				$currencies = array_merge( $currencies, array_keys( $list ) );
			}
		}
		if ( class_exists( 'WOOMULTI_CURRENCY_Data' ) ) {
			$data = \WOOMULTI_CURRENCY_Data::get_ins();
			if ( method_exists( $data, 'get_list_currencies' ) ) {
				$list = $data->get_list_currencies();
				if ( is_array( $list ) ) {
					$currencies = array_merge( $currencies, array_keys( $list ) );
				}
			}
		}
		$currencies = array_map( 'strtoupper', array_filter( $currencies, 'is_string' ) );
		return array_values( array_unique( $currencies ) );
	}

	/**
	 * Execute a callback inside an isolated target language & currency context.
	 * Restores previous state unconditionally in a finally block.
	 *
	 * @param string   $target_lang     Target language code (empty keeps current).
	 * @param string   $target_currency Target ISO-4217 currency code (empty keeps base).
	 * @param callable $callback        Work closure receiving array( 'currency' => string, 'language' => string ).
	 * @return mixed Callback return value.
	 */
	public static function run_in_context( $target_lang, $target_currency, $callback ) {
		$base_currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'USD';
		$prev_lang     = self::current_language();
		$prev_woocs    = null;
		$prev_curcy    = null;
		$prev_wcml     = null;
		$switched_wpml = false;

		$lang = trim( (string) $target_lang );
		$curr = strtoupper( trim( (string) $target_currency ) );
		if ( 3 !== strlen( $curr ) || 1 !== preg_match( '/^[A-Z]{3}$/', $curr ) ) {
			$curr = $base_currency;
		}

		// Snapshot prior plugin contexts before switching.
		if ( '' !== $lang && has_action( 'wpml_switch_language' ) && $lang !== $prev_lang ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party WPML integration hook.
			do_action( 'wpml_switch_language', $lang );
			$switched_wpml = true;
		}

		if ( isset( $GLOBALS['WOOCS'] ) && is_object( $GLOBALS['WOOCS'] ) && property_exists( $GLOBALS['WOOCS'], 'current_currency' ) ) {
			$prev_woocs = $GLOBALS['WOOCS']->current_currency;
			if ( method_exists( $GLOBALS['WOOCS'], 'set_currency' ) ) {
				$GLOBALS['WOOCS']->set_currency( $curr );
			} else {
				$GLOBALS['WOOCS']->current_currency = $curr;
			}
		}

		if ( class_exists( 'WOOMULTI_CURRENCY_Data' ) ) {
			$data = \WOOMULTI_CURRENCY_Data::get_ins();
			if ( method_exists( $data, 'get_current_currency' ) && method_exists( $data, 'set_current_currency' ) ) {
				$prev_curcy = $data->get_current_currency();
				$data->set_current_currency( $curr );
			}
		}

		if ( has_filter( 'wcml_multi_currency_current_currency' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party WCML integration hook.
			$prev_wcml = apply_filters( 'wcml_multi_currency_current_currency', $base_currency );
		}

		$effective_lang = '' !== $lang ? $lang : $prev_lang;

		try {
			return call_user_func(
				$callback,
				array(
					'language'      => $effective_lang,
					'currency'      => $curr,
					'base_currency' => $base_currency,
				)
			);
		} finally {
			// Always restore previous language and currency contexts.
			if ( $switched_wpml && has_action( 'wpml_switch_language' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party WPML integration hook.
				do_action( 'wpml_switch_language', $prev_lang );
			}
			if ( null !== $prev_woocs && isset( $GLOBALS['WOOCS'] ) && is_object( $GLOBALS['WOOCS'] ) ) {
				if ( method_exists( $GLOBALS['WOOCS'], 'set_currency' ) ) {
					$GLOBALS['WOOCS']->set_currency( $prev_woocs );
				} else {
					$GLOBALS['WOOCS']->current_currency = $prev_woocs;
				}
			}
			if ( null !== $prev_curcy && class_exists( 'WOOMULTI_CURRENCY_Data' ) ) {
				$data = \WOOMULTI_CURRENCY_Data::get_ins();
				if ( method_exists( $data, 'set_current_currency' ) ) {
					$data->set_current_currency( $prev_curcy );
				}
			}
			// Trigger extensibility hook for custom switchers / tests verifying restoration.
			do_action( 'feedmint_context_restored', $prev_lang, $base_currency, $prev_wcml );
		}
	}

	/**
	 * Convert a numeric base-currency price into the target currency safely.
	 * Rejects blank/non-finite conversions to prevent cross-feed price wipeout.
	 *
	 * @param float  $amount          Base display price.
	 * @param string $target_currency Target ISO-4217 currency.
	 * @param string $base_currency   Store base ISO-4217 currency.
	 * @return float
	 */
	public static function convert_price( $amount, $target_currency, $base_currency ) {
		$val  = (float) $amount;
		$curr = strtoupper( trim( (string) $target_currency ) );
		$base = strtoupper( trim( (string) $base_currency ) );

		if ( $val <= 0 || '' === $curr || $curr === $base ) {
			return round( max( 0.0, $val ), 2 );
		}

		$converted = $val;
		if ( has_filter( 'wc_aelia_cs_convert' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party Aelia Currency Switcher integration hook.
			$candidate = apply_filters( 'wc_aelia_cs_convert', $val, $base, $curr );
			if ( is_numeric( $candidate ) && is_finite( (float) $candidate ) && (float) $candidate > 0 ) {
				$converted = (float) $candidate;
			}
		} elseif ( has_filter( 'wcml_raw_price_amount' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party WCML integration hook.
			$candidate = apply_filters( 'wcml_raw_price_amount', $val, $curr );
			if ( is_numeric( $candidate ) && is_finite( (float) $candidate ) && (float) $candidate > 0 ) {
				$converted = (float) $candidate;
			}
		} elseif ( isset( $GLOBALS['WOOCS'] ) && is_object( $GLOBALS['WOOCS'] ) && method_exists( $GLOBALS['WOOCS'], 'woocs_exchange_value' ) ) {
			$candidate = $GLOBALS['WOOCS']->woocs_exchange_value( $val );
			if ( is_numeric( $candidate ) && is_finite( (float) $candidate ) && (float) $candidate > 0 ) {
				$converted = (float) $candidate;
			}
		} elseif ( class_exists( 'WOOMULTI_CURRENCY_Data' ) ) {
			$data = \WOOMULTI_CURRENCY_Data::get_ins();
			if ( method_exists( $data, 'get_list_currencies' ) ) {
				$list = $data->get_list_currencies();
				if ( is_array( $list ) && isset( $list[ $curr ]['rate'] ) && is_numeric( $list[ $curr ]['rate'] ) && (float) $list[ $curr ]['rate'] > 0 ) {
					$converted = $val * (float) $list[ $curr ]['rate'];
				}
			}
		}

		// Allow explicit currency override filter (also useful for custom stores and tests).
		$filtered = apply_filters( 'feedmint_convert_price', $converted, $val, $base, $curr );
		if ( is_numeric( $filtered ) && is_finite( (float) $filtered ) && (float) $filtered > 0 ) {
			$converted = (float) $filtered;
		}

		return round( $converted, 2 );
	}
}
