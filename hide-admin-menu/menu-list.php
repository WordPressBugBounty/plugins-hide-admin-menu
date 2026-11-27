<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---------- Assets ---------- */

function bhm_enqueue_assets( $hook ) {
	if ( false === strpos( (string) $hook, 'hide-admin-menu' ) ) {
		return;
	}
	wp_enqueue_style( 'bhm-admin', plugin_dir_url( __FILE__ ) . 'css/style-admin.css', array(), BHM_VERSION );
}
add_action( 'admin_enqueue_scripts', 'bhm_enqueue_assets' );

/* ---------- Form handling (runs before any output, so redirects work) ---------- */

function bhm_handle_form() {
	if ( ! isset( $_POST['bhm_action'] ) ) {
		return;
	}
	if ( ! isset( $_GET['page'] ) || 'hide-admin-menu' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	check_admin_referer( 'bhm_save_menus' );

	$action      = sanitize_key( wp_unslash( $_POST['bhm_action'] ) );
	$valid_roles = array_keys( wp_roles()->roles );

	if ( 'default' === $action ) {
		update_option( 'hide_menu_bh_plugin', '' );
		update_option( 'hide_sub_menu_bh_plugin', '' );
		update_option( 'hide_top_menu_bh_plugin', '' );
		$message = 'default';
	} elseif ( 'save' === $action ) {
		$side = isset( $_POST['menu_list'] ) ? bhm_clean_list( wp_unslash( $_POST['menu_list'] ), $valid_roles ) : array();
		$sub  = isset( $_POST['sub_menu_list'] ) ? bhm_clean_list( wp_unslash( $_POST['sub_menu_list'] ), $valid_roles ) : array();
		$top  = isset( $_POST['top_menu_list'] ) ? bhm_clean_list( wp_unslash( $_POST['top_menu_list'] ), $valid_roles ) : array();

		update_option( 'hide_menu_bh_plugin', wp_json_encode( $side ) );
		update_option( 'hide_sub_menu_bh_plugin', wp_json_encode( $sub ) );
		update_option( 'hide_top_menu_bh_plugin', wp_json_encode( $top ) );
		$message = 'save';
	} else {
		return;
	}

	wp_safe_redirect( add_query_arg( array( 'page' => 'hide-admin-menu', 'message' => $message ), admin_url( 'admin.php' ) ) );
	exit;
}
add_action( 'admin_init', 'bhm_handle_form' );

/**
 * AJAX handler to persist the "Hide inline Pro promotions" preference.
 */
function bhm_toggle_inline_promos() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}
	check_ajax_referer( 'bhm_toggle_promos', 'nonce' );

	$hide = isset( $_POST['hide'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['hide'] ) ) ? '1' : '0';
	update_option( 'bhm_hide_inline_promos', $hide );
	wp_send_json_success( array( 'hide' => $hide ) );
}
add_action( 'wp_ajax_bhm_toggle_promos', 'bhm_toggle_inline_promos' );

/**
 * Clean posted checkbox data: only known roles, only non-empty string values.
 */
function bhm_clean_list( $raw, $valid_roles ) {
	$clean = array();
	if ( ! is_array( $raw ) ) {
		return $clean;
	}
	foreach ( $raw as $role => $items ) {
		$role = sanitize_key( $role );
		if ( ! in_array( $role, $valid_roles, true ) || ! is_array( $items ) ) {
			continue;
		}
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$item = sanitize_text_field( $item );
			if ( '' !== $item ) {
				$clean[ $role ][] = $item;
			}
		}
	}
	return $clean;
}

/* ---------- Render helpers ---------- */

function bhm_is_checked( $data, $role, $value ) {
	if ( empty( $data[ $role ] ) || ! is_array( $data[ $role ] ) ) {
		return false;
	}
	return in_array( (string) $value, array_map( 'strval', $data[ $role ] ), true );
}

function bhm_checkbox_cell( $field, $role_key, $value, $checked, $label ) {
	echo '<td class="bhm-check"><input type="checkbox" name="' . esc_attr( $field . '[' . $role_key . '][]' ) . '" value="' . esc_attr( $value ) . '"' . checked( $checked, true, false ) . ' aria-label="' . esc_attr( $label ) . '" /></td>';
}

/**
 * Sidebar parent items that are real menus (skip separators and empty rows).
 */
function bhm_side_items( $menu ) {
	$items = array();
	if ( ! is_array( $menu ) ) {
		return $items;
	}
	foreach ( $menu as $row ) {
		if ( empty( $row[0] ) || empty( $row[2] ) ) {
			continue;
		}
		if ( isset( $row[4] ) && false !== strpos( (string) $row[4], 'wp-menu-separator' ) ) {
			continue;
		}
		$items[] = $row;
	}
	return $items;
}

/**
 * Group top bar nodes into parents and children.
 */
function bhm_build_top_tree( $nodes ) {
	$tree = array();
	if ( ! is_array( $nodes ) ) {
		return $tree;
	}
	foreach ( $nodes as $id => $node ) {
		if ( 'menu-toggle' === $id ) {
			continue;
		}
		$parent = (string) $node->parent;
		if ( '' === $parent || 'top-secondary' === $parent ) {
			$tree[ $id ] = array( 'node' => $node, 'children' => array() );
		}
	}
	foreach ( $nodes as $id => $node ) {
		$parent = (string) $node->parent;
		if ( '' === $parent || 'top-secondary' === $parent || 'menu-toggle' === $id ) {
			continue;
		}
		if ( 'wp-logo-external' === $parent ) {
			$parent = 'wp-logo';
		} elseif ( 'user-actions' === $parent ) {
			$parent = 'my-account';
		}
		if ( isset( $tree[ $parent ] ) ) {
			$tree[ $parent ]['children'][] = $node;
		}
	}
	return $tree;
}

/* ---------- Settings page ---------- */

function bhm_get_menu_list() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'hide-admin-menu' ) );
	}

	// NOTE: Freemius opt-in screen is handled natively by Freemius SDK.
	// Freemius overrides bhm_get_menu_list with _connect_page_render via
	// override_plugin_menu_with_activation() when is_activation_mode() = true.
	// No manual call needed here.

	global $bhm_session;

	$roles       = wp_roles()->roles;
	$hidden_side = bhm_read_option( 'hide_menu_bh_plugin' );
	$hidden_sub  = bhm_read_option( 'hide_sub_menu_bh_plugin' );
	$hidden_top  = bhm_read_option( 'hide_top_menu_bh_plugin' );

	$side_menu = isset( $bhm_session['side'] ) ? $bhm_session['side'] : array();
	$side_sub  = isset( $bhm_session['side_sub'] ) ? $bhm_session['side_sub'] : array();
	$top_tree  = bhm_build_top_tree( isset( $bhm_session['top'] ) ? $bhm_session['top'] : array() );

	$message = isset( $_GET['message'] ) ? sanitize_key( wp_unslash( $_GET['message'] ) ) : '';
	$notice  = '';
	if ( 'save' === $message ) {
		$notice = __( 'Your changes have been saved.', 'hide-admin-menu' );
	} elseif ( 'default' === $message ) {
		$notice = __( 'Default settings restored. All menu items are visible again.', 'hide-admin-menu' );
	}

	$col_count    = 2 + count( $roles );
	$side_rows    = bhm_side_items( $side_menu );
	$upgrade_url  = function_exists( 'ham_fs' ) ? ham_fs()->get_upgrade_url() : 'https://freemius.com/';
	$hide_promos  = ( '1' === get_option( 'bhm_hide_inline_promos', '0' ) );
	$promos_nonce = wp_create_nonce( 'bhm_toggle_promos' );
	?>
	<div id="bhm-wrap" class="wrap bhm-wrap<?php echo $hide_promos ? ' bhm-hide-promos' : ''; ?>">

		<header class="bhm-header" style="display: flex; align-items: flex-end; justify-content: space-between; flex-wrap: wrap; gap: 14px; margin-bottom: 16px;">
			<div>
				<h1 class="bhm-title"><?php esc_html_e( 'Hide Admin Menu', 'hide-admin-menu' ); ?></h1>
				<p class="bhm-subtitle"><?php esc_html_e( 'Choose which sidebar and top bar items each user role should not see.', 'hide-admin-menu' ); ?></p>
			</div>
			<div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
				<label class="bhm-promo-toggle" title="<?php esc_attr_e( 'Hide inline Pro badges, drag handles, and rename icons from the menu tables', 'hide-admin-menu' ); ?>">
					<input type="checkbox" id="bhm-hide-promos-toggle" <?php checked( $hide_promos ); ?> />
					<span><?php esc_html_e( 'Hide inline Pro promos', 'hide-admin-menu' ); ?></span>
				</label>
				<button type="button" onclick="bhmOpenProModal('reorder')" class="button bhm-pro-btn bhm-promo-inline" title="<?php esc_attr_e( 'View Pro Drag & Drop Reordering & Renaming Demo', 'hide-admin-menu' ); ?>" style="display: inline-flex !important; align-items: center !important; justify-content: center !important; height: 32px !important; min-height: 32px !important; padding: 0 10px !important; font-size: 13px !important; font-weight: 500 !important; color: #1d2327 !important; gap: 6px !important; background: #fff !important; border: 1px solid #c3c4c7 !important; border-radius: 4px !important; box-shadow: 0 1px 0 rgba(0,0,0,0.04); cursor: pointer; text-decoration: none !important;">
					<span class="dashicons dashicons-move" style="color: #2271b1; font-size: 16px; width: 16px; height: 16px; line-height: 16px; margin: 0 !important; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle;"></span>
					<span style="color: #1d2327; line-height: 1; vertical-align: middle;"><?php esc_html_e( 'Reorder & Rename', 'hide-admin-menu' ); ?></span>
					<span style="background: #2271b1; color: #fff; font-size: 9px; padding: 2px 5px; border-radius: 3px; font-weight: 700; line-height: 1; display: inline-block;">PRO</span>
				</button>
				<button type="button" onclick="bhmOpenProModal('export')" class="button bhm-pro-btn bhm-promo-inline" title="<?php esc_attr_e( 'View Pro Export & Import Feature', 'hide-admin-menu' ); ?>" style="display: inline-flex !important; align-items: center !important; justify-content: center !important; height: 32px !important; min-height: 32px !important; padding: 0 10px !important; font-size: 13px !important; font-weight: 500 !important; color: #1d2327 !important; gap: 6px !important; background: #fff !important; border: 1px solid #c3c4c7 !important; border-radius: 4px !important; box-shadow: 0 1px 0 rgba(0,0,0,0.04); cursor: pointer; text-decoration: none !important;">
					<span class="dashicons dashicons-database-export" style="color: #2271b1; font-size: 16px; width: 16px; height: 16px; line-height: 16px; margin: 0 !important; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle;"></span>
					<span style="color: #1d2327; line-height: 1; vertical-align: middle;"><?php esc_html_e( 'Export & Import', 'hide-admin-menu' ); ?></span>
					<span style="background: #2271b1; color: #fff; font-size: 9px; padding: 2px 5px; border-radius: 3px; font-weight: 700; line-height: 1; display: inline-block;">PRO</span>
				</button>
			</div>
		</header>

		<?php if ( '' !== $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
		<?php endif; ?>

		<form method="post" action="" class="bhm-form">
			<?php wp_nonce_field( 'bhm_save_menus' ); ?>

			<div class="bhm-layout">
				<div class="bhm-main">

					<section class="bhm-card">
						<div class="bhm-card-head" style="padding-right: 18px;">
							<h2><?php esc_html_e( 'Sidebar menu', 'hide-admin-menu' ); ?></h2>
							<div style="display: flex; align-items: center; gap: 10px;">
								<a href="#pro-reorder" class="bhm-promo-inline" onclick="bhmOpenProModal('reorder'); return false;" style="text-decoration: none; font-size: 12px; color: #2271b1; display: inline-flex; align-items: center; gap: 4px; font-weight: 500;">
									<span class="dashicons dashicons-move" style="font-size: 14px; width: 14px; height: 14px;"></span>
									<?php esc_html_e( 'Drag handle or use arrows to reorder', 'hide-admin-menu' ); ?>
									<span style="background: #2271b1; color: #fff; font-size: 9px; padding: 1px 4px; border-radius: 3px; font-weight: 700;">PRO</span>
								</a>
								<span class="bhm-count"><?php echo esc_html( count( $side_rows ) ); ?> <?php esc_html_e( 'items', 'hide-admin-menu' ); ?></span>
							</div>
						</div>
						<div class="bhm-table-wrap">
							<table class="bhm-table">
								<thead>
									<tr>
										<th scope="col" class="bhm-promo-col" style="width: 72px; text-align: center; color: #50575e;">
											<?php esc_html_e( 'Order', 'hide-admin-menu' ); ?>
											<span style="background: #2271b1; color: #fff; font-size: 9px; padding: 1px 4px; border-radius: 3px; font-weight: 700; margin-left: 2px;" title="<?php esc_attr_e( 'Drag & Drop Menu Reordering is available in Pro', 'hide-admin-menu' ); ?>">PRO</span>
										</th>
										<th scope="col" class="bhm-name-col"><?php esc_html_e( 'Menu item', 'hide-admin-menu' ); ?></th>
										<?php foreach ( $roles as $role ) : ?>
											<th scope="col" class="bhm-role-col"><?php echo esc_html( $role['name'] ); ?></th>
										<?php endforeach; ?>
									</tr>
								</thead>
								<tbody>
								<?php if ( empty( $side_rows ) ) : ?>
									<tr><td colspan="<?php echo esc_attr( $col_count ); ?>" class="bhm-empty"><?php esc_html_e( 'No sidebar menus found. Open this page again after the other plugins have loaded.', 'hide-admin-menu' ); ?></td></tr>
								<?php endif; ?>

								<?php foreach ( $side_rows as $row ) :
									$slug     = $row[2];
									$label    = wp_strip_all_tags( $row[0] );
									$icon     = ( isset( $row[6] ) && is_string( $row[6] ) && 0 === strpos( $row[6], 'dashicons-' ) ) ? $row[6] : 'dashicons-admin-generic';
									$children = isset( $side_sub[ $slug ] ) ? (array) $side_sub[ $slug ] : array();
									?>
									<tr class="bhm-parent">
										<td class="bhm-promo-col" style="text-align: center; vertical-align: middle; padding: 6px 4px;">
											<span class="bhm-order-handle" onclick="bhmOpenProModal('reorder')" title="<?php esc_attr_e( 'Upgrade to Pro to drag & drop reorder menus', 'hide-admin-menu' ); ?>" style="display: inline-flex; align-items: center; gap: 3px; cursor: pointer; color: #8c8f94; padding: 3px 5px; border: 1px solid #dcdcde; border-radius: 4px; background: #f6f7f7;">
												<span class="dashicons dashicons-menu" style="font-size: 14px; width: 14px; height: 14px; line-height: 14px;"></span>
												<span class="dashicons dashicons-arrow-up-alt2" style="font-size: 10px; width: 10px; height: 10px; line-height: 10px;"></span>
												<span class="dashicons dashicons-arrow-down-alt2" style="font-size: 10px; width: 10px; height: 10px; line-height: 10px;"></span>
											</span>
										</td>
										<td class="bhm-name">
											<span class="dashicons <?php echo esc_attr( $icon ); ?> bhm-icon" aria-hidden="true"></span>
											<span class="bhm-label"><?php echo esc_html( $label ); ?></span>
											<span class="bhm-rename-icon bhm-promo-inline" onclick="bhmOpenProModal('rename')" title="<?php esc_attr_e( 'Upgrade to Pro to rename menus', 'hide-admin-menu' ); ?>" style="margin-left: 6px; cursor: pointer; color: #a7aaad; display: inline-block; vertical-align: middle;">
												<span class="dashicons dashicons-edit" style="font-size: 13px; width: 13px; height: 13px; line-height: 13px;"></span>
											</span>
										</td>
										<?php foreach ( $roles as $role_key => $role ) :
											bhm_checkbox_cell( 'menu_list', $role_key, $slug, bhm_is_checked( $hidden_side, $role_key, $slug ), $label . ' - ' . $role['name'] );
										endforeach; ?>
									</tr>

									<?php foreach ( $children as $child ) :
										if ( empty( $child[0] ) || empty( $child[2] ) ) {
											continue;
										}
										$child_value = $slug . '__con__' . $child[2];
										$child_label = wp_strip_all_tags( $child[0] );
										?>
										<tr class="bhm-sub">
											<td class="bhm-promo-col" style="text-align: center; vertical-align: middle; padding: 6px 4px;">
												<span class="bhm-order-handle" onclick="bhmOpenProModal('reorder')" title="<?php esc_attr_e( 'Upgrade to Pro to drag & drop reorder submenus', 'hide-admin-menu' ); ?>" style="display: inline-flex; align-items: center; gap: 3px; cursor: pointer; color: #b0b4b8; padding: 3px 5px; border: 1px solid #f0f0f1; border-radius: 4px; background: #fafafa; opacity: 0.85;">
													<span class="dashicons dashicons-menu" style="font-size: 13px; width: 13px; height: 13px; line-height: 13px;"></span>
													<span class="dashicons dashicons-arrow-up-alt2" style="font-size: 9px; width: 9px; height: 9px; line-height: 9px;"></span>
													<span class="dashicons dashicons-arrow-down-alt2" style="font-size: 9px; width: 9px; height: 9px; line-height: 9px;"></span>
												</span>
											</td>
											<td class="bhm-name">
												<span class="bhm-label"><?php echo esc_html( $child_label ); ?></span>
												<span class="bhm-rename-icon bhm-promo-inline" onclick="bhmOpenProModal('rename')" title="<?php esc_attr_e( 'Upgrade to Pro to rename submenus', 'hide-admin-menu' ); ?>" style="margin-left: 6px; cursor: pointer; color: #c3c4c7; display: inline-block; vertical-align: middle;">
													<span class="dashicons dashicons-edit" style="font-size: 12px; width: 12px; height: 12px; line-height: 12px;"></span>
												</span>
											</td>
											<?php foreach ( $roles as $role_key => $role ) :
												bhm_checkbox_cell( 'sub_menu_list', $role_key, $child_value, bhm_is_checked( $hidden_sub, $role_key, $child_value ), $child_label . ' - ' . $role['name'] );
											endforeach; ?>
										</tr>
									<?php endforeach; ?>
								<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					</section>

					<section class="bhm-card">
						<div class="bhm-card-head" style="padding-right: 18px;">
							<h2><?php esc_html_e( 'Top bar menu', 'hide-admin-menu' ); ?></h2>
							<a href="#pro-reorder" class="bhm-promo-inline" onclick="bhmOpenProModal('reorder'); return false;" style="text-decoration: none; font-size: 12px; color: #2271b1; display: inline-flex; align-items: center; gap: 4px; font-weight: 500;">
								<span class="dashicons dashicons-move" style="font-size: 14px; width: 14px; height: 14px;"></span>
								<?php esc_html_e( 'Reorder top bar menus', 'hide-admin-menu' ); ?>
								<span style="background: #2271b1; color: #fff; font-size: 9px; padding: 1px 4px; border-radius: 3px; font-weight: 700;">PRO</span>
							</a>
						</div>
						<div class="bhm-table-wrap">
							<table class="bhm-table">
								<thead>
									<tr>
										<th scope="col" class="bhm-promo-col" style="width: 72px; text-align: center; color: #50575e;">
											<?php esc_html_e( 'Order', 'hide-admin-menu' ); ?>
											<span style="background: #2271b1; color: #fff; font-size: 9px; padding: 1px 4px; border-radius: 3px; font-weight: 700; margin-left: 2px;">PRO</span>
										</th>
										<th scope="col" class="bhm-name-col"><?php esc_html_e( 'Menu item', 'hide-admin-menu' ); ?></th>
										<?php foreach ( $roles as $role ) : ?>
											<th scope="col" class="bhm-role-col"><?php echo esc_html( $role['name'] ); ?></th>
										<?php endforeach; ?>
									</tr>
								</thead>
								<tbody>
								<?php
								$has_top = false;
								foreach ( $top_tree as $id => $item ) :
									$title = wp_strip_all_tags( (string) $item['node']->title );
									if ( '' === trim( $title ) ) {
										continue;
									}
									$has_top = true;
									?>
									<tr class="bhm-parent">
										<td class="bhm-promo-col" style="text-align: center; vertical-align: middle; padding: 6px 4px;">
											<span class="bhm-order-handle" onclick="bhmOpenProModal('reorder')" title="<?php esc_attr_e( 'Upgrade to Pro to drag & drop reorder top menus', 'hide-admin-menu' ); ?>" style="display: inline-flex; align-items: center; gap: 3px; cursor: pointer; color: #8c8f94; padding: 3px 5px; border: 1px solid #dcdcde; border-radius: 4px; background: #f6f7f7;">
												<span class="dashicons dashicons-menu" style="font-size: 14px; width: 14px; height: 14px; line-height: 14px;"></span>
												<span class="dashicons dashicons-arrow-up-alt2" style="font-size: 10px; width: 10px; height: 10px; line-height: 10px;"></span>
												<span class="dashicons dashicons-arrow-down-alt2" style="font-size: 10px; width: 10px; height: 10px; line-height: 10px;"></span>
											</span>
										</td>
										<td class="bhm-name"><span class="bhm-label"><?php echo esc_html( $title ); ?></span></td>
										<?php foreach ( $roles as $role_key => $role ) :
											bhm_checkbox_cell( 'top_menu_list', $role_key, $id, bhm_is_checked( $hidden_top, $role_key, $id ), $title . ' - ' . $role['name'] );
										endforeach; ?>
									</tr>
									<?php foreach ( $item['children'] as $child ) :
										$child_title = wp_strip_all_tags( (string) $child->title );
										if ( '' === trim( $child_title ) ) {
											continue;
										}
										?>
										<tr class="bhm-sub">
											<td class="bhm-promo-col" style="text-align: center; vertical-align: middle; padding: 6px 4px;">
												<span class="bhm-order-handle" onclick="bhmOpenProModal('reorder')" title="<?php esc_attr_e( 'Upgrade to Pro to drag & drop reorder top menus', 'hide-admin-menu' ); ?>" style="display: inline-flex; align-items: center; gap: 3px; cursor: pointer; color: #b0b4b8; padding: 3px 5px; border: 1px solid #f0f0f1; border-radius: 4px; background: #fafafa; opacity: 0.85;">
													<span class="dashicons dashicons-menu" style="font-size: 13px; width: 13px; height: 13px; line-height: 13px;"></span>
													<span class="dashicons dashicons-arrow-up-alt2" style="font-size: 9px; width: 9px; height: 9px; line-height: 9px;"></span>
													<span class="dashicons dashicons-arrow-down-alt2" style="font-size: 9px; width: 9px; height: 9px; line-height: 9px;"></span>
												</span>
											</td>
											<td class="bhm-name"><span class="bhm-label"><?php echo esc_html( $child_title ); ?></span></td>
											<?php foreach ( $roles as $role_key => $role ) :
												bhm_checkbox_cell( 'top_menu_list', $role_key, $child->id, bhm_is_checked( $hidden_top, $role_key, $child->id ), $child_title . ' - ' . $role['name'] );
											endforeach; ?>
										</tr>
									<?php endforeach; ?>
								<?php endforeach; ?>
								<?php if ( ! $has_top ) : ?>
									<tr><td colspan="<?php echo esc_attr( $col_count ); ?>" class="bhm-empty"><?php esc_html_e( 'No top bar menus found.', 'hide-admin-menu' ); ?></td></tr>
								<?php endif; ?>
								</tbody>
							</table>
						</div>
					</section>

				</div>

				<aside class="bhm-aside">
					<div class="bhm-card bhm-pro-card" style="background: linear-gradient(135deg, #f0f7ff 0%, #e6f0fa 100%); border: 1px solid #72aee6; border-left: 4px solid #2271b1; padding: 20px;">
						<h2 style="color: #1d2327; margin-top: 0; display: flex; align-items: center; gap: 8px;">
							<span class="dashicons dashicons-star-filled" style="color: #f0b849; font-size: 18px; width: 18px; height: 18px; line-height: 18px; margin: 0 !important;"></span>
							<span><?php esc_html_e( 'Upgrade to Pro', 'hide-admin-menu' ); ?></span>
						</h2>
						<p style="font-size: 13px; color: #50575e; margin-bottom: 12px;">
							<?php esc_html_e( 'Unlock powerful premium features to manage your dashboard:', 'hide-admin-menu' ); ?>
						</p>
						<ul style="list-style: none; margin: 0 0 16px 0; padding: 0; font-size: 13px; line-height: 1.8;">
							<li><span class="dashicons dashicons-yes" style="color: #00a32a; font-size: 16px; width: 16px; height: 16px; line-height: 16px; vertical-align: middle; margin: 0 !important;"></span> <?php esc_html_e( 'Drag & Drop Menu Reordering', 'hide-admin-menu' ); ?></li>
							<li><span class="dashicons dashicons-yes" style="color: #00a32a; font-size: 16px; width: 16px; height: 16px; line-height: 16px; vertical-align: middle; margin: 0 !important;"></span> <?php esc_html_e( 'Custom Menu & Submenu Renaming', 'hide-admin-menu' ); ?></li>
							<li><span class="dashicons dashicons-yes" style="color: #00a32a; font-size: 16px; width: 16px; height: 16px; line-height: 16px; vertical-align: middle; margin: 0 !important;"></span> <?php esc_html_e( 'Top Admin Bar Menu Reordering', 'hide-admin-menu' ); ?></li>
							<li><span class="dashicons dashicons-yes" style="color: #00a32a; font-size: 16px; width: 16px; height: 16px; line-height: 16px; vertical-align: middle; margin: 0 !important;"></span> <?php esc_html_e( 'Export & Import Settings Across Sites', 'hide-admin-menu' ); ?></li>
						</ul>

						<button type="button" onclick="bhmOpenProModal('reorder')" class="button" style="width: 100%; box-sizing: border-box; text-align: center; justify-content: center; display: inline-flex !important; align-items: center !important; gap: 6px; font-size: 13px; margin-bottom: 10px; height: 38px; min-height: 38px; color: #2271b1; border-color: #72aee6; background: #fff; font-weight: 600;">
							<span class="dashicons dashicons-format-image" style="font-size: 16px; width: 16px; height: 16px; line-height: 16px; margin: 0 !important; vertical-align: middle;"></span>
							<span style="display: inline-block; vertical-align: middle; line-height: 1;"><?php esc_html_e( '📸 View Screenshots & Demo', 'hide-admin-menu' ); ?></span>
						</button>

						<a href="<?php echo esc_url( $upgrade_url ); ?>" class="button button-primary button-large" style="width: 100%; box-sizing: border-box; text-align: center; justify-content: center; display: inline-flex !important; align-items: center !important; gap: 8px; font-weight: 600; min-height: 42px; font-size: 14px; padding: 0 16px;">
							<span class="dashicons dashicons-cart" style="font-size: 19px; width: 19px; height: 19px; line-height: 19px; vertical-align: middle; margin: 0 !important; display: inline-block;"></span>
							<span style="display: inline-block; vertical-align: middle; line-height: 1;"><?php esc_html_e( 'Get Pro - $19/yr', 'hide-admin-menu' ); ?></span>
						</a>
					</div>

					<div class="bhm-card">
						<h2><?php esc_html_e( 'How it works', 'hide-admin-menu' ); ?></h2>
						<ul class="bhm-list">
							<li><?php esc_html_e( 'Tick an item to hide it for that role.', 'hide-admin-menu' ); ?></li>
							<li><?php esc_html_e( 'Untick it and save to show it again.', 'hide-admin-menu' ); ?></li>
							<li><?php esc_html_e( 'This hides menu links only. Use role capabilities to block direct page access.', 'hide-admin-menu' ); ?></li>
						</ul>
					</div>
				</aside>
			</div>

			<div class="bhm-savebar">
				<button type="submit" name="bhm_action" value="save" class="button button-primary button-large"><?php esc_html_e( 'Save changes', 'hide-admin-menu' ); ?></button>
				<button type="submit" name="bhm_action" value="default" class="button button-large" onclick="return confirm('<?php echo esc_js( __( 'Reset all hidden menus for every role?', 'hide-admin-menu' ) ); ?>');"><?php esc_html_e( 'Reset to default', 'hide-admin-menu' ); ?></button>
			</div>
		</form>
	</div>

	<!-- Pro Features Modal Lightbox -->
	<div id="bhm-pro-modal" style="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.65); z-index: 100000; align-items: center; justify-content: center; padding: 20px;">
		<div style="background: #fff; border-radius: 10px; max-width: 1140px; width: 96%; max-height: 92vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 12px 35px rgba(0,0,0,0.35);">
			<!-- Header -->
			<div style="padding: 16px 22px; border-bottom: 1px solid #e2e4e7; display: flex; align-items: center; justify-content: space-between; background: #f8f9fa;">
				<div style="display: flex; align-items: center; gap: 8px;">
					<span class="dashicons dashicons-star-filled" style="color: #f0b849; font-size: 20px; width: 20px; height: 20px; margin: 0 !important;"></span>
					<h3 style="margin: 0; font-size: 16px; font-weight: 600; color: #1d2327;"><?php esc_html_e( 'Hide Admin Menu Pro - Visual Preview & Screenshots', 'hide-admin-menu' ); ?></h3>
				</div>
				<button type="button" onclick="bhmCloseProModal()" style="border: none; background: transparent; cursor: pointer; color: #50575e; padding: 4px; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center;">
					<span class="dashicons dashicons-no-alt" style="font-size: 24px; width: 24px; height: 24px; line-height: 24px; margin: 0 !important;"></span>
				</button>
			</div>
			<!-- Tabs -->
			<div style="display: flex; border-bottom: 1px solid #e2e4e7; background: #fff; padding: 0 20px; gap: 8px;">
				<button type="button" id="bhm-tab-btn-reorder" onclick="bhmSwitchProTab('reorder')" style="padding: 12px 18px; border: none; border-bottom: 3px solid #2271b1; background: transparent; font-weight: 600; color: #2271b1; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 13.5px;">
					<span class="dashicons dashicons-move" style="margin: 0 !important;"></span>
					<?php esc_html_e( '1. Drag & Drop Reordering & Renaming', 'hide-admin-menu' ); ?>
				</button>
				<button type="button" id="bhm-tab-btn-export" onclick="bhmSwitchProTab('export')" style="padding: 12px 18px; border: none; border-bottom: 3px solid transparent; background: transparent; font-weight: 600; color: #50575e; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 13.5px;">
					<span class="dashicons dashicons-database-export" style="margin: 0 !important;"></span>
					<?php esc_html_e( '2. Export & Import Settings', 'hide-admin-menu' ); ?>
				</button>
			</div>
			<!-- Body Content -->
			<div style="padding: 22px; overflow-y: auto; flex: 1; background: #fdfdfd;">
				<!-- Tab 1 -->
				<div id="bhm-tab-content-reorder">
					<div style="margin-bottom: 14px; background: #f0f7ff; border: 1px solid #c5d9ed; border-left: 4px solid #2271b1; padding: 12px 16px; border-radius: 4px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
						<div>
							<strong style="color: #1d2327; font-size: 14px;"><?php esc_html_e( 'Drag & Drop Menu Reordering & Custom Renaming', 'hide-admin-menu' ); ?></strong>
							<p style="margin: 4px 0 0 0; color: #50575e; font-size: 13px;">
								<?php esc_html_e( 'Grab the drag handle (☰) or click arrow buttons (▲ ▼) to reorganize your menus. Click the pencil icon to rename any item.', 'hide-admin-menu' ); ?>
							</p>
						</div>
						<a href="<?php echo esc_url( plugins_url( 'images/pro-reorder-rename.png', __FILE__ ) ); ?>" target="_blank" class="button" style="display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: #2271b1; white-space: nowrap;">
							<span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; line-height: 14px; margin: 0 !important;"></span>
							<?php esc_html_e( 'View 100% Full Resolution', 'hide-admin-menu' ); ?>
						</a>
					</div>
					<div style="border: 1px solid #dcdcde; border-radius: 6px; overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.08); background: #fff;">
						<a href="<?php echo esc_url( plugins_url( 'images/pro-reorder-rename.png', __FILE__ ) ); ?>" target="_blank" title="<?php esc_attr_e( 'Click to view full-resolution image', 'hide-admin-menu' ); ?>" style="display: block; cursor: zoom-in;">
							<img src="<?php echo esc_url( plugins_url( 'images/pro-reorder-rename.png', __FILE__ ) ); ?>" alt="Drag & Drop Menu Reordering and Renaming" style="width: 100%; height: auto; display: block; image-rendering: -webkit-optimize-contrast;">
						</a>
					</div>
				</div>
				<!-- Tab 2 -->
				<div id="bhm-tab-content-export" style="display: none;">
					<div style="margin-bottom: 14px; background: #f0f7ff; border: 1px solid #c5d9ed; border-left: 4px solid #2271b1; padding: 12px 16px; border-radius: 4px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
						<div>
							<strong style="color: #1d2327; font-size: 14px;"><?php esc_html_e( 'Backup & Migrate Configurations Across Sites', 'hide-admin-menu' ); ?></strong>
							<p style="margin: 4px 0 0 0; color: #50575e; font-size: 13px;">
								<?php esc_html_e( 'Export your complete menu setup to a JSON file and restore it on any client website in 1 click.', 'hide-admin-menu' ); ?>
							</p>
						</div>
						<a href="<?php echo esc_url( plugins_url( 'images/pro-export-import.png', __FILE__ ) ); ?>" target="_blank" class="button" style="display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: #2271b1; white-space: nowrap;">
							<span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; line-height: 14px; margin: 0 !important;"></span>
							<?php esc_html_e( 'View 100% Full Resolution', 'hide-admin-menu' ); ?>
						</a>
					</div>
					<div style="border: 1px solid #dcdcde; border-radius: 6px; overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.08); background: #fff;">
						<a href="<?php echo esc_url( plugins_url( 'images/pro-export-import.png', __FILE__ ) ); ?>" target="_blank" title="<?php esc_attr_e( 'Click to view full-resolution image', 'hide-admin-menu' ); ?>" style="display: block; cursor: zoom-in;">
							<img src="<?php echo esc_url( plugins_url( 'images/pro-export-import.png', __FILE__ ) ); ?>" alt="Export & Import Settings Across Sites" style="width: 100%; height: auto; display: block; image-rendering: -webkit-optimize-contrast;">
						</a>
					</div>
				</div>
			</div>
			<!-- Footer -->
			<div style="padding: 14px 22px; border-top: 1px solid #e2e4e7; background: #f8f9fa; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
				<div style="font-size: 13px; color: #50575e;">
					⭐ <strong><?php esc_html_e( 'Ready to unlock these features?', 'hide-admin-menu' ); ?></strong> <?php esc_html_e( 'Instant upgrade with automatic activation.', 'hide-admin-menu' ); ?>
				</div>
				<div style="display: flex; gap: 10px;">
					<button type="button" onclick="bhmCloseProModal()" class="button button-large"><?php esc_html_e( 'Close', 'hide-admin-menu' ); ?></button>
					<a href="<?php echo esc_url( $upgrade_url ); ?>" class="button button-primary button-large" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600;">
						<span class="dashicons dashicons-cart" style="font-size: 18px; width: 18px; height: 18px; line-height: 18px; margin: 0 !important;"></span>
						<?php esc_html_e( 'Get Pro - $19/yr', 'hide-admin-menu' ); ?>
					</a>
				</div>
			</div>
		</div>
	</div>

	<script>
	function bhmOpenProModal(tab) {
		var modal = document.getElementById('bhm-pro-modal');
		if (modal) {
			modal.style.display = 'flex';
			bhmSwitchProTab(tab || 'reorder');
		}
	}
	function bhmCloseProModal() {
		var modal = document.getElementById('bhm-pro-modal');
		if (modal) {
			modal.style.display = 'none';
		}
	}
	function bhmSwitchProTab(tab) {
		var btnReorder = document.getElementById('bhm-tab-btn-reorder');
		var btnExport = document.getElementById('bhm-tab-btn-export');
		var contentReorder = document.getElementById('bhm-tab-content-reorder');
		var contentExport = document.getElementById('bhm-tab-content-export');
		if (!btnReorder || !btnExport || !contentReorder || !contentExport) return;

		if (tab === 'export') {
			btnExport.style.borderBottomColor = '#2271b1';
			btnExport.style.color = '#2271b1';
			btnReorder.style.borderBottomColor = 'transparent';
			btnReorder.style.color = '#50575e';
			contentExport.style.display = 'block';
			contentReorder.style.display = 'none';
		} else {
			btnReorder.style.borderBottomColor = '#2271b1';
			btnReorder.style.color = '#2271b1';
			btnExport.style.borderBottomColor = 'transparent';
			btnExport.style.color = '#50575e';
			contentReorder.style.display = 'block';
			contentExport.style.display = 'none';
		}
	}

	document.addEventListener('DOMContentLoaded', function() {
		// Close modal on escape or overlay click
		var modal = document.getElementById('bhm-pro-modal');
		if (modal) {
			modal.addEventListener('click', function(e) {
				if (e.target === modal) bhmCloseProModal();
			});
			document.addEventListener('keydown', function(e) {
				if (e.key === 'Escape') bhmCloseProModal();
			});
		}

		// Toggle inline Pro promos cleanly and persist preference via AJAX
		var promoToggle = document.getElementById('bhm-hide-promos-toggle');
		var wrap = document.getElementById('bhm-wrap');
		if (promoToggle && wrap) {
			promoToggle.addEventListener('change', function() {
				var hide = promoToggle.checked ? '1' : '0';
				wrap.classList.toggle('bhm-hide-promos', promoToggle.checked);
				if (typeof ajaxurl !== 'undefined') {
					var body = new URLSearchParams();
					body.append('action', 'bhm_toggle_promos');
					body.append('nonce', '<?php echo esc_js( $promos_nonce ); ?>');
					body.append('hide', hide);
					fetch(ajaxurl, {
						method: 'POST',
						credentials: 'same-origin',
						headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
						body: body.toString()
					});
				}
			});
		}
	});
	</script>
	<?php
}

/**
 * Render Export & Import Pro Preview Page.
 */
function bhm_render_export_import_preview() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'hide-admin-menu' ) );
	}
	$upgrade_url = function_exists( 'ham_fs' ) ? ham_fs()->get_upgrade_url() : 'https://freemius.com/';
	$img_url     = plugins_url( 'images/pro-export-import.png', __FILE__ );
	?>
	<div class="wrap bhm-wrap">
		<header class="bhm-header" style="margin-bottom: 22px;">
			<div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 15px;">
				<div>
					<h1 class="bhm-title" style="display: flex; align-items: center; gap: 8px;">
						<?php esc_html_e( 'Export & Import Settings', 'hide-admin-menu' ); ?>
						<span style="background: #2271b1; color: #fff; font-size: 11px; padding: 2px 8px; border-radius: 4px; font-weight: 700; text-transform: uppercase;">PRO Feature</span>
					</h1>
					<p class="bhm-subtitle">
						<?php esc_html_e( 'Backup your menu configuration or migrate hidden menus, custom reordering, and custom names between WordPress sites.', 'hide-admin-menu' ); ?>
					</p>
				</div>
				<div>
					<a href="<?php echo esc_url( $upgrade_url ); ?>" class="button button-primary button-large" style="display: inline-flex; align-items: center; gap: 8px; font-weight: 600; padding: 6px 18px; min-height: 40px;">
						<span class="dashicons dashicons-lock" style="font-size: 17px; width: 17px; height: 17px; line-height: 17px;"></span>
						<?php esc_html_e( 'Upgrade to Pro to Unlock - $19/yr', 'hide-admin-menu' ); ?>
					</a>
				</div>
			</div>
		</header>

		<div class="bhm-card" style="padding: 26px; border-left: 4px solid #2271b1; background: #fff; margin-bottom: 24px;">
			<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 24px; align-items: center;">
				<div>
					<h2 style="padding: 0 0 12px 0; border: none; font-size: 19px; color: #1d2327; margin: 0;">
						<?php esc_html_e( 'Why upgrade to Hide Admin Menu Pro?', 'hide-admin-menu' ); ?>
					</h2>
					<p style="color: #50575e; font-size: 14px; line-height: 1.6; margin: 0 0 16px 0;">
						<?php esc_html_e( 'Managing multiple client websites? The Pro version lets you export your exact dashboard menu layout into a single JSON file and import it onto any other site in seconds.', 'hide-admin-menu' ); ?>
					</p>
					<ul style="list-style: none; margin: 0 0 22px 0; padding: 0; font-size: 13.5px; line-height: 2;">
						<li><span class="dashicons dashicons-yes-alt" style="color: #00a32a; vertical-align: middle;"></span> <?php esc_html_e( 'Backup hidden sidebar & top bar items per role', 'hide-admin-menu' ); ?></li>
						<li><span class="dashicons dashicons-yes-alt" style="color: #00a32a; vertical-align: middle;"></span> <?php esc_html_e( 'Migrate custom drag & drop menu reordering sequence', 'hide-admin-menu' ); ?></li>
						<li><span class="dashicons dashicons-yes-alt" style="color: #00a32a; vertical-align: middle;"></span> <?php esc_html_e( 'Transfer all customized/renamed menu titles', 'hide-admin-menu' ); ?></li>
						<li><span class="dashicons dashicons-yes-alt" style="color: #00a32a; vertical-align: middle;"></span> <?php esc_html_e( 'Restore clean dashboards on new client installations instantly', 'hide-admin-menu' ); ?></li>
					</ul>
					<a href="<?php echo esc_url( $upgrade_url ); ?>" class="button button-primary button-large" style="display: inline-flex; align-items: center; gap: 8px; font-weight: 600; padding: 6px 20px; font-size: 14px;">
						<span class="dashicons dashicons-cart" style="font-size: 18px; width: 18px; height: 18px; line-height: 18px;"></span>
						<?php esc_html_e( 'Get Pro Now - $19/yr', 'hide-admin-menu' ); ?>
					</a>
				</div>
				<div style="text-align: center;">
					<div style="position: relative; display: inline-block; border-radius: 8px; overflow: hidden; box-shadow: 0 6px 20px rgba(0,0,0,0.12); border: 1px solid #dcdcde;">
						<a href="<?php echo esc_url( $img_url ); ?>" target="_blank" title="<?php esc_attr_e( 'Click to view full-resolution image', 'hide-admin-menu' ); ?>" style="display: block; cursor: zoom-in;">
							<img src="<?php echo esc_url( $img_url ); ?>" alt="Export and Import Pro Preview" style="max-width: 100%; height: auto; display: block; image-rendering: -webkit-optimize-contrast;">
						</a>
						<div style="position: absolute; top: 12px; right: 12px; background: rgba(34, 113, 177, 0.95); color: #fff; padding: 5px 12px; border-radius: 4px; font-size: 12px; font-weight: 600; box-shadow: 0 2px 4px rgba(0,0,0,0.2); pointer-events: none;">
							📸 Pro Interface
						</div>
					</div>
					<div style="margin-top: 8px;">
						<a href="<?php echo esc_url( $img_url ); ?>" target="_blank" class="button button-small" style="display: inline-flex; align-items: center; gap: 4px; color: #2271b1;">
							<span class="dashicons dashicons-external" style="font-size: 13px; width: 13px; height: 13px; line-height: 13px; margin: 0 !important;"></span>
							<?php esc_html_e( 'View 100% Full Resolution', 'hide-admin-menu' ); ?>
						</a>
					</div>
				</div>
			</div>
		</div>
	</div>
	<?php
}
