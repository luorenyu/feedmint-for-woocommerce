<?php
/**
 * Single WooCommerce submenu admin UI with 5 focused native WordPress tabs.
 * Zero global admin_notices banners and zero storefront assets.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin {

	const MENU_SLUG  = 'feedvane-for-woocommerce';
	const PAGE_HOOK  = 'woocommerce_page_feedvane-for-woocommerce';
	const VALID_TABS = array( 'setup', 'bulk', 'preflight', 'cloud', 'status' );

	/**
	 * Register admin-only hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_feedvane_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_feedvane_rebuild_feed', array( __CLASS__, 'handle_rebuild_feed' ) );
		add_action( 'admin_post_feedvane_regenerate_url', array( __CLASS__, 'handle_regenerate_url' ) );
		add_action( 'admin_post_feedvane_save_cloud_token', array( __CLASS__, 'handle_save_cloud_token' ) );
		add_action( 'admin_post_feedvane_create_feed', array( __CLASS__, 'handle_create_feed' ) );
		add_action( 'admin_post_feedvane_save_profile', array( __CLASS__, 'handle_save_profile' ) );
		add_action( 'admin_post_feedvane_clone_feed', array( __CLASS__, 'handle_clone_feed' ) );
		add_action( 'admin_post_feedvane_delete_feed', array( __CLASS__, 'handle_delete_feed' ) );
	}

	/**
	 * Add submenu under WooCommerce -> FeedVane.
	 */
	public static function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'FeedVane', 'feedvane-for-woocommerce' ),
			__( 'FeedVane', 'feedvane-for-woocommerce' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue styles and scripts strictly on FeedVane admin page and WooCommerce product editor.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( $hook ) {
		$load = ( self::PAGE_HOOK === $hook );
		if ( ! $load && ( 'post.php' === $hook || 'post-new.php' === $hook ) ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && 'product' === $screen->post_type ) {
				$load = true;
			}
		}
		if ( ! $load ) {
			return;
		}

		wp_enqueue_style(
			'feedvane-admin',
			FEEDVANE_PLUGIN_URL . 'assets/admin.css',
			array(),
			FEEDVANE_VERSION
		);
		wp_enqueue_script(
			'feedvane-admin',
			FEEDVANE_PLUGIN_URL . 'assets/admin.js',
			array(),
			FEEDVANE_VERSION,
			true
		);
		wp_localize_script(
			'feedvane-admin',
			'feedvaneAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'feedvane_admin_nonce' ),
				'strings' => array(
					'running'      => __( 'Running live URL & store trust check against your public feed...', 'feedvane-for-woocommerce' ),
					'polling'      => __( 'Audit running in cloud batches. Checking status...', 'feedvane-for-woocommerce' ),
					'copied'       => __( 'Copied to clipboard.', 'feedvane-for-woocommerce' ),
					'failed'       => __( 'Request failed.', 'feedvane-for-woocommerce' ),
					'validGtin'               => __( 'Valid', 'feedvane-for-woocommerce' ),
					'invalidGtin'             => __( 'Invalid', 'feedvane-for-woocommerce' ),
					'noTaxMatches'            => __( 'No taxonomy matches found.', 'feedvane-for-woocommerce' ),
					'previewEmpty'            => __( 'No published products found to preview.', 'feedvane-for-woocommerce' ),
					'purgingCache'            => __( 'Step 1/2: Purging store page cache...', 'feedvane-for-woocommerce' ),
					'purgeFailed'             => __( 'Cache purge failed. Live re-check was not started.', 'feedvane-for-woocommerce' ),
					'purgeStartingCheck'      => __( 'Step 2/2: Cache purge finished. Starting live 20-SKU re-check...', 'feedvane-for-woocommerce' ),
					'recheckAfterPurgeFailed' => __( 'Cache purged, but live re-check failed:', 'feedvane-for-woocommerce' ),
					'recheckCompleted'        => __( 'Cache purged and live re-check completed.', 'feedvane-for-woocommerce' ),
					'completed'               => __( 'Completed.', 'feedvane-for-woocommerce' ),
					'showToken'               => __( 'Show', 'feedvane-for-woocommerce' ),
					'hideToken'               => __( 'Hide', 'feedvane-for-woocommerce' ),
					'showTokenAria'           => __( 'Show store-scoped token', 'feedvane-for-woocommerce' ),
					'hideTokenAria'           => __( 'Hide store-scoped token', 'feedvane-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Handle saving Tab 1 global defaults, category mapping, and opt-in storefront fixer/cache toggles.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_save_settings_action', 'feedvane_nonce' );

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
			'default_gender'          => isset( $_POST['default_gender'] ) ? sanitize_key( wp_unslash( $_POST['default_gender'] ) ) : '',
			'default_age_group'       => isset( $_POST['default_age_group'] ) ? sanitize_key( wp_unslash( $_POST['default_age_group'] ) ) : '',
			'default_shipping_rule'   => isset( $_POST['default_shipping_rule'] ) ? sanitize_text_field( wp_unslash( $_POST['default_shipping_rule'] ) ) : '',
			'category_map'            => $clean_map,
			'mpn_fallback_sku'        => isset( $_POST['mpn_fallback_sku'] ) ? 'yes' : 'no',
			'exclude_out_of_stock'    => isset( $_POST['exclude_out_of_stock'] ) ? 'yes' : 'no',
			'fix_variation_jsonld'    => isset( $_POST['fix_variation_jsonld'] ) ? 'yes' : 'no',
			'dedupe_product_schema'   => isset( $_POST['dedupe_product_schema'] ) ? 'yes' : 'no',
			'auto_purge_cache'        => isset( $_POST['auto_purge_cache'] ) ? 'yes' : 'no',
		);

		Settings::update( $input );
		Feed_Generator::sync_recurring_schedule();
		Settings::add_log( 'info', 'Saved Feed Setup settings.' );

		$feed_id = isset( $_POST['active_feed'] ) ? sanitize_key( wp_unslash( $_POST['active_feed'] ) ) : 'default';
		wp_safe_redirect( self::tab_url( 'setup', 'saved', array( 'fm_feed' => $feed_id ) ) );
		exit;
	}

	/**
	 * Handle manual rebuild button for a selected feed profile.
	 */
	public static function handle_rebuild_feed() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_rebuild_feed_action', 'feedvane_nonce' );

		$feed_id = isset( $_POST['feed_id'] ) ? sanitize_key( wp_unslash( $_POST['feed_id'] ) ) : 'default';
		$outcome = Feed_Generator::start_manual_build( $feed_id );
		$msg_key = ( isset( $outcome['mode'] ) && 'async' === $outcome['mode'] ) ? 'rebuild_queued' : 'rebuilt';

		wp_safe_redirect( self::tab_url( 'setup', $msg_key, array( 'fm_feed' => $feed_id ) ) );
		exit;
	}

	/**
	 * Handle regenerating unguessable feed URL filename.
	 */
	public static function handle_regenerate_url() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_regenerate_url_action', 'feedvane_nonce' );

		$feed_id = isset( $_POST['feed_id'] ) ? sanitize_key( wp_unslash( $_POST['feed_id'] ) ) : 'default';
		Feeds::regenerate_filename( $feed_id );
		$outcome = Feed_Generator::start_manual_build( $feed_id );
		$msg_key = ( isset( $outcome['mode'] ) && 'async' === $outcome['mode'] ) ? 'rebuild_queued' : 'regenerated';

		wp_safe_redirect( self::tab_url( 'setup', $msg_key, array( 'fm_feed' => $feed_id ) ) );
		exit;
	}

	/**
	 * Handle creating a new multi-feed profile.
	 */
	public static function handle_create_feed() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_create_feed_action', 'feedvane_nonce' );

		$name    = isset( $_POST['feed_name'] ) ? sanitize_text_field( wp_unslash( $_POST['feed_name'] ) ) : '';
		$format  = isset( $_POST['feed_format'] ) ? sanitize_key( wp_unslash( $_POST['feed_format'] ) ) : 'google_rss';
		$profile = Feeds::create(
			array(
				'name'   => '' !== $name ? $name : __( 'New Channel Feed', 'feedvane-for-woocommerce' ),
				'format' => $format,
			)
		);
		wp_safe_redirect( self::tab_url( 'setup', 'feed_created', array( 'fm_feed' => $profile['id'] ) ) );
		exit;
	}

	/**
	 * Handle saving profile-specific rules, title optimizer, auto custom labels, and channel targets.
	 */
	public static function handle_save_profile() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_save_profile_action', 'feedvane_nonce' );

		$feed_id = isset( $_POST['feed_id'] ) ? sanitize_key( wp_unslash( $_POST['feed_id'] ) ) : 'default';
		$input   = array(
			'name'                     => isset( $_POST['profile_name'] ) ? sanitize_text_field( wp_unslash( $_POST['profile_name'] ) ) : '',
			'format'                   => isset( $_POST['profile_format'] ) ? sanitize_key( wp_unslash( $_POST['profile_format'] ) ) : 'google_rss',
			'enabled'                  => isset( $_POST['profile_enabled'] ) ? 'yes' : 'no',
			'target_language'          => isset( $_POST['target_language'] ) ? sanitize_text_field( wp_unslash( $_POST['target_language'] ) ) : '',
			'target_currency'          => isset( $_POST['target_currency'] ) ? sanitize_text_field( wp_unslash( $_POST['target_currency'] ) ) : '',
			'include_grouped_children' => isset( $_POST['include_grouped_children'] ) ? 'yes' : 'no',
			'shipping_rule'            => isset( $_POST['shipping_rule'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_rule'] ) ) : '',
			'rules'                    => array(
				'exclude_categories'    => isset( $_POST['exclude_categories'] ) ? sanitize_text_field( wp_unslash( $_POST['exclude_categories'] ) ) : '',
				'exclude_tags'          => isset( $_POST['exclude_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['exclude_tags'] ) ) : '',
				'min_price'             => isset( $_POST['min_price'] ) ? sanitize_text_field( wp_unslash( $_POST['min_price'] ) ) : '',
				'max_price'             => isset( $_POST['max_price'] ) ? sanitize_text_field( wp_unslash( $_POST['max_price'] ) ) : '',
				'exclude_out_of_stock'  => isset( $_POST['rule_exclude_oos'] ) ? 'yes' : 'no',
				'exclude_missing_image' => isset( $_POST['rule_exclude_missing_image'] ) ? 'yes' : 'no',
			),
			'title_optimizer'          => array(
				'template'     => isset( $_POST['title_template'] ) ? sanitize_text_field( wp_unslash( $_POST['title_template'] ) ) : '{title}',
				'dedupe_brand' => isset( $_POST['dedupe_brand'] ) ? 'yes' : 'no',
				'strip_promo'  => isset( $_POST['strip_promo'] ) ? 'yes' : 'no',
				'fix_all_caps' => isset( $_POST['fix_all_caps'] ) ? 'yes' : 'no',
			),
			'auto_labels'              => array(
				'price_tier_slot'     => isset( $_POST['price_tier_slot'] ) ? sanitize_text_field( wp_unslash( $_POST['price_tier_slot'] ) ) : '',
				'high_ticket_min'     => isset( $_POST['high_ticket_min'] ) ? sanitize_text_field( wp_unslash( $_POST['high_ticket_min'] ) ) : '100',
				'mid_tier_min'        => isset( $_POST['mid_tier_min'] ) ? sanitize_text_field( wp_unslash( $_POST['mid_tier_min'] ) ) : '35',
				'on_sale_slot'        => isset( $_POST['on_sale_slot'] ) ? sanitize_text_field( wp_unslash( $_POST['on_sale_slot'] ) ) : '',
				'low_stock_slot'      => isset( $_POST['low_stock_slot'] ) ? sanitize_text_field( wp_unslash( $_POST['low_stock_slot'] ) ) : '',
				'low_stock_threshold' => isset( $_POST['low_stock_threshold'] ) ? sanitize_text_field( wp_unslash( $_POST['low_stock_threshold'] ) ) : '5',
			),
		);

		$updated = Feeds::update( $feed_id, $input );
		Settings::add_log( 'info', 'Updated feed profile rules: ' . $updated['name'] );

		wp_safe_redirect( self::tab_url( 'setup', 'profile_saved', array( 'fm_feed' => $updated['id'] ) ) );
		exit;
	}

	/**
	 * Handle cloning an existing feed profile.
	 */
	public static function handle_clone_feed() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_clone_feed_action', 'feedvane_nonce' );

		$source_id = isset( $_POST['feed_id'] ) ? sanitize_key( wp_unslash( $_POST['feed_id'] ) ) : 'default';
		$cloned    = Feeds::clone_profile( $source_id );
		wp_safe_redirect( self::tab_url( 'setup', 'feed_cloned', array( 'fm_feed' => $cloned['id'] ) ) );
		exit;
	}

	/**
	 * Handle deleting a non-default feed profile.
	 */
	public static function handle_delete_feed() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_delete_feed_action', 'feedvane_nonce' );

		$feed_id = isset( $_POST['feed_id'] ) ? sanitize_key( wp_unslash( $_POST['feed_id'] ) ) : '';
		Feeds::delete( $feed_id );
		wp_safe_redirect( self::tab_url( 'setup', 'feed_deleted', array( 'fm_feed' => 'default' ) ) );
		exit;
	}

	/**
	 * Handle saving optional store-scoped cloud token and verification override token in Tab 4.
	 */
	public static function handle_save_cloud_token() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_save_cloud_token_action', 'feedvane_nonce' );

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
	 * @param string $tab   Tab key.
	 * @param string $msg   Optional notice key rendered strictly inside FeedVane page.
	 * @param array  $extra Optional extra query args.
	 * @return string
	 */
	private static function tab_url( $tab, $msg = '', $extra = array() ) {
		$args = array_merge(
			array(
				'page' => self::MENU_SLUG,
				'tab'  => $tab,
			),
			$extra
		);
		if ( '' !== $msg ) {
			$args['fm_msg'] = $msg;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Validate a URL is strictly http(s) before rendering an external link.
	 *
	 * @param string $url Raw URL.
	 * @return string Safe URL or empty string.
	 */
	private static function safe_http_url( $url ) {
		$trimmed = trim( (string) $url );
		if ( 1 === preg_match( '#^https?://#i', $trimmed ) ) {
			return $trimmed;
		}
		return '';
	}

	/**
	 * Render visual Feed XML vs Live Page diff pill markup when message matches known mismatch format.
	 *
	 * @param array $finding Single cloud finding row.
	 * @return string Escaped HTML markup.
	 */
	private static function render_cloud_diff_html( $finding ) {
		$code = isset( $finding['code'] ) ? (string) $finding['code'] : '';
		$msg  = isset( $finding['message'] ) ? (string) $finding['message'] : '';

		if ( 'PRICE_MISMATCH' === $code && 1 === preg_match( '/^Feed:\s*(.+?)\s+vs\s+Live\s*\((.+?)\):\s*(.+?)\.?$/', $msg, $m ) ) {
			return '<div class="feedvane-diff-pair">'
				. '<span class="feedvane-diff-cell"><strong>' . esc_html__( 'Feed XML', 'feedvane-for-woocommerce' ) . '</strong> ' . esc_html( $m[1] ) . '</span>'
				. '<span class="feedvane-diff-cell feedvane-diff-live"><strong>' . esc_html( $m[2] ) . '</strong> ' . esc_html( $m[3] ) . '</span>'
				. '</div>';
		}

		if ( 'AVAILABILITY_MISMATCH' === $code && 1 === preg_match( '/^Feed says "(.+?)" but live page \((.+?)\) says "(.+?)"\.?$/', $msg, $m ) ) {
			return '<div class="feedvane-diff-pair">'
				. '<span class="feedvane-diff-cell"><strong>' . esc_html__( 'Feed XML', 'feedvane-for-woocommerce' ) . '</strong> ' . esc_html( $m[1] ) . '</span>'
				. '<span class="feedvane-diff-cell feedvane-diff-live"><strong>' . esc_html( $m[2] ) . '</strong> ' . esc_html( $m[3] ) . '</span>'
				. '</div>';
		}

		return '<div class="feedvane-finding-msg">' . esc_html( $msg ) . '</div>';
	}

	/**
	 * Render Store Trust / GMC Misrepresentation check card from cloud report.
	 *
	 * @param array $trust storeTrust payload.
	 */
	private static function render_store_trust_card( $trust ) {
		if ( ! is_array( $trust ) || empty( $trust['checks'] ) || ! is_array( $trust['checks'] ) ) {
			return;
		}
		$grade       = isset( $trust['grade'] ) ? sanitize_key( (string) $trust['grade'] ) : 'unverifiable';
		$grade_label = array(
			'strong'          => __( 'Strong', 'feedvane-for-woocommerce' ),
			'needs-attention' => __( 'Needs Attention', 'feedvane-for-woocommerce' ),
			'high-risk'       => __( 'High Risk', 'feedvane-for-woocommerce' ),
			'unverifiable'    => __( 'Unverifiable', 'feedvane-for-woocommerce' ),
		);
		$badge_text = isset( $grade_label[ $grade ] ) ? $grade_label[ $grade ] : $grade_label['unverifiable'];
		$score      = isset( $trust['score'] ) ? (int) $trust['score'] : 0;
		$passed     = isset( $trust['passed'] ) ? (int) $trust['passed'] : 0;
		$total      = isset( $trust['total'] ) ? (int) $trust['total'] : count( $trust['checks'] );
		?>
		<div class="feedvane-card feedvane-trust-card" id="feedvane-store-trust">
			<div class="feedvane-trust-head">
				<div>
					<h3><?php esc_html_e( 'Store Trust & GMC Misrepresentation Policy Check', 'feedvane-for-woocommerce' ); ?></h3>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: passed count, 2: total checks, 3: origin URL */
								__( 'Passed %1$d of %2$d policy checks for %3$s.', 'feedvane-for-woocommerce' ),
								$passed,
								$total,
								isset( $trust['origin'] ) ? (string) $trust['origin'] : ''
							)
						);
						?>
					</p>
				</div>
				<div class="feedvane-trust-score-box">
					<span class="feedvane-trust-score"><?php echo esc_html( (string) $score ); ?>/100</span>
					<span class="feedvane-badge feedvane-trust-grade-<?php echo esc_attr( $grade ); ?>"><?php echo esc_html( $badge_text ); ?></span>
				</div>
			</div>
			<div class="feedvane-trust-grid">
				<?php foreach ( $trust['checks'] as $chk ) : ?>
					<?php
					$status   = isset( $chk['status'] ) ? sanitize_key( (string) $chk['status'] ) : 'unverifiable';
					$safe_url = isset( $chk['url'] ) ? self::safe_http_url( (string) $chk['url'] ) : '';
					?>
					<div class="feedvane-trust-item feedvane-trust-status-<?php echo esc_attr( $status ); ?>">
						<div class="feedvane-trust-item-head">
							<strong><?php echo esc_html( isset( $chk['label'] ) ? (string) $chk['label'] : '' ); ?></strong>
							<span class="feedvane-badge feedvane-trust-badge-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( strtoupper( $status ) ); ?></span>
						</div>
						<p class="feedvane-trust-msg"><?php echo esc_html( isset( $chk['message'] ) ? (string) $chk['message'] : '' ); ?></p>
						<?php if ( ! empty( $chk['hint'] ) ) : ?>
							<small class="feedvane-hint"><?php echo esc_html( (string) $chk['hint'] ); ?></small>
						<?php endif; ?>
						<?php if ( '' !== $safe_url ) : ?>
							<div class="feedvane-trust-url"><a href="<?php echo esc_url( $safe_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $safe_url ); ?></a></div>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render main WooCommerce -> FeedVane page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'setup';
		if ( ! in_array( $tab, self::VALID_TABS, true ) ) {
			$tab = 'setup';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$fm_msg = isset( $_GET['fm_msg'] ) ? sanitize_key( wp_unslash( $_GET['fm_msg'] ) ) : '';

		$messages = array(
			'saved'              => __( 'Feed settings saved and schedule synced.', 'feedvane-for-woocommerce' ),
			'rebuilt'            => __( 'Feed rebuilt atomically and verification updated.', 'feedvane-for-woocommerce' ),
			'rebuild_queued'     => __( 'Background Action Scheduler rebuild queued (over 100 published products). Your previous live feed remains online until the atomic swap completes.', 'feedvane-for-woocommerce' ),
			'regenerated'        => __( 'Feed URL regenerated and rebuilt.', 'feedvane-for-woocommerce' ),
			'feed_created'       => __( 'New feed profile created. Configure rules below and click Rebuild Feed Now.', 'feedvane-for-woocommerce' ),
			'feed_cloned'        => __( 'Feed profile cloned with a unique URL.', 'feedvane-for-woocommerce' ),
			'feed_deleted'       => __( 'Feed profile deleted and its file removed.', 'feedvane-for-woocommerce' ),
			'profile_saved'      => __( 'Feed profile rules and title optimizer saved.', 'feedvane-for-woocommerce' ),
			'bulk_saved'         => __( 'Bulk Fixer product changes saved.', 'feedvane-for-woocommerce' ),
			'bulk_saved_rebuilt' => __( 'Bulk Fixer changes saved and default Google Shopping XML rebuilt atomically.', 'feedvane-for-woocommerce' ),
			'cloud_saved'        => __( 'Cloud token settings saved.', 'feedvane-for-woocommerce' ),
		);

		echo '<div class="wrap feedvane-wrap">';
		echo '<div class="feedvane-hero-bar">';
		echo '<div>';
		echo '<h1>' . esc_html__( 'FeedVane for WooCommerce', 'feedvane-for-woocommerce' ) . ' <span class="feedvane-version-pill">v' . esc_html( FEEDVANE_VERSION ) . '</span></h1>';
		echo '<p class="feedvane-subtitle">' . esc_html__( 'Multi-channel WooCommerce product feeds with full 5,595 Google taxonomy, Bulk Fixer, atomic HPOS builds, and opt-in live price & store trust auditing.', 'feedvane-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '</div>';

		if ( isset( $messages[ $fm_msg ] ) ) {
			echo '<div class="feedvane-inline-banner">' . esc_html( $messages[ $fm_msg ] ) . '</div>';
		}

		$tab_labels = array(
			'setup'     => __( '1. Feeds & Setup', 'feedvane-for-woocommerce' ),
			'bulk'      => __( '2. Bulk Fixer', 'feedvane-for-woocommerce' ),
			'preflight' => __( '3. Pre-Flight Check (Local)', 'feedvane-for-woocommerce' ),
			'cloud'     => __( '4. Live URL & Trust Audit (Cloud)', 'feedvane-for-woocommerce' ),
			'status'    => __( '5. Status, Logs & Support', 'feedvane-for-woocommerce' ),
		);

		echo '<nav class="nav-tab-wrapper feedvane-tabs">';
		foreach ( $tab_labels as $key => $label ) {
			$classes = 'nav-tab' . ( $tab === $key ? ' nav-tab-active' : '' );
			echo '<a href="' . esc_url( self::tab_url( $key ) ) . '" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		echo '<div class="feedvane-tab-body">';
		if ( 'setup' === $tab ) {
			self::render_setup_tab();
		} elseif ( 'bulk' === $tab ) {
			Bulk_Fixer::render_tab();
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
	 * Render Tab 1: 3-step onboarding + Multi-Feed Profiles + Rules/Title Optimizer + Defaults + Opt-in Fixer.
	 */
	private static function render_setup_tab() {
		$settings    = Settings::get();
		$feeds       = Feeds::get_all();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_id   = isset( $_GET['fm_feed'] ) ? sanitize_key( wp_unslash( $_GET['fm_feed'] ) ) : 'default';
		if ( ! isset( $feeds[ $active_id ] ) ) {
			$active_id = 'default';
		}
		$profile     = $feeds[ $active_id ];
		$feed_url    = Feeds::get_file_url( $profile );
		$feed_path   = Feeds::get_file_path( $profile );
		$file_exists = file_exists( $feed_path );
		$tax_display = get_option( 'woocommerce_tax_display_shop', 'excl' );
		$env         = I18n_Currency::detect_environment();
		$last_audit  = Local_Auditor::get_last_report();
		$step1_done  = ( '' !== trim( (string) $settings['default_brand'] ) || '' !== trim( (string) $settings['default_google_category'] ) );
		$step2_done  = file_exists( Feeds::get_file_path( 'default' ) );
		$step3_done  = is_array( $last_audit ) && (int) $last_audit['checked'] > 0;

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 500,
			)
		);
		$cat_map = is_array( $settings['category_map'] ) ? $settings['category_map'] : array();
		$fmt_info = Feeds::format_meta( $profile['format'] );
		$slots    = array(
			''  => __( 'Disabled', 'feedvane-for-woocommerce' ),
			'0' => 'custom_label_0',
			'1' => 'custom_label_1',
			'2' => 'custom_label_2',
			'3' => 'custom_label_3',
			'4' => 'custom_label_4',
		);
		$rules = $profile['rules'];
		$topt  = $profile['title_optimizer'];
		$albl  = $profile['auto_labels'];
		?>
		<div class="feedvane-onboarding-strip" aria-label="<?php esc_attr_e( 'Setup steps', 'feedvane-for-woocommerce' ); ?>">
			<div class="feedvane-step <?php echo $step1_done ? 'is-done' : ''; ?>">
				<span class="feedvane-step-num">1</span>
				<div><strong><?php esc_html_e( 'Map Brand & Taxonomy', 'feedvane-for-woocommerce' ); ?></strong><small><?php echo $step1_done ? esc_html__( 'Configured', 'feedvane-for-woocommerce' ) : esc_html__( 'Set defaults below', 'feedvane-for-woocommerce' ); ?></small></div>
			</div>
			<div class="feedvane-step <?php echo $step2_done ? 'is-done' : ''; ?>">
				<span class="feedvane-step-num">2</span>
				<div><strong><?php esc_html_e( 'Build Live Feed URL', 'feedvane-for-woocommerce' ); ?></strong><small><?php echo $step2_done ? esc_html__( 'Feed ready', 'feedvane-for-woocommerce' ) : esc_html__( 'Click Rebuild Feed Now', 'feedvane-for-woocommerce' ); ?></small></div>
			</div>
			<div class="feedvane-step <?php echo $step3_done ? 'is-done' : ''; ?>">
				<span class="feedvane-step-num">3</span>
				<div><strong><?php esc_html_e( 'Fix Issues & Check Live', 'feedvane-for-woocommerce' ); ?></strong><small><a href="<?php echo esc_url( self::tab_url( 'bulk' ) ); ?>"><?php esc_html_e( 'Open Bulk Fixer', 'feedvane-for-woocommerce' ); ?></a></small></div>
			</div>
		</div>

		<div class="feedvane-card feedvane-card-accent">
			<div class="feedvane-feed-header">
				<div>
					<h2><?php esc_html_e( 'Multi-Feed Profiles & Channels', 'feedvane-for-woocommerce' ); ?></h2>
					<div class="feedvane-profile-tabs">
						<?php foreach ( $feeds as $fid => $fobj ) : ?>
							<?php
							$p_active = ( $fid === $active_id ) ? 'feedvane-profile-pill is-active' : 'feedvane-profile-pill';
							$p_fmt    = 'meta_xml' === $fobj['format'] ? 'META' : ( 'merchant_tsv' === $fobj['format'] ? 'TSV' : 'RSS' );
							?>
							<a class="<?php echo esc_attr( $p_active ); ?>" href="<?php echo esc_url( self::tab_url( 'setup', '', array( 'fm_feed' => $fid ) ) ); ?>">
								<span><?php echo esc_html( $fobj['name'] ); ?></span>
								<small><?php echo esc_html( $p_fmt ); ?></small>
							</a>
						<?php endforeach; ?>
					</div>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedvane-new-feed-form">
					<input type="hidden" name="action" value="feedvane_create_feed" />
					<?php wp_nonce_field( 'feedvane_create_feed_action', 'feedvane_nonce' ); ?>
					<input type="text" name="feed_name" placeholder="<?php esc_attr_e( 'New feed name...', 'feedvane-for-woocommerce' ); ?>" required />
					<select name="feed_format">
						<option value="google_rss"><?php esc_html_e( 'Google RSS XML', 'feedvane-for-woocommerce' ); ?></option>
						<option value="meta_xml"><?php esc_html_e( 'Meta Catalog XML', 'feedvane-for-woocommerce' ); ?></option>
						<option value="merchant_tsv"><?php esc_html_e( 'Merchant TSV', 'feedvane-for-woocommerce' ); ?></option>
					</select>
					<button type="submit" class="button"><?php esc_html_e( '+ Add Feed', 'feedvane-for-woocommerce' ); ?></button>
				</form>
			</div>

			<div class="feedvane-url-box">
				<span class="feedvane-format-badge"><?php echo esc_html( $fmt_info['label'] ); ?></span>
				<code class="feedvane-url" id="feedvane-feed-url"><?php echo esc_html( $feed_url ); ?></code>
				<button type="button" class="button" data-copy-target="feedvane-feed-url"><?php esc_html_e( 'Copy URL', 'feedvane-for-woocommerce' ); ?></button>
				<?php if ( $file_exists ) : ?>
					<a class="button" href="<?php echo esc_url( $feed_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Feed', 'feedvane-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</div>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: tax display mode, 2: ISO currency code, 3: taxonomy count */
						__( 'Base shop tax display: %1$s | Base currency: %2$s | Bundled Google Taxonomy: %3$d entries. Builds run in 100-product ID-cursor chunks and swap atomically.', 'feedvane-for-woocommerce' ),
						$tax_display,
						$env['base_currency'],
						Taxonomy::count()
					)
				);
				?>
			</p>
			<div class="feedvane-action-row">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedvane-inline-form">
					<input type="hidden" name="action" value="feedvane_rebuild_feed" />
					<input type="hidden" name="feed_id" value="<?php echo esc_attr( $profile['id'] ); ?>" />
					<?php wp_nonce_field( 'feedvane_rebuild_feed_action', 'feedvane_nonce' ); ?>
					<button type="submit" class="button button-primary feedvane-btn-primary"><?php esc_html_e( 'Rebuild Feed Now', 'feedvane-for-woocommerce' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedvane-inline-form">
					<input type="hidden" name="action" value="feedvane_regenerate_url" />
					<input type="hidden" name="feed_id" value="<?php echo esc_attr( $profile['id'] ); ?>" />
					<?php wp_nonce_field( 'feedvane_regenerate_url_action', 'feedvane_nonce' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Regenerate URL', 'feedvane-for-woocommerce' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedvane-inline-form">
					<input type="hidden" name="action" value="feedvane_clone_feed" />
					<input type="hidden" name="feed_id" value="<?php echo esc_attr( $profile['id'] ); ?>" />
					<?php wp_nonce_field( 'feedvane_clone_feed_action', 'feedvane_nonce' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Clone Feed', 'feedvane-for-woocommerce' ); ?></button>
				</form>
				<?php if ( 'default' !== $profile['id'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedvane-inline-form">
						<input type="hidden" name="action" value="feedvane_delete_feed" />
						<input type="hidden" name="feed_id" value="<?php echo esc_attr( $profile['id'] ); ?>" />
						<?php wp_nonce_field( 'feedvane_delete_feed_action', 'feedvane_nonce' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Delete Feed', 'feedvane-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedvane-card" id="feedvane-profile-form">
			<input type="hidden" name="action" value="feedvane_save_profile" />
			<input type="hidden" name="feed_id" id="fm-profile-feed-id" value="<?php echo esc_attr( $profile['id'] ); ?>" />
			<?php wp_nonce_field( 'feedvane_save_profile_action', 'feedvane_nonce' ); ?>
			<h2><?php esc_html_e( 'Active Profile: Rules, Title Optimizer & Channels', 'feedvane-for-woocommerce' ); ?></h2>
			<div class="feedvane-grid-2">
				<div>
					<label class="feedvane-field-label" for="fm_profile_name"><?php esc_html_e( 'Profile Name', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_profile_name" type="text" class="regular-text" name="profile_name" value="<?php echo esc_attr( $profile['name'] ); ?>" />
				</div>
				<div>
					<label class="feedvane-field-label" for="fm_profile_format"><?php esc_html_e( 'Output Format', 'feedvane-for-woocommerce' ); ?></label>
					<select id="fm_profile_format" name="profile_format" <?php disabled( 'default', $profile['id'] ); ?>>
						<option value="google_rss" <?php selected( $profile['format'], 'google_rss' ); ?>><?php esc_html_e( 'Google Shopping RSS 2.0 XML', 'feedvane-for-woocommerce' ); ?></option>
						<option value="meta_xml" <?php selected( $profile['format'], 'meta_xml' ); ?>><?php esc_html_e( 'Meta / Facebook / Instagram XML', 'feedvane-for-woocommerce' ); ?></option>
						<option value="merchant_tsv" <?php selected( $profile['format'], 'merchant_tsv' ); ?>><?php esc_html_e( 'Google / Merchant TSV', 'feedvane-for-woocommerce' ); ?></option>
					</select>
				</div>
				<div>
					<label class="feedvane-field-label" for="fm_target_lang"><?php esc_html_e( 'Target Language (i18n Isolated)', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_target_lang" type="text" class="small-text" name="target_language" value="<?php echo esc_attr( $profile['target_language'] ); ?>" placeholder="<?php echo esc_attr( $env['base_language'] ); ?>" />
				</div>
				<div>
					<label class="feedvane-field-label" for="fm_target_curr"><?php esc_html_e( 'Target Currency (ISO-4217)', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_target_curr" type="text" class="small-text" name="target_currency" value="<?php echo esc_attr( $profile['target_currency'] ); ?>" placeholder="<?php echo esc_attr( $env['base_currency'] ); ?>" />
				</div>
				<div>
					<label class="feedvane-field-label" for="fm_shipping_rule"><?php esc_html_e( 'Optional Flat Shipping Rule (CC:Service:Price)', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_shipping_rule" type="text" class="regular-text" name="shipping_rule" value="<?php echo esc_attr( $profile['shipping_rule'] ); ?>" placeholder="US:Standard:4.99" />
				</div>
				<div>
					<label class="feedvane-check-line"><input type="checkbox" name="profile_enabled" value="yes" <?php checked( 'yes', $profile['enabled'] ); ?> /> <?php esc_html_e( 'Include in scheduled Action Scheduler runs', 'feedvane-for-woocommerce' ); ?></label>
					<label class="feedvane-check-line"><input type="checkbox" name="include_grouped_children" value="yes" <?php checked( 'yes', $profile['include_grouped_children'] ); ?> /> <?php esc_html_e( 'Expand grouped product children (deduplicated)', 'feedvane-for-woocommerce' ); ?></label>
				</div>
			</div>

			<h3><?php esc_html_e( 'IF/THEN Exclusion Rules', 'feedvane-for-woocommerce' ); ?></h3>
			<div class="feedvane-grid-2">
				<div>
					<label class="feedvane-field-label" for="fm_excl_cats"><?php esc_html_e( 'Exclude Category IDs (comma-separated)', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_excl_cats" type="text" class="regular-text" name="exclude_categories" value="<?php echo esc_attr( implode( ',', $rules['exclude_categories'] ) ); ?>" />
				</div>
				<div>
					<label class="feedvane-field-label" for="fm_excl_tags"><?php esc_html_e( 'Exclude Tag Slugs (comma-separated)', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_excl_tags" type="text" class="regular-text" name="exclude_tags" value="<?php echo esc_attr( implode( ',', $rules['exclude_tags'] ) ); ?>" />
				</div>
				<div>
					<label class="feedvane-field-label" for="fm_min_price"><?php esc_html_e( 'Min Price', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_min_price" type="number" step="0.01" min="0" class="small-text" name="min_price" value="<?php echo esc_attr( $rules['min_price'] ); ?>" />
					<label class="feedvane-inline-label" for="fm_max_price"><?php esc_html_e( 'Max Price', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_max_price" type="number" step="0.01" min="0" class="small-text" name="max_price" value="<?php echo esc_attr( $rules['max_price'] ); ?>" />
				</div>
				<div>
					<label class="feedvane-check-line"><input type="checkbox" name="rule_exclude_oos" value="yes" <?php checked( 'yes', $rules['exclude_out_of_stock'] ); ?> /> <?php esc_html_e( 'Exclude out-of-stock items', 'feedvane-for-woocommerce' ); ?></label>
					<label class="feedvane-check-line"><input type="checkbox" name="rule_exclude_missing_image" value="yes" <?php checked( 'yes', $rules['exclude_missing_image'] ); ?> /> <?php esc_html_e( 'Exclude items missing image', 'feedvane-for-woocommerce' ); ?></label>
				</div>
			</div>

			<h3><?php esc_html_e( 'Title Optimizer & Auto Custom Labels', 'feedvane-for-woocommerce' ); ?></h3>
			<div class="feedvane-grid-2">
				<div>
					<label class="feedvane-field-label" for="fm_title_template"><?php esc_html_e( 'Title Template', 'feedvane-for-woocommerce' ); ?></label>
					<input id="fm_title_template" type="text" class="large-text" name="title_template" value="<?php echo esc_attr( $topt['template'] ); ?>" placeholder="{brand} {title} {color} {size}" />
					<p class="description"><?php esc_html_e( 'Tokens: {title}, {brand}, {color}, {size}, {sku}', 'feedvane-for-woocommerce' ); ?></p>
				</div>
				<div>
					<label class="feedvane-check-line"><input type="checkbox" name="dedupe_brand" value="yes" <?php checked( 'yes', $topt['dedupe_brand'] ); ?> /> <?php esc_html_e( 'Smart brand de-duplication', 'feedvane-for-woocommerce' ); ?></label>
					<label class="feedvane-check-line"><input type="checkbox" name="strip_promo" value="yes" <?php checked( 'yes', $topt['strip_promo'] ); ?> /> <?php esc_html_e( 'Strip GMC promo phrases (free shipping, 50% off, clearance...)', 'feedvane-for-woocommerce' ); ?></label>
					<label class="feedvane-check-line"><input type="checkbox" name="fix_all_caps" value="yes" <?php checked( 'yes', $topt['fix_all_caps'] ); ?> /> <?php esc_html_e( 'Convert ALL CAPS titles to Title Case', 'feedvane-for-woocommerce' ); ?></label>
				</div>
				<div>
					<span class="feedvane-field-label"><?php esc_html_e( 'Price Tier Auto Label', 'feedvane-for-woocommerce' ); ?></span>
					<div class="feedvane-subfields-row">
						<div class="feedvane-subfield">
							<label class="feedvane-sub-label" for="fm_price_tier_slot"><?php esc_html_e( 'Label Slot', 'feedvane-for-woocommerce' ); ?></label>
							<select id="fm_price_tier_slot" name="price_tier_slot">
								<?php foreach ( $slots as $sv => $sl ) : ?>
									<option value="<?php echo esc_attr( $sv ); ?>" <?php selected( $albl['price_tier_slot'], $sv ); ?>><?php echo esc_html( $sl ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="feedvane-subfield">
							<label class="feedvane-sub-label" for="fm_high_ticket_min"><?php esc_html_e( 'High-Ticket Min', 'feedvane-for-woocommerce' ); ?></label>
							<input id="fm_high_ticket_min" type="number" step="0.01" class="small-text" name="high_ticket_min" value="<?php echo esc_attr( (string) $albl['high_ticket_min'] ); ?>" />
						</div>
						<div class="feedvane-subfield">
							<label class="feedvane-sub-label" for="fm_mid_tier_min"><?php esc_html_e( 'Mid-Tier Min', 'feedvane-for-woocommerce' ); ?></label>
							<input id="fm_mid_tier_min" type="number" step="0.01" class="small-text" name="mid_tier_min" value="<?php echo esc_attr( (string) $albl['mid_tier_min'] ); ?>" />
						</div>
					</div>
				</div>
				<div>
					<span class="feedvane-field-label"><?php esc_html_e( 'On-Sale & Low-Stock Auto Labels', 'feedvane-for-woocommerce' ); ?></span>
					<div class="feedvane-subfields-row">
						<div class="feedvane-subfield">
							<label class="feedvane-sub-label" for="fm_on_sale_slot"><?php esc_html_e( 'On-Sale Slot', 'feedvane-for-woocommerce' ); ?></label>
							<select id="fm_on_sale_slot" name="on_sale_slot">
								<?php foreach ( $slots as $sv => $sl ) : ?>
									<option value="<?php echo esc_attr( $sv ); ?>" <?php selected( $albl['on_sale_slot'], $sv ); ?>><?php echo esc_html( $sl ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="feedvane-subfield">
							<label class="feedvane-sub-label" for="fm_low_stock_slot"><?php esc_html_e( 'Low-Stock Slot', 'feedvane-for-woocommerce' ); ?></label>
							<select id="fm_low_stock_slot" name="low_stock_slot">
								<?php foreach ( $slots as $sv => $sl ) : ?>
									<option value="<?php echo esc_attr( $sv ); ?>" <?php selected( $albl['low_stock_slot'], $sv ); ?>><?php echo esc_html( $sl ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="feedvane-subfield">
							<label class="feedvane-sub-label" for="fm_low_stock_threshold"><?php esc_html_e( 'Low-Stock Threshold', 'feedvane-for-woocommerce' ); ?></label>
							<input id="fm_low_stock_threshold" type="number" min="0" class="small-text" name="low_stock_threshold" value="<?php echo esc_attr( (string) $albl['low_stock_threshold'] ); ?>" />
						</div>
					</div>
				</div>
			</div>

			<div class="feedvane-action-row">
				<button type="submit" class="button button-primary feedvane-btn-primary"><?php esc_html_e( 'Save Profile Rules', 'feedvane-for-woocommerce' ); ?></button>
				<button type="button" class="button" id="feedvane-preview-rules-btn"><?php esc_html_e( 'Preview 3 Products', 'feedvane-for-woocommerce' ); ?></button>
			</div>
			<div id="feedvane-rules-preview-box" class="feedvane-preview-box" hidden></div>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedvane-card">
			<input type="hidden" name="action" value="feedvane_save_settings" />
			<input type="hidden" name="active_feed" value="<?php echo esc_attr( $profile['id'] ); ?>" />
			<?php wp_nonce_field( 'feedvane_save_settings_action', 'feedvane_nonce' ); ?>
			<h2><?php esc_html_e( 'Global Defaults, Category Mapping & Opt-In Storefront Tools', 'feedvane-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Primary Feed', 'feedvane-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="feed_enabled" value="yes" <?php checked( 'yes', $settings['feed_enabled'] ); ?> />
							<?php esc_html_e( 'Allow scheduled Action Scheduler builds', 'feedvane-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_schedule"><?php esc_html_e( 'Rebuild Schedule', 'feedvane-for-woocommerce' ); ?></label></th>
					<td>
						<select id="fm_schedule" name="schedule">
							<option value="hourly" <?php selected( 'hourly', $settings['schedule'] ); ?>><?php esc_html_e( 'Hourly', 'feedvane-for-woocommerce' ); ?></option>
							<option value="twicedaily" <?php selected( 'twicedaily', $settings['schedule'] ); ?>><?php esc_html_e( 'Twice Daily', 'feedvane-for-woocommerce' ); ?></option>
							<option value="daily" <?php selected( 'daily', $settings['schedule'] ); ?>><?php esc_html_e( 'Daily', 'feedvane-for-woocommerce' ); ?></option>
							<option value="manual" <?php selected( 'manual', $settings['schedule'] ); ?>><?php esc_html_e( 'Manual Only', 'feedvane-for-woocommerce' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_default_brand"><?php esc_html_e( 'Default Brand', 'feedvane-for-woocommerce' ); ?></label></th>
					<td><input id="fm_default_brand" type="text" class="regular-text" name="default_brand" value="<?php echo esc_attr( $settings['default_brand'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_default_condition"><?php esc_html_e( 'Default Condition', 'feedvane-for-woocommerce' ); ?></label></th>
					<td>
						<select id="fm_default_condition" name="default_condition">
							<option value="new" <?php selected( 'new', $settings['default_condition'] ); ?>><?php esc_html_e( 'New', 'feedvane-for-woocommerce' ); ?></option>
							<option value="refurbished" <?php selected( 'refurbished', $settings['default_condition'] ); ?>><?php esc_html_e( 'Refurbished', 'feedvane-for-woocommerce' ); ?></option>
							<option value="used" <?php selected( 'used', $settings['default_condition'] ); ?>><?php esc_html_e( 'Used', 'feedvane-for-woocommerce' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_default_gcat"><?php esc_html_e( 'Default Google Product Category', 'feedvane-for-woocommerce' ); ?></label></th>
					<td>
						<input id="fm_default_gcat" type="text" class="large-text feedvane-tax-input" data-feedvane-taxonomy-picker="1" autocomplete="off" name="default_google_category" value="<?php echo esc_attr( $settings['default_google_category'] ); ?>" placeholder="<?php esc_attr_e( 'Search 5,595 Google taxonomy entries by ID or keyword...', 'feedvane-for-woocommerce' ); ?>" />
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Default Apparel Fallbacks', 'feedvane-for-woocommerce' ); ?></th>
					<td>
						<select name="default_gender">
							<option value=""><?php esc_html_e( 'Gender: None', 'feedvane-for-woocommerce' ); ?></option>
							<option value="male" <?php selected( 'male', $settings['default_gender'] ); ?>><?php esc_html_e( 'Male', 'feedvane-for-woocommerce' ); ?></option>
							<option value="female" <?php selected( 'female', $settings['default_gender'] ); ?>><?php esc_html_e( 'Female', 'feedvane-for-woocommerce' ); ?></option>
							<option value="unisex" <?php selected( 'unisex', $settings['default_gender'] ); ?>><?php esc_html_e( 'Unisex', 'feedvane-for-woocommerce' ); ?></option>
						</select>
						<select name="default_age_group">
							<option value=""><?php esc_html_e( 'Age Group: None', 'feedvane-for-woocommerce' ); ?></option>
							<option value="newborn" <?php selected( 'newborn', $settings['default_age_group'] ); ?>><?php esc_html_e( 'Newborn', 'feedvane-for-woocommerce' ); ?></option>
							<option value="infant" <?php selected( 'infant', $settings['default_age_group'] ); ?>><?php esc_html_e( 'Infant', 'feedvane-for-woocommerce' ); ?></option>
							<option value="toddler" <?php selected( 'toddler', $settings['default_age_group'] ); ?>><?php esc_html_e( 'Toddler', 'feedvane-for-woocommerce' ); ?></option>
							<option value="kids" <?php selected( 'kids', $settings['default_age_group'] ); ?>><?php esc_html_e( 'Kids', 'feedvane-for-woocommerce' ); ?></option>
							<option value="adult" <?php selected( 'adult', $settings['default_age_group'] ); ?>><?php esc_html_e( 'Adult', 'feedvane-for-woocommerce' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fm_default_ship"><?php esc_html_e( 'Default Shipping Rule', 'feedvane-for-woocommerce' ); ?></label></th>
					<td><input id="fm_default_ship" type="text" class="regular-text" name="default_shipping_rule" value="<?php echo esc_attr( $settings['default_shipping_rule'] ); ?>" placeholder="US:Standard:4.99" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'MPN & Stock Fallbacks', 'feedvane-for-woocommerce' ); ?></th>
					<td>
						<label class="feedvane-check-line"><input type="checkbox" name="mpn_fallback_sku" value="yes" <?php checked( 'yes', $settings['mpn_fallback_sku'] ); ?> /> <?php esc_html_e( 'Use product SKU as g:mpn when _feedvane_mpn is empty', 'feedvane-for-woocommerce' ); ?></label>
						<label class="feedvane-check-line"><input type="checkbox" name="exclude_out_of_stock" value="yes" <?php checked( 'yes', $settings['exclude_out_of_stock'] ); ?> /> <?php esc_html_e( 'Exclude out-of-stock items globally (legacy default)', 'feedvane-for-woocommerce' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Opt-In Storefront Schema Fixer (OFF by default)', 'feedvane-for-woocommerce' ); ?></th>
					<td>
						<label class="feedvane-check-line"><input type="checkbox" name="fix_variation_jsonld" value="yes" <?php checked( 'yes', $settings['fix_variation_jsonld'] ); ?> /> <?php esc_html_e( 'Fix variable product ?attribute_* WooCommerce JSON-LD offer price, stock, SKU, and GTIN', 'feedvane-for-woocommerce' ); ?></label>
						<label class="feedvane-check-line"><input type="checkbox" name="dedupe_product_schema" value="yes" <?php checked( 'yes', $settings['dedupe_product_schema'] ); ?> /> <?php esc_html_e( 'Suppress duplicate WooCommerce Product schema when Yoast SEO or Rank Math outputs Product schema', 'feedvane-for-woocommerce' ); ?></label>
						<label class="feedvane-check-line"><input type="checkbox" name="auto_purge_cache" value="yes" <?php checked( 'yes', $settings['auto_purge_cache'] ); ?> /> <?php esc_html_e( 'Auto-purge detected page cache when products or variations update', 'feedvane-for-woocommerce' ); ?></label>
						<p class="feedvane-action-row">
							<button type="button" class="button" data-feedvane-purge-cache="1"><?php esc_html_e( 'Purge Store Cache Now', 'feedvane-for-woocommerce' ); ?></button>
							<span class="feedvane-live-status" id="feedvane-cache-status"></span>
						</p>
					</td>
				</tr>
			</table>

			<?php if ( is_array( $terms ) && ! empty( $terms ) && ! is_wp_error( $terms ) ) : ?>
				<h3><?php esc_html_e( 'WooCommerce Category -> Google Product Category Mapping', 'feedvane-for-woocommerce' ); ?></h3>
				<table class="widefat striped feedvane-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'WooCommerce Category', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Google Product Category (AJAX Search)', 'feedvane-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $terms as $term ) : ?>
							<tr>
								<td><?php echo esc_html( $term->name ); ?></td>
								<td>
									<input type="text" class="large-text feedvane-tax-input" data-feedvane-taxonomy-picker="1" autocomplete="off" name="category_map[<?php echo esc_attr( (string) $term->term_id ); ?>]" value="<?php echo esc_attr( isset( $cat_map[ $term->term_id ] ) ? $cat_map[ $term->term_id ] : '' ); ?>" placeholder="<?php esc_attr_e( 'Type keyword or ID...', 'feedvane-for-woocommerce' ); ?>" />
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<p class="submit">
				<button type="submit" class="button button-primary feedvane-btn-primary"><?php esc_html_e( 'Save Settings', 'feedvane-for-woocommerce' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * Render Tab 3: Local Static Pre-Flight Auditor.
	 */
	private static function render_preflight_tab() {
		$report = Local_Auditor::get_last_report();
		if ( ! $report ) {
			?>
			<div class="feedvane-card">
				<h2><?php esc_html_e( 'Local Pre-Flight Audit', 'feedvane-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'No local audit report yet. Click "Rebuild Feed Now" in Tab 1 to generate your XML feed and calculate your 0-100 GMC Readiness Score.', 'feedvane-for-woocommerce' ); ?></p>
			</div>
			<?php
			return;
		}
		?>
		<div class="feedvane-metrics">
			<div class="feedvane-metric feedvane-metric-score">
				<?php $score_formula_tip = __( 'Clean SKU = 1.0, Warning-only SKU = 0.7, Critical SKU = 0.0. Score = round(sum / checked * 100).', 'feedvane-for-woocommerce' ); ?>
				<span class="feedvane-metric-label feedvane-metric-label-with-tip">
					<span><?php esc_html_e( 'GMC Readiness Score', 'feedvane-for-woocommerce' ); ?></span>
					<span class="feedvane-info-tip" tabindex="0" role="img" title="<?php echo esc_attr( $score_formula_tip ); ?>" aria-label="<?php echo esc_attr( $score_formula_tip ); ?>">
						<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
					</span>
				</span>
				<strong><?php echo esc_html( (string) $report['score'] ); ?>/100</strong>
			</div>
			<div class="feedvane-metric">
				<span class="feedvane-metric-label"><?php esc_html_e( 'SKUs Checked', 'feedvane-for-woocommerce' ); ?></span>
				<strong><?php echo esc_html( (string) $report['checked'] ); ?></strong>
			</div>
			<div class="feedvane-metric feedvane-metric-critical">
				<span class="feedvane-metric-label"><?php esc_html_e( 'Critical Findings', 'feedvane-for-woocommerce' ); ?></span>
				<strong><?php echo esc_html( (string) $report['critical_count'] ); ?></strong>
			</div>
			<div class="feedvane-metric feedvane-metric-warning">
				<span class="feedvane-metric-label"><?php esc_html_e( 'Warning Findings', 'feedvane-for-woocommerce' ); ?></span>
				<strong><?php echo esc_html( (string) $report['warning_count'] ); ?></strong>
			</div>
		</div>

		<?php if ( ! empty( $report['truncated'] ) ) : ?>
			<div class="feedvane-inline-banner feedvane-warn-banner">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: maximum stored rows */
						__( 'Stored local table capped at %d flagged rows to prevent wp_options bloat.', 'feedvane-for-woocommerce' ),
						(int) $report['max_stored']
					)
				);
				?>
			</div>
		<?php endif; ?>

		<div class="feedvane-card">
			<div class="feedvane-filter-row">
				<button type="button" class="button button-primary feedvane-btn-primary" data-issue-filter="all"><?php esc_html_e( 'All', 'feedvane-for-woocommerce' ); ?></button>
				<button type="button" class="button" data-issue-filter="critical"><?php esc_html_e( 'Critical', 'feedvane-for-woocommerce' ); ?></button>
				<button type="button" class="button" data-issue-filter="warning"><?php esc_html_e( 'Warning', 'feedvane-for-woocommerce' ); ?></button>
				<a href="<?php echo esc_url( self::tab_url( 'bulk', '', array( 'fm_filter' => 'flagged' ) ) ); ?>" class="button"><?php esc_html_e( 'Fix in Bulk Fixer', 'feedvane-for-woocommerce' ); ?></a>
			</div>
			<?php if ( empty( $report['issues'] ) ) : ?>
				<p><?php esc_html_e( 'Zero local static issues detected across checked SKUs.', 'feedvane-for-woocommerce' ); ?></p>
			<?php else : ?>
				<table class="widefat striped feedvane-table" id="feedvane-preflight-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Severity', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'SKU / ID', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Code', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Finding & Fix Hint', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Action', 'feedvane-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $report['issues'] as $issue ) : ?>
							<?php
							$edit_link = ! empty( $issue['product_id'] ) ? get_edit_post_link( (int) $issue['product_id'] ) : '';
							$bulk_flt  = 'APPAREL_MISSING_REQUIRED_ATTR' === $issue['code'] ? 'apparel_missing' : ( 'INVALID_GTIN' === $issue['code'] ? 'invalid_gtin' : 'flagged' );
							?>
							<tr data-severity="<?php echo esc_attr( $issue['severity'] ); ?>">
								<td><span class="feedvane-badge feedvane-badge-<?php echo esc_attr( $issue['severity'] ); ?>"><?php echo esc_html( strtoupper( $issue['severity'] ) ); ?></span></td>
								<td><?php echo esc_html( $issue['item_id'] ); ?><br /><small><?php echo esc_html( $issue['title'] ); ?></small></td>
								<td><code><?php echo esc_html( $issue['code'] ); ?></code></td>
								<td><?php echo esc_html( $issue['message'] ); ?><br /><small><?php echo esc_html( $issue['hint'] ); ?></small></td>
								<td class="feedvane-col-actions">
									<div class="feedvane-row-actions">
										<?php if ( $edit_link ) : ?>
											<a href="<?php echo esc_url( $edit_link ); ?>" class="button button-small"><?php esc_html_e( 'Edit', 'feedvane-for-woocommerce' ); ?></a>
										<?php endif; ?>
										<a href="<?php echo esc_url( self::tab_url( 'bulk', '', array( 'fm_filter' => $bulk_flt ) ) ); ?>" class="button button-small"><?php esc_html_e( 'Bulk Fix', 'feedvane-for-woocommerce' ); ?></a>
									</div>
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
	 * Render Tab 4: Strictly opt-in Cloud Live URL & Store Trust Audit.
	 */
	private static function render_cloud_tab() {
		$settings     = Settings::get();
		$verify_token = Settings::get_effective_verify_token();
		$last_cloud   = Cloud_Bridge::get_last_report();
		?>
		<div class="feedvane-card feedvane-card-accent">
			<h2><?php esc_html_e( 'Opt-In Live URL & Store Trust Audit (Cloud)', 'feedvane-for-woocommerce' ); ?></h2>
			<p class="feedvane-consent">
				<strong><?php esc_html_e( 'Off by default — privacy disclosure:', 'feedvane-for-woocommerce' ); ?></strong>
				<?php esc_html_e( 'Nothing is ever sent automatically on activation, cron, or page load. Only when you click "Run Free 20-SKU Live Check" below does your store send its public XML feed URL (and optional store-scoped token) to https://feedvane.xianyuhouse.site to compare live cached product HTML, JSON-LD schema, availability, image health, and up to 6 public storefront policy/contact pages against GMC rules. Zero customer PII, zero order data, and zero wp-admin credentials are transmitted.', 'feedvane-for-woocommerce' ); ?>
			</p>
			<p>
				<?php esc_html_e( 'Every local WooCommerce plugin feature stays 100% free and unlocked with no license key required.', 'feedvane-for-woocommerce' ); ?>
				<a href="https://feedvane.xianyuhouse.site/privacy.html" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'feedvane-for-woocommerce' ); ?></a> ·
				<a href="https://feedvane.xianyuhouse.site/terms.html" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'feedvane-for-woocommerce' ); ?></a> ·
				<a href="https://feedvane.xianyuhouse.site/dashboard.html" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Cloud Dashboard', 'feedvane-for-woocommerce' ); ?></a>
			</p>
			<div class="feedvane-action-row">
				<button type="button" class="button button-primary feedvane-btn-primary" id="feedvane-run-live-check"><?php esc_html_e( 'Run Free 20-SKU Live Check', 'feedvane-for-woocommerce' ); ?></button>
				<button type="button" class="button" id="feedvane-quick-enable-fixer" data-mode="both"><?php esc_html_e( 'Enable Variation JSON-LD Fixer', 'feedvane-for-woocommerce' ); ?></button>
				<button type="button" class="button" id="feedvane-purge-and-recheck" data-feedvane-purge-cache="1" data-feedvane-recheck="1"><?php esc_html_e( 'Purge Cache & Re-Check', 'feedvane-for-woocommerce' ); ?></button>
				<span id="feedvane-live-status" class="feedvane-live-status"></span>
			</div>
		</div>

		<div id="feedvane-cloud-results">
			<?php if ( ! $last_cloud ) : ?>
				<div class="feedvane-card">
					<h3><?php esc_html_e( 'Latest Live URL & Store Trust Results', 'feedvane-for-woocommerce' ); ?></h3>
					<p><?php esc_html_e( 'No live URL check has been executed from this store yet.', 'feedvane-for-woocommerce' ); ?></p>
				</div>
			<?php else : ?>
				<?php
				if ( isset( $last_cloud['storeTrust'] ) && is_array( $last_cloud['storeTrust'] ) ) {
					self::render_store_trust_card( $last_cloud['storeTrust'] );
				}
				$summary  = isset( $last_cloud['summary'] ) && is_array( $last_cloud['summary'] ) ? $last_cloud['summary'] : array();
				$partial  = isset( $last_cloud['partialCoverage'] ) && is_array( $last_cloud['partialCoverage'] ) ? $last_cloud['partialCoverage'] : array();
				$findings = isset( $last_cloud['findings'] ) && is_array( $last_cloud['findings'] ) ? $last_cloud['findings'] : array();
				$score    = isset( $summary['score'] ) ? (string) (int) $summary['score'] . '/100' : '—';
				$checked  = isset( $summary['checked'] ) ? (int) $summary['checked'] : ( isset( $partial['checked'] ) ? (int) $partial['checked'] : 0 );
				$crit_cnt = isset( $summary['critical'] ) ? (int) $summary['critical'] : 0;
				$warn_cnt = isset( $summary['warning'] ) ? (int) $summary['warning'] : 0;
				$unv_cnt  = isset( $summary['unverifiable'] ) ? (int) $summary['unverifiable'] : 0;
				?>
				<div class="feedvane-card">
					<h3><?php esc_html_e( 'Latest Live URL Check Results (SKU Feed vs Live)', 'feedvane-for-woocommerce' ); ?></h3>
					<div class="feedvane-metrics">
						<div class="feedvane-metric feedvane-metric-score">
							<span class="feedvane-metric-label"><?php esc_html_e( 'Live Readiness Score', 'feedvane-for-woocommerce' ); ?></span>
							<strong><?php echo esc_html( $score ); ?></strong>
						</div>
						<div class="feedvane-metric">
							<span class="feedvane-metric-label"><?php esc_html_e( 'SKUs Checked', 'feedvane-for-woocommerce' ); ?></span>
							<strong><?php echo esc_html( (string) $checked ); ?></strong>
						</div>
						<div class="feedvane-metric feedvane-metric-critical">
							<span class="feedvane-metric-label"><?php esc_html_e( 'Critical', 'feedvane-for-woocommerce' ); ?></span>
							<strong><?php echo esc_html( (string) $crit_cnt ); ?></strong>
						</div>
						<div class="feedvane-metric feedvane-metric-warning">
							<span class="feedvane-metric-label"><?php esc_html_e( 'Warnings', 'feedvane-for-woocommerce' ); ?></span>
							<strong><?php echo esc_html( (string) $warn_cnt ); ?></strong>
						</div>
						<div class="feedvane-metric feedvane-metric-info">
							<span class="feedvane-metric-label"><?php esc_html_e( 'Unverifiable', 'feedvane-for-woocommerce' ); ?></span>
							<strong><?php echo esc_html( (string) $unv_cnt ); ?></strong>
						</div>
					</div>

					<?php if ( ! empty( $partial['capped'] ) ) : ?>
						<div class="feedvane-inline-banner feedvane-warn-banner">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: checked count, 2: total count */
									__( 'Partial Coverage: checked %1$d of %2$d SKUs (deterministic priority sample). Unchecked SKUs are not claimed clean.', 'feedvane-for-woocommerce' ),
									isset( $partial['checked'] ) ? (int) $partial['checked'] : 0,
									isset( $partial['total'] ) ? (int) $partial['total'] : 0
								)
							);
							?>
						</div>
					<?php endif; ?>

					<?php if ( ! empty( $last_cloud['findingsTruncated'] ) ) : ?>
						<div class="feedvane-inline-banner feedvane-warn-banner">
							<?php esc_html_e( 'Stored findings table capped at 500 rows (showing first 100 below). Summary counts above reflect every checked SKU.', 'feedvane-for-woocommerce' ); ?>
						</div>
					<?php endif; ?>

					<?php if ( empty( $findings ) ) : ?>
						<p><?php esc_html_e( 'Zero issues detected across checked items.', 'feedvane-for-woocommerce' ); ?></p>
					<?php else : ?>
						<table class="widefat striped feedvane-table" id="feedvane-cloud-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Severity', 'feedvane-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'SKU / Product', 'feedvane-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Code', 'feedvane-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Feed vs Live & Fix Hint', 'feedvane-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'URL', 'feedvane-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( array_slice( $findings, 0, 100 ) as $finding ) : ?>
									<?php
									$sev       = isset( $finding['severity'] ) ? strtolower( (string) $finding['severity'] ) : 'warning';
									$sev_class = in_array( $sev, array( 'critical', 'warning', 'unverifiable' ), true ) ? $sev : 'warning';
									$item_id   = isset( $finding['itemId'] ) ? (string) $finding['itemId'] : '';
									$title     = isset( $finding['title'] ) ? (string) $finding['title'] : '';
									$code      = isset( $finding['code'] ) ? (string) $finding['code'] : '';
									$hint      = isset( $finding['hint'] ) ? (string) $finding['hint'] : '';
									$safe_url  = isset( $finding['link'] ) ? self::safe_http_url( (string) $finding['link'] ) : '';
									?>
									<tr>
										<td><span class="feedvane-badge feedvane-badge-<?php echo esc_attr( $sev_class ); ?>"><?php echo esc_html( strtoupper( $sev_class ) ); ?></span></td>
										<td><?php echo esc_html( $item_id ); ?><?php if ( '' !== $title ) : ?><br /><small><?php echo esc_html( $title ); ?></small><?php endif; ?></td>
										<td><code><?php echo esc_html( $code ); ?></code></td>
										<td>
											<?php echo self::render_cloud_diff_html( $finding ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- All values escaped inside render_cloud_diff_html(). ?>
											<?php if ( '' !== $hint ) : ?>
												<small class="feedvane-hint"><?php echo esc_html( $hint ); ?></small>
											<?php endif; ?>
										</td>
										<td>
											<?php if ( '' !== $safe_url ) : ?>
												<a href="<?php echo esc_url( $safe_url ); ?>" class="button button-small" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open URL', 'feedvane-for-woocommerce' ); ?></a>
											<?php else : ?>
												—
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>

		<div class="feedvane-card">
			<h3><?php esc_html_e( 'Ownership Verification & Optional Store-Scoped Token', 'feedvane-for-woocommerce' ); ?></h3>
			<p>
				<?php esc_html_e( 'Active XML header comment token (embedded as <!-- feedvane-verify:TOKEN -->):', 'feedvane-for-woocommerce' ); ?>
				<br />
				<code id="feedvane-verify-token"><?php echo esc_html( $verify_token ); ?></code>
				<button type="button" class="button button-small" data-copy-target="feedvane-verify-token"><?php esc_html_e( 'Copy Token', 'feedvane-for-woocommerce' ); ?></button>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="feedvane_save_cloud_token" />
				<?php wp_nonce_field( 'feedvane_save_cloud_token_action', 'feedvane_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fm_custom_verify"><?php esc_html_e( 'Custom Verify Token', 'feedvane-for-woocommerce' ); ?></label></th>
						<td><input id="fm_custom_verify" type="text" class="regular-text" name="custom_verify_token" value="<?php echo esc_attr( $settings['custom_verify_token'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="fm_store_token"><?php esc_html_e( 'Store-Scoped Token (Optional)', 'feedvane-for-woocommerce' ); ?></label></th>
						<td>
							<div class="feedvane-password-wrap">
								<input id="fm_store_token" type="password" class="regular-text" name="cloud_store_token" value="<?php echo esc_attr( $settings['cloud_store_token'] ); ?>" autocomplete="off" placeholder="fv_st_..." />
								<button type="button" class="button feedvane-toggle-secret" id="feedvane-toggle-store-token" data-toggle-password="fm_store_token" aria-pressed="false" aria-controls="fm_store_token" aria-label="<?php esc_attr_e( 'Show store-scoped token', 'feedvane-for-woocommerce' ); ?>"><?php esc_html_e( 'Show', 'feedvane-for-woocommerce' ); ?></button>
							</div>
							<p class="description"><?php esc_html_e( 'Least-privilege token minted per store in https://feedvane.xianyuhouse.site/dashboard.html. Never paste an Agency master Creem key into a client site.', 'feedvane-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button"><?php esc_html_e( 'Save Optional Token Settings', 'feedvane-for-woocommerce' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Render Tab 5: Status, Environment Diagnostics, Feed & Cache Logs, and Support.
	 */
	private static function render_status_tab() {
		$feeds      = Feeds::get_all();
		$logs       = Settings::get_logs();
		$cache_logs = Cache_Purger::get_logs();
		$env        = I18n_Currency::detect_environment();
		$caches     = Cache_Purger::detect_plugins();
		$seo_prov   = Storefront_Fixer::detect_seo_schema_provider();
		$as_active  = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Feed_Generator::HOOK_SCHEDULED_START, array(), Feed_Generator::ACTION_GROUP ) : false;
		$settings   = Settings::get();
		?>
		<div class="feedvane-card feedvane-card-accent">
			<h2><?php esc_html_e( 'Multi-Feed Build Status', 'feedvane-for-woocommerce' ); ?></h2>
			<table class="widefat striped feedvane-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Profile', 'feedvane-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Format', 'feedvane-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Status', 'feedvane-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Items', 'feedvane-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Size', 'feedvane-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Last Completed (UTC)', 'feedvane-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $feeds as $fid => $fobj ) : ?>
						<?php
						$rs   = Feeds::get_run_state( $fid );
						$path = Feeds::get_file_path( $fobj );
						$size = file_exists( $path ) ? size_format( (int) filesize( $path ) ) : __( 'Not generated yet', 'feedvane-for-woocommerce' );
						?>
						<tr>
							<td><strong><?php echo esc_html( $fobj['name'] ); ?></strong><br /><small><code><?php echo esc_html( $fid ); ?></code></small></td>
							<td><code><?php echo esc_html( $fobj['format'] ); ?></code></td>
							<td><?php echo esc_html( isset( $rs['status'] ) ? $rs['status'] : 'never_run' ); ?></td>
							<td><?php echo esc_html( isset( $rs['item_count'] ) ? (string) $rs['item_count'] : '0' ); ?></td>
							<td><?php echo esc_html( $size ); ?></td>
							<td><?php echo esc_html( isset( $rs['completed_at'] ) ? $rs['completed_at'] : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: next scheduled run ISO date or label */
						__( 'Next scheduled Action Scheduler run: %s', 'feedvane-for-woocommerce' ),
						$as_active ? gmdate( 'c', (int) $as_active ) : __( 'Manual / Not scheduled', 'feedvane-for-woocommerce' )
					)
				);
				?>
			</p>
		</div>

		<div class="feedvane-card">
			<h2><?php esc_html_e( 'Detected Store Environment', 'feedvane-for-woocommerce' ); ?></h2>
			<div class="feedvane-metrics">
				<div class="feedvane-metric">
					<span class="feedvane-metric-label"><?php esc_html_e( 'Google Taxonomy Entries', 'feedvane-for-woocommerce' ); ?></span>
					<strong><?php echo esc_html( (string) Taxonomy::count() ); ?></strong>
				</div>
				<div class="feedvane-metric">
					<span class="feedvane-metric-label"><?php esc_html_e( 'i18n Plugins', 'feedvane-for-woocommerce' ); ?></span>
					<strong><?php echo esc_html( ! empty( $env['i18n_plugins'] ) ? implode( ', ', $env['i18n_plugins'] ) : __( 'None', 'feedvane-for-woocommerce' ) ); ?></strong>
				</div>
				<div class="feedvane-metric">
					<span class="feedvane-metric-label"><?php esc_html_e( 'Currency Plugins', 'feedvane-for-woocommerce' ); ?></span>
					<?php
					$currency_plugins_label = ! empty( $env['currency_plugins'] )
						? implode( ', ', $env['currency_plugins'] )
						: sprintf(
							/* translators: %s: store base ISO-4217 currency code */
							__( 'None (Base: %s)', 'feedvane-for-woocommerce' ),
							$env['base_currency']
						);
					?>
					<strong><?php echo esc_html( $currency_plugins_label ); ?></strong>
				</div>
				<div class="feedvane-metric">
					<span class="feedvane-metric-label"><?php esc_html_e( 'Cache Plugins', 'feedvane-for-woocommerce' ); ?></span>
					<strong><?php echo esc_html( ! empty( $caches ) ? implode( ', ', $caches ) : __( 'None', 'feedvane-for-woocommerce' ) ); ?></strong>
				</div>
			</div>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: SEO provider or None, 2: variation fixer state, 3: dedupe state */
						__( 'SEO Schema Provider: %1$s | Variation JSON-LD Fixer: %2$s | Duplicate Schema Dedupe: %3$s', 'feedvane-for-woocommerce' ),
						'' !== $seo_prov ? $seo_prov : __( 'None detected', 'feedvane-for-woocommerce' ),
						'yes' === $settings['fix_variation_jsonld'] ? __( 'ON', 'feedvane-for-woocommerce' ) : __( 'OFF (default)', 'feedvane-for-woocommerce' ),
						'yes' === $settings['dedupe_product_schema'] ? __( 'ON', 'feedvane-for-woocommerce' ) : __( 'OFF (default)', 'feedvane-for-woocommerce' )
					)
				);
				?>
			</p>
		</div>

		<div class="feedvane-card">
			<h2><?php esc_html_e( 'Recent Build Logs (Last 20)', 'feedvane-for-woocommerce' ); ?></h2>
			<?php if ( empty( $logs ) ) : ?>
				<p><?php esc_html_e( 'No log entries recorded yet.', 'feedvane-for-woocommerce' ); ?></p>
			<?php else : ?>
				<table class="widefat striped feedvane-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Timestamp (UTC)', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Level', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Message', 'feedvane-for-woocommerce' ); ?></th>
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

		<div class="feedvane-card">
			<h2><?php esc_html_e( 'Cache Purge Logs (Last 20)', 'feedvane-for-woocommerce' ); ?></h2>
			<?php if ( empty( $cache_logs ) ) : ?>
				<p><?php esc_html_e( 'No cache purge events recorded yet.', 'feedvane-for-woocommerce' ); ?></p>
			<?php else : ?>
				<table class="widefat striped feedvane-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Timestamp (UTC)', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Level', 'feedvane-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Message', 'feedvane-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $cache_logs as $row ) : ?>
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

		<div class="feedvane-card">
			<h2><?php esc_html_e( 'Support & Bug Reports', 'feedvane-for-woocommerce' ); ?></h2>
			<ul class="feedvane-support-links">
				<li><a href="https://github.com/luorenyu/feedvane-for-woocommerce/issues" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub Issues (Public Plugin Repo)', 'feedvane-for-woocommerce' ); ?></a></li>
				<li><a href="https://feedvane.xianyuhouse.site/support.html" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Web Bug Report Form', 'feedvane-for-woocommerce' ); ?></a></li>
				<li><a href="https://wordpress.org/support/plugin/feedvane-for-woocommerce/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'WordPress.org Support Forum', 'feedvane-for-woocommerce' ); ?></a></li>
				<li><?php esc_html_e( 'Email:', 'feedvane-for-woocommerce' ); ?> <a href="mailto:xianyuhouse@gmail.com">xianyuhouse@gmail.com</a></li>
			</ul>
			<p class="description"><?php esc_html_e( 'FeedVane for WooCommerce is an independent product and is not affiliated with Google LLC, Meta Platforms, or Automattic / WooCommerce.', 'feedvane-for-woocommerce' ); ?></p>
		</div>
		<?php
	}
}
