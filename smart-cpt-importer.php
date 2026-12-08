<?php
/**
 * Plugin Name:       Smart CPT & JetEngine CSV Importer
 * Plugin URI:        https://www.linkedin.com/in/akash-wpexpert
 * Description:       Universal, modular batch CSV importer for Custom Post Types, JetEngine meta & repeater fields, taxonomies, and local media sideloading.
 * Version:           2.1.0
 * Author:            Abu Abdullah Akash
 * Author URI:        https://www.linkedin.com/in/akash-wpexpert
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       smart-cpt-importer
 * Domain Path:       /languages
 * Requires at least: 5.8
 * Tested up to:      7.1
 * Requires PHP:      7.4
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

// Define Plugin Constants
define('SMART_CPT_IMPORTER_VERSION', '2.1.0');
define('SMART_CPT_IMPORTER_PATH', plugin_dir_path(__FILE__));
define('SMART_CPT_IMPORTER_URL', plugin_dir_url(__FILE__));
define('SMART_CPT_IMPORTER_BASENAME', plugin_basename(__FILE__));

// Require Core Modules
require_once SMART_CPT_IMPORTER_PATH . 'includes/class-media-handler.php';
require_once SMART_CPT_IMPORTER_PATH . 'includes/class-jetengine-handler.php';
require_once SMART_CPT_IMPORTER_PATH . 'includes/class-importer.php';
require_once SMART_CPT_IMPORTER_PATH . 'includes/class-admin.php';
require_once SMART_CPT_IMPORTER_PATH . 'includes/class-ajax-handler.php';
require_once SMART_CPT_IMPORTER_PATH . 'includes/class-plugin.php';

/**
 * Initialize the plugin
 */
function smart_cpt_importer_init() {
    Smart_CPT_Importer_Plugin::get_instance();
}
add_action('plugins_loaded', 'smart_cpt_importer_init');

/**
 * Activation Hook - Create protected CSV staging directory.
 */
function smart_cpt_importer_activate() {
    $upload_dir = wp_upload_dir();
    if (!empty($upload_dir['error']) || empty($upload_dir['basedir'])) {
        return;
    }

    $import_dir = trailingslashit($upload_dir['basedir']) . 'smart-cpt-imports';
    if (!is_dir($import_dir) && !wp_mkdir_p($import_dir)) {
        return;
    }

    if (!file_exists($import_dir . '/index.html')) {
        file_put_contents($import_dir . '/index.html', '');
    }
    if (!file_exists($import_dir . '/.htaccess')) {
        $htaccess = "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n";
        file_put_contents($import_dir . '/.htaccess', $htaccess);
    }
}
register_activation_hook(__FILE__, 'smart_cpt_importer_activate');
