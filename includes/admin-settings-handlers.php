<?php
/**
 * Admin Settings POST/AJAX handlers and CSV import/export utilities.
 */

if (!defined('ABSPATH')) exit;

// ОБРАБОТЧИКИ IMPORT / EXPORT И AJAX
// ---------------------------------------------------------

if (!function_exists('dashd_csv_safe_value')) {
    /**
     * Prevent CSV/Excel formula injection for exported user/content data.
     */
    function dashd_csv_safe_value($value) {
        if (is_null($value)) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            $string = (string) $value;
        } else {
            $string = wp_json_encode($value);
            if (!is_string($string)) {
                $string = '';
            }
        }

        $string = str_replace("\0", '', $string);
        $left_trimmed = ltrim($string);

        if ($left_trimmed === '') {
            return $string;
        }

        // Keep plain numbers as-is to avoid changing numeric semantics in CSV.
        if (is_numeric(str_replace(',', '.', $left_trimmed))) {
            return $string;
        }

        // If a cell can be interpreted as formula in spreadsheet apps, prefix apostrophe.
        if (preg_match('/^[\t\r\n]/', $string) === 1 || preg_match('/^[=\+@\-]/', $left_trimmed) === 1) {
            return "'" . $string;
        }

        return $string;
    }
}

if (!function_exists('dashd_csv_safe_row')) {
    function dashd_csv_safe_row(array $row) {
        return array_map('dashd_csv_safe_value', $row);
    }
}

if (!function_exists('dashd_admin_csv_upload_error_message')) {
    function dashd_admin_csv_upload_error_message($error_code) {
        $error_code = (int) $error_code;
        switch ($error_code) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return __('Uploaded file is too large.', 'dashd-analytics-pro');
            case UPLOAD_ERR_PARTIAL:
                return __('File upload was interrupted. Please try again.', 'dashd-analytics-pro');
            case UPLOAD_ERR_NO_FILE:
                return __('No file uploaded.', 'dashd-analytics-pro');
            case UPLOAD_ERR_NO_TMP_DIR:
            case UPLOAD_ERR_CANT_WRITE:
            case UPLOAD_ERR_EXTENSION:
                return __('Server could not process uploaded file.', 'dashd-analytics-pro');
            case UPLOAD_ERR_OK:
            default:
                return __('Unable to upload file.', 'dashd-analytics-pro');
        }
    }
}

if (!function_exists('dashd_admin_validate_uploaded_csv')) {
    /**
     * Validate uploaded CSV file and return tmp path.
     */
    function dashd_admin_validate_uploaded_csv($field_name, $max_bytes = 0) {
        $field_name = (string) $field_name;
        if ($field_name === '' || empty($_FILES[$field_name]) || !is_array($_FILES[$field_name])) {
            wp_die(__('No file uploaded.', 'dashd-analytics-pro'));
        }

        $upload = $_FILES[$field_name];
        $error_code = isset($upload['error']) ? (int) $upload['error'] : UPLOAD_ERR_NO_FILE;
        if ($error_code !== UPLOAD_ERR_OK) {
            wp_die(dashd_admin_csv_upload_error_message($error_code));
        }

        $tmp_path = isset($upload['tmp_name']) ? (string) $upload['tmp_name'] : '';
        if ($tmp_path === '' || !is_uploaded_file($tmp_path) || !is_readable($tmp_path)) {
            wp_die(__('Uploaded file is not readable.', 'dashd-analytics-pro'));
        }

        $file_name = isset($upload['name']) ? (string) $upload['name'] : '';
        $extension = strtolower((string) pathinfo($file_name, PATHINFO_EXTENSION));
        if ($extension !== 'csv') {
            wp_die(__('Only CSV files are allowed.', 'dashd-analytics-pro'));
        }

        $size = isset($upload['size']) ? (int) $upload['size'] : 0;
        if ($size <= 0) {
            wp_die(__('Uploaded CSV is empty.', 'dashd-analytics-pro'));
        }

        $max_bytes = (int) $max_bytes;
        if ($max_bytes > 0 && $size > $max_bytes) {
            wp_die(__('CSV file is too large.', 'dashd-analytics-pro'));
        }

        // Lightweight MIME checks (allow common CSV MIME variants).
        $allowed_mimes = [
            'text/csv',
            'text/plain',
            'text/x-csv',
            'application/csv',
            'application/vnd.ms-excel',
            'application/octet-stream',
        ];

        $client_mime = isset($upload['type']) ? strtolower(trim((string) $upload['type'])) : '';
        if ($client_mime !== '' && !in_array($client_mime, $allowed_mimes, true) && strpos($client_mime, 'text/') !== 0) {
            wp_die(__('Invalid file type. Please upload a valid CSV.', 'dashd-analytics-pro'));
        }

        if (function_exists('finfo_open') && defined('FILEINFO_MIME_TYPE')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $detected_mime = @finfo_file($finfo, $tmp_path);
                @finfo_close($finfo);

                if (is_string($detected_mime) && $detected_mime !== '') {
                    $detected_mime = strtolower(trim($detected_mime));
                    if (!in_array($detected_mime, $allowed_mimes, true) && strpos($detected_mime, 'text/') !== 0) {
                        wp_die(__('Invalid file type. Please upload a valid CSV.', 'dashd-analytics-pro'));
                    }
                }
            }
        }

        return $tmp_path;
    }
}

if (!function_exists('dashd_admin_limit_text')) {
    /**
     * Trim and limit text length for DB varchar safety.
     */
    function dashd_admin_limit_text($value, $max_len = 255) {
        $value = sanitize_text_field((string) $value);
        $max_len = max(1, (int) $max_len);

        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max_len);
        }

        return substr($value, 0, $max_len);
    }
}

add_action('admin_post_dashd_export_leads', 'dashd_handle_export_leads');
function dashd_handle_export_leads() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }
    check_admin_referer('dashd_export_leads', 'dashd_export_leads_nonce');
    global $wpdb;

    $total_leads = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}dashd_leads");
    if ($total_leads < 1) wp_die(__('No leads found.', 'dashd-analytics-pro'));

    if (function_exists('nocache_headers')) {
        nocache_headers();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dashd_leads_' . current_time('Y-m-d') . '.csv"');

    $output = fopen('php://output', 'w');
    fputs($output, $bom = (chr(0xEF) . chr(0xBB) . chr(0xBF)));
    fputcsv($output, ['email', 'download_type', 'widget_source', 'created_at']);

    $chunk = 1000;
    for ($offset = 0; $offset < $total_leads; $offset += $chunk) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT email, download_type, widget_source, created_at FROM {$wpdb->prefix}dashd_leads ORDER BY created_at DESC LIMIT %d OFFSET %d",
            $chunk,
            $offset
        ), ARRAY_A);
        if (empty($rows)) break;
        foreach ($rows as $row) {
            fputcsv($output, dashd_csv_safe_row($row));
        }
    }
    fclose($output);
    exit;
}

add_action('admin_post_dashd_add_source', function() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die();
    }
    check_admin_referer('dashd_add_source', 'dashd_add_source_nonce');
    global $wpdb;
    
    // Подготавливаем Headers (убираем экранирование слешей от WP)
    $source_key_raw = isset($_POST['s_key']) ? wp_unslash((string) $_POST['s_key']) : '';
    $source_type_raw = isset($_POST['s_type']) ? wp_unslash((string) $_POST['s_type']) : 'csv';
    $source_label_raw = isset($_POST['s_label']) ? wp_unslash((string) $_POST['s_label']) : '';
    $source_url_raw = isset($_POST['s_url']) ? wp_unslash((string) $_POST['s_url']) : '';
    $api_method_raw = isset($_POST['s_method']) ? wp_unslash((string) $_POST['s_method']) : 'GET';
    $headers_raw = isset($_POST['s_headers']) ? wp_unslash((string) $_POST['s_headers']) : '';

    $source_key = function_exists('dashd_normalize_source_key')
        ? dashd_normalize_source_key($source_key_raw)
        : sanitize_key($source_key_raw);
    $source_type = function_exists('dashd_normalize_source_type') ? dashd_normalize_source_type($source_type_raw) : sanitize_key($source_type_raw);
    $source_label = function_exists('dashd_admin_limit_text')
        ? dashd_admin_limit_text($source_label_raw, 255)
        : sanitize_text_field($source_label_raw);
    $source_url = function_exists('dashd_sanitize_source_url') ? dashd_sanitize_source_url($source_url_raw) : esc_url_raw($source_url_raw);
    $api_method = function_exists('dashd_normalize_http_method') ? dashd_normalize_http_method($api_method_raw) : sanitize_text_field($api_method_raw);
    $headers = function_exists('dashd_sanitize_source_headers') ? dashd_sanitize_source_headers($headers_raw) : '';

    if ($source_key === '' || $source_label === '' || $source_url === '' || (trim($headers_raw) !== '' && $headers === '')) {
        wp_safe_redirect(admin_url("admin.php?page=dashd-settings&tab=sources&status=source_invalid"));
        exit;
    }

    $inserted = $wpdb->insert(dashd_table('settings'), [
        'source_key'   => $source_key,
        'source_type'  => $source_type,
        'source_label' => $source_label,
        'source_url'   => $source_url,
        'api_method'   => $api_method,
        'api_headers'  => $headers
    ]);
    if ($inserted === false) {
        wp_redirect(admin_url("admin.php?page=dashd-settings&tab=sources&status=source_exists"));
        exit;
    }
    if (function_exists('dashd_clear_all_caches')) dashd_clear_all_caches();
    wp_redirect(admin_url("admin.php?page=dashd-settings&tab=sources"));
    exit;
});

add_action('admin_post_dashd_delete_source', function() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die();
    }
    $source_id = intval($_POST['id'] ?? 0);
    check_admin_referer('dashd_delete_source_' . $source_id, 'dashd_delete_source_nonce');
    global $wpdb;
    $wpdb->delete(dashd_table('settings'), ['id' => intval($_POST['id'])]);
    if (function_exists('dashd_clear_all_caches')) dashd_clear_all_caches();
    wp_redirect(admin_url("admin.php?page=dashd-settings&tab=sources"));
    exit;
});

add_action('admin_post_dashd_update_source', function() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }

    global $wpdb;
    $source_id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    if ($source_id <= 0) {
        wp_redirect(admin_url('admin.php?page=dashd-settings&tab=sources&status=source_not_found'));
        exit;
    }

    check_admin_referer('dashd_update_source_' . $source_id, 'dashd_update_source_nonce');

    $return_source_filter = isset($_POST['return_source_filter'])
        ? (function_exists('dashd_normalize_source_key')
            ? dashd_normalize_source_key((string) $_POST['return_source_filter'])
            : sanitize_key((string) $_POST['return_source_filter']))
        : '';
    $return_per_page = isset($_POST['return_per_page']) ? max(1, (int) $_POST['return_per_page']) : 50;
    $return_orderby = isset($_POST['return_orderby']) ? sanitize_key((string) $_POST['return_orderby']) : 'data_year';
    if (!in_array($return_orderby, ['data_year', 'ind', 'cty'], true)) {
        $return_orderby = 'data_year';
    }
    $return_order = (isset($_POST['return_order']) && strtoupper((string) $_POST['return_order']) === 'ASC') ? 'ASC' : 'DESC';
    $return_paged = isset($_POST['return_paged']) ? max(1, (int) $_POST['return_paged']) : 1;

    $build_return_url = static function($status) use ($return_source_filter, $return_per_page, $return_orderby, $return_order, $return_paged, $source_id) {
        $args = [
            'page' => 'dashd-settings',
            'tab' => 'sources',
            'status' => sanitize_key((string) $status),
            'source_filter' => $return_source_filter,
            'per_page' => $return_per_page,
            'orderby' => $return_orderby,
            'order' => $return_order,
            'paged' => $return_paged,
            'edit_source' => $source_id,
        ];
        return add_query_arg($args, admin_url('admin.php'));
    };

    $existing = $wpdb->get_row($wpdb->prepare("SELECT id, source_key, api_headers FROM " . dashd_table('settings') . " WHERE id = %d", $source_id));
    if (!$existing || empty($existing->id)) {
        wp_safe_redirect($build_return_url('source_not_found'));
        exit;
    }

    $source_type_raw = isset($_POST['s_type']) ? wp_unslash((string) $_POST['s_type']) : 'csv';
    $source_label_raw = isset($_POST['s_label']) ? wp_unslash((string) $_POST['s_label']) : '';
    $source_url_raw = isset($_POST['s_url']) ? wp_unslash((string) $_POST['s_url']) : '';
    $api_method_raw = isset($_POST['s_method']) ? wp_unslash((string) $_POST['s_method']) : 'GET';
    $headers_raw = isset($_POST['s_headers']) ? wp_unslash((string) $_POST['s_headers']) : '';
    $clear_headers = !empty($_POST['s_headers_clear']);

    $source_type = function_exists('dashd_normalize_source_type') ? dashd_normalize_source_type($source_type_raw) : sanitize_key($source_type_raw);
    $source_label = function_exists('dashd_admin_limit_text') ? dashd_admin_limit_text($source_label_raw, 255) : sanitize_text_field($source_label_raw);
    $source_url = function_exists('dashd_sanitize_source_url') ? dashd_sanitize_source_url($source_url_raw) : esc_url_raw($source_url_raw);
    $api_method = function_exists('dashd_normalize_http_method') ? dashd_normalize_http_method($api_method_raw) : sanitize_text_field($api_method_raw);

    if ($clear_headers) {
        $headers = '';
    } elseif (trim($headers_raw) !== '') {
        $headers = function_exists('dashd_sanitize_source_headers') ? dashd_sanitize_source_headers($headers_raw) : '';
        if ($headers === '') {
            wp_safe_redirect($build_return_url('source_update_invalid'));
            exit;
        }
    } else {
        $headers = (string) ($existing->api_headers ?? '');
    }

    if ($source_label === '' || $source_url === '') {
        wp_safe_redirect($build_return_url('source_update_invalid'));
        exit;
    }

    $updated = $wpdb->update(
        dashd_table('settings'),
        [
            'source_type' => $source_type,
            'source_label' => $source_label,
            'source_url' => $source_url,
            'api_method' => $api_method,
            'api_headers' => $headers,
        ],
        ['id' => $source_id]
    );

    if ($updated === false) {
        wp_redirect($build_return_url('source_update_invalid'));
        exit;
    }

    if (function_exists('dashd_clear_all_caches')) {
        dashd_clear_all_caches();
    }

    $success_url = add_query_arg(
        [
            'page' => 'dashd-settings',
            'tab' => 'sources',
            'status' => 'source_updated',
            'source_filter' => $return_source_filter,
            'per_page' => $return_per_page,
            'orderby' => $return_orderby,
            'order' => $return_order,
            'paged' => $return_paged,
        ],
        admin_url('admin.php')
    );
    wp_redirect($success_url);
    exit;
});

add_action('wp_ajax_dashd_update_raw_value', 'dashd_handle_update_raw_value');
function dashd_handle_update_raw_value() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST', true);
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(true);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }
    check_ajax_referer('dashd_update_raw_value', 'nonce');
    global $wpdb;
    
    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    if ($id <= 0) {
        wp_send_json_error(['msg' => __('Invalid record ID.', 'dashd-analytics-pro')]);
    }

    $raw_val = isset($_POST['val']) ? (string) wp_unslash($_POST['val']) : '';
    $val = function_exists('dashd_parse_numeric_value') ? dashd_parse_numeric_value($raw_val) : null;
    if ($val === null) {
        wp_send_json_error(['msg' => __('Invalid numeric value or out of allowed range.', 'dashd-analytics-pro')]);
    }

    if (function_exists('dashd_network_sync_lock') && !dashd_network_sync_lock()) {
        wp_send_json_error(['msg' => __('Another data operation is currently running. Please try again.', 'dashd-analytics-pro')], 409);
    }

    try {
        $current_val = $wpdb->get_var($wpdb->prepare(
            "SELECT val FROM " . dashd_table('data_records') . " WHERE id=%d",
            $id
        ));
        if ($current_val === null) {
            wp_send_json_error(['msg' => __('Raw data record not found.', 'dashd-analytics-pro')]);
        }
        $now_mysql = current_time('mysql');
        $updated = (float) $current_val === $val ? 0 : $wpdb->update(
            dashd_table('data_records'),
            ['val' => $val, 'record_date' => $now_mysql],
            ['id' => $id]
        );
        
        if ($updated !== false) {
            if ($updated > 0 && function_exists('dashd_process_calculated_indicators')) {
                dashd_process_calculated_indicators($now_mysql);
            }
            if (function_exists('dashd_clear_all_caches')) dashd_clear_all_caches();
            wp_send_json_success([
                'formatted' => number_format($val, 2, '.', ' '),
                'is_negative' => $val < 0,
            ]);
        } else {
            wp_send_json_error();
        }
    } finally {
        if (function_exists('dashd_network_sync_unlock')) {
            dashd_network_sync_unlock();
        }
    }
}

add_action('wp_ajax_dashd_delete_raw_records', 'dashd_handle_delete_raw_records');
function dashd_handle_delete_raw_records() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST', true);
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(true);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }
    check_ajax_referer('dashd_delete_raw_records', 'nonce');
    global $wpdb;

    $ids_raw = isset($_POST['ids']) ? (string) wp_unslash($_POST['ids']) : '';
    $ids = [];
    foreach (preg_split('/[,\s]+/', $ids_raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
        $id = (int) $part;
        if ($id > 0) {
            $ids[$id] = $id;
        }
        if (count($ids) >= 1000) {
            break;
        }
    }
    $ids = array_values($ids);

    if (empty($ids)) {
        wp_send_json_error(['msg' => __('No valid record IDs provided.', 'dashd-analytics-pro')]);
    }

    if (function_exists('dashd_network_sync_lock') && !dashd_network_sync_lock()) {
        wp_send_json_error(['msg' => __('Another data operation is currently running. Please try again.', 'dashd-analytics-pro')], 409);
    }

    try {
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $sql = "DELETE FROM " . dashd_table('data_records') . " WHERE id IN ($placeholders)";
        $deleted = $wpdb->query($wpdb->prepare($sql, ...$ids));

        if ($deleted === false) {
            wp_send_json_error(['msg' => __('Failed to delete records.', 'dashd-analytics-pro')]);
        }

        if ($deleted > 0 && function_exists('dashd_process_calculated_indicators')) {
            dashd_process_calculated_indicators(current_time('mysql'));
        }
        if (function_exists('dashd_clear_all_caches')) {
            dashd_clear_all_caches();
        }

        wp_send_json_success([
            'deleted' => (int) $deleted,
            'ids' => $ids,
        ]);
    } finally {
        if (function_exists('dashd_network_sync_unlock')) {
            dashd_network_sync_unlock();
        }
    }
}

add_action('wp_ajax_dashd_add_raw_record', 'dashd_handle_add_raw_record');
function dashd_handle_add_raw_record() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST', true);
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(true);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }
    check_ajax_referer('dashd_add_raw_record', 'nonce');
    global $wpdb;

    $source_key = isset($_POST['source_key'])
        ? (function_exists('dashd_normalize_source_key') ? dashd_normalize_source_key((string) wp_unslash($_POST['source_key'])) : sanitize_key((string) wp_unslash($_POST['source_key'])))
        : '';
    if ($source_key === '') {
        wp_send_json_error(['msg' => __('Invalid source key.', 'dashd-analytics-pro')]);
    }

    $source_exists = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM " . dashd_table('settings') . " WHERE source_key = %s",
        $source_key
    ));
    if ($source_exists < 1) {
        wp_send_json_error(['msg' => __('Source does not exist.', 'dashd-analytics-pro')]);
    }

    $indicator_id = isset($_POST['indicator_id']) ? (int) $_POST['indicator_id'] : 0;
    $country_id = isset($_POST['country_id']) ? (int) $_POST['country_id'] : 0;
    $data_year = isset($_POST['data_year']) ? (int) $_POST['data_year'] : 0;
    $data_quarter = isset($_POST['data_quarter']) ? strtoupper(trim((string) wp_unslash($_POST['data_quarter']))) : '';
    $raw_val = isset($_POST['val']) ? (string) wp_unslash($_POST['val']) : '';

    if ($indicator_id <= 0 || $country_id <= 0) {
        wp_send_json_error(['msg' => __('Invalid indicator or country.', 'dashd-analytics-pro')]);
    }
    if ($data_year < 1900 || $data_year > 2100) {
        wp_send_json_error(['msg' => __('Invalid year.', 'dashd-analytics-pro')]);
    }
    if (!in_array($data_quarter, ['Q1', 'Q2', 'Q3', 'Q4'], true)) {
        wp_send_json_error(['msg' => __('Invalid quarter.', 'dashd-analytics-pro')]);
    }

    $val = function_exists('dashd_parse_numeric_value') ? dashd_parse_numeric_value($raw_val) : null;
    if ($val === null) {
        wp_send_json_error(['msg' => __('Invalid numeric value or out of allowed range.', 'dashd-analytics-pro')]);
    }

    if (function_exists('dashd_network_sync_lock') && !dashd_network_sync_lock()) {
        wp_send_json_error(['msg' => __('Another data operation is currently running. Please try again.', 'dashd-analytics-pro')], 409);
    }

    try {
        $indicator_exists = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . dashd_table('indicators') . " WHERE id = %d",
            $indicator_id
        ));
        $country_exists = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . dashd_table('countries') . " WHERE id = %d",
            $country_id
        ));
        if ($indicator_exists < 1 || $country_exists < 1) {
            wp_send_json_error(['msg' => __('Selected indicator or country does not exist.', 'dashd-analytics-pro')]);
        }

        $existing_record = $wpdb->get_row($wpdb->prepare(
            "SELECT id, val FROM " . dashd_table('data_records') . "
             WHERE source_key=%s AND indicator_id=%d AND country_id=%d AND data_year=%d AND data_quarter=%s
             LIMIT 1",
            $source_key,
            $indicator_id,
            $country_id,
            $data_year,
            $data_quarter
        ));
        $existing_id = $existing_record ? (int) $existing_record->id : 0;

        $now_mysql = current_time('mysql');
        $result = false;
        $mode = 'inserted';
        if ($existing_id > 0) {
            if ((float) $existing_record->val === $val) {
                $result = 0;
                $mode = 'unchanged';
            } else {
                $result = $wpdb->update(
                    dashd_table('data_records'),
                    ['val' => $val, 'record_date' => $now_mysql],
                    ['id' => $existing_id]
                );
                $mode = 'updated';
            }
        } else {
            $result = $wpdb->insert(
                dashd_table('data_records'),
                [
                    'source_key' => $source_key,
                    'indicator_id' => $indicator_id,
                    'country_id' => $country_id,
                    'data_year' => $data_year,
                    'data_quarter' => $data_quarter,
                    'val' => $val,
                    'record_date' => $now_mysql,
                ],
                ['%s', '%d', '%d', '%d', '%s', '%f', '%s']
            );
        }

        if ($result === false) {
            wp_send_json_error(['msg' => __('Failed to save raw data point.', 'dashd-analytics-pro')]);
        }

        if ($mode !== 'unchanged' && function_exists('dashd_process_calculated_indicators')) {
            dashd_process_calculated_indicators($now_mysql);
        }
        if (function_exists('dashd_clear_all_caches')) {
            dashd_clear_all_caches();
        }

        $saved_id = $existing_id > 0 ? $existing_id : (int) $wpdb->insert_id;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT r.id, r.data_year, r.data_quarter, r.val, i.name_en AS ind, c.name_en AS cty
             FROM " . dashd_table('data_records') . " r
             JOIN " . dashd_table('indicators') . " i ON r.indicator_id = i.id
             JOIN " . dashd_table('countries') . " c ON r.country_id = c.id
             WHERE r.id = %d
             LIMIT 1",
            $saved_id
        ));

        $row_payload = null;
        if ($row) {
            $row_payload = [
                'id' => (int) $row->id,
                'period' => (string) $row->data_quarter . ' ' . (string) $row->data_year,
                'indicator' => (string) $row->ind,
                'country' => (string) $row->cty,
                'val_raw' => (string) $row->val,
                'val_formatted' => number_format((float) $row->val, 2, '.', ' '),
                'is_negative' => ((float) $row->val) < 0,
            ];
        }

        wp_send_json_success([
            'mode' => $mode,
            'id' => $saved_id,
            'row' => $row_payload,
        ]);
    } finally {
        if (function_exists('dashd_network_sync_unlock')) {
            dashd_network_sync_unlock();
        }
    }
}

add_action('admin_post_dashd_export_csv', 'dashd_handle_export_csv');
function dashd_handle_export_csv() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }
    check_admin_referer('dashd_export_csv', 'dashd_export_csv_nonce');
    global $wpdb;
    
    $tab = sanitize_key($_POST['tab'] ?? 'sources');
    if ($tab === 'countries') {
        $results = $wpdb->get_results("SELECT * FROM " . dashd_table('countries'), ARRAY_A);
    } elseif ($tab === 'indicators') {
        $results = $wpdb->get_results("SELECT * FROM " . dashd_table('indicators'), ARRAY_A);
    } else {
        // Never export api_headers secrets in plaintext CSV.
        $results = $wpdb->get_results("SELECT id, source_key, source_label, source_url, source_type, api_method, sync_interval, last_sync FROM " . dashd_table('settings'), ARRAY_A);
    }
    if (empty($results)) wp_die(__('No data to export in this tab.', 'dashd-analytics-pro'));

    if (function_exists('nocache_headers')) {
        nocache_headers();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dashd_' . $tab . '_export_' . current_time('Y-m-d') . '.csv"');

    $output = fopen('php://output', 'w');
    fputs($output, $bom =( chr(0xEF) . chr(0xBB) . chr(0xBF) )); 
    fputcsv($output, dashd_csv_safe_row(array_keys($results[0]))); 
    foreach ($results as $row) {
        fputcsv($output, dashd_csv_safe_row($row));
    }
    fclose($output);
    exit;
}

add_action('admin_post_dashd_import_csv', 'dashd_handle_import_csv');
function dashd_handle_import_csv() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }
    check_admin_referer('dashd_import_csv', 'dashd_import_csv_nonce');
    global $wpdb;

    $tab = sanitize_key($_POST['tab'] ?? 'sources');
    if ($tab === 'countries') {
        $table = dashd_table('countries');
        $unique_key = 'name_en';
    } elseif ($tab === 'indicators') {
        $table = dashd_table('indicators');
        $unique_key = 'name_en';
    } else {
        $table = dashd_table('settings');
        $unique_key = 'source_key';
    }

    $known_sources = ['all' => true];
    $source_rows = $wpdb->get_col("SELECT source_key FROM " . dashd_table('settings'));
    if (is_array($source_rows)) {
        foreach ($source_rows as $src_key) {
            $normalized_key = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key((string) $src_key)
                : sanitize_key((string) $src_key);
            if ($normalized_key !== '') {
                $known_sources[$normalized_key] = true;
            }
        }
    }

    $default_csv_max_bytes = (defined('MB_IN_BYTES') ? MB_IN_BYTES : 1048576) * 2;
    $csv_max_bytes = (int) apply_filters('dashd_import_csv_max_bytes', $default_csv_max_bytes, $tab);
    $csv_max_rows = (int) apply_filters('dashd_import_csv_max_rows', 50000, $tab);
    $csv_max_columns = (int) apply_filters('dashd_import_csv_max_columns', 80, $tab);
    if ($csv_max_rows < 1) {
        $csv_max_rows = 1;
    }
    if ($csv_max_columns < 2) {
        $csv_max_columns = 2;
    }

    $tmp_path = dashd_admin_validate_uploaded_csv('csv_file', $csv_max_bytes);
    $file = fopen($tmp_path, 'rb');
    if (!is_resource($file)) {
        wp_die(__('Unable to read uploaded CSV file.', 'dashd-analytics-pro'));
    }
    $bom = fread($file, 3);
    if ($bom !== b"\xEF\xBB\xBF") rewind($file);

    $headers = fgetcsv($file, 0, ',', '"', '');
    if (!$headers) wp_die(__('Invalid or empty CSV file.', 'dashd-analytics-pro'));
    $headers = array_map('trim', $headers); 
    if (count($headers) > $csv_max_columns) {
        fclose($file);
        wp_die(__('CSV has too many columns.', 'dashd-analytics-pro'));
    }
    
    $imported_count = 0;
    $row_count = 0;
    while (($data = fgetcsv($file, 0, ',', '"', '')) !== false) {
        $row_count++;
        if ($row_count > $csv_max_rows) {
            break;
        }
        if (count($headers) !== count($data)) continue;
        $row = array_combine($headers, $data);
        if (!is_array($row)) continue;
        if (empty($row[$unique_key])) continue; 

        $key_value = sanitize_text_field((string) $row[$unique_key]);
        $update_data = [];

        // Harden imported source settings.
        if ($table === dashd_table('settings')) {
            $source_key = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key((string) ($row['source_key'] ?? $key_value))
                : sanitize_key((string) ($row['source_key'] ?? $key_value));
            $source_type = function_exists('dashd_normalize_source_type') ? dashd_normalize_source_type((string) ($row['source_type'] ?? 'csv')) : 'csv';
            $source_label = dashd_admin_limit_text((string) ($row['source_label'] ?? $source_key), 255);
            $source_url = function_exists('dashd_sanitize_source_url') ? dashd_sanitize_source_url((string) ($row['source_url'] ?? '')) : esc_url_raw((string) ($row['source_url'] ?? ''));
            $api_method = function_exists('dashd_normalize_http_method') ? dashd_normalize_http_method((string) ($row['api_method'] ?? 'GET')) : 'GET';
            $api_headers = function_exists('dashd_sanitize_source_headers') ? dashd_sanitize_source_headers((string) ($row['api_headers'] ?? '')) : '';

            if ($source_key === '' || $source_label === '' || $source_url === '') {
                continue;
            }

            $key_value = $source_key;
            $update_data = [
                'source_key'   => $source_key,
                'source_type'  => $source_type,
                'source_label' => $source_label,
                'source_url'   => $source_url,
                'api_method'   => $api_method,
                'api_headers'  => $api_headers
            ];
        } elseif ($table === dashd_table('indicators')) {
            $name_en = dashd_admin_limit_text((string) ($row['name_en'] ?? $key_value), 255);
            if ($name_en === '') {
                continue;
            }

            $target_source = sanitize_key((string) ($row['target_source'] ?? 'all'));
            if ($target_source === '' || !isset($known_sources[$target_source])) {
                $target_source = 'all';
            }

            $is_calculated = !empty($row['is_calculated']) ? 1 : 0;
            $formula_raw = (string) ($row['formula'] ?? '');
            $formula = $is_calculated
                ? (function_exists('dashd_normalize_calc_formula')
                    ? dashd_normalize_calc_formula($formula_raw)
                    : dashd_admin_limit_text($formula_raw, 255))
                : '';
            if ($is_calculated === 1 && $formula === '') {
                $is_calculated = 0;
            }
            $sort_order = isset($row['sort_order']) ? (int) $row['sort_order'] : 0;

            $key_value = $name_en;
            $update_data = [
                'name_en'       => $name_en,
                'name_uk'       => dashd_admin_limit_text((string) ($row['name_uk'] ?? ''), 255),
                'name_hy'       => dashd_admin_limit_text((string) ($row['name_hy'] ?? ''), 255),
                'name_ro'       => dashd_admin_limit_text((string) ($row['name_ro'] ?? ''), 255),
                'name_ka'       => dashd_admin_limit_text((string) ($row['name_ka'] ?? ''), 255),
                'is_calculated' => $is_calculated,
                'formula'       => $formula,
                'target_source' => $target_source,
                'sort_order'    => $sort_order,
            ];
        } else {
            // Countries dictionary: import only known fields (ignore unknown CSV columns).
            $name_en = dashd_admin_limit_text((string) ($row['name_en'] ?? $key_value), 255);
            if ($name_en === '') {
                continue;
            }

            $sort_order = isset($row['sort_order']) ? (int) $row['sort_order'] : 0;
            $key_value = $name_en;
            $update_data = [
                'name_en'    => $name_en,
                'name_uk'    => dashd_admin_limit_text((string) ($row['name_uk'] ?? ''), 255),
                'name_hy'    => dashd_admin_limit_text((string) ($row['name_hy'] ?? ''), 255),
                'name_ro'    => dashd_admin_limit_text((string) ($row['name_ro'] ?? ''), 255),
                'name_ka'    => dashd_admin_limit_text((string) ($row['name_ka'] ?? ''), 255),
                'flag_url'   => esc_url_raw((string) ($row['flag_url'] ?? '')),
                'sort_order' => $sort_order,
            ];
        }

        if (empty($update_data)) {
            continue;
        }

        $existing_id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE $unique_key = %s", $key_value));
        if ($existing_id > 0) {
            $updated = $wpdb->update($table, $update_data, ['id' => $existing_id]);
            if ($updated !== false) {
                $imported_count++;
            }
        } else {
            $inserted = $wpdb->insert($table, $update_data);
            if ($inserted !== false) {
                $imported_count++;
            }
        }
    }
    fclose($file);
    if (function_exists('dashd_clear_all_caches')) dashd_clear_all_caches();
    wp_redirect(admin_url("admin.php?page=dashd-settings&tab={$tab}&imported={$imported_count}"));
    exit;
}

add_action('admin_post_dashd_export_raw_data', 'dashd_handle_export_raw_data');
function dashd_handle_export_raw_data() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }
    check_admin_referer('dashd_export_raw_data', 'dashd_export_raw_data_nonce');
    global $wpdb;

    $total_rows = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . dashd_table('data_records'));
    if ($total_rows < 1) wp_die(__('No raw data found.', 'dashd-analytics-pro'));

    if (function_exists('nocache_headers')) {
        nocache_headers();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dashd_raw_data_' . current_time('Y-m-d') . '.csv"');

    $output = fopen('php://output', 'w');
    fputs($output, $bom = (chr(0xEF) . chr(0xBB) . chr(0xBF)));
    fputcsv($output, ['source_key', 'indicator', 'country', 'val', 'data_year', 'data_quarter', 'record_date']);

    $chunk = 1000;
    for ($offset = 0; $offset < $total_rows; $offset += $chunk) {
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT r.source_key, i.name_en as indicator, c.name_en as country, r.val, r.data_year, r.data_quarter, r.record_date
            FROM " . dashd_table('data_records') . " r
            JOIN " . dashd_table('indicators') . " i ON r.indicator_id = i.id
            JOIN " . dashd_table('countries') . " c ON r.country_id = c.id
            ORDER BY r.data_year DESC, r.data_quarter DESC, i.name_en ASC, r.id ASC
            LIMIT %d OFFSET %d
        ", $chunk, $offset), ARRAY_A);
        if (empty($rows)) break;
        foreach ($rows as $row) {
            fputcsv($output, dashd_csv_safe_row($row));
        }
    }
    fclose($output);
    exit;
}

add_action('admin_post_dashd_import_raw_data', 'dashd_handle_import_raw_data');
function dashd_handle_import_raw_data() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }
    check_admin_referer('dashd_import_raw_data', 'dashd_import_raw_data_nonce');
    global $wpdb;

    $default_raw_max_bytes = (defined('MB_IN_BYTES') ? MB_IN_BYTES : 1048576) * 8;
    $raw_max_bytes = (int) apply_filters('dashd_import_raw_max_bytes', $default_raw_max_bytes);
    $raw_max_rows = (int) apply_filters('dashd_import_raw_max_rows', 200000);
    $raw_max_columns = (int) apply_filters('dashd_import_raw_max_columns', 40);
    if ($raw_max_rows < 1) {
        $raw_max_rows = 1;
    }
    if ($raw_max_columns < 2) {
        $raw_max_columns = 2;
    }

    $tmp_path = dashd_admin_validate_uploaded_csv('csv_file', $raw_max_bytes);
    $file = fopen($tmp_path, 'rb');
    if (!is_resource($file)) {
        wp_die(__('Unable to read uploaded CSV file.', 'dashd-analytics-pro'));
    }
    $bom = fread($file, 3);
    if ($bom !== b"\xEF\xBB\xBF") rewind($file);

    $headers = fgetcsv($file, 0, ',', '"', '');
    if (!$headers) wp_die(__('Invalid CSV', 'dashd-analytics-pro'));
    $headers = array_map('trim', $headers);
    if (count($headers) > $raw_max_columns) {
        fclose($file);
        wp_die(__('CSV has too many columns.', 'dashd-analytics-pro'));
    }

    if (function_exists('dashd_network_sync_lock') && !dashd_network_sync_lock()) {
        fclose($file);
        wp_safe_redirect(admin_url('admin.php?page=dashd-settings&tab=sources&status=sync_busy'));
        exit;
    }

    $max_abs = (float) apply_filters('dashd_max_raw_value_abs', 1e12);
    if ($max_abs <= 0 || !is_finite($max_abs)) {
        $max_abs = 1e12;
    }

    $known_sources_raw = $wpdb->get_col("SELECT source_key FROM " . dashd_table('settings'));
    $known_sources = [];
    foreach ((array) $known_sources_raw as $sk) {
        $sk_norm = function_exists('dashd_normalize_source_key') ? dashd_normalize_source_key((string) $sk) : sanitize_key((string) $sk);
        if ($sk_norm !== '') $known_sources[$sk_norm] = true;
    }

    $imported_count = 0;
    $sync_date = current_time('mysql');
    $row_count = 0;
    $dictionary_service = class_exists('DashD_Sync_Dictionary_Service')
        ? new DashD_Sync_Dictionary_Service()
        : null;
    $record_store_map = [];

    try {
    while (($data = fgetcsv($file, 0, ',', '"', '')) !== false) {
        $row_count++;
        if ($row_count > $raw_max_rows) {
            break;
        }
        if (count($headers) !== count($data)) continue;
        $row = array_combine($headers, $data);
        if (!is_array($row)) continue;

        $source_key = function_exists('dashd_normalize_source_key')
            ? dashd_normalize_source_key((string) ($row['source_key'] ?? ''))
            : sanitize_key((string) ($row['source_key'] ?? ''));
        if ($source_key === '' || !isset($known_sources[$source_key])) continue;

        $ind_name   = sanitize_text_field($row['indicator'] ?? '');
        $cty_name   = sanitize_text_field($row['country'] ?? '');
        $val = function_exists('dashd_parse_numeric_value')
            ? dashd_parse_numeric_value($row['val'] ?? null, $max_abs)
            : null;
        if ($val === null) {
            continue;
        }
        $year       = (int)($row['data_year'] ?? 0);
        $quarter_raw = strtoupper((string) sanitize_text_field($row['data_quarter'] ?? ''));
        $quarter = in_array($quarter_raw, ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $quarter_raw : '';

        if (!$source_key || !$ind_name || !$cty_name || !$year || !$quarter) continue;
        if ($year < 1900 || $year > 2200) continue;

        if ($dictionary_service instanceof DashD_Sync_Dictionary_Service) {
            $iid = (int) $dictionary_service->get_indicator_id($ind_name);
            $cid = (int) $dictionary_service->get_country_id($cty_name);
        } else {
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO " . dashd_table('indicators') . " (name_en) VALUES (%s)", $ind_name));
            $iid = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM " . dashd_table('indicators') . " WHERE name_en = %s", $ind_name));

            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO " . dashd_table('countries') . " (name_en) VALUES (%s)", $cty_name));
            $cid = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM " . dashd_table('countries') . " WHERE name_en = %s", $cty_name));
        }

        if ($iid <= 0 || $cid <= 0) {
            continue;
        }

        if (!isset($record_store_map[$source_key]) && class_exists('DashD_Sync_Source_Record_Store')) {
            $record_store_map[$source_key] = new DashD_Sync_Source_Record_Store($source_key, $sync_date);
        }

        if (isset($record_store_map[$source_key]) && $record_store_map[$source_key] instanceof DashD_Sync_Source_Record_Store) {
            $op = $record_store_map[$source_key]->upsert_record($iid, $cid, $year, $quarter, $val);
            if ($op === 'inserted' || $op === 'updated') {
                $imported_count++;
            }
            continue;
        }

        $existing_record = $wpdb->get_row($wpdb->prepare(
            "SELECT id, val FROM " . dashd_table('data_records') . " WHERE source_key=%s AND indicator_id=%d AND country_id=%d AND data_year=%d AND data_quarter=%s",
            $source_key, $iid, $cid, $year, $quarter
        ));

        if ($existing_record) {
            if ((float) $existing_record->val === $val) {
                continue;
            }
            $updated = $wpdb->update(
                dashd_table('data_records'),
                ['val' => $val, 'record_date' => $sync_date],
                ['id' => (int) $existing_record->id]
            );
            if ($updated > 0) {
                $imported_count++;
            }
        } else {
            $inserted = $wpdb->insert(dashd_table('data_records'), [
                'source_key' => $source_key, 'indicator_id' => $iid, 'country_id' => $cid,
                'val' => $val, 'data_year' => $year, 'data_quarter' => $quarter, 'record_date' => $sync_date
            ]);
            if ($inserted !== false) {
                $imported_count++;
            }
        }
    }
    
        if ($imported_count > 0 && function_exists('dashd_process_calculated_indicators')) {
            dashd_process_calculated_indicators($sync_date);
        }
    } finally {
        fclose($file);
        if (function_exists('dashd_network_sync_unlock')) {
            dashd_network_sync_unlock();
        }
    }
    if (function_exists('dashd_clear_all_caches')) dashd_clear_all_caches();
    wp_safe_redirect(admin_url("admin.php?page=dashd-settings&tab=sources&imported_raw={$imported_count}"));
    exit;
}

add_action('admin_post_dashd_check_updates', 'dashd_handle_check_updates');
function dashd_handle_check_updates() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    $can_manage_updates = function_exists('dashd_can_manage_plugin_updates')
        ? dashd_can_manage_plugin_updates()
        : current_user_can('update_plugins');
    if (!$can_manage_updates) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }

    check_admin_referer('dashd_check_updates', 'dashd_check_updates_nonce');

    $allowed_tabs = ['sources', 'excel_import', 'countries', 'indicators', 'branding', 'leads', 'display', 'logs'];
    $tab = isset($_POST['tab']) ? sanitize_key((string) $_POST['tab']) : 'sources';
    if (!in_array($tab, $allowed_tabs, true)) {
        $tab = 'sources';
    }

    $status = 'updates_checked';
    $check_result = [];
    if (function_exists('dashd_github_updater_check_now')) {
        $result = dashd_github_updater_check_now();
        if (is_wp_error($result)) {
            $status = 'updates_check_failed';
            $check_result = ['error' => $result->get_error_message()];
        } elseif (is_array($result)) {
            $check_result = $result;
        }
    } else {
        $status = 'updates_check_failed';
        $check_result = ['error' => __('Update checker is unavailable.', 'dashd-analytics-pro')];
    }

    set_transient('dashd_update_check_' . get_current_user_id(), $check_result, 10 * MINUTE_IN_SECONDS);

    wp_safe_redirect(admin_url('admin.php?page=dashd-settings&tab=' . rawurlencode($tab) . '&status=' . rawurlencode($status)));
    exit;
}

add_action('admin_post_dashd_save_update_cache_ttl', 'dashd_handle_save_update_cache_ttl');
function dashd_handle_save_update_cache_ttl() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    $can_manage_updates = function_exists('dashd_can_manage_plugin_updates')
        ? dashd_can_manage_plugin_updates()
        : current_user_can('update_plugins');
    if (!$can_manage_updates) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die(__('Access denied', 'dashd-analytics-pro'));
    }

    check_admin_referer('dashd_save_update_cache_ttl', 'dashd_save_update_cache_ttl_nonce');

    $allowed_tabs = ['sources', 'excel_import', 'countries', 'indicators', 'branding', 'leads', 'display', 'logs'];
    $tab = isset($_POST['tab']) ? sanitize_key((string) $_POST['tab']) : 'sources';
    if (!in_array($tab, $allowed_tabs, true)) {
        $tab = 'sources';
    }

    $ttl_raw = isset($_POST['updates_ttl_hours']) ? wp_unslash((string) $_POST['updates_ttl_hours']) : '';
    if ($ttl_raw === '' || !is_numeric($ttl_raw)) {
        wp_safe_redirect(admin_url('admin.php?page=dashd-settings&tab=' . rawurlencode($tab) . '&status=updates_ttl_invalid'));
        exit;
    }

    $ttl_hours = (int) $ttl_raw;
    if ($ttl_hours < 12 || $ttl_hours > 24) {
        wp_safe_redirect(admin_url('admin.php?page=dashd-settings&tab=' . rawurlencode($tab) . '&status=updates_ttl_invalid'));
        exit;
    }

    $use_site = function_exists('dashd_github_use_site_storage') && dashd_github_use_site_storage();
    if ($use_site && function_exists('update_site_option')) {
        $saved = update_site_option('dashd_github_updater_cache_ttl_hours', $ttl_hours);
        $existing = (int) get_site_option('dashd_github_updater_cache_ttl_hours', 12);
    } else {
        $saved = update_option('dashd_github_updater_cache_ttl_hours', $ttl_hours, false);
        $existing = (int) get_option('dashd_github_updater_cache_ttl_hours', 12);
    }
    if ($saved === false && $existing !== $ttl_hours) {
        wp_safe_redirect(admin_url('admin.php?page=dashd-settings&tab=' . rawurlencode($tab) . '&status=updates_ttl_failed'));
        exit;
    }

    $repo = defined('DASHD_GITHUB_REPO') ? (string) DASHD_GITHUB_REPO : '';
    $repo = trim((string) apply_filters('dashd_github_repo', $repo));
    $branch = defined('DASHD_GITHUB_BRANCH') ? (string) DASHD_GITHUB_BRANCH : 'main';
    $branch = trim((string) apply_filters('dashd_github_branch', $branch));
    if ($branch === '') {
        $branch = 'main';
    }

    if ($repo !== '' && preg_match('/^[a-z0-9_.-]+\/[a-z0-9_.-]+$/i', $repo) === 1 && function_exists('dashd_github_updater_cache_key')) {
        $cache_key = dashd_github_updater_cache_key($repo, $branch);
        if (function_exists('dashd_github_delete_release_cache')) {
            dashd_github_delete_release_cache($cache_key);
        } else {
            delete_transient($cache_key);
        }
    }
    delete_site_transient('update_plugins');
    if (function_exists('wp_clean_plugins_cache')) {
        wp_clean_plugins_cache(true);
    }

    wp_safe_redirect(admin_url('admin.php?page=dashd-settings&tab=' . rawurlencode($tab) . '&status=updates_ttl_saved'));
    exit;
}
