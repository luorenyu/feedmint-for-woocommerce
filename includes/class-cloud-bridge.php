<?php
/**
 * Strictly opt-in bridge to the FeedMint Cloud Live URL Checker.
 * Never auto-fires, never sends PII/order data, never asks for a master Creem key.
 *
 * @package FeedMint
 */

namespace FeedMint;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cloud_Bridge {

	const API_BASE                  = 'https://feedmint.xianyuhouse.site';
	const LAST_CLOUD_OPTION         = 'feedmint_last_cloud_audit';
	const LEGACY_LAST_CLOUD_OPTION  = 'feedmint_last_cloud_report';

	/**
	 * Register admin-ajax handlers only (zero frontend hooks).
	 */
	public static function init() {
		add_action( 'wp_ajax_feedmint_run_live_check', array( __CLASS__, 'ajax_run_live_check' ) );
		add_action( 'wp_ajax_feedmint_poll_live_check', array( __CLASS__, 'ajax_poll_live_check' ) );
	}

	/**
	 * Determine whether a URL points to localhost or a private/non-public IP range.
	 *
	 * @param string $url Target feed URL.
	 * @return bool
	 */
	public static function is_private_or_local_url( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return true;
		}
		$host = strtolower( (string) $parts['host'] );
		if (
			'localhost' === $host ||
			'.localhost' === substr( $host, -10 ) ||
			'.local' === substr( $host, -6 ) ||
			'.test' === substr( $host, -5 ) ||
			'.internal' === substr( $host, -9 )
		) {
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Handle explicit opt-in live check AJAX trigger.
	 */
	public static function ajax_run_live_check() {
		check_ajax_referer( 'feedmint_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'feedmint-for-woocommerce' ) ), 403 );
		}

		$feed_url = Settings::get_feed_url();
		if ( ! file_exists( Settings::get_feed_file_path() ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No XML feed file exists yet. Rebuild your feed in Tab 1 first.', 'feedmint-for-woocommerce' ) ),
				400
			);
		}

		if ( self::is_private_or_local_url( $feed_url ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Your feed URL is not publicly reachable from the internet (localhost or private host). Run local Pre-Flight checks now, and run Live URL Check after launching on a public domain.', 'feedmint-for-woocommerce' ),
				),
				400
			);
		}

		$settings    = Settings::get();
		$store_token = trim( (string) $settings['cloud_store_token'] );
		$headers     = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);
		if ( '' !== $store_token ) {
			$headers['Authorization'] = 'Bearer ' . $store_token;
		}

		$response = wp_safe_remote_post(
			self::API_BASE . '/api/audit',
			array(
				'timeout' => 55,
				'headers' => $headers,
				'body'    => wp_json_encode(
					array(
						'feedUrl' => $feed_url,
						'source'  => 'wp-plugin',
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			Settings::add_log( 'warning', 'Cloud live check request failed: ' . $response->get_error_message() );
			wp_send_json_error( array( 'message' => $response->get_error_message() ), 502 );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		$data   = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			wp_send_json_error( array( 'message' => __( 'Unexpected response from FeedMint Cloud Auditor.', 'feedmint-for-woocommerce' ) ), 502 );
		}

		if ( 200 === $status || 202 === $status ) {
			if ( 200 === $status ) {
				update_option( self::LAST_CLOUD_OPTION, $data, 'no' );
				Settings::add_log( 'info', 'Completed opt-in Cloud Live URL check.' );
			}
			wp_send_json_success(
				array(
					'status' => $status,
					'data'   => $data,
				)
			);
		}

		$err_msg = isset( $data['error'] ) ? sanitize_text_field( (string) $data['error'] ) : __( 'Cloud live check failed.', 'feedmint-for-woocommerce' );
		wp_send_json_error( array( 'message' => $err_msg ), $status > 0 ? $status : 500 );
	}

	/**
	 * Poll an async paid audit run by runId (only when store token is configured).
	 */
	public static function ajax_poll_live_check() {
		check_ajax_referer( 'feedmint_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'feedmint-for-woocommerce' ) ), 403 );
		}

		$run_id = isset( $_POST['runId'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', sanitize_text_field( wp_unslash( $_POST['runId'] ) ) ) : '';
		if ( '' === $run_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing runId.', 'feedmint-for-woocommerce' ) ), 400 );
		}

		$settings    = Settings::get();
		$store_token = trim( (string) $settings['cloud_store_token'] );
		$headers     = array( 'Accept' => 'application/json' );
		if ( '' !== $store_token ) {
			$headers['Authorization'] = 'Bearer ' . $store_token;
		}

		$response = wp_safe_remote_get(
			self::API_BASE . '/api/audit/' . rawurlencode( $run_id ),
			array(
				'timeout' => 20,
				'headers' => $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => $response->get_error_message() ), 502 );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			wp_send_json_error( array( 'message' => __( 'Unexpected poll response.', 'feedmint-for-woocommerce' ) ), 502 );
		}

		if ( 200 === $status && isset( $data['status'] ) && 'completed' === $data['status'] ) {
			update_option( self::LAST_CLOUD_OPTION, $data, 'no' );
		}

		if ( $status >= 200 && $status < 300 ) {
			wp_send_json_success( $data );
		}

		$err_msg = isset( $data['error'] ) ? sanitize_text_field( (string) $data['error'] ) : __( 'Unable to fetch audit run.', 'feedmint-for-woocommerce' );
		wp_send_json_error( array( 'message' => $err_msg ), $status > 0 ? $status : 500 );
	}

	/**
	 * Fetch last completed cloud live check snapshot.
	 *
	 * @return array|null
	 */
	public static function get_last_report() {
		$report = get_option( self::LAST_CLOUD_OPTION, null );
		if ( is_array( $report ) ) {
			return $report;
		}
		$legacy = get_option( self::LEGACY_LAST_CLOUD_OPTION, null );
		return is_array( $legacy ) ? $legacy : null;
	}
}
