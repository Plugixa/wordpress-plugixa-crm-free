<?php

/**
 * Plugin Name: Plugixa CRM
 * Plugin URI: https://www.plugixa.com/plugins/plugixa-crm
 * Description: A modular enterprise CRM for WordPress — accounts, contacts, leads, opportunities, activities and calendar, with a React admin application.
 * Version: 1.0.3
 * Author: Plugixa
 * Author URI: https://plugixa.com
 * License: GPL-2.0
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: plugixa-crm
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 8.2
 *
 * @package   PlugixaCrm
 * @copyright 2026 Plugixa (https://plugixa.com)
 *
 * LICENCE IS GPL-2.0 RATHER THAN GPL-2.0+, AND THE REASON IS LOAD-BEARING AGAIN. It is pinned to
 * GPL-2.0-only because the plugin bundles mpdf/mpdf, which upstream licenses as "GPL-2.0-only" —
 * and a GPL-2.0-only component means the combined work can only be conveyed under GPL-2.0 exactly,
 * so claiming "+" would claim a relicensing right we do not hold.
 *
 * For one release the constraint was gone: mPDF left with the commerce features in 3.2.0, and this
 * note said so while recording that the pin was being kept anyway, because PDF templates were on
 * the roadmap and would bring it straight back. They landed in 3.10.0 and it did. The pin was never
 * changed, so nothing had to be undone — which is the argument for not relicensing opportunistically
 * in the first place.
 *
 */
declare (strict_types = 1);
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
define( 'PLUGIXA_CRM_VERSION', '1.0.3' );
define( 'PLUGIXA_CRM_PATH', plugin_dir_path( __FILE__ ) );
define( 'PLUGIXA_CRM_URL', plugin_dir_url( __FILE__ ) );
define( 'PLUGIXA_CRM_BASENAME', plugin_basename( __FILE__ ) );
/**
 * Core Composer autoloader: the Freemius SDK plus the PSR-4 root
 * `PlugixaCrm\` => includes/.
 */
$plugixa_crm_autoload = PLUGIXA_CRM_PATH . 'vendor/autoload.php';
if ( !file_exists( $plugixa_crm_autoload ) ) {
    add_action( 'admin_notices', static function () : void {
        echo '<div class="notice notice-error"><p>';
        esc_html_e( 'Plugixa CRM: dependencies are missing. Run "composer install" in the plugin directory.', 'plugixa-crm' );
        echo '</p></div>';
    } );
    return;
}
require_once $plugixa_crm_autoload;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Freemius mandates this helper/global naming.
if ( !function_exists( 'plugixa_crm_fs' ) ) {
    /**
     * Freemius SDK accessor.
     *
     * @return Freemius
     */
    function plugixa_crm_fs() {
        global $plugixa_crm_fs;
        if ( !isset( $plugixa_crm_fs ) ) {
            require_once PLUGIXA_CRM_PATH . 'vendor/freemius/wordpress-sdk/start.php';
            $plugixa_crm_fs = fs_dynamic_init( array(
                'id'               => '32650',
                'slug'             => 'plugixa-crm',
                'type'             => 'plugin',
                'public_key'       => 'pk_4ca47050bd5283dc325fe26665a13',
                'is_premium'       => false,
                'premium_suffix'   => 'Pro',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'menu'             => array(
                    'slug'    => 'plugixa-crm',
                    'support' => false,
                ),
                'is_live'          => true,
            ) );
            // No trial is offered: no trial banner, trial menu item or trial call to action.
            $plugixa_crm_fs->add_filter( 'show_trial', '__return_false' );
        }
        return $plugixa_crm_fs;
    }

    plugixa_crm_fs();
    do_action( 'plugixa_crm_fs_loaded' );
}
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
register_activation_hook( __FILE__, array(\PlugixaCrm\Core\Activator::class, 'activate') );
register_deactivation_hook( __FILE__, array(\PlugixaCrm\Core\Deactivator::class, 'deactivate') );
/**
 * Freemius ships its own uninstall.php and forbids the plugin from bundling one,
 * so cleanup is registered through the SDK instead of a root uninstall.php.
 */
plugixa_crm_fs()->add_action( 'after_uninstall', static function () : void {
    \PlugixaCrm\Core\Uninstaller::uninstall();
} );
add_action( 'plugins_loaded', static function () : void {
    \PlugixaCrm\Core\Plugin::instance()->boot();
} );