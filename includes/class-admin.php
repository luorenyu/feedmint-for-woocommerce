<?php
/**
 * Single WooCommerce submenu admin UI with 4 focused tabs.
 * Zero global admin_notices banners and zero storefront assets.
 *
 * @package FeedMint
 */

namespace FeedMint;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin {

	const MENU_SLUG  = 'feedmint-for-woocommerce';
	const PAGE_HOOK  = 'woocommerce_page_feedmint-for-woocommerce';
	const VALID_TABS = array( 'setup', 'preflight', 'cloud', 'status' );

	/**
	 * Register admin-only hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_feedmint_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_feedmint_rebuild_feed', array( __CLASS__, 'handle_rebuild_feed' ) );
		add_action( 'admin_post_feedmint_regenerate_url', array( __CLASS__, 'handle_regenerate_url' ) );
		add_action( 'admin_post_feedmint_save_cloud_token', array( __CLASS__, 'handle_save_cloud_token' ) );
	}

	/**
	 * Add submenu under WooCommerce -> FeedMint.
	 */
	public static function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'FeedMint', 'feedmint-for-woocommerce' ),
			__( 'FeedMint', 'feedmint-for-woocommerce' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue styles and scripts strictly on our own submenu page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( $hook ) {
		if ( self::PAGE_HOOK !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'feedmint-admin',
			FEEDMINT_PLUGIN_URL . 'assets/admin.css',
			array(),
			FEEDMINT_VERSION
		);
		wp_enqueue_script(
			'feedmint-admin',
			FEEDMINT_PLUGIN_URL . 'assets/admin.js',
			array(),
			FEEDMINT_VERSION,
			true
		);
		wp_localize_script(
			'feedmint-admin',
			'feedmintAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'feedmint_admin_nonce' ),
				'strings' => array(
					'running' => __( 'Running live URL check against your public XML feed...', 'feedmint-for-woocommerce' ),
					'polling' => __( 'Audit running in cloud batches. Checking status...', 'feedmint-for-woocommerce' ),
					'copied'  => __( 'Copied to clipboard.', 'feedmint-for-woocommerce' ),
					'failed'  => __( 'Request failed.', 'feedmint-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Handle saving Tab 1 feed setup settings.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedmint-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedmint_save_settings_action', 'feedmint_nonce' );

		$raw_category_map = isset( $_POST['category_map'] ) && is_array( $_POST['category_map'] ) ? wp_unslash( $_POST['category_map'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$clean_map        = array();
		foreach ( $raw_category_map as $term_id => $gcat ) {
			$clean_map[ absint( $term_id ) ] = sanitize_text_field( (string) $gcat );
		}

		$input = array(
			'feed_enabled'            => isset( $_POST['feed_enabled'] ) ? 'yes' : 'no',
			'schedule'                => isset( $_POST['schedule'] ) ? sanitize_key( wp_unslash( $_POST['schedule'] ) ) : 'daily',
			'default_brand'           => isset( $_POST['default_brand'] ) ? sanitize_text_field( wp_unslash( $_POST['default_brand'] ) ) : '',
			'default_condition'       => isset( $_POST['default_condition'] ) ? sanitize_key( wp_unslash( $_POST['default_condition'] ) ) : 'new',
			'default_google_category' => isset( $_POST['default_google_category'] ) ? sanitize_text_field( wp_unslash( $_POST['default_google_category'] ) ) : '',
			'category_map'            => $clean_map,
			'mpn_fallback_sku'        => isset( $_POST['mpn_fallback_sku'] ) ? 'yes' : 'no',
			'exclude_out_of_stock'    => isset( $_POST['exclude_out_of_stock'] ) ? 'yes' : 'no',
		);

		Settings::update( $input );
		Feed_Generator::sync_recurring_schedule();
		Settings::add_log( 'info', 'Saved Feed Setup settings.' );

		wp_safe_redirect( self::tab_url( 'setup', 'saved' ) );
		exit;
	}

	/**
	 * Handle manual rebuild button.
	 */
	public static function handle_rebuild_feed() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedmint-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedmint_rebuild_feed_action', 'feedmint_nonce' );

		Feed_Generator::run_sync_build();

		wp_safe_redirect( self::tab_url( 'setup', 'rebuilt' ) );
		exit;
	}

	/**
	 * Handle regenerating unguessable feed URL filename.
	 */
	public static function handle_regenerate_url() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedmint-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedmint_regenerate_url_action', 'feedmint_nonce' );

		Settings::regenerate_feed_filename();
		Feed_Generator::run_sync_build();

		wp_safe_redirect( self::tab_url( 'setup', 'regenerated' ) );
		exit;
	}

	/**
	 * Handle saving optional store-scoped cloud token and verification override token in Tab 3.
	 */
	public static function handle_save_cloud_token() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedmint-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedmint_save_cloud_token_action', 'feedmint_nonce' );

		$input = array(
			'cloud_store_token'   => isset( $_POST['cloud_store_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cloud_store_token'] ) ) : '',
			'custom_verify_token' => isset( $_POST['custom_verify_token'] ) ? sanitize_text_field( wp_unslash( $_POST['custom_verify_token'] ) ) : '',
		);
		Settings::update( $input );
		Settings::add_log( 'info', 'Updated Cloud Live Check optional token settings.' );

		wp_safe_redirect( self::tab_url( 'cloud', 'cloud_saved' ) );
		exit;
	}

	/**
	 * Build URL for a specific plugin tab and optional message flag.
	 *
	 * @param string $tab Tab key.
	 * @param string $msg Optional notice key rendered strictly inside FeedMint page.
	 * @return string
	 */
	private static function tab_url( $tab, $msg = '' ) {
		$args = array(
			'page' => self::MENU_SLUG,
			'tab'  => $tab,
		);
		if ( '' !== $msg ) {
			$args['fm_msg'] = $msg;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Render main WooCommerce -> FeedMint page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedmint-for-woocommerce' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'setup';
		if ( ! in_array( $tab, self::VALID_TABS, true ) ) {
			$tab = 'setup';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$fm_msg = isset( $_GET['fm_msg'] ) ? sanitize_key( wp_unslash( $_GET['fm_msg'] ) ) : '';

		$messages = array(
			'saved'       => __( 'Feed settings saved and schedule synced.', 'feedmint-for-woocommerce' ),
			'rebuilt'     => __( 'Google Shopping XML rebuilt atomically and local pre-flight audit updated.', 'feedmint-for-woocommerce' ),
			'regenerated' => __( 'Feed URL regenerated and XML rebuilt.', 'feedmint-for-woocommerce' ),
			'cloud_saved' => __( 'Cloud token settings saved.', 'feedmint-for-woocommerce' ),
		);

		echo '<div class="wrap feedmint-wrap">';
		echo '<h1>' . esc_html__( 'FeedMint for WooCommerce', 'feedmint-for-woocommerce' ) . '</h1>';
		echo '<p class="feedmint-subtitle">' . esc_html__( 'Zero-bloat Google Shopping RSS 2.0 XML feed, GS1 GTIN validator, and static GMC pre-flight audit. 100% free locally — zero Google Ads OAuth required.', 'feedmint-for-woocommerce' ) . '</p>';

		if ( isset( $messages[ $fm_msg ] ) ) {
			echo '<div class="feedmint-inline-banner">' . esc_html( $messages[ $fm_msg ] ) . '</div>';
		}

		$tab_labels = array(
			'setup'     => __( '1. Feed Setup & Mapping', 'feedmint-for-woocommerce' ),
			'preflight' => __( '2. Pre-Flight Check (Local)', 'feedmint-for-woocommerce' ),
			'cloud'     => __( '3. Live URL Check (Cloud)', 'feedmint-for-woocommerce' ),
			'status'    => __( '4. Status, Logs & Support', 'feedmint-for-woocommerce' ),
		);

		echo '<nav class="nav-tab-wrapper feedmint-tabs">';
		foreach ( $tab_labels as $key => $label ) {
			$classes = 'nav-tab' . ( $tab === $key ? ' nav-tab-active' : '' );
			echo '<a href="' . esc_url( self::tab_url( $key ) ) . '" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		echo '<div class="feedmint-tab-body">';
		if ( 'setup' === $tab ) {
			self::render_setup_tab();
		} elseif ( 'preflight' === $tab ) {
			self::render_preflight_tab();
		} elseif ( 'cloud' === $tab ) {
			self::render_cloud_tab();
		} else {
			self::render_status_tab();
		}
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Render Tab 1: Feed Setup & Mapping.
	 */
	private static function render_setup_tab() {
		$settings    = Settings::get();
		$feed_url    = Settings::get_feed_url();
		$feed_path   = Settings::get_feed_file_path();
		$file_exists = file_exists( $feed_path );
		$tax_display = get_option( 'woocommerce_tax_display_shop', 'excl' );
		$currency    = get_woocommerce_currency();
		$taxonomy    = Settings::get_bundled_taxonomy();
		$terms       = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 100,
			)
		);
		$cat_map     = is_array( $settings['category_map'] ) ? $settings['category_map'] : array();
		?>
		<div class="feedmint-card">
			<h2><?php esc_html_e( 'Google Shopping XML Feed URL', 'feedmint-for-woocommerce' ); ?></h2>
			<p>
				<code class="feedmint-url" id="feedmint-feed-url"><?php echo esc_html( $feed_url ); ?></code>
				<button type="button" class="button" data-copy-target="feedmint-feed-url"><?php esc_html_e( 'Copy URL', 'feedmint-for-woocommerce' ); ?></button>
				<?php if ( $file_exists ) : ?>
					<a class="button" href="<?php echo esc_url( $feed_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open XML', 'feedmint-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</p>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: tax display mode, 2: ISO currency code */
						__( 'Prices follow WooCommerce shop tax display (%1$s) and base currency (%2$s). Feeds build in 100-product chunks via Action Scheduler and swap atomically so failures never blank out the live XML.', 'feedmint-for-woocommerce' ),
						$tax_display,
						$currency
					)
				);
				?>
			</p>
			<div class="feedmint-action-row">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedmint-inline-form">
					<input type="hidden" name="action" value="feedmint_rebuild_feed" />
					<?php wp_nonce_field( 'feedmint_rebuild_feed_action', 'feedmint_nonce' ); ?>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Rebuild Feed Now', 'feedmint-for-woocommerce' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedmint-inline-form">
					<input type="hidden" name="action" value="feedmint_regenerate_url" />
					<?php wp_nonce_field( 'feedmint_regenerate_url_action', 'feedmint_nonce' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Regenerate Unguessable URL', 'feedmint-for-woocommerce' ); ?></button>
				</form>
			</div>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedmint-card">
			<input type="hidden" name="action" value="feedmint_save_settings" />
			<?php wp_nonce_field( 'feedmint_save_settings_action', 'feedmint_nonce' ); ?>
			<h2><?php esc_html_e( 'Defaults & Attribute Mapping', 'feedmint-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Feed', 'feedmint-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="feed_enabled" value="yes" <?php checked( 'yes', $settings['feed_enabled'] ); ?> />
							<?php esc_html_e( 'Allow scheduled Action Scheduler XML builds', 'feedmint-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_schedule"><?php esc_html_e( 'Rebuild Schedule', 'feedmint-for-woocommerce' ); ?></label></th>
					<td>
						<select id="fm_schedule" name="schedule">
							<option value="hourly" <?php selected( 'hourly', $settings['schedule'] ); ?>><?php esc_html_e( 'Hourly', 'feedmint-for-woocommerce' ); ?></option>
							<option value="twicedaily" <?php selected( 'twicedaily', $settings['schedule'] ); ?>><?php esc_html_e( 'Twice Daily', 'feedmint-for-woocommerce' ); ?></option>
							<option value="daily" <?php selected( 'daily', $settings['schedule'] ); ?>><?php esc_html_e( 'Daily', 'feedmint-for-woocommerce' ); ?></option>
							<option value="manual" <?php selected( 'manual', $settings['schedule'] ); ?>><?php esc_html_e( 'Manual Only', 'feedmint-for-woocommerce' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_default_brand"><?php esc_html_e( 'Default Brand', 'feedmint-for-woocommerce' ); ?></label></th>
					<td>
						<input id="fm_default_brand" type="text" class="regular-text" name="default_brand" value="<?php echo esc_attr( $settings['default_brand'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Priority: _feedmint_brand -> product_brand taxonomy -> Default Brand.', 'feedmint-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_default_condition"><?php esc_html_e( 'Default Condition', 'feedmint-for-woocommerce' ); ?></label></th>
					<td>
						<select id="fm_default_condition" name="default_condition">
							<option value="new" <?php selected( 'new', $settings['default_condition'] ); ?>><?php esc_html_e( 'New', 'feedmint-for-woocommerce' ); ?></option>
							<option value="refurbished" <?php selected( 'refurbished', $settings['default_condition'] ); ?>><?php esc_html_e( 'Refurbished', 'feedmint-for-woocommerce' ); ?></option>
							<option value="used" <?php selected( 'used', $settings['default_condition'] ); ?>><?php esc_html_e( 'Used', 'feedmint-for-woocommerce' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_default_gcat"><?php esc_html_e( 'Default Google Product Category', 'feedmint-for-woocommerce' ); ?></label></th>
					<td>
						<input id="fm_default_gcat" type="text" class="large-text" list="feedmint_taxonomy_datalist" name="default_google_category" value="<?php echo esc_attr( $settings['default_google_category'] ); ?>" placeholder="<?php esc_attr_e( 'Start typing (offline bundled Google taxonomy)...', 'feedmint-for-woocommerce' ); ?>" />
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'MPN Fallback', 'feedmint-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="mpn_fallback_sku" value="yes" <?php checked( 'yes', $settings['mpn_fallback_sku'] ); ?> />
							<?php esc_html_e( 'Use product SKU as g:mpn when _feedmint_mpn is empty', 'feedmint-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Out-of-Stock Products', 'feedmint-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="exclude_out_of_stock" value="yes" <?php checked( 'yes', $settings['exclude_out_of_stock'] ); ?> />
							<?php esc_html_e( 'Exclude out-of-stock items instead of exporting g:availability=out_of_stock', 'feedmint-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<?php if ( is_array( $terms ) && ! empty( $terms ) && ! is_wp_error( $terms ) ) : ?>
				<h3><?php esc_html_e( 'WooCommerce Category -> Google Product Category Mapping', 'feedmint-for-woocommerce' ); ?></h3>
				<table class="widefat striped feedmint-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'WooCommerce Category', 'feedmint-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Google Product Category', 'feedmint-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $terms as $term ) : ?>
							<tr>
								<td><?php echo esc_html( $term->name ); ?></td>
								<td>
									<input type="text" class="large-text" list="feedmint_taxonomy_datalist" name="category_map[<?php echo esc_attr( (string) $term->term_id ); ?>]" value="<?php echo esc_attr( isset( $cat_map[ $term->term_id ] ) ? $cat_map[ $term->term_id ] : '' ); ?>" />
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<datalist id="feedmint_taxonomy_datalist">
				<?php foreach ( $taxonomy as $entry ) : ?>
					<option value="<?php echo esc_attr( $entry ); ?>"></option>
				<?php endforeach; ?>
			</datalist>

			<p class="submit">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Settings', 'feedmint-for-woocommerce' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * Render Tab 2: Local Static Pre-Flight Auditor.
	 */
	private static function render_preflight_tab() {
		$report = Local_Auditor::get_last_report();
		if ( ! $report ) {
			?>
			<div class="feedmint-card">
				<h2><?php esc_html_e( 'Local Pre-Flight Audit', 'feedmint-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'No local audit report yet. Click "Rebuild Feed Now" in Tab 1 to generate your XML feed and calculate your 0-100 GMC Readiness Score.', 'feedmint-for-woocommerce' ); ?></p>
			</div>
			<?php
			return;
		}
		?>
		<div class="feedmint-metrics">
			<div class="feedmint-metric">
				<span class="feedmint-metric-label" title="<?php esc_attr_e( 'Clean SKU = 1.0, Warning-only SKU = 0.7, Critical SKU = 0.0. Score = round(sum / checked * 100).', 'feedmint-for-woocommerce' ); ?>"><?php esc_html_e( 'GMC Readiness Score', 'feedmint-for-woocommerce' ); ?> (?)</span>
				<strong><?php echo esc_html( (string) $report['score'] ); ?>/100</strong>
			</div>
			<div class="feedmint-metric">
				<span class="feedmint-metric-label"><?php esc_html_e( 'SKUs Checked', 'feedmint-for-woocommerce' ); ?></span>
				<strong><?php echo esc_html( (string) $report['checked'] ); ?></strong>
			</div>
			<div class="feedmint-metric feedmint-metric-critical">
				<span class="feedmint-metric-label"><?php esc_html_e( 'Critical Findings', 'feedmint-for-woocommerce' ); ?></span>
				<strong><?php echo esc_html( (string) $report['critical_count'] ); ?></strong>
			</div>
			<div class="feedmint-metric feedmint-metric-warning">
				<span class="feedmint-metric-label"><?php esc_html_e( 'Warning Findings', 'feedmint-for-woocommerce' ); ?></span>
				<strong><?php echo esc_html( (string) $report['warning_count'] ); ?></strong>
			</div>
		</div>

		<?php if ( ! empty( $report['truncated'] ) ) : ?>
			<div class="feedmint-inline-banner feedmint-warn-banner">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: maximum stored rows */
						__( 'Stored local table capped at %d flagged rows to prevent wp_options bloat.', 'feedmint-for-woocommerce' ),
						(int) $report['max_stored']
					)
				);
				?>
			</div>
		<?php endif; ?>

		<div class="feedmint-card">
			<div class="feedmint-filter-row">
				<button type="button" class="button button-primary" data-issue-filter="all"><?php esc_html_e( 'All', 'feedmint-for-woocommerce' ); ?></button>
				<button type="button" class="button" data-issue-filter="critical"><?php esc_html_e( 'Critical', 'feedmint-for-woocommerce' ); ?></button>
				<button type="button" class="button" data-issue-filter="warning"><?php esc_html_e( 'Warning', 'feedmint-for-woocommerce' ); ?></button>
			</div>
			<?php if ( empty( $report['issues'] ) ) : ?>
				<p><?php esc_html_e( 'Zero local static issues detected across checked SKUs.', 'feedmint-for-woocommerce' ); ?></p>
			<?php else : ?>
				<table class="widefat striped feedmint-table" id="feedmint-preflight-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Severity', 'feedmint-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'SKU / ID', 'feedmint-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Code', 'feedmint-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Finding & Fix Hint', 'feedmint-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Action', 'feedmint-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $report['issues'] as $issue ) : ?>
							<?php $edit_link = ! empty( $issue['product_id'] ) ? get_edit_post_link( (int) $issue['product_id'] ) : ''; ?>
							<tr data-severity="<?php echo esc_attr( $issue['severity'] ); ?>">
								<td><span class="feedmint-badge feedmint-badge-<?php echo esc_attr( $issue['severity'] ); ?>"><?php echo esc_html( strtoupper( $issue['severity'] ) ); ?></span></td>
								<td><?php echo esc_html( $issue['item_id'] ); ?><br /><small><?php echo esc_html( $issue['title'] ); ?></small></td>
								<td><code><?php echo esc_html( $issue['code'] ); ?></code></td>
								<td><?php echo esc_html( $issue['message'] ); ?><br /><small><?php echo esc_html( $issue['hint'] ); ?></small></td>
								<td>
									<?php if ( $edit_link ) : ?>
										<a href="<?php echo esc_url( $edit_link ); ?>" class="button button-small"><?php esc_html_e( 'Edit', 'feedmint-for-woocommerce' ); ?></a>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render Tab 3: Strictly opt-in Cloud Live URL Check.
	 */
	private static function render_cloud_tab() {
		$settings     = Settings::get();
		$verify_token = Settings::get_effective_verify_token();
		$last_cloud   = Cloud_Bridge::get_last_report();
		?>
		<div class="feedmint-card">
			<h2><?php esc_html_e( 'Opt-In Live URL Mismatch Check (Cloud)', 'feedmint-for-woocommerce' ); ?></h2>
			<p class="feedmint-consent">
				<strong><?php esc_html_e( 'Off by default — privacy disclosure:', 'feedmint-for-woocommerce' ); ?></strong>
				<?php esc_html_e( 'Nothing is ever sent automatically on activation, cron, or page load. Only when you click "Run Free 20-SKU Live Check" below does your store send its public XML feed URL (and optional store-scoped token) to https://feedmint.xianyuhouse.site to compare live cached product HTML, JSON-LD schema, availability, and image health against your XML. Zero customer PII, zero order data, and zero wp-admin credentials are transmitted.', 'feedmint-for-woocommerce' ); ?>
			</p>
			<p>
				<?php esc_html_e( 'Every local WooCommerce plugin feature stays 100% free and unlocked with no license key required.', 'feedmint-for-woocommerce' ); ?>
				<a href="https://feedmint.xianyuhouse.site/privacy.html" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'feedmint-for-woocommerce' ); ?></a> ·
				<a href="https://feedmint.xianyuhouse.site/terms.html" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'feedmint-for-woocommerce' ); ?></a> ·
				<a href="https://feedmint.xianyuhouse.site/dashboard.html" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Cloud Dashboard', 'feedmint-for-woocommerce' ); ?></a>
			</p>
			<p>
				<button type="button" class="button button-primary" id="feedmint-run-live-check"><?php esc_html_e( 'Run Free 20-SKU Live Check', 'feedmint-for-woocommerce' ); ?></button>
				<span id="feedmint-live-status" class="feedmint-live-status"></span>
			</p>
		</div>

		<div class="feedmint-card">
			<h3><?php esc_html_e( 'Ownership Verification & Optional Store-Scoped Token', 'feedmint-for-woocommerce' ); ?></h3>
			<p>
				<?php esc_html_e( 'Active XML header comment token (embedded as <!-- feedmint-verify:TOKEN -->):', 'feedmint-for-woocommerce' ); ?>
				<br />
				<code id="feedmint-verify-token"><?php echo esc_html( $verify_token ); ?></code>
				<button type="button" class="button button-small" data-copy-target="feedmint-verify-token"><?php esc_html_e( 'Copy Token', 'feedmint-for-woocommerce' ); ?></button>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="feedmint_save_cloud_token" />
				<?php wp_nonce_field( 'feedmint_save_cloud_token_action', 'feedmint_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fm_custom_verify"><?php esc_html_e( 'Custom Verify Token', 'feedmint-for-woocommerce' ); ?></label></th>
						<td>
							<input id="fm_custom_verify" type="text" class="regular-text" name="custom_verify_token" value="<?php echo esc_attr( $settings['custom_verify_token'] ); ?>" placeholder="<?php esc_attr_e( 'Optional override from Dashboard wizard', 'feedmint-for-woocommerce' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fm_store_token"><?php esc_html_e( 'Store-Scoped Token (Optional)', 'feedmint-for-woocommerce' ); ?></label></th>
						<td>
							<input id="fm_store_token" type="password" class="regular-text" name="cloud_store_token" value="<?php echo esc_attr( $settings['cloud_store_token'] ); ?>" autocomplete="off" placeholder="fm_st_..." />
							<p class="description"><?php esc_html_e( 'Optional least-privilege token minted per store in https://feedmint.xianyuhouse.site/dashboard.html. Never paste an Agency master Creem license key into a client WordPress site.', 'feedmint-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button"><?php esc_html_e( 'Save Optional Token Settings', 'feedmint-for-woocommerce' ); ?></button>
				</p>
			</form>
		</div>

		<div class="feedmint-card" id="feedmint-cloud-results">
			<h3><?php esc_html_e( 'Latest Live URL Check Results', 'feedmint-for-woocommerce' ); ?></h3>
			<?php if ( ! $last_cloud ) : ?>
				<p><?php esc_html_e( 'No live URL check has been executed from this store yet.', 'feedmint-for-woocommerce' ); ?></p>
			<?php else : ?>
				<?php if ( ! empty( $last_cloud['partialCoverage']['capped'] ) ) : ?>
					<div class="feedmint-inline-banner feedmint-warn-banner">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: checked count, 2: total count */
								__( 'Partial Coverage: checked %1$d of %2$d SKUs.', 'feedmint-for-woocommerce' ),
								(int) $last_cloud['partialCoverage']['checked'],
								(int) $last_cloud['partialCoverage']['total']
							)
						);
						?>
					</div>
				<?php endif; ?>
				<p>
					<?php
					$summary = isset( $last_cloud['summary'] ) && is_array( $last_cloud['summary'] ) ? $last_cloud['summary'] : array();
					echo esc_html(
						sprintf(
							/* translators: 1: critical, 2: warning, 3: unverifiable */
							__( 'Critical: %1$d | Warnings: %2$d | Unverifiable (WAF / robots.txt): %3$d', 'feedmint-for-woocommerce' ),
							isset( $summary['critical'] ) ? (int) $summary['critical'] : 0,
							isset( $summary['warning'] ) ? (int) $summary['warning'] : 0,
							isset( $summary['unverifiable'] ) ? (int) $summary['unverifiable'] : 0
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render Tab 4: Status, Logs & Support.
	 */
	private static function render_status_tab() {
		$run_state = Feed_Generator::get_run_state();
		$logs      = Settings::get_logs();
		$feed_path = Settings::get_feed_file_path();
		$file_size = file_exists( $feed_path ) ? size_format( (int) filesize( $feed_path ) ) : __( 'Not generated yet', 'feedmint-for-woocommerce' );
		$as_active = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Feed_Generator::HOOK_SCHEDULED_START, array(), Feed_Generator::ACTION_GROUP ) : false;
		?>
		<div class="feedmint-card">
			<h2><?php esc_html_e( 'Generation Status', 'feedmint-for-woocommerce' ); ?></h2>
			<table class="widefat striped feedmint-table">
				<tbody>
					<tr><th><?php esc_html_e( 'Last Run Status', 'feedmint-for-woocommerce' ); ?></th><td><?php echo esc_html( isset( $run_state['status'] ) ? $run_state['status'] : 'never_run' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Last Completed', 'feedmint-for-woocommerce' ); ?></th><td><?php echo esc_html( isset( $run_state['completed_at'] ) ? $run_state['completed_at'] : '—' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Emitted Items (SKUs)', 'feedmint-for-woocommerce' ); ?></th><td><?php echo esc_html( isset( $run_state['item_count'] ) ? (string) $run_state['item_count'] : '0' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'XML File Size', 'feedmint-for-woocommerce' ); ?></th><td><?php echo esc_html( $file_size ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Next Scheduled Run', 'feedmint-for-woocommerce' ); ?></th><td><?php echo esc_html( $as_active ? gmdate( 'c', (int) $as_active ) : __( 'Manual / Not scheduled', 'feedmint-for-woocommerce' ) ); ?></td></tr>
				</tbody>
			</table>
		</div>

		<div class="feedmint-card">
			<h2><?php esc_html_e( 'Recent Logs (Last 20)', 'feedmint-for-woocommerce' ); ?></h2>
			<?php if ( empty( $logs ) ) : ?>
				<p><?php esc_html_e( 'No log entries recorded yet.', 'feedmint-for-woocommerce' ); ?></p>
			<?php else : ?>
				<table class="widefat striped feedmint-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Timestamp (UTC)', 'feedmint-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Level', 'feedmint-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Message', 'feedmint-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $logs as $row ) : ?>
							<tr>
								<td><code><?php echo esc_html( isset( $row['time'] ) ? $row['time'] : '' ); ?></code></td>
								<td><?php echo esc_html( isset( $row['level'] ) ? strtoupper( $row['level'] ) : 'INFO' ); ?></td>
								<td><?php echo esc_html( isset( $row['message'] ) ? $row['message'] : '' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<div class="feedmint-card">
			<h2><?php esc_html_e( 'Support & Bug Reports', 'feedmint-for-woocommerce' ); ?></h2>
			<ul class="feedmint-support-links">
				<li><a href="https://github.com/luorenyu/feedmint-for-woocommerce/issues" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub Issues (Public Plugin Repo)', 'feedmint-for-woocommerce' ); ?></a></li>
				<li><a href="https://feedmint.xianyuhouse.site/support.html" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Web Bug Report Form', 'feedmint-for-woocommerce' ); ?></a></li>
				<li><a href="https://wordpress.org/support/plugin/feedmint-for-woocommerce/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'WordPress.org Support Forum', 'feedmint-for-woocommerce' ); ?></a></li>
				<li><?php esc_html_e( 'Email:', 'feedmint-for-woocommerce' ); ?> <a href="mailto:xianyuhouse@gmail.com">xianyuhouse@gmail.com</a></li>
			</ul>
			<p class="description"><?php esc_html_e( 'FeedMint for WooCommerce is an independent product and is not affiliated with Google LLC or Automattic / WooCommerce.', 'feedmint-for-woocommerce' ); ?></p>
		</div>
		<?php
	}
}
