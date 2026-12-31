<?php
/**
 * Tab 2 Bulk Fixer: inline table editor with live client-side GS1 Mod-10 validation,
 * issue filters, Fill Blank Rows toolbar, pagination (25/page), and save + rebuild.
 *
 * @package FeedVane
 */

namespace FeedVane;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Bulk_Fixer {

	const PER_PAGE = 25;

	/**
	 * Register admin-post bulk save handler.
	 */
	public static function init() {
		add_action( 'admin_post_feedvane_bulk_save', array( __CLASS__, 'handle_bulk_save' ) );
	}

	/**
	 * Persist sanitized bulk-edited rows into WooCommerce product/variation meta.
	 *
	 * @param array $rows Map of post_id => associative field values.
	 * @return int Number of rows updated.
	 */
	public static function save_rows( $rows ) {
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return 0;
		}
		$updated = 0;
		foreach ( $rows as $raw_id => $fields ) {
			$pid = absint( $raw_id );
			if ( $pid <= 0 || ! is_array( $fields ) ) {
				continue;
			}
			if ( function_exists( 'current_user_can' ) && ! current_user_can( 'edit_post', $pid ) ) {
				continue;
			}

			if ( array_key_exists( 'gtin', $fields ) ) {
				update_post_meta( $pid, Product_Fields::META_GTIN, Gtin::sanitize( (string) $fields['gtin'] ) );
			}
			if ( array_key_exists( 'brand', $fields ) ) {
				update_post_meta( $pid, Product_Fields::META_BRAND, sanitize_text_field( (string) $fields['brand'] ) );
			}
			if ( array_key_exists( 'mpn', $fields ) ) {
				update_post_meta( $pid, Product_Fields::META_MPN, sanitize_text_field( (string) $fields['mpn'] ) );
			}
			if ( array_key_exists( 'google_category', $fields ) ) {
				update_post_meta( $pid, Product_Fields::META_GOOGLE_CATEGORY, sanitize_text_field( (string) $fields['google_category'] ) );
			}
			if ( array_key_exists( 'gender', $fields ) ) {
				$gender = sanitize_key( (string) $fields['gender'] );
				update_post_meta( $pid, Product_Fields::META_GENDER, in_array( $gender, Settings::VALID_GENDERS, true ) ? $gender : '' );
			}
			if ( array_key_exists( 'age_group', $fields ) ) {
				$age = sanitize_key( (string) $fields['age_group'] );
				update_post_meta( $pid, Product_Fields::META_AGE_GROUP, in_array( $age, Settings::VALID_AGE_GROUPS, true ) ? $age : '' );
			}
			if ( array_key_exists( 'present', $fields ) ) {
				$exclude = ! empty( $fields['exclude'] ) ? 'yes' : 'no';
				update_post_meta( $pid, Product_Fields::META_EXCLUDE, $exclude );
			}
			$updated++;
		}
		return $updated;
	}

	/**
	 * Handle Tab 2 Save Changes / Save Changes & Rebuild submission.
	 */
	public static function handle_bulk_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feedvane-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'feedvane_bulk_save_action', 'feedvane_nonce' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_rows = isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? wp_unslash( $_POST['rows'] ) : array();
		$count    = self::save_rows( $raw_rows );
		$rebuild  = ! empty( $_POST['rebuild_after'] );

		Settings::add_log( 'info', sprintf( 'Bulk Fixer saved %d product row(s).', $count ) );

		$msg_key = 'bulk_saved';
		if ( $rebuild ) {
			$outcome = Feed_Generator::start_manual_build( 'default' );
			$msg_key = ( isset( $outcome['mode'] ) && 'async' === $outcome['mode'] ) ? 'rebuild_queued' : 'bulk_saved_rebuilt';
		}

		$filter = isset( $_POST['return_filter'] ) ? sanitize_key( wp_unslash( $_POST['return_filter'] ) ) : 'all';
		$paged  = isset( $_POST['return_paged'] ) ? max( 1, absint( wp_unslash( $_POST['return_paged'] ) ) ) : 1;
		$url    = add_query_arg(
			array(
				'page'      => Admin::MENU_SLUG,
				'tab'       => 'bulk',
				'fm_filter' => $filter,
				'paged'     => $paged,
				'fm_msg'    => $msg_key,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Check whether a product row matches a selected Bulk Fixer issue filter.
	 *
	 * @param array $row         Prepared row data.
	 * @param string $filter     Filter key.
	 * @param array $flagged_ids Set of flagged item IDs from last local audit.
	 * @return bool
	 */
	private static function row_matches_filter( $row, $filter, $flagged_ids ) {
		if ( 'all' === $filter || '' === $filter ) {
			return true;
		}
		if ( 'missing_gtin' === $filter ) {
			return '' === $row['effective_gtin'];
		}
		if ( 'invalid_gtin' === $filter ) {
			return '' !== $row['raw_gtin'] && ! Gtin::is_valid( $row['raw_gtin'] );
		}
		if ( 'missing_brand' === $filter ) {
			return '' === $row['brand'];
		}
		if ( 'missing_category' === $filter ) {
			return '' === $row['effective_gcat'];
		}
		if ( 'apparel_missing' === $filter ) {
			return Taxonomy::is_apparel_category( $row['effective_gcat'] )
				&& ( '' === $row['effective_gender'] || '' === $row['effective_age_group'] || '' === $row['color'] || '' === $row['size'] );
		}
		if ( 'flagged' === $filter ) {
			return isset( $flagged_ids[ (string) $row['id'] ] ) || isset( $flagged_ids[ (string) $row['parent_id'] ] );
		}
		return true;
	}

	/**
	 * Render Tab 2: Bulk Fixer inline editor.
	 */
	public static function render_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter = isset( $_GET['fm_filter'] ) ? sanitize_key( wp_unslash( $_GET['fm_filter'] ) ) : 'all';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['fm_s'] ) ? sanitize_text_field( wp_unslash( $_GET['fm_s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$cat_id = isset( $_GET['fm_cat'] ) ? absint( wp_unslash( $_GET['fm_cat'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;

		$settings    = Settings::get();
		$last_audit  = Local_Auditor::get_last_report();
		$flagged_ids = array();
		if ( is_array( $last_audit ) && ! empty( $last_audit['issues'] ) ) {
			foreach ( $last_audit['issues'] as $iss ) {
				if ( ! empty( $iss['item_id'] ) ) {
					$flagged_ids[ (string) $iss['item_id'] ] = true;
				}
				if ( ! empty( $iss['product_id'] ) ) {
					$flagged_ids[ (string) $iss['product_id'] ] = true;
				}
			}
		}

		$query_args = array(
			'status'  => 'publish',
			'type'    => array( 'simple', 'variable', 'grouped', 'bundle', 'composite' ),
			'limit'   => 250,
			'orderby' => 'ID',
			'order'   => 'ASC',
		);
		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}
		if ( $cat_id > 0 ) {
			$term = get_term( $cat_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$query_args['category'] = array( $term->slug );
			}
		}

		$products = wc_get_products( $query_args );
		$all_rows = array();
		foreach ( $products as $product ) {
			if ( ! is_object( $product ) || Feed_Generator::is_password_protected_product( $product ) ) {
				continue;
			}
			$items = array();
			if ( $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $cid ) {
					$var = wc_get_product( (int) $cid );
					if ( $var && 'publish' === $var->get_status() && ! Feed_Generator::is_password_protected_product( $var ) ) {
						$items[] = array( $var, $product );
					}
				}
			} else {
				$items[] = array( $product, null );
			}

			foreach ( $items as $pair ) {
				$p      = $pair[0];
				$parent = $pair[1];
				$pid    = (int) $p->get_id();
				$raw_g  = Product_Fields::resolve_raw_gtin( $p, $parent );
				$color  = '';
				$size   = '';
				if ( $parent && method_exists( $p, 'get_attributes' ) ) {
					foreach ( (array) $p->get_attributes() as $k => $v ) {
						$kl = strtolower( (string) $k );
						if ( false !== strpos( $kl, 'color' ) || false !== strpos( $kl, 'colour' ) ) {
							$color = Feed_Generator::resolve_attribute_label( (string) $k, (string) $v );
						} elseif ( false !== strpos( $kl, 'size' ) ) {
							$size = Feed_Generator::resolve_attribute_label( (string) $k, (string) $v );
						}
					}
				}

				$row = array(
					'id'                  => $pid,
					'parent_id'           => $parent ? (int) $parent->get_id() : $pid,
					'is_variation'        => (bool) $parent,
					'title'               => $p->get_name(),
					'sku'                 => (string) $p->get_sku(),
					'gtin'                => (string) get_post_meta( $pid, Product_Fields::META_GTIN, true ),
					'raw_gtin'            => $raw_g,
					'effective_gtin'      => Gtin::is_valid( $raw_g ) ? $raw_g : '',
					'brand'               => (string) get_post_meta( $pid, Product_Fields::META_BRAND, true ),
					'effective_brand'     => Product_Fields::resolve_brand( $p, $parent, $settings ),
					'mpn'                 => (string) get_post_meta( $pid, Product_Fields::META_MPN, true ),
					'google_category'     => (string) get_post_meta( $pid, Product_Fields::META_GOOGLE_CATEGORY, true ),
					'effective_gcat'      => Product_Fields::resolve_google_category( $p, $parent, $settings ),
					'gender'              => (string) get_post_meta( $pid, Product_Fields::META_GENDER, true ),
					'effective_gender'    => Product_Fields::resolve_gender( $p, $parent, $settings ),
					'age_group'           => (string) get_post_meta( $pid, Product_Fields::META_AGE_GROUP, true ),
					'effective_age_group' => Product_Fields::resolve_age_group( $p, $parent, $settings ),
					'color'               => $color,
					'size'                => $size,
					'is_excluded'         => ( 'yes' === get_post_meta( $pid, Product_Fields::META_EXCLUDE, true ) ),
				);

				if ( self::row_matches_filter( $row, $filter, $flagged_ids ) ) {
					$all_rows[] = $row;
				}
			}
		}

		$total_rows  = count( $all_rows );
		$total_pages = max( 1, (int) ceil( $total_rows / self::PER_PAGE ) );
		$paged       = min( $paged, $total_pages );
		$offset      = ( $paged - 1 ) * self::PER_PAGE;
		$page_rows   = array_slice( $all_rows, $offset, self::PER_PAGE );

		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 200,
			)
		);
		$filters = array(
			'all'              => __( 'All', 'feedvane-for-woocommerce' ),
			'missing_gtin'     => __( 'Missing GTIN', 'feedvane-for-woocommerce' ),
			'invalid_gtin'     => __( 'Invalid GTIN', 'feedvane-for-woocommerce' ),
			'missing_brand'    => __( 'Missing Brand', 'feedvane-for-woocommerce' ),
			'missing_category' => __( 'Missing Category', 'feedvane-for-woocommerce' ),
			'apparel_missing'  => __( 'Apparel Missing Attrs', 'feedvane-for-woocommerce' ),
			'flagged'          => __( 'Flagged Only', 'feedvane-for-woocommerce' ),
		);
		?>
		<div class="feedvane-card feedvane-card-accent">
			<h2><?php esc_html_e( 'Bulk GMC Attribute Fixer', 'feedvane-for-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Edit GTIN, Brand, MPN, Google Taxonomy (all 5,595 entries), Gender, Age Group, and Exclusion inline. GTINs validate live using GS1 Mod-10 check digits as you type.', 'feedvane-for-woocommerce' ); ?></p>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="feedvane-bulk-filterbar">
				<input type="hidden" name="page" value="<?php echo esc_attr( Admin::MENU_SLUG ); ?>" />
				<input type="hidden" name="tab" value="bulk" />
				<select name="fm_filter" aria-label="<?php esc_attr_e( 'Filter rows', 'feedvane-for-woocommerce' ); ?>">
					<?php foreach ( $filters as $fkey => $flabel ) : ?>
						<option value="<?php echo esc_attr( $fkey ); ?>" <?php selected( $filter, $fkey ); ?>><?php echo esc_html( $flabel ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php if ( is_array( $categories ) && ! is_wp_error( $categories ) ) : ?>
					<select name="fm_cat" aria-label="<?php esc_attr_e( 'Category filter', 'feedvane-for-woocommerce' ); ?>">
						<option value="0"><?php esc_html_e( 'All Categories', 'feedvane-for-woocommerce' ); ?></option>
						<?php foreach ( $categories as $term ) : ?>
							<option value="<?php echo esc_attr( (string) $term->term_id ); ?>" <?php selected( $cat_id, (int) $term->term_id ); ?>><?php echo esc_html( $term->name ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php endif; ?>
				<input type="search" name="fm_s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search product title...', 'feedvane-for-woocommerce' ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'feedvane-for-woocommerce' ); ?></button>
				<span class="feedvane-bulk-count">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of matching rows */
							__( '%d matching SKU row(s)', 'feedvane-for-woocommerce' ),
							$total_rows
						)
					);
					?>
				</span>
			</form>

			<div class="feedvane-fill-toolbar">
				<strong><?php esc_html_e( 'Fill Blank Rows on Page:', 'feedvane-for-woocommerce' ); ?></strong>
				<input type="text" id="fm-fill-brand" placeholder="<?php esc_attr_e( 'Brand', 'feedvane-for-woocommerce' ); ?>" />
				<input type="text" id="fm-fill-gcat" class="feedvane-tax-input" data-feedvane-taxonomy-picker="1" autocomplete="off" placeholder="<?php esc_attr_e( 'Google Taxonomy...', 'feedvane-for-woocommerce' ); ?>" />
				<select id="fm-fill-gender">
					<option value=""><?php esc_html_e( 'Gender...', 'feedvane-for-woocommerce' ); ?></option>
					<option value="male"><?php esc_html_e( 'Male', 'feedvane-for-woocommerce' ); ?></option>
					<option value="female"><?php esc_html_e( 'Female', 'feedvane-for-woocommerce' ); ?></option>
					<option value="unisex"><?php esc_html_e( 'Unisex', 'feedvane-for-woocommerce' ); ?></option>
				</select>
				<select id="fm-fill-age">
					<option value=""><?php esc_html_e( 'Age Group...', 'feedvane-for-woocommerce' ); ?></option>
					<option value="newborn"><?php esc_html_e( 'Newborn', 'feedvane-for-woocommerce' ); ?></option>
					<option value="infant"><?php esc_html_e( 'Infant', 'feedvane-for-woocommerce' ); ?></option>
					<option value="toddler"><?php esc_html_e( 'Toddler', 'feedvane-for-woocommerce' ); ?></option>
					<option value="kids"><?php esc_html_e( 'Kids', 'feedvane-for-woocommerce' ); ?></option>
					<option value="adult"><?php esc_html_e( 'Adult', 'feedvane-for-woocommerce' ); ?></option>
				</select>
				<button type="button" class="button" id="fm-fill-blanks-btn"><?php esc_html_e( 'Apply to Blanks', 'feedvane-for-woocommerce' ); ?></button>
			</div>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="feedvane-card">
			<input type="hidden" name="action" value="feedvane_bulk_save" />
			<input type="hidden" name="return_filter" value="<?php echo esc_attr( $filter ); ?>" />
			<input type="hidden" name="return_paged" value="<?php echo esc_attr( (string) $paged ); ?>" />
			<?php wp_nonce_field( 'feedvane_bulk_save_action', 'feedvane_nonce' ); ?>

			<?php if ( empty( $page_rows ) ) : ?>
				<p><?php esc_html_e( 'No products match this filter.', 'feedvane-for-woocommerce' ); ?></p>
			<?php else : ?>
				<div class="feedvane-table-scroll">
					<table class="widefat striped feedvane-table feedvane-bulk-table" id="feedvane-bulk-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Product / SKU', 'feedvane-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'GTIN (GS1 Check)', 'feedvane-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Brand', 'feedvane-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'MPN', 'feedvane-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Google Taxonomy', 'feedvane-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Gender', 'feedvane-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Age Group', 'feedvane-for-woocommerce' ); ?></th>
								<th class="feedvane-col-excl"><?php esc_html_e( 'Excl.', 'feedvane-for-woocommerce' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $page_rows as $row ) : ?>
								<?php
								$rid      = (int) $row['id'];
								$g_status = 'empty';
								if ( '' !== $row['gtin'] ) {
									$g_status = Gtin::is_valid( $row['gtin'] ) ? 'valid' : 'invalid';
								}
								?>
								<tr>
									<td>
										<input type="hidden" name="rows[<?php echo esc_attr( (string) $rid ); ?>][present]" value="1" />
										<strong><?php echo esc_html( $row['title'] ); ?></strong>
										<br />
										<small>
											<code>#<?php echo esc_html( (string) $rid ); ?></code>
											<?php if ( '' !== $row['sku'] ) : ?>
												· <?php echo esc_html( $row['sku'] ); ?>
											<?php endif; ?>
											<?php if ( $row['is_variation'] ) : ?>
												· <?php esc_html_e( 'Var', 'feedvane-for-woocommerce' ); ?>
											<?php endif; ?>
										</small>
									</td>
									<td>
										<div class="feedvane-gtin-cell">
											<input type="text" class="small-text feedvane-gtin-input" name="rows[<?php echo esc_attr( (string) $rid ); ?>][gtin]" value="<?php echo esc_attr( $row['gtin'] ); ?>" placeholder="<?php esc_attr_e( 'EAN / UPC', 'feedvane-for-woocommerce' ); ?>" />
											<span class="feedvane-gs1-badge feedvane-gs1-<?php echo esc_attr( $g_status ); ?>" aria-live="polite">
												<?php
												if ( 'valid' === $g_status ) {
													esc_html_e( 'Valid', 'feedvane-for-woocommerce' );
												} elseif ( 'invalid' === $g_status ) {
													esc_html_e( 'Invalid', 'feedvane-for-woocommerce' );
												} else {
													echo '—';
												}
												?>
											</span>
										</div>
									</td>
									<td>
										<input type="text" class="small-text feedvane-bulk-brand" name="rows[<?php echo esc_attr( (string) $rid ); ?>][brand]" value="<?php echo esc_attr( $row['brand'] ); ?>" placeholder="<?php echo esc_attr( $row['effective_brand'] ); ?>" />
									</td>
									<td>
										<input type="text" class="small-text feedvane-bulk-mpn" name="rows[<?php echo esc_attr( (string) $rid ); ?>][mpn]" value="<?php echo esc_attr( $row['mpn'] ); ?>" />
									</td>
									<td>
										<input type="text" class="regular-text feedvane-tax-input feedvane-bulk-gcat" data-feedvane-taxonomy-picker="1" autocomplete="off" name="rows[<?php echo esc_attr( (string) $rid ); ?>][google_category]" value="<?php echo esc_attr( $row['google_category'] ); ?>" placeholder="<?php echo esc_attr( $row['effective_gcat'] ); ?>" />
									</td>
									<td>
										<select class="feedvane-bulk-gender" name="rows[<?php echo esc_attr( (string) $rid ); ?>][gender]">
											<option value="">—</option>
											<option value="male" <?php selected( $row['gender'], 'male' ); ?>><?php esc_html_e( 'Male', 'feedvane-for-woocommerce' ); ?></option>
											<option value="female" <?php selected( $row['gender'], 'female' ); ?>><?php esc_html_e( 'Female', 'feedvane-for-woocommerce' ); ?></option>
											<option value="unisex" <?php selected( $row['gender'], 'unisex' ); ?>><?php esc_html_e( 'Unisex', 'feedvane-for-woocommerce' ); ?></option>
										</select>
									</td>
									<td>
										<select class="feedvane-bulk-age" name="rows[<?php echo esc_attr( (string) $rid ); ?>][age_group]">
											<option value="">—</option>
											<option value="newborn" <?php selected( $row['age_group'], 'newborn' ); ?>><?php esc_html_e( 'Newborn', 'feedvane-for-woocommerce' ); ?></option>
											<option value="infant" <?php selected( $row['age_group'], 'infant' ); ?>><?php esc_html_e( 'Infant', 'feedvane-for-woocommerce' ); ?></option>
											<option value="toddler" <?php selected( $row['age_group'], 'toddler' ); ?>><?php esc_html_e( 'Toddler', 'feedvane-for-woocommerce' ); ?></option>
											<option value="kids" <?php selected( $row['age_group'], 'kids' ); ?>><?php esc_html_e( 'Kids', 'feedvane-for-woocommerce' ); ?></option>
											<option value="adult" <?php selected( $row['age_group'], 'adult' ); ?>><?php esc_html_e( 'Adult', 'feedvane-for-woocommerce' ); ?></option>
										</select>
									</td>
									<td class="feedvane-col-excl">
										<input type="checkbox" name="rows[<?php echo esc_attr( (string) $rid ); ?>][exclude]" value="1" <?php checked( $row['is_excluded'] ); ?> aria-label="<?php esc_attr_e( 'Exclude product', 'feedvane-for-woocommerce' ); ?>" />
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<div class="feedvane-action-row">
					<button type="submit" name="save_only" value="1" class="button"><?php esc_html_e( 'Save Changes', 'feedvane-for-woocommerce' ); ?></button>
					<button type="submit" name="rebuild_after" value="1" class="button button-primary feedvane-btn-primary"><?php esc_html_e( 'Save Changes & Rebuild', 'feedvane-for-woocommerce' ); ?></button>
				</div>

				<?php if ( $total_pages > 1 ) : ?>
					<div class="feedvane-pagination">
						<?php for ( $p_i = 1; $p_i <= $total_pages; $p_i++ ) : ?>
							<?php
							$page_link = add_query_arg(
								array(
									'page'      => Admin::MENU_SLUG,
									'tab'       => 'bulk',
									'fm_filter' => $filter,
									'fm_cat'    => $cat_id,
									'fm_s'      => $search,
									'paged'     => $p_i,
								),
								admin_url( 'admin.php' )
							);
							?>
							<a class="button button-small <?php echo ( $p_i === $paged ) ? 'button-primary feedvane-btn-primary' : ''; ?>" href="<?php echo esc_url( $page_link ); ?>"><?php echo esc_html( (string) $p_i ); ?></a>
						<?php endfor; ?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</form>
		<?php
	}
}
