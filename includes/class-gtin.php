<?php
/**
 * GS1 GTIN validator and identifier_exists helper.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Gtin {

	/**
	 * Strip spaces, hyphens, and non-printable characters from a GTIN input.
	 *
	 * @param string $raw Raw GTIN string.
	 * @return string
	 */
	public static function sanitize( $raw ) {
		if ( ! is_string( $raw ) && ! is_numeric( $raw ) ) {
			return '';
		}
		$cleaned = preg_replace( '/[\s\-]+/', '', (string) $raw );
		return is_string( $cleaned ) ? trim( $cleaned ) : '';
	}

	/**
	 * Validate a GTIN-8, GTIN-12, GTIN-13, or GTIN-14 using GS1 mod-10 check digit.
	 *
	 * @param string $raw Raw GTIN string.
	 * @return bool
	 */
	public static function is_valid( $raw ) {
		$gtin = self::sanitize( $raw );
		if ( '' === $gtin ) {
			return false;
		}
		if ( 1 !== preg_match( '/^(?:\d{8}|\d{12}|\d{13}|\d{14})$/', $gtin ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^0+$/', $gtin ) ) {
			return false;
		}

		$len      = strlen( $gtin );
		$payload  = substr( $gtin, 0, $len - 1 );
		$check    = (int) substr( $gtin, -1 );
		$sum      = 0;
		$position = 0;

		for ( $i = strlen( $payload ) - 1; $i >= 0; $i-- ) {
			$digit  = (int) $payload[ $i ];
			$weight = ( 0 === ( $position % 2 ) ) ? 3 : 1;
			$sum   += $digit * $weight;
			$position++;
		}

		$expected = ( 10 - ( $sum % 10 ) ) % 10;
		return $check === $expected;
	}

	/**
	 * Return true when Google Merchant Center considers identifiers present.
	 *
	 * @param string $valid_gtin Validated GTIN string (empty if invalid/missing).
	 * @param string $brand      Brand string.
	 * @param string $mpn        MPN string.
	 * @return bool
	 */
	public static function identifier_exists( $valid_gtin, $brand, $mpn ) {
		if ( '' !== trim( (string) $valid_gtin ) ) {
			return true;
		}
		return ( '' !== trim( (string) $brand ) && '' !== trim( (string) $mpn ) );
	}
}
