<?php
/**
 * Uninstall cleanup for Smart CPT & JetEngine CSV Importer.
 *
 * Removes temporary uploaded CSV files and the temporary staging directory
 * without touching any imported posts, taxonomies, or media attachments.
 *
 * @package Smart_CPT_Importer
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$upload_dir = wp_upload_dir();
if (empty($upload_dir['error']) && !empty($upload_dir['basedir'])) {
    $import_dir = trailingslashit($upload_dir['basedir']) . 'smart-cpt-imports';
    if (is_dir($import_dir)) {
        $items = scandir($import_dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $target = $import_dir . '/' . $item;
                if (is_file($target) || is_link($target)) {
                    if (function_exists('wp_delete_file')) {
                        wp_delete_file($target);
                    } elseif (is_writable($target)) {
                        unlink($target);
                    }
                }
            }
        }
        $remaining = scandir($import_dir);
        if (is_array($remaining) && count($remaining) <= 2) {
            rmdir($import_dir);
        }
    }
}
