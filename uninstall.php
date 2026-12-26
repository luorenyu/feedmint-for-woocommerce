<?php
/**
 * Uninstall handler for FeedMint for WooCommerce.
 * Removes plugin options, scheduled actions, and generated feed files.
 *
 * @package FeedMint
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$feedmint_options = array(
	'feedmint_settings',
	'feedmint_feeds',
	'feedmint_feed_run_states',
	'feedmint_active_runs',
	'feedmint_run_state',
	'feedmint_last_audit',
	'feedmint_audit_in_progress',
	'feedmint_last_cloud_audit',
	'feedmint_last_cloud_report',
	'feedmint_logs',
	'feedmint_cache_logs',
);

foreach ( $feedmint_options as $feedmint_option ) {
	delete_option( $feedmint_option );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'feedmint_generate_feed_batch', array(), 'feedmint' );
	as_unschedule_all_actions( 'feedmint_scheduled_feed_start', array(), 'feedmint' );
}

$feedmint_upload_dir = wp_upload_dir();
if ( isset( $feedmint_upload_dir['basedir'] ) && is_string( $feedmint_upload_dir['basedir'] ) ) {
	$feedmint_dir = trailingslashit( $feedmint_upload_dir['basedir'] ) . 'feedmint';
	if ( is_dir( $feedmint_dir ) ) {
		$feedmint_files = glob( trailingslashit( $feedmint_dir ) . '*' );
		if ( is_array( $feedmint_files ) ) {
			foreach ( $feedmint_files as $feedmint_file ) {
				if ( is_file( $feedmint_file ) ) {
					wp_delete_file( $feedmint_file );
				}
			}
		}
		if ( is_file( trailingslashit( $feedmint_dir ) . '.htaccess' ) ) {
			wp_delete_file( trailingslashit( $feedmint_dir ) . '.htaccess' );
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( $wp_filesystem && method_exists( $wp_filesystem, 'rmdir' ) ) {
			$wp_filesystem->rmdir( $feedmint_dir, false );
		}
	}
}
