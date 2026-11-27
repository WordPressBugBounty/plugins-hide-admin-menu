<?php
/*
Plugin Name: Hide Admin Menu
Plugin URI: https://wordpress.org/plugins/hide-admin-menu/
Description: Hide sidebar and top admin bar menu items for each user role.
Version: 1.2.0
Author: Bhavin Thummar
Author URI: https://www.linkedin.com/in/bhavin-thummar
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: hide-admin-menu
Requires at least: 4.6
Requires PHP: 7.4
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( function_exists( 'ham_fs' ) ) {
    ham_fs()->set_basename( false, __FILE__ );
} else {
    // Create a helper function for easy SDK access.
    function ham_fs() {
        global $ham_fs;

        if ( ! isset( $ham_fs ) ) {
            // Include Freemius SDK.
            $fs_start = dirname( __FILE__ ) . '/freemius/start.php';
            if ( ! file_exists( $fs_start ) ) {
                $fs_start = dirname( __FILE__ ) . '/vendor/freemius/start.php';
            }
            require_once $fs_start;

            // Allow Freemius opt-in screen to appear on TasteWP / InstaWP sandbox sites too.
            add_filter( 'fs_playground_anonymous_mode_hide-admin-menu', '__return_false' );

            $ham_fs = fs_dynamic_init( array(
                'id'                  => '46418',
                'slug'                => 'hide-admin-menu',
                'type'                => 'plugin',
                'public_key'          => 'pk_eb5adf4df525899a69334a84faece',
                'is_premium'          => false,
                'has_premium_version' => true,
                'has_addons'          => false,
                'has_paid_plans'      => true,
                'is_org_compliant'    => true,
                'menu'                => array(
                    'slug'           => 'hide-admin-menu',
                    'support'        => false,
                ),
            ) );
        }

        return $ham_fs;
    }

    // Init Freemius.
    ham_fs();

    // Prevent residual whitelabel flag from previous Pro tests from blocking pricing/upgrade pages.
    if ( ! ham_fs()->is_paying() && true === ham_fs()->get_storage()->is_whitelabeled ) {
        ham_fs()->get_storage()->is_whitelabeled = false;
    }

    // Signal that SDK was initiated.
    do_action( 'ham_fs_loaded' );
}


define( 'BHM_VERSION', '1.2.0' );

/**
 * Create default options on activation.
 */
function bhm_activate() {
	add_option( 'hide_menu_bh_plugin', '' );
	add_option( 'hide_sub_menu_bh_plugin', '' );
	add_option( 'hide_top_menu_bh_plugin', '' );
	add_option( 'menu_order_bh_plugin', '' );
}
register_activation_hook( __FILE__, 'bhm_activate' );

/**
 * Read a stored option that holds a JSON array keyed by role.
 */
function bhm_read_option( $name ) {
	$raw = get_option( $name, '' );
	if ( ! is_string( $raw ) || '' === $raw || 'null' === $raw ) {
		return array();
	}
	$data = json_decode( $raw, true );
	return is_array( $data ) ? $data : array();
}

/**
 * Roles of the currently logged-in user.
 */
function bhm_current_user_roles() {
	$user = wp_get_current_user();
	return is_array( $user->roles ) ? $user->roles : array();
}

/**
 * Settings page registration.
 */
function bhm_register_menu_page() {
	add_menu_page(
		__( 'Hide Menu', 'hide-admin-menu' ),
		__( 'Hide Menu', 'hide-admin-menu' ),
		'manage_options',
		'hide-admin-menu',
		'bhm_get_menu_list',
		'dashicons-hidden'
	);

	add_submenu_page(
		'hide-admin-menu',
		__( 'Export & Import (Pro)', 'hide-admin-menu' ),
		__( 'Export & Import <span style="background: #2271b1; color: #fff; font-size: 9px; padding: 1px 5px; border-radius: 3px; font-weight: 600; vertical-align: middle; margin-left: 3px;">PRO</span>', 'hide-admin-menu' ),
		'manage_options',
		'hide-admin-menu-export-import',
		'bhm_render_export_import_preview'
	);
}
add_action( 'admin_menu', 'bhm_register_menu_page' );

/**
 * Store the full menu list before anything is hidden, so the settings page can show every item.
 */
function bhm_capture_side_menus() {
	global $menu, $submenu, $bhm_session;
	$bhm_session['side']     = $menu;
	$bhm_session['side_sub'] = $submenu;
}
add_action( 'admin_menu', 'bhm_capture_side_menus', 9998 );

/**
 * Hide sidebar menus for the current user's roles.
 */
function bhm_hide_side_menus() {
	global $submenu;
	$roles = bhm_current_user_roles();

	$hidden = bhm_read_option( 'hide_menu_bh_plugin' );
	foreach ( $roles as $role ) {
		if ( empty( $hidden[ $role ] ) || ! is_array( $hidden[ $role ] ) ) {
			continue;
		}
		foreach ( $hidden[ $role ] as $slug ) {
			remove_menu_page( $slug );
		}
	}

	$hidden_sub = bhm_read_option( 'hide_sub_menu_bh_plugin' );
	foreach ( $roles as $role ) {
		if ( empty( $hidden_sub[ $role ] ) || ! is_array( $hidden_sub[ $role ] ) ) {
			continue;
		}
		foreach ( $hidden_sub[ $role ] as $pair ) {
			$parts = explode( '__con__', $pair, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			list( $parent, $child ) = $parts;

			// Special case: the Customize link is stored at a fixed index in the Appearance submenu.
			if ( 'themes.php' === $parent && 'customize.php' === wp_parse_url( $child, PHP_URL_PATH ) ) {
				unset( $submenu['themes.php'][6] );
			}
			remove_submenu_page( $parent, $child );
		}
	}
}
add_action( 'admin_menu', 'bhm_hide_side_menus', 9999 );

/**
 * Store the top bar nodes before anything is removed.
 */
function bhm_capture_top_menus( $wp_admin_bar ) {
	global $bhm_session;
	$bhm_session['top'] = $wp_admin_bar->get_nodes();
}
add_action( 'admin_bar_menu', 'bhm_capture_top_menus', 9998 );

/**
 * Hide top bar items for the current user's roles.
 */
function bhm_hide_top_menus( $wp_admin_bar ) {
	$hidden = bhm_read_option( 'hide_top_menu_bh_plugin' );
	foreach ( bhm_current_user_roles() as $role ) {
		if ( empty( $hidden[ $role ] ) || ! is_array( $hidden[ $role ] ) ) {
			continue;
		}
		foreach ( $hidden[ $role ] as $node_id ) {
			$wp_admin_bar->remove_node( $node_id );
		}
	}
}
add_action( 'admin_bar_menu', 'bhm_hide_top_menus', 9999 );

/**
 * Footer text on the settings page only.
 */
function bhm_admin_footer_text( $text ) {
	$screen = get_current_screen();
	if ( $screen && false !== strpos( $screen->id, 'hide-admin-menu' ) ) {
		return sprintf(
			/* translators: %s: plugin name in bold */
			__( 'If you like %s please leave us a rating. A huge thanks in advance!', 'hide-admin-menu' ),
			'<strong>Hide Admin Menu</strong>'
		);
	}
	return $text;
}
add_filter( 'admin_footer_text', 'bhm_admin_footer_text', 1 );

/**
 * Beautify Freemius Pricing & Checkout Page.
 */
function bhm_beautify_freemius_pricing_page() {
	if ( ! isset( $_GET['page'] ) || 'hide-admin-menu-pricing' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
		return;
	}
	?>
	<style id="bhm-pricing-beautify">
	#fs_pricing {
		max-width: 1080px;
		margin: 20px auto 40px auto;
	}
	#fs_pricing .fs-plugin-title-and-logo {
		background: #ffffff !important;
		border: 1px solid #e2e4e7 !important;
		border-radius: 12px !important;
		padding: 16px 24px !important;
		box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04) !important;
		margin-bottom: 24px !important;
	}
	#fs_pricing .fs-packages {
		display: flex !important;
		gap: 20px !important;
		align-items: stretch !important;
		justify-content: center !important;
		margin: 20px 0 !important;
	}
	#fs_pricing .fs-package-option {
		flex: 1 1 0 !important;
		background: #ffffff !important;
		border: 1px solid #dcdcde !important;
		border-radius: 14px !important;
		padding: 24px 20px 28px 20px !important;
		box-shadow: 0 4px 16px rgba(0, 0, 0, 0.05) !important;
		transition: transform 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease !important;
		position: relative !important;
		display: flex !important;
		flex-direction: column !important;
		justify-content: space-between !important;
	}
	#fs_pricing .fs-package-option:hover {
		transform: translateY(-6px) !important;
		box-shadow: 0 14px 32px rgba(0, 0, 0, 0.12) !important;
		border-color: #2271b1 !important;
	}
	#fs_pricing .fs-package-option:nth-child(2) {
		border: 2px solid #2271b1 !important;
		box-shadow: 0 8px 28px rgba(34, 113, 177, 0.16) !important;
		background: linear-gradient(180deg, #fbfdff 0%, #ffffff 100%) !important;
		transform: scale(1.02);
	}
	#fs_pricing .fs-package-option:nth-child(2):hover {
		transform: scale(1.02) translateY(-6px) !important;
		box-shadow: 0 16px 36px rgba(34, 113, 177, 0.24) !important;
	}
	#fs_pricing .fs-package-option:nth-child(2)::before {
		content: "★ MOST POPULAR";
		position: absolute;
		top: -13px;
		left: 50%;
		transform: translateX(-50%);
		background: linear-gradient(135deg, #2271b1, #135e96);
		color: #ffffff;
		font-size: 11px;
		font-weight: 700;
		letter-spacing: 0.8px;
		padding: 3px 14px;
		border-radius: 20px;
		box-shadow: 0 2px 6px rgba(34, 113, 177, 0.35);
		text-transform: uppercase;
	}
	#fs_pricing .fs-plan-title {
		font-size: 16px !important;
		font-weight: 700 !important;
		color: #1d2327 !important;
		letter-spacing: 0.6px !important;
		text-transform: uppercase !important;
		text-align: center !important;
		margin-bottom: 12px !important;
		padding-bottom: 10px !important;
		border-bottom: 1px solid #f0f0f1 !important;
	}
	#fs_pricing .fs-selected-pricing-amount {
		display: flex !important;
		align-items: baseline !important;
		justify-content: center !important;
		margin: 14px 0 6px 0 !important;
	}
	#fs_pricing .fs-currency-symbol {
		font-size: 26px !important;
		font-weight: 700 !important;
		color: #1d2327 !important;
		margin-right: 2px !important;
	}
	#fs_pricing .fs-selected-pricing-amount-integer {
		font-size: 46px !important;
		font-weight: 800 !important;
		color: #1d2327 !important;
		line-height: 1 !important;
	}
	#fs_pricing .fs-selected-pricing-amount-fraction {
		font-size: 20px !important;
		font-weight: 700 !important;
		color: #50575e !important;
	}
	#fs_pricing .fs-selected-pricing-amount-cycle {
		font-size: 14px !important;
		font-weight: 500 !important;
		color: #646970 !important;
		margin-left: 4px !important;
	}
	#fs_pricing .fs-selected-pricing-cycle {
		font-size: 11.5px !important;
		font-weight: 600 !important;
		color: #2271b1 !important;
		text-transform: uppercase !important;
		letter-spacing: 0.6px !important;
		text-align: center !important;
		background: #f0f6fc;
		display: inline-block;
		margin: 0 auto 14px auto;
		padding: 3px 10px;
		border-radius: 12px;
	}
	#fs_pricing .fs-support-and-main-features,
	#fs_pricing .fs-plan-support {
		background: #f8f9fa !important;
		border: 1px solid #f0f0f1 !important;
		border-radius: 8px !important;
		padding: 12px 14px !important;
		margin: 14px 0 !important;
		font-size: 13.5px !important;
		color: #3c434a !important;
		text-align: center !important;
		line-height: 1.5 !important;
	}
	#fs_pricing .fs-upgrade-button,
	#fs_pricing button.fs-upgrade-button,
	#fs_pricing .fs-button.fs-upgrade-button {
		background: linear-gradient(180deg, #2271b1 0%, #135e96 100%) !important;
		color: #ffffff !important;
		border: none !important;
		border-radius: 7px !important;
		padding: 13px 20px !important;
		font-size: 14px !important;
		font-weight: 700 !important;
		letter-spacing: 0.6px !important;
		text-transform: uppercase !important;
		box-shadow: 0 4px 12px rgba(34, 113, 177, 0.35) !important;
		width: 100% !important;
		cursor: pointer !important;
		transition: all 0.2s ease-in-out !important;
		display: inline-flex !important;
		align-items: center !important;
		justify-content: center !important;
		margin-top: 10px !important;
	}
	#fs_pricing .fs-upgrade-button:hover,
	#fs_pricing button.fs-upgrade-button:hover,
	#fs_pricing .fs-button.fs-upgrade-button:hover {
		background: linear-gradient(180deg, #135e96 0%, #0a4b78 100%) !important;
		box-shadow: 0 6px 18px rgba(34, 113, 177, 0.5) !important;
		transform: translateY(-2px) !important;
		color: #ffffff !important;
	}
	#fs_pricing .fs-package-option:nth-child(2) .fs-upgrade-button {
		background: linear-gradient(180deg, #008a20 0%, #007017 100%) !important;
		box-shadow: 0 4px 14px rgba(0, 138, 32, 0.4) !important;
	}
	#fs_pricing .fs-package-option:nth-child(2) .fs-upgrade-button:hover {
		background: linear-gradient(180deg, #007017 0%, #005c12 100%) !important;
		box-shadow: 0 6px 20px rgba(0, 138, 32, 0.55) !important;
	}
	#fs_pricing .fs-badges {
		margin-top: 30px !important;
		padding-top: 20px !important;
		border-top: 1px solid #e2e4e7 !important;
	}
	</style>
	<?php
}
add_action( 'admin_head', 'bhm_beautify_freemius_pricing_page', 999 );

require_once plugin_dir_path( __FILE__ ) . 'menu-list.php';
