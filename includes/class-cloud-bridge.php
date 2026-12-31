<?php
/**
 * Strictly opt-in bridge to the FeedVane Cloud Live URL Checker.
 * Never auto-fires, never sends PII/order data, never asks for a master Creem key.
 * All external API payloads are strictly allowlisted and sanitized before storage or output.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cloud_Bridge {

	const API_BASE          = 'https://feedvane.xianyuhouse.site';
	const LAST_CLOUD_OPTION = 'feedvane_last_cloud_audit';
	const MAX_FINDINGS      = 500;
	const MAX_TRUST_CHECKS  = 20;
	const MAX_VERIFY_TOKENS = 20;

	/**
	 * Register admin-ajax handlers only (zero frontend hooks).
	 */
	public static function init() {
		add_action( 'wp_ajax_feedvane_run_live_check', array( __CLASS__, 'ajax_run_live_check' ) );
		add_action( 'wp_ajax_feedvane_poll_live_check', array( __CLASS__, 'ajax_poll_live_check' ) );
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
	 * Strip tags (including script/style inner content), sanitize text, and bound length.
	 *
	 * @param mixed $value   Raw scalar value.
	 * @param int   $max_len Maximum character count.
	 * @return string
	 */
	private static function sanitize_bounded_text( $value, $max_len = 500 ) {
		if ( is_bool( $value ) || is_array( $value ) || is_object( $value ) || null === $value ) {
			return '';
		}
		$text = sanitize_text_field( wp_strip_all_tags( (string) $value, true ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max_len, 'UTF-8' );
		}
		return substr( $text, 0, $max_len );
	}

	/**
	 * Allow strictly http/https URLs via esc_url_raw, rejecting javascript:/data:/other schemes.
	 *
	 * @param mixed $value Raw URL value.
	 * @return string
	 */
	private static function sanitize_http_url( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed || 1 !== preg_match( '#^https?://#i', $trimmed ) ) {
			return '';
		}
		$clean = esc_url_raw( $trimmed, array( 'http', 'https' ) );
		if ( ! is_string( $clean ) || 1 !== preg_match( '#^https?://#i', $clean ) ) {
			return '';
		}
		return substr( $clean, 0, 2048 );
	}

	/**
	 * Strictly allowlist and sanitize decoded JSON from the Cloud Auditor API.
	 * Drops all unknown keys, strips HTML/script tags, validates enums, clamps numbers,
	 * rejects non-http(s) URLs, and bounds array lengths.
	 *
	 * @param mixed $raw Raw decoded API response.
	 * @return array Sanitized report array safe for wp_options storage and JSON output.
	 */
	public static function sanitize_cloud_report( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$allowed_statuses       = array( 'completed', 'running', 'failed', 'queued', 'pending' );
		$allowed_formats        = array( 'rss', 'atom', 'xml', 'tsv', '' );
		$allowed_severities     = array( 'critical', 'warning', 'unverifiable' );
		$allowed_sources        = array( 'static', 'live', 'image', 'xml', 'trust', '' );
		$allowed_grades         = array( 'strong', 'needs-attention', 'high-risk', 'unverifiable' );
		$allowed_trust_statuses = array( 'pass', 'warn', 'fail', 'unverifiable' );

		$clean = array();

		if ( isset( $raw['runId'] ) && is_scalar( $raw['runId'] ) ) {
			$run_id = preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $raw['runId'] );
			if ( is_string( $run_id ) && '' !== $run_id ) {
				$clean['runId'] = substr( $run_id, 0, 128 );
			}
		}

		if ( isset( $raw['status'] ) && is_scalar( $raw['status'] ) ) {
			$status = strtolower( sanitize_key( (string) $raw['status'] ) );
			if ( in_array( $status, $allowed_statuses, true ) ) {
				$clean['status'] = $status;
			}
		}

		if ( array_key_exists( 'isSample', $raw ) ) {
			$clean['isSample'] = (bool) $raw['isSample'];
		}

		if ( isset( $raw['format'] ) && is_scalar( $raw['format'] ) ) {
			$format = strtolower( sanitize_key( (string) $raw['format'] ) );
			if ( in_array( $format, $allowed_formats, true ) ) {
				$clean['format'] = $format;
			}
		}

		if ( isset( $raw['feedUrl'] ) ) {
			$feed_url = self::sanitize_http_url( $raw['feedUrl'] );
			if ( '' !== $feed_url ) {
				$clean['feedUrl'] = $feed_url;
			}
		}

		if ( isset( $raw['pollUrl'] ) && is_string( $raw['pollUrl'] ) ) {
			$poll = trim( $raw['pollUrl'] );
			if ( 1 === preg_match( '#^/api/audit/[a-zA-Z0-9_\-]{1,128}$#', $poll ) ) {
				$clean['pollUrl'] = $poll;
			}
		}

		if ( isset( $raw['startedAt'] ) ) {
			$clean['startedAt'] = self::sanitize_bounded_text( $raw['startedAt'], 64 );
		}
		if ( isset( $raw['completedAt'] ) ) {
			$clean['completedAt'] = self::sanitize_bounded_text( $raw['completedAt'], 64 );
		}
		if ( isset( $raw['error'] ) ) {
			$clean['error'] = self::sanitize_bounded_text( $raw['error'], 400 );
		}

		$clean['findingsTruncated'] = ! empty( $raw['findingsTruncated'] );

		if ( isset( $raw['verifyTokensFound'] ) && is_array( $raw['verifyTokensFound'] ) ) {
			$tokens = array();
			foreach ( array_slice( $raw['verifyTokensFound'], 0, self::MAX_VERIFY_TOKENS ) as $tok ) {
				if ( ! is_scalar( $tok ) ) {
					continue;
				}
				$safe_tok = preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $tok );
				if ( is_string( $safe_tok ) && '' !== $safe_tok ) {
					$tokens[] = substr( $safe_tok, 0, 128 );
				}
			}
			$clean['verifyTokensFound'] = $tokens;
		}

		if ( isset( $raw['progress'] ) && is_array( $raw['progress'] ) ) {
			$clean['progress'] = array(
				'checked' => isset( $raw['progress']['checked'] ) ? absint( $raw['progress']['checked'] ) : 0,
				'total'   => isset( $raw['progress']['total'] ) ? absint( $raw['progress']['total'] ) : 0,
			);
		}

		if ( isset( $raw['partialCoverage'] ) && is_array( $raw['partialCoverage'] ) ) {
			$clean['partialCoverage'] = array(
				'checked' => isset( $raw['partialCoverage']['checked'] ) ? absint( $raw['partialCoverage']['checked'] ) : 0,
				'total'   => isset( $raw['partialCoverage']['total'] ) ? absint( $raw['partialCoverage']['total'] ) : 0,
				'capped'  => ! empty( $raw['partialCoverage']['capped'] ),
			);
		}

		if ( isset( $raw['summary'] ) && is_array( $raw['summary'] ) ) {
			$raw_score = isset( $raw['summary']['score'] ) && is_numeric( $raw['summary']['score'] )
				? (int) round( (float) $raw['summary']['score'] )
				: 0;
			$score     = max( 0, min( 100, $raw_score ) );
			$clean['summary'] = array(
				'score'        => $score,
				'checked'      => isset( $raw['summary']['checked'] ) ? absint( $raw['summary']['checked'] ) : 0,
				'critical'     => isset( $raw['summary']['critical'] ) ? absint( $raw['summary']['critical'] ) : 0,
				'warning'      => isset( $raw['summary']['warning'] ) ? absint( $raw['summary']['warning'] ) : 0,
				'unverifiable' => isset( $raw['summary']['unverifiable'] ) ? absint( $raw['summary']['unverifiable'] ) : 0,
			);
			foreach ( array( 'criticalSkus', 'warningSkus', 'cleanSkus' ) as $extra_cnt ) {
				if ( isset( $raw['summary'][ $extra_cnt ] ) ) {
					$clean['summary'][ $extra_cnt ] = absint( $raw['summary'][ $extra_cnt ] );
				}
			}
		}

		if ( isset( $raw['findings'] ) && is_array( $raw['findings'] ) ) {
			$findings = array();
			if ( count( $raw['findings'] ) > self::MAX_FINDINGS ) {
				$clean['findingsTruncated'] = true;
			}
			foreach ( array_slice( $raw['findings'], 0, self::MAX_FINDINGS ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$sev = isset( $row['severity'] ) && is_scalar( $row['severity'] )
					? strtolower( sanitize_key( (string) $row['severity'] ) )
					: 'warning';
				if ( ! in_array( $sev, $allowed_severities, true ) ) {
					$sev = 'warning';
				}
				$src = isset( $row['source'] ) && is_scalar( $row['source'] )
					? strtolower( sanitize_key( (string) $row['source'] ) )
					: '';
				if ( ! in_array( $src, $allowed_sources, true ) ) {
					$src = '';
				}
				$code = isset( $row['code'] ) && is_scalar( $row['code'] )
					? strtoupper( (string) preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $row['code'] ) )
					: '';

				$findings[] = array(
					'itemId'   => self::sanitize_bounded_text( isset( $row['itemId'] ) ? $row['itemId'] : '', 120 ),
					'title'    => self::sanitize_bounded_text( isset( $row['title'] ) ? $row['title'] : '', 200 ),
					'link'     => isset( $row['link'] ) ? self::sanitize_http_url( $row['link'] ) : '',
					'source'   => $src,
					'severity' => $sev,
					'code'     => substr( $code, 0, 80 ),
					'message'  => self::sanitize_bounded_text( isset( $row['message'] ) ? $row['message'] : '', 600 ),
					'hint'     => self::sanitize_bounded_text( isset( $row['hint'] ) ? $row['hint'] : '', 500 ),
				);
			}
			$clean['findings'] = $findings;
		}

		if ( isset( $raw['storeTrust'] ) && is_array( $raw['storeTrust'] ) ) {
			$rt    = $raw['storeTrust'];
			$grade = isset( $rt['grade'] ) && is_scalar( $rt['grade'] )
				? strtolower( sanitize_key( (string) $rt['grade'] ) )
				: 'unverifiable';
			if ( ! in_array( $grade, $allowed_grades, true ) ) {
				$grade = 'unverifiable';
			}
			$t_score_raw = isset( $rt['score'] ) && is_numeric( $rt['score'] ) ? (int) round( (float) $rt['score'] ) : 0;
			$checks      = array();
			if ( isset( $rt['checks'] ) && is_array( $rt['checks'] ) ) {
				foreach ( array_slice( $rt['checks'], 0, self::MAX_TRUST_CHECKS ) as $chk ) {
					if ( ! is_array( $chk ) ) {
						continue;
					}
					$c_status = isset( $chk['status'] ) && is_scalar( $chk['status'] )
						? strtolower( sanitize_key( (string) $chk['status'] ) )
						: 'unverifiable';
					if ( ! in_array( $c_status, $allowed_trust_statuses, true ) ) {
						$c_status = 'unverifiable';
					}
					$c_code = isset( $chk['code'] ) && is_scalar( $chk['code'] )
						? strtoupper( (string) preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $chk['code'] ) )
						: '';

					$checks[] = array(
						'code'    => substr( $c_code, 0, 80 ),
						'label'   => self::sanitize_bounded_text( isset( $chk['label'] ) ? $chk['label'] : '', 160 ),
						'status'  => $c_status,
						'url'     => isset( $chk['url'] ) ? self::sanitize_http_url( $chk['url'] ) : '',
						'message' => self::sanitize_bounded_text( isset( $chk['message'] ) ? $chk['message'] : '', 500 ),
						'hint'    => self::sanitize_bounded_text( isset( $chk['hint'] ) ? $chk['hint'] : '', 400 ),
					);
				}
			}

			$clean['storeTrust'] = array(
				'origin'    => isset( $rt['origin'] ) ? self::sanitize_http_url( $rt['origin'] ) : '',
				'score'     => max( 0, min( 100, $t_score_raw ) ),
				'grade'     => $grade,
				'passed'    => isset( $rt['passed'] ) ? absint( $rt['passed'] ) : 0,
				'total'     => isset( $rt['total'] ) ? absint( $rt['total'] ) : count( $checks ),
				'checkedAt' => isset( $rt['checkedAt'] ) ? self::sanitize_bounded_text( $rt['checkedAt'], 64 ) : '',
				'checks'    => $checks,
			);
		}

		return $clean;
	}

	/**
	 * Handle explicit opt-in live check AJAX trigger.
	 */
	public static function ajax_run_live_check() {
		check_ajax_referer( 'feedvane_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'feedvane-for-woocommerce' ) ), 403 );
		}

		$feed_url = Settings::get_feed_url();
		if ( ! file_exists( Settings::get_feed_file_path() ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No XML feed file exists yet. Rebuild your feed in Tab 1 first.', 'feedvane-for-woocommerce' ) ),
				400
			);
		}

		if ( self::is_private_or_local_url( $feed_url ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Your feed URL is not publicly reachable from the internet (localhost or private host). Run local Pre-Flight checks now, and run Live URL Check after launching on a public domain.', 'feedvane-for-woocommerce' ),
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
			wp_send_json_error( array( 'message' => __( 'Unexpected response from FeedVane Cloud Auditor.', 'feedvane-for-woocommerce' ) ), 502 );
		}

		if ( 200 === $status || 202 === $status ) {
			$clean = self::sanitize_cloud_report( $data );
			if ( 200 === $status ) {
				update_option( self::LAST_CLOUD_OPTION, $clean, 'no' );
				Settings::add_log( 'info', 'Completed opt-in Cloud Live URL check.' );
			}
			wp_send_json_success(
				array(
					'status' => $status,
					'data'   => $clean,
				)
			);
		}

		$err_msg = isset( $data['error'] ) ? self::sanitize_bounded_text( $data['error'], 300 ) : __( 'Cloud live check failed.', 'feedvane-for-woocommerce' );
		wp_send_json_error( array( 'message' => $err_msg ), $status > 0 ? $status : 500 );
	}

	/**
	 * Poll an async paid audit run by runId (only when store token is configured).
	 */
	public static function ajax_poll_live_check() {
		check_ajax_referer( 'feedvane_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'feedvane-for-woocommerce' ) ), 403 );
		}

		$run_id = isset( $_POST['runId'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', sanitize_text_field( wp_unslash( $_POST['runId'] ) ) ) : '';
		if ( '' === $run_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing runId.', 'feedvane-for-woocommerce' ) ), 400 );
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
			wp_send_json_error( array( 'message' => __( 'Unexpected poll response.', 'feedvane-for-woocommerce' ) ), 502 );
		}

		if ( $status >= 200 && $status < 300 ) {
			$clean = self::sanitize_cloud_report( $data );
			if ( 200 === $status && isset( $clean['status'] ) && 'completed' === $clean['status'] ) {
				update_option( self::LAST_CLOUD_OPTION, $clean, 'no' );
			}
			wp_send_json_success( $clean );
		}

		$err_msg = isset( $data['error'] ) ? self::sanitize_bounded_text( $data['error'], 300 ) : __( 'Unable to fetch audit run.', 'feedvane-for-woocommerce' );
		wp_send_json_error( array( 'message' => $err_msg ), $status > 0 ? $status : 500 );
	}

	/**
	 * Fetch last completed cloud live check snapshot.
	 *
	 * @return array|null
	 */
	public static function get_last_report() {
		$report = get_option( self::LAST_CLOUD_OPTION, null );
		return is_array( $report ) ? $report : null;
	}
}
