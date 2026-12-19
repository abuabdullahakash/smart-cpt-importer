<?php
/**
 * AJAX Handler
 *
 * Handles asynchronous file upload, batch processing, and cleanup.
 *
 * @package Smart_CPT_Importer
 */

if (!defined('ABSPATH')) {
    exit;
}

class Smart_CPT_Ajax_Handler {

    /**
     * Constructor - Register WordPress AJAX actions
     */
    public function __construct() {
        add_action('wp_ajax_smart_cpt_upload_csv', [$this, 'handle_upload_csv']);
        add_action('wp_ajax_smart_cpt_get_fields', [$this, 'handle_get_fields']);
        add_action('wp_ajax_smart_cpt_import_batch', [$this, 'handle_import_batch']);
        add_action('wp_ajax_smart_cpt_cleanup', [$this, 'handle_cleanup']);
    }

    /**
     * Get temporary storage directory for uploaded CSVs
     *
     * @return string
     */
    protected function get_upload_dir() {
        $upload_info = wp_upload_dir();
        $dir = (!empty($upload_info['basedir'])) ? trailingslashit($upload_info['basedir']) . 'smart-cpt-imports' : '';
        if ($dir === '') {
            return '';
        }
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (!file_exists($dir . '/index.html')) {
            file_put_contents($dir . '/index.html', '');
        }
        if (!file_exists($dir . '/.htaccess')) {
            $htaccess = "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n";
            file_put_contents($dir . '/.htaccess', $htaccess);
        }
        $this->purge_stale_csvs($dir);
        return $dir;
    }

    /**
     * Remove abandoned staged CSV files older than 24 hours.
     *
     * @param string $dir
     */
    protected function purge_stale_csvs($dir) {
        $cutoff = time() - (defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400);
        $files  = glob($dir . '/import_*.csv');
        if (!is_array($files)) {
            return;
        }
        foreach ($files as $file) {
            if (is_file($file) && @filemtime($file) < $cutoff) {
                wp_delete_file($file);
            }
        }
    }

    /**
     * Strictly validate a staged CSV token and return its contained filesystem path.
     *
     * @param string $raw_token
     * @return string Empty string when invalid or escaping the staging directory.
     */
    protected function resolve_staged_csv_path($raw_token) {
        $token = sanitize_file_name(basename((string) $raw_token));
        if (!preg_match('/^import_[A-Za-z0-9]{16}$/', $token)) {
            return '';
        }

        $upload_dir = $this->get_upload_dir();
        if ($upload_dir === '') {
            return '';
        }

        $real_dir = realpath($upload_dir);
        if ($real_dir === false) {
            return '';
        }

        $file_path = $real_dir . DIRECTORY_SEPARATOR . $token . '.csv';
        if (file_exists($file_path)) {
            $real_file = realpath($file_path);
            if ($real_file === false || strpos($real_file, $real_dir . DIRECTORY_SEPARATOR) !== 0) {
                return '';
            }
            return $real_file;
        }

        return $file_path;
    }

    /**
     * Strip UTF-8 BOM and ASCII control chars while preserving valid Unicode headers (e.g. Bengali/Arabic).
     *
     * @param string $header
     * @return string
     */
    protected function clean_first_header($header) {
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header);
        $clean = preg_replace('/[\x00-\x1F\x7F]/', '', (string) $clean);
        return trim((string) $clean);
    }

    /**
     * Position the stream before the first CSV field, skipping any UTF-8 BOM.
     * A leading BOM prevents PHP from recognizing the opening quote.
     *
     * @param resource $handle
     */
    protected function rewind_csv($handle) {
        rewind($handle);
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
    }

    /**
     * Handle CSV File Upload via AJAX
     */
    public function handle_upload_csv() {
        check_ajax_referer('smart_cpt_importer_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'smart-cpt-importer')]);
        }

        if (empty($_FILES['csv_file']) || empty($_FILES['csv_file']['tmp_name'])) {
            wp_send_json_error(['message' => __('No file uploaded.', 'smart-cpt-importer')]);
        }

        $file = $_FILES['csv_file'];
        if (!isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            wp_send_json_error(['message' => __('File upload failed or was interrupted.', 'smart-cpt-importer')]);
        }

        $orig_name = isset($file['name']) ? sanitize_file_name(wp_unslash((string) $file['name'])) : '';
        $ext       = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            wp_send_json_error(['message' => __('Please upload a valid .csv file.', 'smart-cpt-importer')]);
        }

        $checked       = wp_check_filetype_and_ext($file['tmp_name'], $orig_name, ['csv' => 'text/csv']);
        $allowed_mimes = ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'text/comma-separated-values', 'application/octet-stream'];
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $detected_mime = finfo_file($finfo, $file['tmp_name']);
                finfo_close($finfo);
                if (is_string($detected_mime) && $detected_mime !== '' && !in_array($detected_mime, $allowed_mimes, true)) {
                    wp_send_json_error(['message' => __('Invalid CSV MIME type detected.', 'smart-cpt-importer')]);
                }
            }
        } elseif (!empty($checked['type']) && !in_array($checked['type'], $allowed_mimes, true)) {
            wp_send_json_error(['message' => __('Invalid CSV file type.', 'smart-cpt-importer')]);
        }

        // Reject binary payloads masquerading as .csv
        $sample = file_get_contents($file['tmp_name'], false, null, 0, 4096);
        if ($sample === false || trim($sample) === '' || strpos($sample, "\0") !== false) {
            wp_send_json_error(['message' => __('Uploaded file is empty or contains invalid binary content.', 'smart-cpt-importer')]);
        }

        $upload_dir = $this->get_upload_dir();
        if ($upload_dir === '') {
            wp_send_json_error(['message' => __('Upload directory is unavailable.', 'smart-cpt-importer')]);
        }

        $token = 'import_' . wp_generate_password(16, false, false);
        $dest_file = $upload_dir . '/' . $token . '.csv';

        if (!move_uploaded_file($file['tmp_name'], $dest_file)) {
            wp_send_json_error(['message' => __('Failed to save uploaded CSV file on server.', 'smart-cpt-importer')]);
        }

        // Parse file to count rows and extract headers
        $handle = fopen($dest_file, 'r');
        if (!$handle) {
            wp_delete_file($dest_file);
            wp_send_json_error(['message' => __('Unable to read the uploaded CSV file.', 'smart-cpt-importer')]);
        }

        // Auto-detect delimiter
        $this->rewind_csv($handle);
        $first_line = fgets($handle);
        if ($first_line === false || trim($first_line) === '') {
            fclose($handle);
            wp_delete_file($dest_file);
            wp_send_json_error(['message' => __('The CSV file is empty or unreadable.', 'smart-cpt-importer')]);
        }

        $delimiters = [',', ';', "\t"];
        $delimiter = ',';
        $max_count = 0;

        foreach ($delimiters as $delim) {
            $count = count(str_getcsv($first_line, $delim, '"', ''));
            if ($count > $max_count) {
                $max_count = $count;
                $delimiter = $delim;
            }
        }

        // Rewind and read headers
        $this->rewind_csv($handle);
        $headers = fgetcsv($handle, 0, $delimiter, '"', '');

        if (empty($headers)) {
            fclose($handle);
            wp_delete_file($dest_file);
            wp_send_json_error(['message' => __('The CSV file has no header row.', 'smart-cpt-importer')]);
        }

        // Clean UTF-8 BOM mark if present without destroying non-ASCII headers
        $headers[0] = $this->clean_first_header($headers[0]);

        $total_rows = 0;
        $preview_row = null;
        $rows_summary = [];

        // Identify title index
        $title_index = 0;
        foreach ($headers as $idx => $h) {
            $h_clean = strtolower(trim($h));
            if (in_array($h_clean, ['post_title', 'title', 'name'], true)) {
                $title_index = $idx;
                break;
            }
        }

        while (($data = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            // Skip empty rows
            if (empty(array_filter($data, 'strlen'))) {
                continue;
            }
            if ($total_rows === 0) {
                $preview_row = array_combine(
                    array_slice($headers, 0, count($data)),
                    array_slice($data, 0, count($headers))
                );
            }

            // Build bounded summary record for client accordion preview (cap at 1,000 rows & 200 chars/cell to prevent browser/PHP OOM)
            if ($total_rows < 1000) {
                $row_title = isset($data[$title_index]) ? $data[$title_index] : ('Row #' . ($total_rows + 1));
                $row_cols  = [];
                foreach ($headers as $c_idx => $c_name) {
                    if ($c_name === 'post_content' || $c_name === 'post_excerpt') {
                        continue;
                    }
                    $cell_val = isset($data[$c_idx]) ? (string) $data[$c_idx] : '';
                    if (strlen($cell_val) > 200) {
                        $cell_val = substr($cell_val, 0, 197) . '...';
                    }
                    $row_cols[$c_name] = $cell_val;
                }

                $rows_summary[] = [
                    'index' => $total_rows + 1,
                    'title' => $row_title,
                    'cols'  => $row_cols
                ];
            }

            $total_rows++;
        }
        fclose($handle);

        wp_send_json_success([
            'file_token'   => $token,
            'file_name'    => sanitize_file_name($file['name']),
            'delimiter'    => $delimiter,
            'total_rows'   => $total_rows,
            'headers'      => $headers,
            'preview_row'  => $preview_row,
            'rows_summary' => $rows_summary,
            'message'      => sprintf(__('CSV uploaded successfully. Found %d records.', 'smart-cpt-importer'), $total_rows)
        ]);
    }

    /**
     * Handle Fetching Post Type Schema & Meta Slugs
     */
    public function handle_get_fields() {
        check_ajax_referer('smart_cpt_importer_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'smart-cpt-importer')]);
        }

        $post_type = sanitize_key(wp_unslash($_POST['post_type'] ?? 'post'));
        if (!post_type_exists($post_type)) {
            wp_send_json_error(['message' => __('Invalid or unregistered post type.', 'smart-cpt-importer')]);
        }

        $admin  = new Smart_CPT_Admin(false);
        $schema = $admin->get_post_type_schema($post_type);

        wp_send_json_success($schema);
    }

    /**
     * Handle Batch Import via AJAX
     */
    public function handle_import_batch() {
        check_ajax_referer('smart_cpt_importer_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'smart-cpt-importer')]);
        }

        $raw_token      = isset($_POST['file_token']) ? wp_unslash((string) $_POST['file_token']) : '';
        $offset         = max(0, (int) ($_POST['offset'] ?? 0));
        $batch_size     = max(1, min(50, (int) ($_POST['batch_size'] ?? 3)));
        $post_type      = sanitize_key(wp_unslash($_POST['post_type'] ?? 'post'));
        $post_status    = sanitize_key(wp_unslash($_POST['post_status'] ?? 'publish'));
        $duplicate_mode = sanitize_key(wp_unslash($_POST['duplicate_mode'] ?? 'update'));

        // Strictly allowlist delimiter (preserve "\t" — sanitize_text_field would strip tab to empty string!)
        $raw_delim = isset($_POST['delimiter']) ? (string) wp_unslash($_POST['delimiter']) : ',';
        $delimiter = in_array($raw_delim, [',', ';', "\t"], true) ? $raw_delim : ',';

        // Optional targeted 1-based row indices (used by Retry Failed Rows)
        $target_row_indices = [];
        if (!empty($_POST['row_indices'])) {
            $raw_indices = is_array($_POST['row_indices']) ? wp_unslash($_POST['row_indices']) : json_decode((string) wp_unslash($_POST['row_indices']), true);
            if (is_array($raw_indices)) {
                $target_row_indices = array_values(array_unique(array_filter(array_map('absint', $raw_indices))));
            }
        }

        // Parse optional custom mappings sent from UI
        $mapping = [];
        if (!empty($_POST['mapping'])) {
            $raw_mapping = is_array($_POST['mapping']) ? wp_unslash($_POST['mapping']) : json_decode((string) wp_unslash($_POST['mapping']), true);
            if (is_array($raw_mapping)) {
                foreach ($raw_mapping as $mk => $mv) {
                    $clean_k = sanitize_text_field((string) $mk);
                    $clean_v = sanitize_text_field((string) $mv);
                    if ($clean_k !== '' && $clean_v !== '') {
                        $mapping[$clean_k] = $clean_v;
                    }
                }
            }
        }

        $repeater_mapping = [];
        if (!empty($_POST['repeater_mapping'])) {
            $raw_rep = is_array($_POST['repeater_mapping']) ? wp_unslash($_POST['repeater_mapping']) : json_decode((string) wp_unslash($_POST['repeater_mapping']), true);
            if (is_array($raw_rep)) {
                $repeater_mapping = $raw_rep;
            }
        }

        // Parse global taxonomy override if set
        $global_taxonomy = [];
        if (!empty($_POST['global_taxonomy'])) {
            $raw_gt = is_array($_POST['global_taxonomy']) ? wp_unslash($_POST['global_taxonomy']) : json_decode((string) wp_unslash($_POST['global_taxonomy']), true);
            if (is_array($raw_gt) && !empty($raw_gt['taxonomy']) && !empty($raw_gt['term'])) {
                $gt_tax  = sanitize_key((string) $raw_gt['taxonomy']);
                $gt_term = is_array($raw_gt['term'])
                    ? array_map('sanitize_text_field', $raw_gt['term'])
                    : sanitize_text_field((string) $raw_gt['term']);
                if ($gt_tax !== '' && !empty($gt_term)) {
                    $global_taxonomy = [
                        'taxonomy' => $gt_tax,
                        'term'     => $gt_term,
                    ];
                }
            }
        }

        $file_path = $this->resolve_staged_csv_path($raw_token);
        if ($file_path === '') {
            wp_send_json_error(['message' => __('Invalid file token.', 'smart-cpt-importer')]);
        }

        if (!file_exists($file_path)) {
            wp_send_json_error(['message' => __('Import file not found. Please re-upload.', 'smart-cpt-importer')]);
        }

        $handle = fopen($file_path, 'r');
        if (!$handle) {
            wp_send_json_error(['message' => __('Could not open CSV file.', 'smart-cpt-importer')]);
        }

        // Read header row
        $this->rewind_csv($handle);
        $headers = fgetcsv($handle, 0, $delimiter, '"', '');
        if (empty($headers)) {
            fclose($handle);
            wp_send_json_error(['message' => __('CSV header row is missing.', 'smart-cpt-importer')]);
        }
        $headers[0] = $this->clean_first_header($headers[0]);

        $importer = new Smart_CPT_Importer();
        $import_options = [
            'post_type'        => $post_type,
            'post_status'      => $post_status,
            'duplicate_mode'   => $duplicate_mode,
            'mapping'          => $mapping,
            'repeater_mapping' => $repeater_mapping,
            'global_taxonomy'  => $global_taxonomy,
        ];

        $results        = [];
        $rows_processed = 0;

        if (!empty($target_row_indices)) {
            $target_lookup = array_flip($target_row_indices);
            $max_target    = max($target_row_indices);
            $row_num       = 0;

            while (($row_data = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                if (empty(array_filter($row_data, 'strlen'))) {
                    continue;
                }
                $row_num++;
                if (!isset($target_lookup[$row_num])) {
                    if ($row_num >= $max_target) {
                        break;
                    }
                    continue;
                }

                $row_assoc    = [];
                $header_count = count($headers);
                for ($i = 0; $i < $header_count; $i++) {
                    $row_assoc[$headers[$i]] = isset($row_data[$i]) ? $row_data[$i] : '';
                }

                $import_options['row_index'] = $row_num;
                $res = $importer->import_row($row_assoc, $import_options);
                $res['row_index'] = $row_num;
                $results[] = $res;
                $rows_processed++;
            }

            fclose($handle);
            wp_send_json_success([
                'offset'         => $offset,
                'next_offset'    => $offset + $rows_processed,
                'rows_processed' => $rows_processed,
                'is_finished'    => true,
                'results'        => $results,
            ]);
        }

        // Seek to the requested offset
        $current_index = 0;
        while ($current_index < $offset && !feof($handle)) {
            $discard = fgetcsv($handle, 0, $delimiter, '"', '');
            if (!empty(array_filter((array) $discard, 'strlen'))) {
                $current_index++;
            }
        }

        while ($rows_processed < $batch_size && ($row_data = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            // Skip empty rows
            if (empty(array_filter($row_data, 'strlen'))) {
                continue;
            }

            // Combine header with data safely
            $row_assoc = [];
            $header_count = count($headers);
            $data_count = count($row_data);

            for ($i = 0; $i < $header_count; $i++) {
                $col_name = $headers[$i];
                $col_val = isset($row_data[$i]) ? $row_data[$i] : '';
                $row_assoc[$col_name] = $col_val;
            }

            $current_row_index = $offset + $rows_processed + 1;
            $import_options['row_index'] = $current_row_index;

            $res = $importer->import_row($row_assoc, $import_options);
            $res['row_index'] = $current_row_index;
            $results[] = $res;
            $rows_processed++;
        }

        $is_eof = feof($handle);
        fclose($handle);

        $next_offset = $offset + $rows_processed;

        wp_send_json_success([
            'offset'          => $offset,
            'next_offset'     => $next_offset,
            'rows_processed'  => $rows_processed,
            'is_finished'     => ($rows_processed === 0 || $is_eof),
            'results'         => $results
        ]);
    }

    /**
     * Handle Cleanup of Temporary CSV
     */
    public function handle_cleanup() {
        check_ajax_referer('smart_cpt_importer_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'smart-cpt-importer')]);
        }

        $raw_token = isset($_POST['file_token']) ? wp_unslash((string) $_POST['file_token']) : '';
        $file_path = $this->resolve_staged_csv_path($raw_token);
        if ($file_path !== '' && file_exists($file_path)) {
            wp_delete_file($file_path);
        }

        wp_send_json_success(['message' => __('Temporary files cleaned up.', 'smart-cpt-importer')]);
    }
}
