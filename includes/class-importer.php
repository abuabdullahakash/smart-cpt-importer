<?php
/**
 * Core Importer Engine
 *
 * Handles CSV row parsing, post creation/updates, JetEngine repeaters,
 * field-type-aware media sideloading, dates, and taxonomy/meta mapping.
 *
 * @package Smart_CPT_Importer
 */

if (!defined('ABSPATH')) {
    exit;
}

class Smart_CPT_Importer {

    /**
     * Import a single CSV row
     *
     * @param array $row Associative array of column => value
     * @param array $options Configuration options
     * @return array Result summary
     */
    public function import_row($row, $options = []) {
        $default_options = [
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'duplicate_mode' => 'update', // 'update', 'skip', 'create'
        ];
        $opts = wp_parse_args($options, $default_options);

        // Normalize keys and trim values
        $clean_row = [];
        foreach ($row as $k => $v) {
            $clean_row[trim((string) $k)] = is_string($v) ? trim($v) : $v;
        }

        // Custom Field and Repeater Mappings
        $mapping = (!empty($opts['mapping']) && is_array($opts['mapping'])) ? $opts['mapping'] : [];

        // Determine Post Title
        $post_title = '';
        if (!empty($mapping['post_title']) && !empty($clean_row[$mapping['post_title']])) {
            $post_title = $clean_row[$mapping['post_title']];
        } elseif (!empty($clean_row['post_title'])) {
            $post_title = $clean_row['post_title'];
        } elseif (!empty($clean_row['title'])) {
            $post_title = $clean_row['title'];
        } elseif (!empty($clean_row['name'])) {
            $post_title = $clean_row['name'];
        }

        if (empty($post_title)) {
            return [
                'status'  => 'error',
                'title'   => 'Unknown',
                'action'  => 'Skipped',
                'message' => __('Row skipped: Missing post title.', 'smart-cpt-importer')
            ];
        }

        // Determine Post Type with allowlist validation (block internal/system WP post types)
        $blocked_post_types = [
            'attachment', 'revision', 'nav_menu_item', 'custom_css',
            'customize_changeset', 'oembed_cache', 'user_request',
            'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation',
            'wp_global_styles',
        ];
        $post_type = !empty($clean_row['post_type']) ? sanitize_key($clean_row['post_type']) : sanitize_key($opts['post_type']);
        if (empty($post_type) || in_array($post_type, $blocked_post_types, true) || !post_type_exists($post_type)) {
            $fallback_pt = sanitize_key($opts['post_type']);
            if (!empty($fallback_pt) && !in_array($fallback_pt, $blocked_post_types, true) && post_type_exists($fallback_pt)) {
                $post_type = $fallback_pt;
            } else {
                return [
                    'status'  => 'error',
                    'title'   => $post_title,
                    'action'  => 'Failed',
                    'message' => __('Invalid or disallowed target post type.', 'smart-cpt-importer')
                ];
            }
        }

        // Determine Post Status
        $raw_status = (!empty($mapping['post_status']) && !empty($clean_row[$mapping['post_status']]))
            ? $clean_row[$mapping['post_status']]
            : ($clean_row['post_status'] ?? $opts['post_status']);
        $post_status = sanitize_key((string) $raw_status);
        if (!in_array($post_status, ['publish', 'draft', 'pending', 'private'], true)) {
            $post_status = 'publish';
        }

        // Determine Post Slug (match existing post by slug first when provided)
        $post_slug = '';
        if (!empty($mapping['post_name']) && !empty($clean_row[$mapping['post_name']])) {
            $post_slug = sanitize_title($clean_row[$mapping['post_name']]);
        } elseif (!empty($clean_row['post_name'])) {
            $post_slug = sanitize_title($clean_row['post_name']);
        } elseif (!empty($clean_row['slug'])) {
            $post_slug = sanitize_title($clean_row['slug']);
        }

        $existing_post_id = ($opts['duplicate_mode'] !== 'create')
            ? $this->find_existing_post_id($post_title, $post_type, $post_slug)
            : false;
        $is_update = false;

        if ($existing_post_id) {
            if ($opts['duplicate_mode'] === 'skip') {
                return [
                    'status'  => 'skipped',
                    'title'   => $post_title,
                    'post_id' => $existing_post_id,
                    'action'  => 'Skipped',
                    'message' => sprintf(__('Skipped: Post "%s" already exists (ID: %d).', 'smart-cpt-importer'), $post_title, $existing_post_id)
                ];
            } elseif ($opts['duplicate_mode'] === 'update') {
                $is_update = true;
            }
        }

        // Build WordPress Post Data
        $row_index = isset($opts['row_index']) ? max(1, (int) $opts['row_index']) : 1;
        $post_args = [
            'post_title'  => wp_strip_all_tags($post_title),
            'post_status' => $post_status,
            'post_type'   => $post_type,
            'menu_order'  => $row_index,
        ];

        // Optional explicit Publish Date from CSV, or sequential real timestamp on new inserts
        $raw_post_date = '';
        if (!empty($mapping['post_date']) && !empty($clean_row[$mapping['post_date']])) {
            $raw_post_date = $clean_row[$mapping['post_date']];
        } elseif (!empty($clean_row['post_date'])) {
            $raw_post_date = $clean_row['post_date'];
        }

        if (!empty($raw_post_date)) {
            $parsed_ts = strtotime($raw_post_date);
            if ($parsed_ts !== false) {
                $local_dt = gmdate('Y-m-d H:i:s', $parsed_ts);
                $post_args['post_date']     = $local_dt;
                $post_args['post_date_gmt'] = get_gmt_from_date($local_dt);
                $post_args['edit_date']     = true;
            }
        } elseif (!$is_update) {
            // Preserve CSV ordering using site-timezone-aware timestamp offset by row index
            $base_ts  = time() - $row_index;
            $local_dt = function_exists('wp_date') ? wp_date('Y-m-d H:i:s', $base_ts) : gmdate('Y-m-d H:i:s', $base_ts);
            $post_args['post_date']     = $local_dt;
            $post_args['post_date_gmt'] = get_gmt_from_date($local_dt);
            $post_args['edit_date']     = true;
        }

        // Content
        if (!empty($mapping['post_content']) && isset($clean_row[$mapping['post_content']]) && $clean_row[$mapping['post_content']] !== '') {
            $post_args['post_content'] = $clean_row[$mapping['post_content']];
        } elseif (!empty($clean_row['post_content'])) {
            $post_args['post_content'] = $clean_row['post_content'];
        }

        // Excerpt
        if (!empty($mapping['post_excerpt']) && isset($clean_row[$mapping['post_excerpt']]) && $clean_row[$mapping['post_excerpt']] !== '') {
            $post_args['post_excerpt'] = $clean_row[$mapping['post_excerpt']];
        } elseif (!empty($clean_row['post_excerpt'])) {
            $post_args['post_excerpt'] = $clean_row['post_excerpt'];
        }

        // Slug / post_name
        if (!empty($post_slug)) {
            $post_args['post_name'] = $post_slug;
        }

        if ($is_update && $existing_post_id) {
            $post_args['ID'] = $existing_post_id;
            $post_id = wp_update_post($post_args, true);
        } else {
            $post_id = wp_insert_post($post_args, true);
        }

        if (is_wp_error($post_id)) {
            return [
                'status'  => 'error',
                'title'   => $post_title,
                'action'  => 'Failed',
                'message' => $post_id->get_error_message()
            ];
        }

        // Remove accidental numeric-suffix duplicate posts ({slug}-2, {slug}-3) matching the same post title
        if (!empty($post_slug) && $opts['duplicate_mode'] !== 'create') {
            $this->cleanup_duplicate_slug_posts($post_id, $post_type, $post_slug, $post_title);
        }

        // Process Meta, Media, Taxonomies, and Repeaters
        $processed_details = [];
        $core_fields = [
            'post_title', 'title', 'name',
            'post_name', 'slug',
            'post_content', 'post_excerpt',
            'post_status', 'post_type', 'post_date',
            'ID', 'id',
            'featured_image', 'thumbnail',
        ];

        // 1. Featured Image (ONLY from explicit featured_image / thumbnail column, and images only)
        $featured_img_url = '';
        if (!empty($mapping['featured_image']) && !empty($clean_row[$mapping['featured_image']])) {
            $featured_img_url = $clean_row[$mapping['featured_image']];
        } elseif (!empty($clean_row['featured_image'])) {
            $featured_img_url = $clean_row['featured_image'];
        } elseif (!empty($clean_row['thumbnail'])) {
            $featured_img_url = $clean_row['thumbnail'];
        }

        $featured_attachment_id = ($is_update && has_post_thumbnail($post_id)) ? (int) get_post_thumbnail_id($post_id) : 0;
        if (!empty($featured_img_url) && Smart_CPT_Media_Handler::is_media_url($featured_img_url)) {
            $attach_id = Smart_CPT_Media_Handler::sideload_image($featured_img_url, $post_id, $post_title);
            if (!is_wp_error($attach_id) && $attach_id > 0 && Smart_CPT_Media_Handler::set_featured_image($post_id, $attach_id)) {
                $featured_attachment_id = $attach_id;
                $processed_details[] = __('Featured image attached', 'smart-cpt-importer');
            }
        }

        // 2. Gather mapped and direct unmapped columns
        $items_to_process = [];
        if (!empty($mapping)) {
            foreach ($mapping as $target_slug => $source_col) {
                $target_slug = trim((string) $target_slug);
                if (in_array($target_slug, $core_fields, true) || empty($source_col)) {
                    continue;
                }
                if (isset($clean_row[$source_col]) && $clean_row[$source_col] !== '') {
                    $items_to_process[$target_slug] = (string) $clean_row[$source_col];
                }
            }
        }

        foreach ($clean_row as $column_key => $column_value) {
            if (in_array($column_key, $core_fields, true) || isset($items_to_process[$column_key])) {
                continue;
            }
            if ($column_value !== '' && $column_value !== null) {
                $items_to_process[$column_key] = (string) $column_value;
            }
        }

        // 3. Load JetEngine schema definitions and attached taxonomies for this CPT
        $jet_fields     = Smart_CPT_JetEngine_Handler::get_field_definitions($post_type);
        $attached_taxes = get_object_taxonomies($post_type, 'names');
        $attached_taxes = is_array($attached_taxes) ? $attached_taxes : [];

        // Explicit non-media JetEngine types that must NEVER auto-sideload URLs
        $plain_jet_types = [
            'text', 'textarea', 'wysiwyg', 'number', 'select', 'radio',
            'checkbox', 'switcher', 'iconpicker', 'colorpicker', 'posts', 'html', 'time',
        ];

        $protected_internal_keys = [
            '_wp_attached_file', '_wp_attachment_metadata', '_edit_lock',
            '_edit_last', '_thumbnail_id', '_wp_page_template', '_wp_trash_meta_status',
            '_wp_trash_meta_time', '_wp_old_slug',
        ];

        foreach ($items_to_process as $column_key => $column_value) {
            $is_registered_jet_field = isset($jet_fields[$column_key]);

            // Prevent CSV columns from overwriting WordPress protected internal meta keys
            if (in_array($column_key, $protected_internal_keys, true) || (!$is_registered_jet_field && is_protected_meta($column_key, 'post'))) {
                continue;
            }

            // A. Taxonomy check (registered taxonomy for this CPT, or global taxonomy if not a JetEngine meta field)
            $is_tax = in_array($column_key, $attached_taxes, true)
                || (!$is_registered_jet_field && taxonomy_exists($column_key));

            if ($is_tax) {
                $this->assign_taxonomy_terms($post_id, $column_key, $column_value, $processed_details);
                continue;
            }

            // B. JetEngine-Aware Field Handling
            if ($is_registered_jet_field) {
                $field_def    = $jet_fields[$column_key];
                $field_type   = $field_def['type'];
                $value_format = $field_def['value_format'];

                // B1. Repeater
                if ($field_type === 'repeater' || Smart_CPT_JetEngine_Handler::is_json_repeater($column_value)) {
                    $repeater_array = Smart_CPT_JetEngine_Handler::format_repeater_data($column_value);
                    if ($repeater_array !== false) {
                        Smart_CPT_JetEngine_Handler::save_repeater_field($post_id, $column_key, $repeater_array);
                        $processed_details[] = sprintf(__('Repeater "%s" (%d items)', 'smart-cpt-importer'), $column_key, count($repeater_array));
                        continue;
                    }
                }

                // B2. Gallery
                if ($field_type === 'gallery') {
                    $gallery_ids = $this->sideload_gallery_urls($column_value, $post_id, $post_title);
                    if (!empty($gallery_ids)) {
                        Smart_CPT_JetEngine_Handler::save_gallery_field($post_id, $column_key, $gallery_ids, $value_format);
                        $processed_details[] = sprintf(__('Gallery "%s" (%d items)', 'smart-cpt-importer'), $column_key, count($gallery_ids));
                        continue;
                    }
                    update_post_meta($post_id, $column_key, sanitize_text_field($column_value));
                    continue;
                }

                // B3. Single Media
                if ($field_type === 'media') {
                    if (Smart_CPT_Media_Handler::is_media_url($column_value)) {
                        $media_attach_id = ($featured_attachment_id > 0 && $column_value === $featured_img_url)
                            ? $featured_attachment_id
                            : Smart_CPT_Media_Handler::sideload_image($column_value, $post_id, $post_title);

                        if (!is_wp_error($media_attach_id) && $media_attach_id > 0) {
                            Smart_CPT_JetEngine_Handler::save_media_field($post_id, $column_key, $media_attach_id, $column_value, $value_format);
                            $processed_details[] = sprintf(__('Media "%s"', 'smart-cpt-importer'), $column_key);
                            continue;
                        }
                    }
                    update_post_meta($post_id, $column_key, sanitize_text_field($column_value));
                    continue;
                }

                // B4. Date / Datetime
                if ($field_type === 'date' || $field_type === 'datetime-local') {
                    $formatted_date = Smart_CPT_JetEngine_Handler::format_date_value($column_value, !empty($field_def['is_timestamp']));
                    update_post_meta($post_id, $column_key, $formatted_date);
                    continue;
                }

                // B5. Explicit Non-Media JetEngine Fields (NEVER sideload!)
                if (in_array($field_type, $plain_jet_types, true)) {
                    if ($field_type === 'wysiwyg' || $field_type === 'html') {
                        $val_to_save = wp_kses_post($column_value);
                    } elseif ($field_type === 'textarea') {
                        $val_to_save = sanitize_textarea_field($column_value);
                    } else {
                        $val_to_save = sanitize_text_field($column_value);
                    }
                    update_post_meta($post_id, $column_key, $val_to_save);
                    continue;
                }
            }

            // C. Fallback for Unregistered Custom Meta Keys (e.g. ACF or helper keys)
            if (Smart_CPT_JetEngine_Handler::is_json_repeater($column_value)) {
                $repeater_array = Smart_CPT_JetEngine_Handler::format_repeater_data($column_value);
                if ($repeater_array !== false) {
                    Smart_CPT_JetEngine_Handler::save_repeater_field($post_id, $column_key, $repeater_array);
                    $processed_details[] = sprintf(__('Repeater "%s" (%d items)', 'smart-cpt-importer'), $column_key, count($repeater_array));
                    continue;
                }
            }

            // Only treat comma-separated values as gallery when ALL parts are valid media URLs
            if (strpos($column_value, ',') !== false) {
                $parts = array_filter(array_map('trim', explode(',', $column_value)), 'strlen');
                if (!empty($parts)) {
                    $valid_parts = array_filter($parts, ['Smart_CPT_Media_Handler', 'is_media_url']);
                    if (count($valid_parts) === count($parts)) {
                        $gallery_ids = $this->sideload_gallery_urls($column_value, $post_id, $post_title);
                        if (!empty($gallery_ids)) {
                            Smart_CPT_JetEngine_Handler::save_gallery_field($post_id, $column_key, $gallery_ids, 'id');
                            $processed_details[] = sprintf(__('Gallery "%s" (%d items)', 'smart-cpt-importer'), $column_key, count($gallery_ids));
                            continue;
                        }
                    }
                }
            }

            if (Smart_CPT_Media_Handler::is_media_url($column_value)) {
                $media_attach_id = ($featured_attachment_id > 0 && $column_value === $featured_img_url)
                    ? $featured_attachment_id
                    : Smart_CPT_Media_Handler::sideload_image($column_value, $post_id, $post_title);

                if (!is_wp_error($media_attach_id) && $media_attach_id > 0) {
                    Smart_CPT_JetEngine_Handler::save_media_field($post_id, $column_key, $media_attach_id, $column_value, 'id');
                    $processed_details[] = sprintf(__('Media "%s"', 'smart-cpt-importer'), $column_key);
                    continue;
                }
            }

            update_post_meta($post_id, $column_key, wp_kses_post($column_value));
        }

        // 4. Global Category / Taxonomy Override (if enabled in UI)
        if (!empty($opts['global_taxonomy']['taxonomy']) && !empty($opts['global_taxonomy']['term'])) {
            $gt_tax = sanitize_key($opts['global_taxonomy']['taxonomy']);
            $gt_term = is_array($opts['global_taxonomy']['term']) ? $opts['global_taxonomy']['term'] : trim((string) $opts['global_taxonomy']['term']);

            if (!empty($gt_term) && taxonomy_exists($gt_tax)) {
                if (is_string($gt_term) && !term_exists($gt_term, $gt_tax)) {
                    wp_insert_term($gt_term, $gt_tax);
                }

                wp_set_object_terms($post_id, $gt_term, $gt_tax, false);
                $term_display = is_array($gt_term) ? implode(', ', $gt_term) : $gt_term;
                $processed_details[] = sprintf(__('Taxonomy "%s": "%s"', 'smart-cpt-importer'), $gt_tax, $term_display);
            }
        }

        $action_label = $is_update ? __('Updated', 'smart-cpt-importer') : __('Created', 'smart-cpt-importer');
        $details_text = !empty($processed_details) ? ' (' . implode(', ', $processed_details) . ')' : '';

        return [
            'status'  => 'success',
            'title'   => $post_title,
            'post_id' => $post_id,
            'action'  => $action_label,
            'message' => sprintf(__('%s post "%s" [ID: %d]%s', 'smart-cpt-importer'), $action_label, $post_title, $post_id, $details_text)
        ];
    }

    /**
     * Sideload comma-separated media URLs into WordPress attachment IDs.
     *
     * @param string $raw_urls
     * @param int    $post_id
     * @param string $post_title
     * @return int[]
     */
    protected function sideload_gallery_urls($raw_urls, $post_id, $post_title) {
        $urls = array_filter(array_map('trim', explode(',', (string) $raw_urls)), ['Smart_CPT_Media_Handler', 'is_media_url']);
        $gallery_ids = [];
        foreach ($urls as $g_url) {
            $g_attach_id = Smart_CPT_Media_Handler::sideload_image($g_url, $post_id, $post_title);
            if (!is_wp_error($g_attach_id) && $g_attach_id > 0) {
                $gallery_ids[] = (int) $g_attach_id;
            }
        }
        return $gallery_ids;
    }

    /**
     * Assign taxonomy terms to a post (matching by slug first, then name, creating if missing).
     *
     * @param int    $post_id
     * @param string $taxonomy
     * @param string $raw_value
     * @param array  $processed_details
     */
    protected function assign_taxonomy_terms($post_id, $taxonomy, $raw_value, &$processed_details) {
        $direct_term = get_term_by('slug', sanitize_title($raw_value), $taxonomy);
        if (!$direct_term) {
            $direct_term = get_term_by('name', trim($raw_value), $taxonomy);
        }

        if ($direct_term && !is_wp_error($direct_term)) {
            $raw_terms = [trim($raw_value)];
        } else {
            $raw_terms = array_map('trim', explode(',', $raw_value));
        }

        $term_ids_to_set = [];
        foreach ($raw_terms as $t_val) {
            if ($t_val === '') {
                continue;
            }
            $term_obj = get_term_by('slug', sanitize_title($t_val), $taxonomy);
            if (!$term_obj) {
                $term_obj = get_term_by('name', $t_val, $taxonomy);
            }
            if ($term_obj && !is_wp_error($term_obj)) {
                $term_ids_to_set[] = (int) $term_obj->term_id;
            } else {
                $existing = term_exists($t_val, $taxonomy);
                if ($existing) {
                    $term_ids_to_set[] = is_array($existing) ? (int) $existing['term_id'] : (int) $existing;
                } else {
                    $inserted = wp_insert_term($t_val, $taxonomy, ['slug' => sanitize_title($t_val)]);
                    if (!is_wp_error($inserted)) {
                        $term_ids_to_set[] = (int) $inserted['term_id'];
                    }
                }
            }
        }

        if (!empty($term_ids_to_set)) {
            wp_set_object_terms($post_id, $term_ids_to_set, $taxonomy, false);
            $processed_details[] = sprintf(__('Taxonomy "%s" (%d terms)', 'smart-cpt-importer'), $taxonomy, count($term_ids_to_set));
        }
    }

    /**
     * Find existing post ID by slug or title
     *
     * @param string $title
     * @param string $post_type
     * @param string $slug
     * @return int|false
     */
    protected function find_existing_post_id($title, $post_type, $slug = '') {
        global $wpdb;

        if (!empty($slug)) {
            $clean_slug = sanitize_title($slug);
            $post_id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status NOT IN ('trash', 'auto-draft') LIMIT 1",
                    $clean_slug,
                    $post_type
                )
            );
            if ($post_id) {
                return (int) $post_id;
            }

            $like_slug = $wpdb->esc_like($clean_slug) . '-%';
            $candidates = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_title = %s AND post_type = %s AND post_status NOT IN ('trash', 'auto-draft') AND post_name LIKE %s ORDER BY ID ASC",
                    wp_strip_all_tags($title),
                    $post_type,
                    $like_slug
                )
            );
            if (!empty($candidates)) {
                foreach ($candidates as $cand) {
                    if (preg_match('/^' . preg_quote($clean_slug, '/') . '-[0-9]+$/', $cand->post_name)) {
                        return (int) $cand->ID;
                    }
                }
            }

            return false;
        }

        $post_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_type = %s AND post_status NOT IN ('trash', 'auto-draft') LIMIT 1",
                wp_strip_all_tags($title),
                $post_type
            )
        );

        return $post_id ? (int) $post_id : false;
    }

    /**
     * Move accidental numeric-suffix duplicate posts ({slug}-2, {slug}-3) with the SAME title
     * to Trash while preserving the canonical post ID and distinct sibling posts.
     *
     * @param int    $canonical_post_id
     * @param string $post_type
     * @param string $canonical_slug
     * @param string $post_title
     */
    protected function cleanup_duplicate_slug_posts($canonical_post_id, $post_type, $canonical_slug, $post_title = '') {
        global $wpdb;

        $canonical_slug = sanitize_title($canonical_slug);
        $clean_title    = wp_strip_all_tags((string) $post_title);
        if (empty($canonical_slug) || $clean_title === '') {
            return;
        }

        $like_pattern = $wpdb->esc_like($canonical_slug) . '-%';
        $candidates = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_type = %s AND ID != %d AND post_title = %s AND post_status != 'trash' AND post_name LIKE %s",
                $post_type,
                (int) $canonical_post_id,
                $clean_title,
                $like_pattern
            )
        );

        if (!empty($candidates)) {
            foreach ($candidates as $cand) {
                if (preg_match('/^' . preg_quote($canonical_slug, '/') . '-[0-9]+$/', $cand->post_name)) {
                    wp_trash_post((int) $cand->ID);
                }
            }
        }
    }
}
