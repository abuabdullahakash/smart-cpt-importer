<?php
/**
 * Media Handler
 *
 * Handles remote image downloading, sideloading into the WP Media Library,
 * setting post thumbnails, deduplication, and attachment linking.
 *
 * @package Smart_CPT_Importer
 */

if (!defined('ABSPATH')) {
    exit;
}

class Smart_CPT_Media_Handler {

    /**
     * Check if a string is a valid remote media URL (HTTP/HTTPS with supported extension)
     *
     * @param string $url
     * @return bool
     */
    public static function is_media_url($url) {
        if (!is_string($url) || empty($url)) {
            return false;
        }

        $url = trim($url);
        // URLs with spaces need encoding to be validated and downloaded properly
        $encoded_url = str_replace(' ', '%20', $url);
        if (!filter_var($encoded_url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = strtolower((string) parse_url($encoded_url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        if (function_exists('wp_http_validate_url') && !wp_http_validate_url($encoded_url)) {
            return false;
        }

        $path = parse_url($encoded_url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return false;
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $default_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'pdf'];
        $valid_extensions   = function_exists('apply_filters')
            ? (array) apply_filters('smart_cpt_importer_valid_media_extensions', $default_extensions)
            : $default_extensions;

        return in_array($extension, $valid_extensions, true);
    }

    /**
     * Backward-compatible alias for is_media_url()
     *
     * @param string $url
     * @return bool
     */
    public static function is_image_url($url) {
        return self::is_media_url($url);
    }

    /**
     * Sideload remote image to media library and attach to post
     *
     * @param string $image_url Remote image URL
     * @param int $post_id Post ID to attach to
     * @param string $desc Optional image description/alt
     * @return int|WP_Error Attachment ID on success, WP_Error on failure
     */
    public static function sideload_image($image_url, $post_id = 0, $desc = '') {
        if (!self::is_image_url($image_url)) {
            return new WP_Error('invalid_url', __('Invalid image URL provided.', 'smart-cpt-importer'));
        }

        // Clean and encode spaces for HTTP request
        $clean_url = str_replace(' ', '%20', trim($image_url));
        if (function_exists('wp_http_validate_url') && !wp_http_validate_url($clean_url)) {
            return new WP_Error('invalid_url', __('Blocked unsafe or invalid remote media URL.', 'smart-cpt-importer'));
        }

        // Check if this image has already been downloaded (deduplication)
        $existing_id = self::get_existing_attachment_id($clean_url);
        if ($existing_id) {
            return $existing_id;
        }

        // Ensure WordPress admin media functions are loaded
        if (!function_exists('download_url') || !function_exists('media_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
        }

        // Download image to temporary file
        $temp_file = download_url($clean_url, 45);

        if (is_wp_error($temp_file)) {
            return $temp_file;
        }

        // Prepare file name safely (avoid PHP 8.1+ basename(null) deprecation)
        $url_path  = parse_url($clean_url, PHP_URL_PATH);
        $raw_base  = (is_string($url_path) && $url_path !== '') ? basename($url_path) : '';
        $file_name = $raw_base !== '' ? sanitize_file_name(urldecode($raw_base)) : '';

        if (empty($file_name)) {
            $file_name = 'imported_media_' . time() . '.jpg';
        }

        $file_array = [
            'name'     => $file_name,
            'tmp_name' => $temp_file,
        ];

        // Sideload to media library
        $attachment_id = media_handle_sideload($file_array, $post_id, $desc);

        // Clean up temporary file if sideload failed
        if (is_wp_error($attachment_id)) {
            if (file_exists($temp_file)) {
                wp_delete_file($temp_file);
            }
            return $attachment_id;
        }

        // Save original source URL in attachment meta for deduplication
        update_post_meta($attachment_id, '_smart_cpt_source_url', esc_url_raw($clean_url));

        return $attachment_id;
    }

    /**
     * Check if an attachment already exists for a given source URL
     *
     * @param string $source_url
     * @return int|false
     */
    public static function get_existing_attachment_id($source_url) {
        global $wpdb;

        $attachment_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_smart_cpt_source_url' AND meta_value = %s LIMIT 1",
                esc_url_raw($source_url)
            )
        );

        if ($attachment_id && get_post_type($attachment_id) === 'attachment') {
            return (int) $attachment_id;
        }

        // Optional opt-in fallback: match by filename in _wp_attached_file (disabled by default to prevent generic filename collisions)
        $allow_filename_dedupe = function_exists('apply_filters')
            ? (bool) apply_filters('smart_cpt_importer_dedupe_by_filename', false, $source_url)
            : false;

        if ($allow_filename_dedupe) {
            $url_path = parse_url($source_url, PHP_URL_PATH);
            if (is_string($url_path) && $url_path !== '') {
                $file_name = sanitize_file_name(urldecode(basename($url_path)));
                if (!empty($file_name)) {
                    $like_pattern = '%' . $wpdb->esc_like('/' . $file_name);
                    $by_file_id = $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND (meta_value LIKE %s OR meta_value = %s) LIMIT 1",
                            $like_pattern,
                            $file_name
                        )
                    );
                    if ($by_file_id && get_post_type($by_file_id) === 'attachment') {
                        return (int) $by_file_id;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Set the featured image for a post
     *
     * @param int $post_id
     * @param int $attachment_id
     * @return bool
     */
    public static function set_featured_image($post_id, $attachment_id) {
        $post_id       = absint($post_id);
        $attachment_id = absint($attachment_id);

        if (empty($post_id) || empty($attachment_id)) {
            return false;
        }

        // Never assign PDFs or non-image attachments as Featured Image (_thumbnail_id)
        if (function_exists('wp_attachment_is_image') && !wp_attachment_is_image($attachment_id)) {
            return false;
        }

        return (bool) set_post_thumbnail($post_id, $attachment_id);
    }
}
