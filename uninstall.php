<?php
/**
 * Uninstall handler for FeedVane for WooCommerce.
 * Removes plugin options, scheduled actions, and generated feed files.
 *
 * @package FeedVane
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$feedvane_options = array(
	'feedvane_settings',
	'feedvane_feeds',
	'feedvane_feed_run_states',
	'feedvane_active_runs',
	'feedvane_run_state',
	'feedvane_last_audit',
	'feedvane_audit_in_progress',
	'feedvane_last_cloud_audit',
	'feedvane_logs',
	'feedvane_cache_logs',
);

foreach ( $feedvane_options as $feedvane_option ) {
	delete_option( $feedvane_option );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'feedvane_generate_feed_batch', array(), 'feedvane' );
	as_unschedule_all_actions( 'feedvane_scheduled_feed_start', array(), 'feedvane' );
}

$feedvane_upload_dir = wp_upload_dir();
if ( isset( $feedvane_upload_dir['basedir'] ) && is_string( $feedvane_upload_dir['basedir'] ) ) {
	$feedvane_dir = trailingslashit( $feedvane_upload_dir['basedir'] ) . 'feedvane-for-woocommerce';
	if ( is_dir( $feedvane_dir ) ) {
		$feedvane_files = glob( trailingslashit( $feedvane_dir ) . '*' );
		if ( is_array( $feedvane_files ) ) {
			foreach ( $feedvane_files as $feedvane_file ) {
				if ( is_file( $feedvane_file ) ) {
					wp_delete_file( $feedvane_file );
				}
			}
		}
		if ( is_file( trailingslashit( $feedvane_dir ) . '.htaccess' ) ) {
			wp_delete_file( trailingslashit( $feedvane_dir ) . '.htaccess' );
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( $wp_filesystem && method_exists( $wp_filesystem, 'rmdir' ) ) {
			$wp_filesystem->rmdir( $feedvane_dir, false );
		}
	}
}
