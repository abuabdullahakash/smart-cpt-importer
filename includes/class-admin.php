<?php
/**
 * Admin UI & Menu Management
 *
 * Renders the modern plugin dashboard and enqueues administrative assets.
 *
 * @package Smart_CPT_Importer
 */

if (!defined('ABSPATH')) {
    exit;
}

class Smart_CPT_Admin {

    /**
     * Constructor
     *
     * @param bool $register_hooks Whether to register admin hooks on instantiation.
     */
    public function __construct($register_hooks = true) {
        if ($register_hooks) {
            add_action('admin_menu', [$this, 'register_admin_menu']);
            add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        }
    }

    /**
     * Register Admin Menu Page
     */
    public function register_admin_menu() {
        add_menu_page(
            __('CSV Importer', 'smart-cpt-importer'),
            __('CSV Importer', 'smart-cpt-importer'),
            'manage_options',
            'smart-cpt-importer',
            [$this, 'render_admin_page'],
            'dashicons-database-import',
            28
        );
    }

    /**
     * Enqueue Admin Styles and Scripts
     *
     * @param string $hook
     */
    public function enqueue_assets($hook) {
        if ($hook !== 'toplevel_page_smart-cpt-importer') {
            return;
        }

        $css_file = SMART_CPT_IMPORTER_PATH . 'assets/css/admin.css';
        $css_ver  = file_exists($css_file) ? filemtime($css_file) : SMART_CPT_IMPORTER_VERSION;

        $js_file  = SMART_CPT_IMPORTER_PATH . 'assets/js/admin.js';
        $js_ver   = file_exists($js_file) ? filemtime($js_file) : SMART_CPT_IMPORTER_VERSION;

        wp_enqueue_style(
            'smart-cpt-admin-css',
            SMART_CPT_IMPORTER_URL . 'assets/css/admin.css',
            [],
            $css_ver
        );

        wp_enqueue_script(
            'smart-cpt-admin-js',
            SMART_CPT_IMPORTER_URL . 'assets/js/admin.js',
            ['jquery'],
            $js_ver,
            true
        );

        wp_localize_script('smart-cpt-admin-js', 'smartCptImporter', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('smart_cpt_importer_nonce'),
            'strings'  => [
                'uploading'    => __('Uploading & analyzing CSV file...', 'smart-cpt-importer'),
                'analyzed'     => __('CSV analyzed! Review field mappings below.', 'smart-cpt-importer'),
                'importing'    => __('Importing records in batches...', 'smart-cpt-importer'),
                'completed'    => __('Import process completed!', 'smart-cpt-importer'),
                'stopped'      => __('Import stopped by user.', 'smart-cpt-importer'),
                'error'        => __('An unexpected error occurred.', 'smart-cpt-importer'),
                'confirm_stop' => __('Are you sure you want to pause/cancel the import?', 'smart-cpt-importer'),
            ]
        ]);
    }

    /**
     * Get registered post types for the dropdown (strictly dynamic)
     *
     * @return array
     */
    public function get_selectable_post_types() {
        $post_types = get_post_types(['show_ui' => true], 'objects');

        $excluded = [
            'attachment',
            'revision',
            'nav_menu_item',
            'custom_css',
            'customize_changeset',
            'oembed_cache',
            'user_request',
            'wp_block',
            'wp_template',
            'wp_template_part',
            'wp_navigation',
            'elementor_library',
            'e-floating-buttons',
            'elementor_font',
            'elementor_icons',
            'elementor_snippet',
            'acf-taxonomy',
            'acf-post-type',
            'acf-field-group',
            'jet-engine',
            'jet-cpt',
            'jet-smart-filters',
            'jet-engine-booking',
        ];

        $filtered = [];

        foreach ($post_types as $pt) {
            if (!in_array($pt->name, $excluded, true)) {
                $display_label = !empty($pt->labels->name) ? $pt->labels->name : $pt->labels->singular_name;
                $filtered[$pt->name] = $display_label . ' (' . $pt->name . ')';
            }
        }

        return $filtered;
    }

    /**
     * Discover registered slugs, meta fields, and repeaters for a given post type
     *
     * @param string $post_type
     * @return array
     */
    public function get_post_type_schema($post_type) {
        global $wpdb;

        $schema = [
            'post_type' => $post_type,
            'core' => [
                [
                    'slug'        => 'post_title',
                    'label'       => __('Post Title / Name', 'smart-cpt-importer'),
                    'type'        => 'text',
                    'required'    => true,
                    'description' => __('Main title of the post.', 'smart-cpt-importer')
                ],
                [
                    'slug'        => 'post_name',
                    'label'       => __('Post Slug', 'smart-cpt-importer'),
                    'type'        => 'text',
                    'required'    => false,
                    'description' => __('URL slug (recommended for clean updates & avoiding duplicates).', 'smart-cpt-importer')
                ],
                [
                    'slug'        => 'post_content',
                    'label'       => __('Post Content / Description', 'smart-cpt-importer'),
                    'type'        => 'editor',
                    'required'    => false,
                    'description' => __('Main body content or overview.', 'smart-cpt-importer')
                ],
                [
                    'slug'        => 'post_excerpt',
                    'label'       => __('Post Excerpt', 'smart-cpt-importer'),
                    'type'        => 'text',
                    'required'    => false,
                    'description' => __('Short summary excerpt.', 'smart-cpt-importer')
                ],
                [
                    'slug'        => 'featured_image',
                    'label'       => __('Featured Image', 'smart-cpt-importer'),
                    'type'        => 'media',
                    'required'    => false,
                    'description' => __('Main thumbnail image attached to WordPress Media Library.', 'smart-cpt-importer')
                ],
                [
                    'slug'        => 'post_date',
                    'label'       => __('Publish Date', 'smart-cpt-importer'),
                    'type'        => 'text',
                    'required'    => false,
                    'description' => __('Optional publish date (YYYY-MM-DD HH:MM:SS).', 'smart-cpt-importer')
                ],
                [
                    'slug'        => 'post_status',
                    'label'       => __('Post Status', 'smart-cpt-importer'),
                    'type'        => 'status',
                    'required'    => false,
                    'description' => __('e.g. publish, draft.', 'smart-cpt-importer')
                ]
            ],
            'meta'      => [],
            'repeaters' => []
        ];

        $found_meta_slugs = [];

        // 1. Inspect JetEngine CPT Table if present
        $jet_cpt_table = $wpdb->prefix . 'jet_post_types';
        $has_jet_cpt = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $jet_cpt_table));
        if ($has_jet_cpt) {
            $cpt_table_escaped = esc_sql($jet_cpt_table);
            $cpt_row = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$cpt_table_escaped}` WHERE slug = %s LIMIT 1", $post_type));
            if ($cpt_row && !empty($cpt_row->meta_fields)) {
                $fields = maybe_unserialize($cpt_row->meta_fields);
                if (!is_array($fields)) {
                    $fields = json_decode($cpt_row->meta_fields, true);
                }
                if (is_array($fields)) {
                    foreach ($fields as $f) {
                        $slug = $f['name'] ?? '';
                        $title = $f['title'] ?? $slug;
                        $type = $f['type'] ?? 'text';
                        if (empty($slug)) continue;

                        if ($type === 'repeater') {
                            $sub_fields = [];
                            if (!empty($f['repeater-fields']) && is_array($f['repeater-fields'])) {
                                foreach ($f['repeater-fields'] as $sub) {
                                    $sub_fields[] = [
                                        'slug'  => $sub['name'] ?? '',
                                        'label' => $sub['title'] ?? ($sub['name'] ?? '')
                                    ];
                                }
                            }
                            $schema['repeaters'][] = [
                                'slug'       => $slug,
                                'label'      => $title,
                                'sub_fields' => $sub_fields
                            ];
                        } else {
                            $schema['meta'][] = [
                                'slug'  => $slug,
                                'label' => $title,
                                'type'  => $type
                            ];
                        }
                        $found_meta_slugs[] = $slug;
                    }
                }
            }
        }

        // 2. Inspect JetEngine Meta Boxes if present
        $jet_meta_table = $wpdb->prefix . 'jet_post_types_meta';
        $has_jet_meta = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $jet_meta_table));
        if ($has_jet_meta) {
            $meta_table_escaped = esc_sql($jet_meta_table);
            $meta_boxes = $wpdb->get_results("SELECT * FROM `{$meta_table_escaped}`");
            if (!empty($meta_boxes)) {
                foreach ($meta_boxes as $box) {
                    $args = maybe_unserialize($box->args);
                    if (!is_array($args)) {
                        $args = json_decode((string) $box->args, true);
                    }
                    if (!is_array($args)) {
                        continue;
                    }
                    $allowed = isset($args['allowed_post_type']) ? (array) $args['allowed_post_type'] : [];
                    if (in_array($post_type, $allowed, true) && !empty($box->meta_fields)) {
                        $fields = maybe_unserialize($box->meta_fields);
                        if (is_array($fields)) {
                            foreach ($fields as $f) {
                                $slug = $f['name'] ?? '';
                                if (empty($slug) || in_array($slug, $found_meta_slugs, true)) continue;

                                $title = $f['title'] ?? $slug;
                                $type = $f['type'] ?? 'text';

                                if ($type === 'repeater') {
                                    $sub_fields = [];
                                    if (!empty($f['repeater-fields']) && is_array($f['repeater-fields'])) {
                                        foreach ($f['repeater-fields'] as $sub) {
                                            $sub_fields[] = [
                                                'slug'  => $sub['name'] ?? '',
                                                'label' => $sub['title'] ?? ($sub['name'] ?? '')
                                            ];
                                        }
                                    }
                                    $schema['repeaters'][] = [
                                        'slug'       => $slug,
                                        'label'      => $title,
                                        'sub_fields' => $sub_fields
                                    ];
                                } else {
                                    $schema['meta'][] = [
                                        'slug'  => $slug,
                                        'label' => $title,
                                        'type'  => $type
                                    ];
                                }
                                $found_meta_slugs[] = $slug;
                            }
                        }
                    }
                }
            }
        }

        // 3. Inspect existing post meta keys in database for this post type
        $existing_meta = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT pm.meta_key 
             FROM {$wpdb->postmeta} pm 
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id 
             WHERE p.post_type = %s 
               AND pm.meta_key NOT LIKE %s 
             LIMIT 50",
            $post_type,
            $wpdb->esc_like('_') . '%'
        ));

        if (!empty($existing_meta)) {
            foreach ($existing_meta as $mk) {
                // Skip auto-generated _url helper meta keys (e.g. featured_image_listing_card_url)
                if (substr($mk, -4) === '_url' && in_array(substr($mk, 0, -4), $found_meta_slugs, true)) {
                    continue;
                }
                if (!in_array($mk, $found_meta_slugs, true)) {
                    $schema['meta'][] = [
                        'slug'  => $mk,
                        'label' => ucwords(str_replace(['_', '-'], ' ', $mk)),
                        'type'  => 'text'
                    ];
                    $found_meta_slugs[] = $mk;
                }
            }
        }

        // 4. Taxonomies registered for this post type with terms
        $schema['taxonomies'] = [];
        $taxonomies = get_object_taxonomies($post_type, 'objects');
        foreach ($taxonomies as $tax) {
            if ($tax->public || $tax->show_ui) {
                $terms = get_terms([
                    'taxonomy'   => $tax->name,
                    'hide_empty' => false,
                ]);
                $term_list = [];
                if (!is_wp_error($terms)) {
                    foreach ($terms as $t) {
                        $term_list[] = [
                            'id'   => $t->term_id,
                            'name' => $t->name,
                            'slug' => $t->slug
                        ];
                    }
                }
                $tax_label = !empty($tax->labels->name) ? $tax->labels->name : $tax->labels->singular_name;
                $schema['taxonomies'][] = [
                    'slug'       => $tax->name,
                    'label'      => $tax_label,
                    'terms'      => $term_list
                ];

                if (!in_array($tax->name, $found_meta_slugs, true)) {
                    $schema['meta'][] = [
                        'slug'  => $tax->name,
                        'label' => $tax_label . ' (Taxonomy)',
                        'type'  => 'taxonomy'
                    ];
                    $found_meta_slugs[] = $tax->name;
                }
            }
        }

        return $schema;
    }

    /**
     * Render the Admin Page UI
     */
    public function render_admin_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'smart-cpt-importer'));
        }

        $post_types = $this->get_selectable_post_types();
        $default_selected = key($post_types) ?: 'post';
        foreach ($post_types as $pt_slug => $pt_label) {
            if (!in_array($pt_slug, ['post', 'page'], true)) {
                $default_selected = $pt_slug;
                break;
            }
        }
        ?>
        <div class="wrap smart-cpt-wrap">
            <!-- Modern Header -->
            <div class="smart-cpt-header">
                <div class="header-titles">
                    <h1>
                        <span class="dashicons dashicons-database-import"></span>
                        <?php esc_html_e('Smart CPT & JetEngine CSV Importer', 'smart-cpt-importer'); ?>
                        <span class="badge-v"><?php echo esc_html(SMART_CPT_IMPORTER_VERSION); ?></span>
                    </h1>
                    <p class="subtitle"><?php esc_html_e('Visual Drag & Drop field mapping, JetEngine repeater grouping, and async media sideloading.', 'smart-cpt-importer'); ?></p>
                </div>
            </div>

            <!-- Top Row: Step 1 (Upload & Post Type Selection) -->
            <div class="smart-card step-card">
                <div class="card-header">
                    <h2><span class="step-num">1</span> <?php esc_html_e('Upload CSV & Select Post Type', 'smart-cpt-importer'); ?></h2>
                </div>
                <div class="card-body">
                    <div class="upload-top-grid">
                        <!-- Dropzone -->
                        <div class="drop-zone" id="csv-drop-zone">
                            <span class="dashicons dashicons-upload icon"></span>
                            <p class="drop-text"><?php esc_html_e('Drag and drop your CSV file here, or', 'smart-cpt-importer'); ?></p>
                            <label class="button button-secondary browse-btn">
                                <?php esc_html_e('Browse File', 'smart-cpt-importer'); ?>
                                <input type="file" id="csv-file-input" accept=".csv" style="display:none;">
                            </label>
                            <span class="file-name" id="selected-file-name"></span>
                        </div>

                        <!-- Post Type & Global Options -->
                        <div class="upload-options-box">
                            <div class="form-group">
                                <label for="target-post-type">
                                    <strong><?php esc_html_e('Target Custom Post Type:', 'smart-cpt-importer'); ?></strong>
                                    <span class="tooltip-hint"><?php esc_html_e('(Dynamically loaded from your site)', 'smart-cpt-importer'); ?></span>
                                </label>
                                <select id="target-post-type" class="widefat">
                                    <?php foreach ($post_types as $slug => $label) : ?>
                                        <option value="<?php echo esc_attr($slug); ?>" <?php selected($slug, $default_selected); ?>>
                                            <?php echo esc_html($label); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="form-row-dual">
                                <div class="form-group">
                                    <label for="target-post-status"><strong><?php esc_html_e('Post Status:', 'smart-cpt-importer'); ?></strong></label>
                                    <select id="target-post-status" class="widefat">
                                        <option value="publish" selected><?php esc_html_e('Published', 'smart-cpt-importer'); ?></option>
                                        <option value="draft"><?php esc_html_e('Draft', 'smart-cpt-importer'); ?></option>
                                        <option value="pending"><?php esc_html_e('Pending Review', 'smart-cpt-importer'); ?></option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="duplicate-mode"><strong><?php esc_html_e('Duplicate Posts:', 'smart-cpt-importer'); ?></strong></label>
                                    <select id="duplicate-mode" class="widefat">
                                        <option value="update" selected><?php esc_html_e('Update existing', 'smart-cpt-importer'); ?></option>
                                        <option value="skip"><?php esc_html_e('Skip duplicates', 'smart-cpt-importer'); ?></option>
                                        <option value="create"><?php esc_html_e('Always create new', 'smart-cpt-importer'); ?></option>
                                    </select>
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="batch-size"><strong><?php esc_html_e('Batch Size (AJAX Chunking):', 'smart-cpt-importer'); ?></strong></label>
                                <select id="batch-size" class="widefat">
                                    <option value="1"><?php esc_html_e('1 record / request (Best for large PDFs)', 'smart-cpt-importer'); ?></option>
                                    <option value="2"><?php esc_html_e('2 records / request', 'smart-cpt-importer'); ?></option>
                                    <option value="3" selected><?php esc_html_e('3 records / request (Recommended for images)', 'smart-cpt-importer'); ?></option>
                                    <option value="5"><?php esc_html_e('5 records / request', 'smart-cpt-importer'); ?></option>
                                    <option value="10"><?php esc_html_e('10 records / request', 'smart-cpt-importer'); ?></option>
                                </select>
                            </div>

                            <!-- Custom Category / Global Taxonomy Override Toggle -->
                            <div class="form-group custom-category-toggle-wrap">
                                <label class="checkbox-label" for="toggle-custom-category">
                                    <input type="checkbox" id="toggle-custom-category">
                                    <span><strong><?php esc_html_e('Assign all posts to a specific Category / Taxonomy', 'smart-cpt-importer'); ?></strong></span>
                                </label>

                                <!-- Live CSV Auto-Detected Category Notice (Visible when unchecked & CSV has category) -->
                                <div class="auto-category-notice" id="auto-category-notice" style="display:none;">
                                    <span class="dashicons dashicons-category"></span>
                                    <span id="auto-cat-text"><?php esc_html_e('Detected category in CSV: Auto-categorization active.', 'smart-cpt-importer'); ?></span>
                                </div>

                                <div class="custom-category-box" id="custom-category-box" style="display:none;">
                                    <div class="form-row-dual">
                                        <div class="form-group">
                                            <label for="select-custom-taxonomy"><strong><?php esc_html_e('Target Taxonomy:', 'smart-cpt-importer'); ?></strong></label>
                                            <select id="select-custom-taxonomy" class="widefat">
                                                <!-- Dynamic via JS -->
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label for="select-custom-term"><strong><?php esc_html_e('Assign to Term / Category:', 'smart-cpt-importer'); ?></strong></label>
                                            <select id="select-custom-term" class="widefat">
                                                <!-- Dynamic via JS -->
                                            </select>
                                            <input type="text" id="input-custom-term" class="widefat" placeholder="<?php esc_attr_e('Or enter new category name...', 'smart-cpt-importer'); ?>" style="display:none; margin-top:6px;">
                                        </div>
                                    </div>
                                    <p class="custom-cat-note">
                                        <span class="dashicons dashicons-yes-alt"></span>
                                        <?php esc_html_e('All posts in this CSV will be assigned to this category. Individual category mapping below will be hidden.', 'smart-cpt-importer'); ?>
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Middle Row: Step 2 Visual Field Mapping Canvas (Drag & Drop) -->
            <div class="smart-card step-card" id="mapping-card">
                <div class="card-header mapping-header">
                    <h2>
                        <span class="step-num">2</span> 
                        <?php esc_html_e('Visual Field & Repeater Mapping', 'smart-cpt-importer'); ?>
                        <span class="cpt-active-badge" id="cpt-active-badge"></span>
                    </h2>
                    <div class="mapping-actions">
                        <button type="button" class="button button-secondary" id="btn-auto-match">
                            <span class="dashicons dashicons-forms"></span> <?php esc_html_e('Magic Auto-Match', 'smart-cpt-importer'); ?>
                        </button>
                        <button type="button" class="button button-link" id="btn-reset-mapping">
                            <?php esc_html_e('Reset', 'smart-cpt-importer'); ?>
                        </button>
                    </div>
                </div>
                <div class="card-body">
                    <p class="mapping-instructions">
                        <span class="dashicons dashicons-info"></span>
                        <?php esc_html_e('Drag CSV columns from the right panel and drop them into target CPT field slots on the left. Unmapped columns matching post meta keys will still import automatically.', 'smart-cpt-importer'); ?>
                    </p>

                    <div class="mapping-workspace">
                        <!-- Left Panel: Target Post Type Slugs & Fields -->
                        <div class="target-fields-panel">
                            <!-- Core Fields Section -->
                            <div class="field-category-block">
                                <h3 class="category-title"><span class="dashicons dashicons-admin-post"></span> <?php esc_html_e('Core WordPress Fields', 'smart-cpt-importer'); ?></h3>
                                <div class="target-field-list" id="target-core-fields">
                                    <!-- Populated dynamically via JS -->
                                </div>
                            </div>

                            <!-- JetEngine Meta Fields Section -->
                            <div class="field-category-block" id="meta-category-block">
                                <div class="category-header-flex">
                                    <h3 class="category-title"><span class="dashicons dashicons-admin-settings"></span> <?php esc_html_e('JetEngine & Custom Meta Slugs', 'smart-cpt-importer'); ?></h3>
                                    <button type="button" class="button button-small" id="btn-add-custom-slug">+ <?php esc_html_e('Add Slug', 'smart-cpt-importer'); ?></button>
                                </div>
                                <div class="target-field-list" id="target-meta-fields">
                                    <!-- Populated dynamically via JS -->
                                </div>
                            </div>

                            <!-- JetEngine Repeater Fields Section -->
                            <div class="field-category-block" id="repeater-category-block">
                                <div class="category-header-flex">
                                    <h3 class="category-title"><span class="dashicons dashicons-grid-view"></span> <?php esc_html_e('JetEngine Repeater Groups', 'smart-cpt-importer'); ?></h3>
                                    <button type="button" class="button button-small" id="btn-add-repeater-slug">+ <?php esc_html_e('Add Repeater', 'smart-cpt-importer'); ?></button>
                                </div>
                                <div class="target-field-list" id="target-repeater-fields">
                                    <!-- Populated dynamically via JS -->
                                </div>
                            </div>

                            <!-- CSV Category / Taxonomy Breakdown Accordion -->
                            <div class="field-category-block" id="category-accordion-block">
                                <div class="category-header-flex">
                                    <h3 class="category-title">
                                        <span class="dashicons dashicons-category"></span> 
                                        <?php esc_html_e('CSV Category / Taxonomy Breakdown', 'smart-cpt-importer'); ?>
                                        <span class="cat-summary-badge" id="cat-summary-badge">0 Categories</span>
                                    </h3>
                                    <span class="accordion-tip"><?php esc_html_e('Click any category to expand & inspect posts', 'smart-cpt-importer'); ?></span>
                                </div>
                                <div class="category-accordion-list" id="category-accordion-list">
                                    <div class="empty-meta-hint" style="color:#94a3b8; font-size:12px; font-style:italic;">
                                        <?php esc_html_e('Upload a CSV file to inspect detected categories and posts.', 'smart-cpt-importer'); ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Right Panel: Available CSV Draggable Columns (Sticky) -->
                        <div class="source-csv-panel">
                            <div class="source-panel-header">
                                <h3><?php esc_html_e('CSV Data Columns', 'smart-cpt-importer'); ?> (<span id="csv-cols-count">0</span>)</h3>
                                <span class="drag-tip"><?php esc_html_e('Drag pills to map', 'smart-cpt-importer'); ?></span>
                            </div>
                            <div class="csv-columns-container" id="csv-draggable-columns">
                                <div class="csv-empty-prompt">
                                    <span class="dashicons dashicons-arrow-up-alt"></span>
                                    <p><?php esc_html_e('Upload a CSV file above to load columns.', 'smart-cpt-importer'); ?></p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Start Import Action Button Bar -->
                    <div class="mapping-footer-bar">
                        <button type="button" class="button button-secondary button-hero" id="btn-test-row" disabled>
                            <span class="dashicons dashicons-visibility"></span>
                            <?php esc_html_e('Test 1st Row', 'smart-cpt-importer'); ?>
                        </button>
                        <button type="button" class="button button-primary button-hero" id="btn-start-import" disabled>
                            <span class="dashicons dashicons-controls-play"></span>
                            <?php esc_html_e('Start Import with Mapped Slugs', 'smart-cpt-importer'); ?>
                        </button>
                        <button type="button" class="button button-secondary button-hero" id="btn-stop-import" style="display:none;">
                            <span class="dashicons dashicons-controls-pause"></span>
                            <?php esc_html_e('Stop / Pause Import', 'smart-cpt-importer'); ?>
                        </button>
                        <button type="button" class="button button-secondary button-hero" id="btn-retry-failed" style="display:none; border-color:#dc2626; color:#dc2626;">
                            <span class="dashicons dashicons-update"></span>
                            <?php esc_html_e('Retry Failed Rows', 'smart-cpt-importer'); ?>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Bottom Row: Step 3 (Live Progress & Activity Console) -->
            <div class="smart-card step-card progress-card">
                <div class="card-header">
                    <h2>
                        <span class="step-num">3</span> 
                        <?php esc_html_e('Live Import Progress & Console', 'smart-cpt-importer'); ?>
                    </h2>
                    <span class="status-indicator" id="current-status-badge"><?php esc_html_e('Idle', 'smart-cpt-importer'); ?></span>
                </div>
                <div class="card-body">
                    <!-- Progress Bar -->
                    <div class="progress-container">
                        <div class="progress-bar" id="progress-bar" style="width: 0%;"></div>
                    </div>
                    <div class="progress-meta">
                        <span class="progress-percent" id="progress-percent">0%</span>
                        <span class="progress-count" id="progress-count"><?php esc_html_e('0 of 0 processed', 'smart-cpt-importer'); ?></span>
                    </div>

                    <!-- Metrics Stats -->
                    <div class="stats-grid">
                        <div class="stat-box stat-total">
                            <div class="stat-num" id="stat-total">0</div>
                            <div class="stat-label"><?php esc_html_e('Total Records', 'smart-cpt-importer'); ?></div>
                        </div>
                        <div class="stat-box stat-success">
                            <div class="stat-num" id="stat-success">0</div>
                            <div class="stat-label"><?php esc_html_e('Created / Updated', 'smart-cpt-importer'); ?></div>
                        </div>
                        <div class="stat-box stat-skipped">
                            <div class="stat-num" id="stat-skipped">0</div>
                            <div class="stat-label"><?php esc_html_e('Skipped', 'smart-cpt-importer'); ?></div>
                        </div>
                        <div class="stat-box stat-error">
                            <div class="stat-num" id="stat-error">0</div>
                            <div class="stat-label"><?php esc_html_e('Errors', 'smart-cpt-importer'); ?></div>
                        </div>
                    </div>

                    <!-- Live Activity Console -->
                    <div class="log-section">
                        <div class="log-header">
                            <h3><?php esc_html_e('Real-time Execution Log', 'smart-cpt-importer'); ?></h3>
                            <button type="button" class="button button-small" id="btn-clear-log"><?php esc_html_e('Clear Log', 'smart-cpt-importer'); ?></button>
                        </div>
                        <div class="log-console" id="log-console">
                            <div class="log-entry info">
                                <span class="log-time">[Ready]</span>
                                <span class="log-msg"><?php esc_html_e('Awaiting CSV upload and mapping...', 'smart-cpt-importer'); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
}
