<?php
/**
 * Main Plugin Orchestrator
 *
 * Singleton class that wires together admin interface, ajax handlers, and filters.
 *
 * @package Smart_CPT_Importer
 */

if (!defined('ABSPATH')) {
    exit;
}

class Smart_CPT_Importer_Plugin {

    /**
     * Singleton instance
     *
     * @var Smart_CPT_Importer_Plugin|null
     */
    private static $instance = null;

    /**
     * Admin UI instance
     *
     * @var Smart_CPT_Admin
     */
    public $admin;

    /**
     * AJAX Handler instance
     *
     * @var Smart_CPT_Ajax_Handler
     */
    public $ajax;

    /**
     * Get singleton instance
     *
     * @return Smart_CPT_Importer_Plugin
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        $this->init_components();
        $this->register_hooks();
    }

    /**
     * Initialize sub-components
     */
    private function init_components() {
        $this->admin = new Smart_CPT_Admin();
        $this->ajax  = new Smart_CPT_Ajax_Handler();
    }

    /**
     * Register global filters and actions
     */
    private function register_hooks() {
        add_filter('plugin_action_links_' . SMART_CPT_IMPORTER_BASENAME, [$this, 'add_plugin_action_links']);
    }

    /**
     * Add quick link to plugin listing in WP Admin
     *
     * @param array $links
     * @return array
     */
    public function add_plugin_action_links($links) {
        $import_link = '<a href="' . esc_url(admin_url('admin.php?page=smart-cpt-importer')) . '">' . __('Import CSV', 'smart-cpt-importer') . '</a>';
        array_unshift($links, $import_link);
        return $links;
    }
}
