<?php
/**
 * JetEngine Handler
 *
 * Handles JetEngine field discovery, repeater fields, meta fields, dates, and media formatting.
 *
 * @package Smart_CPT_Importer
 */

if (!defined('ABSPATH')) {
    exit;
}

class Smart_CPT_JetEngine_Handler {

    /**
     * Per-request cache of JetEngine field definitions keyed by post type.
     *
     * @var array
     */
    protected static $field_def_cache = [];

    /**
     * Discover registered JetEngine meta fields for a post type.
     *
     * @param string $post_type
     * @return array Map of field_slug => array(type, value_format, is_timestamp, title, repeater_fields)
     */
    public static function get_field_definitions($post_type) {
        global $wpdb;

        $post_type = sanitize_key($post_type);
        if (empty($post_type)) {
            return [];
        }

        if (isset(self::$field_def_cache[$post_type])) {
            return self::$field_def_cache[$post_type];
        }

        $defs = [];

        // 1. JetEngine CPT Meta Fields
        $jet_cpt_table = $wpdb->prefix . 'jet_post_types';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $jet_cpt_table))) {
            $table_escaped = esc_sql($jet_cpt_table);
            $cpt_row = $wpdb->get_row(
                $wpdb->prepare("SELECT meta_fields FROM `{$table_escaped}` WHERE slug = %s LIMIT 1", $post_type)
            );
            if ($cpt_row && !empty($cpt_row->meta_fields)) {
                self::merge_raw_fields($defs, $cpt_row->meta_fields);
            }
        }

        // 2. JetEngine Meta Boxes attached to this post type
        $jet_meta_table = $wpdb->prefix . 'jet_post_types_meta';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $jet_meta_table))) {
            $meta_escaped = esc_sql($jet_meta_table);
            $boxes = $wpdb->get_results("SELECT args, meta_fields FROM `{$meta_escaped}`");
            if (!empty($boxes)) {
                foreach ($boxes as $box) {
                    $args = maybe_unserialize($box->args);
                    if (!is_array($args)) {
                        $args = json_decode((string) $box->args, true);
                    }
                    if (!is_array($args)) {
                        continue;
                    }
                    $allowed = isset($args['allowed_post_type']) ? (array) $args['allowed_post_type'] : [];
                    if (in_array($post_type, $allowed, true) && !empty($box->meta_fields)) {
                        self::merge_raw_fields($defs, $box->meta_fields);
                    }
                }
            }
        }

        self::$field_def_cache[$post_type] = $defs;
        return $defs;
    }

    /**
     * Unserialize/decode JetEngine meta field definitions into $defs map.
     *
     * @param array        $defs
     * @param string|array $raw_fields
     */
    protected static function merge_raw_fields(&$defs, $raw_fields) {
        $fields = maybe_unserialize($raw_fields);
        if (!is_array($fields)) {
            $fields = json_decode((string) $raw_fields, true);
        }
        if (!is_array($fields)) {
            return;
        }

        foreach ($fields as $f) {
            if (!is_array($f)) {
                continue;
            }
            $slug = isset($f['name']) ? trim((string) $f['name']) : '';
            if (empty($slug) || isset($defs[$slug])) {
                continue;
            }
            $obj_type = isset($f['object_type']) ? (string) $f['object_type'] : 'field';
            if ($obj_type !== 'field' && $obj_type !== '') {
                continue;
            }

            $type = isset($f['type']) ? strtolower((string) $f['type']) : 'text';
            $value_format = isset($f['value_format']) ? strtolower((string) $f['value_format']) : 'id';
            if (!in_array($value_format, ['id', 'url', 'both'], true)) {
                $value_format = 'id';
            }

            $is_timestamp = !empty($f['is_timestamp']) && ($f['is_timestamp'] === true || $f['is_timestamp'] === 'true' || $f['is_timestamp'] === 1 || $f['is_timestamp'] === '1');

            $defs[$slug] = [
                'type'            => $type,
                'value_format'    => $value_format,
                'is_timestamp'    => $is_timestamp,
                'title'           => isset($f['title']) ? (string) $f['title'] : $slug,
                'repeater_fields' => !empty($f['repeater-fields']) && is_array($f['repeater-fields']) ? $f['repeater-fields'] : [],
            ];
        }
    }

    /**
     * Check if a string is a valid JSON array or object (used for repeater data)
     *
     * @param mixed $value
     * @return bool
     */
    public static function is_json_repeater($value) {
        if (!is_string($value) || empty($value)) {
            return false;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return false;
        }
        if (($trimmed[0] === '[' && substr($trimmed, -1) === ']') ||
            ($trimmed[0] === '{' && substr($trimmed, -1) === '}')) {
            $data = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
                return true;
            }
            $data = json_decode(stripslashes($trimmed), true);
            return (json_last_error() === JSON_ERROR_NONE && is_array($data));
        }

        return false;
    }

    /**
     * Convert JSON repeater string into JetEngine's internal array structure.
     *
     * @param string $json_string
     * @return array|false
     */
    public static function format_repeater_data($json_string) {
        if (!is_string($json_string)) {
            return false;
        }

        $trimmed = trim($json_string);
        if ($trimmed === '') {
            return false;
        }

        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            $decoded = json_decode(stripslashes($trimmed), true);
        }
        if (!is_array($decoded) || empty($decoded)) {
            return false;
        }

        // Normalize a single associative object (e.g. {"key":"val"}) into a 1-item repeater list
        $is_single_object = false;
        foreach ($decoded as $k => $v) {
            if (!is_int($k) || !is_array($v)) {
                $is_single_object = !is_int($k) && !is_array($v);
                if ($is_single_object) {
                    break;
                }
            }
        }
        if ($is_single_object) {
            $decoded = [$decoded];
        }

        $formatted = [];
        $index = 0;

        foreach ($decoded as $item) {
            if (is_array($item)) {
                $item_clean = [];
                foreach ($item as $sub_k => $sub_v) {
                    $clean_sub_k = sanitize_key((string) $sub_k);
                    if ($clean_sub_k === '') {
                        continue;
                    }
                    if (is_string($sub_v)) {
                        $item_clean[$clean_sub_k] = sanitize_textarea_field($sub_v);
                    } elseif (is_scalar($sub_v)) {
                        $item_clean[$clean_sub_k] = $sub_v;
                    }
                }
                if (!empty($item_clean)) {
                    $formatted['item-' . $index] = $item_clean;
                    $index++;
                }
            }
        }

        return !empty($formatted) ? $formatted : false;
    }

    /**
     * Save a JetEngine repeater field
     *
     * @param int    $post_id
     * @param string $meta_key
     * @param array  $repeater_data
     * @return bool|int
     */
    public static function save_repeater_field($post_id, $meta_key, $repeater_data) {
        $post_id  = absint($post_id);
        $meta_key = is_string($meta_key) ? preg_replace('/[^a-zA-Z0-9_\-]/', '', $meta_key) : '';

        if (empty($post_id) || empty($meta_key) || !is_array($repeater_data)) {
            return false;
        }

        return update_post_meta($post_id, $meta_key, $repeater_data);
    }

    /**
     * Resolve a WordPress attachment's domain-independent local relative URL (/wp-content/uploads/...).
     *
     * @param int    $attachment_id
     * @param string $fallback_url
     * @return string
     */
    public static function resolve_local_relative_url($attachment_id, $fallback_url = '') {
        $attachment_id = absint($attachment_id);
        $local_url = $attachment_id > 0 ? wp_get_attachment_url($attachment_id) : '';

        if (!empty($local_url)) {
            $saved_url = function_exists('wp_make_link_relative') ? wp_make_link_relative($local_url) : wp_parse_url($local_url, PHP_URL_PATH);
            if (empty($saved_url)) {
                $saved_url = $local_url;
            }
        } else {
            $saved_url = is_string($fallback_url) ? esc_url_raw($fallback_url) : '';
        }

        $saved_url = str_replace(' ', '%20', trim((string) $saved_url));
        if (empty($saved_url)) {
            return '';
        }

        if (substr($saved_url, 0, 1) === '/') {
            return sanitize_text_field('/' . ltrim($saved_url, '/'));
        }

        return esc_url_raw($saved_url);
    }

    /**
     * Save JetEngine Media field honoring JetEngine's configured value_format ('id', 'url', or 'both').
     * Always stores local relative URL in {$meta_key}_url as a reliable migration-safe mirror.
     *
     * @param int    $post_id
     * @param string $meta_key
     * @param int    $attachment_id
     * @param string $source_url
     * @param string $value_format
     * @return bool
     */
    public static function save_media_field($post_id, $meta_key, $attachment_id, $source_url = '', $value_format = 'id') {
        $post_id       = absint($post_id);
        $attachment_id = absint($attachment_id);
        $meta_key      = is_string($meta_key) ? preg_replace('/[^a-zA-Z0-9_\-]/', '', $meta_key) : '';

        if (empty($post_id) || empty($meta_key)) {
            return false;
        }

        $saved_url = self::resolve_local_relative_url($attachment_id, $source_url);

        if ($value_format === 'url') {
            update_post_meta($post_id, $meta_key, !empty($saved_url) ? $saved_url : $attachment_id);
        } elseif ($value_format === 'both') {
            update_post_meta($post_id, $meta_key, [
                'id'  => $attachment_id,
                'url' => $saved_url,
            ]);
        } else {
            update_post_meta($post_id, $meta_key, $attachment_id);
        }

        if (!empty($saved_url)) {
            update_post_meta($post_id, $meta_key . '_url', $saved_url);
        }

        return true;
    }

    /**
     * Save JetEngine Gallery field honoring value_format ('id', 'url', or 'both').
     *
     * @param int    $post_id
     * @param string $meta_key
     * @param int[]  $attachment_ids
     * @param string $value_format
     * @return bool
     */
    public static function save_gallery_field($post_id, $meta_key, $attachment_ids, $value_format = 'id') {
        $post_id  = absint($post_id);
        $meta_key = is_string($meta_key) ? preg_replace('/[^a-zA-Z0-9_\-]/', '', $meta_key) : '';

        if (empty($post_id) || empty($meta_key) || empty($attachment_ids) || !is_array($attachment_ids)) {
            return false;
        }

        $ids = array_values(array_filter(array_map('absint', $attachment_ids)));
        if (empty($ids)) {
            return false;
        }

        if ($value_format === 'url') {
            $urls = array_filter(array_map(function($id) {
                return self::resolve_local_relative_url($id);
            }, $ids));
            update_post_meta($post_id, $meta_key, implode(',', $urls));
        } elseif ($value_format === 'both') {
            $items = array_map(function($id) {
                return [
                    'id'  => $id,
                    'url' => self::resolve_local_relative_url($id),
                ];
            }, $ids);
            update_post_meta($post_id, $meta_key, $items);
        } else {
            update_post_meta($post_id, $meta_key, implode(',', $ids));
        }

        return true;
    }

    /**
     * Format a CSV date string according to JetEngine's is_timestamp setting.
     *
     * @param string $raw_value
     * @param bool   $is_timestamp
     * @return int|string
     */
    public static function format_date_value($raw_value, $is_timestamp = false) {
        $val = trim((string) $raw_value);
        if ($val === '') {
            return '';
        }

        if ($is_timestamp) {
            if (is_numeric($val)) {
                return (int) $val;
            }
            $ts = strtotime($val);
            return ($ts !== false) ? $ts : sanitize_text_field($val);
        }

        return sanitize_text_field($val);
    }
}
