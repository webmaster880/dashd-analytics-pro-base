<?php
/**
 * Admin UI & request handlers for Excel (.xlsx) import validation (XLS-02).
 *
 * Read-only validation seam: uploads are stored privately outside direct web access,
 * validated without mutating analytical tables, dictionaries, or source publication state,
 * and strictly guarded to the Multisite shared-data owner (HTTP 403 otherwise).
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('dashd_excel_get_indicator_mappings')) {
    /**
     * Return active indicator mapping rules (defaults merged with saved aliases).
     *
     * @return array<int,array{source_key:string, indicator_name:string, aliases:string[]}>
     */
    function dashd_excel_get_indicator_mappings() {
        $defaults = DashD_Excel_Validator::default_indicator_mappings();
        $saved = dashd_data_option('dashd_excel_indicator_mapping', []);
        if (!is_array($saved) || empty($saved)) {
            return $defaults;
        }

        $by_indicator = [];
        foreach ($saved as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['indicator_name'] ?? ''));
            $source = trim((string) ($entry['source_key'] ?? ''));
            if ($name === '' || $source === '') {
                continue;
            }
            $aliases = [];
            if (isset($entry['aliases']) && is_array($entry['aliases'])) {
                foreach ($entry['aliases'] as $alias) {
                    $alias = trim((string) $alias);
                    if ($alias !== '' && !in_array($alias, $aliases, true)) {
                        $aliases[] = $alias;
                    }
                }
            }
            $by_indicator[$name] = [
                'source_key' => $source,
                'indicator_name' => $name,
                'aliases' => $aliases,
            ];
        }

        $merged = [];
        foreach ($defaults as $def) {
            $name = $def['indicator_name'];
            if (isset($by_indicator[$name])) {
                $merged[] = $by_indicator[$name];
                unset($by_indicator[$name]);
            } else {
                $merged[] = $def;
            }
        }
        foreach ($by_indicator as $extra) {
            $merged[] = $extra;
        }

        return $merged;
    }
}

if (!function_exists('dashd_excel_get_validator_config')) {
    /**
     * Build read-only validator config from current DB dictionaries and limits.
     *
     * @param string $sheet_name
     * @return array
     */
    function dashd_excel_get_validator_config($sheet_name = '') {
        global $wpdb;

        $countries = [];
        if (isset($wpdb) && function_exists('dashd_table')) {
            $rows = $wpdb->get_col("SELECT name_en FROM " . dashd_table('countries') . " ORDER BY sort_order ASC, id ASC");
            if (is_array($rows)) {
                foreach ($rows as $name) {
                    $name = trim((string) $name);
                    if ($name !== '') {
                        $countries[] = $name;
                    }
                }
            }
        }
        if (empty($countries)) {
            $countries = DashD_Excel_Validator::default_countries();
        }

        $max_file_bytes = (int) apply_filters('dashd_excel_max_file_bytes', DashD_Xlsx_Reader::DEFAULT_MAX_FILE_BYTES);
        $max_rows = (int) apply_filters('dashd_excel_max_rows', DashD_Xlsx_Reader::DEFAULT_MAX_ROWS);
        $max_cols = (int) apply_filters('dashd_excel_max_cols', DashD_Xlsx_Reader::DEFAULT_MAX_COLS);

        return [
            'countries' => $countries,
            'ignored_countries' => DashD_Excel_Validator::default_ignored_countries(),
            'indicator_mappings' => dashd_excel_get_indicator_mappings(),
            'ignored_indicators' => DashD_Excel_Validator::default_ignored_indicators(),
            'sheet_name' => trim((string) $sheet_name),
            'reader_options' => [
                'max_file_bytes' => max(1024, $max_file_bytes),
                'max_rows' => max(10, $max_rows),
                'max_cols' => max(5, $max_cols),
            ],
        ];
    }
}

if (!function_exists('dashd_excel_validation_transient_key')) {
    function dashd_excel_validation_transient_key($user_id = 0) {
        $user_id = (int) ($user_id ?: get_current_user_id());
        return 'dashd_excel_val_' . $user_id;
    }
}

if (!function_exists('dashd_handle_excel_validate')) {
    function dashd_handle_excel_validate() {
        dashd_enforce_http_method('POST');
        dashd_require_shared_data_access();
        if (!current_user_can('dashd_manage_data') && !current_user_can('manage_options')) {
            dashd_forbidden_response();
        }
        check_admin_referer('dashd_excel_validate', 'dashd_excel_validate_nonce');

        $tkey = dashd_excel_validation_transient_key();
        $prev = get_transient($tkey);
        if (is_array($prev) && !empty($prev['token'])) {
            DashD_Excel_Storage::delete_token((string) $prev['token']);
        }

        $redirect_base = admin_url('admin.php?page=dashd-settings&tab=excel_import');

        if (empty($_FILES['excel_file']) || !is_array($_FILES['excel_file'])) {
            set_transient($tkey, [
                'ok' => false,
                'checked_at' => current_time('mysql'),
                'file_name' => '',
                'report' => [
                    'valid' => false,
                    'meta' => null,
                    'errors' => [[
                        'code' => 'missing_upload',
                        'message' => __('No Excel file was uploaded.', 'dashd-analytics-pro'),
                        'sheet' => null,
                        'row' => null,
                        'cell' => null,
                    ]],
                    'warnings' => [],
                    'records' => [],
                    'ignored_rows' => [],
                    'unknown_rows' => [],
                    'mapped_countries' => [],
                    'ignored_countries' => [],
                ],
            ], 30 * MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg('status', 'excel_invalid', $redirect_base));
            exit;
        }

        $upload = $_FILES['excel_file'];
        $upload_error = isset($upload['error']) ? (int) $upload['error'] : UPLOAD_ERR_NO_FILE;
        $tmp_name = isset($upload['tmp_name']) ? (string) $upload['tmp_name'] : '';
        $orig_name = isset($upload['name']) ? (string) wp_unslash($upload['name']) : '';

        if ($upload_error !== UPLOAD_ERR_OK || $tmp_name === '' || !is_uploaded_file($tmp_name)) {
            set_transient($tkey, [
                'ok' => false,
                'checked_at' => current_time('mysql'),
                'file_name' => DashD_Excel_Storage::sanitize_original_filename($orig_name),
                'report' => [
                    'valid' => false,
                    'meta' => null,
                    'errors' => [[
                        'code' => 'upload_failed',
                        'message' => sprintf(__('File upload failed (PHP upload error code %d).', 'dashd-analytics-pro'), $upload_error),
                        'sheet' => null,
                        'row' => null,
                        'cell' => null,
                    ]],
                    'warnings' => [],
                    'records' => [],
                    'ignored_rows' => [],
                    'unknown_rows' => [],
                    'mapped_countries' => [],
                    'ignored_countries' => [],
                ],
            ], 30 * MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg('status', 'excel_invalid', $redirect_base));
            exit;
        }

        $config = dashd_excel_get_validator_config();
        $max_bytes = (int) ($config['reader_options']['max_file_bytes'] ?? DashD_Xlsx_Reader::DEFAULT_MAX_FILE_BYTES);

        $stored = DashD_Excel_Storage::store_xlsx($tmp_name, $orig_name, $max_bytes);
        if (empty($stored['ok'])) {
            $err_code = (string) ($stored['error_code'] ?? 'store_failed');
            $is_security = (strpos($err_code, 'security_') === 0);
            set_transient($tkey, [
                'ok' => false,
                'checked_at' => current_time('mysql'),
                'file_name' => DashD_Excel_Storage::sanitize_original_filename($orig_name),
                'report' => [
                    'valid' => false,
                    'meta' => null,
                    'errors' => [[
                        'code' => $err_code,
                        'severity' => $is_security ? 'security' : 'error',
                        'message' => (string) ($stored['error'] ?? __('Unable to store uploaded file.', 'dashd-analytics-pro')),
                        'sheet' => null,
                        'row' => null,
                        'cell' => null,
                    ]],
                    'warnings' => [],
                    'records' => [],
                    'ignored_rows' => [],
                    'unknown_rows' => [],
                    'mapped_countries' => [],
                    'ignored_countries' => [],
                ],
            ], 30 * MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg('status', $is_security ? 'excel_security_blocked' : 'excel_invalid', $redirect_base));
            exit;
        }

        $token = (string) $stored['token'];
        $run = DashD_Excel_Storage::with_readable_xlsx($token, static function ($readable_path) use ($config) {
            return DashD_Excel_Validator::validate_file($readable_path, $config);
        });

        $preview = null;
        if (empty($run['ok']) || !is_array($run['result'])) {
            DashD_Excel_Storage::delete_token($token);
            $report = [
                'valid' => false,
                'meta' => null,
                'errors' => [[
                    'code' => 'read_private_failed',
                    'message' => (string) ($run['error'] ?? __('Could not read stored XLSX file.', 'dashd-analytics-pro')),
                    'sheet' => null,
                    'row' => null,
                    'cell' => null,
                ]],
                'warnings' => [],
                'records' => [],
                'ignored_rows' => [],
                'unknown_rows' => [],
                'mapped_countries' => [],
                'ignored_countries' => [],
            ];
            $keep_token = '';
        } else {
            $report = $run['result'];
            global $wpdb;
            $preview = DashD_Excel_Preview_Service::build_preview($wpdb, $report, [
                'file_token' => $token,
                'file_name' => (string) $stored['original_name'],
                'file_sha256' => (string) $stored['sha256'],
            ]);

            // Keep privately staged file only when valid AND changes exist; remove invalid or already-imported uploads immediately.
            if (empty($report['valid']) || empty($preview['can_apply'])) {
                DashD_Excel_Storage::delete_token($token);
                $keep_token = '';
                if (is_array($preview)) {
                    $preview['file_token'] = '';
                }
            } else {
                $keep_token = $token;
            }
        }

        set_transient($tkey, [
            'ok' => !empty($report['valid']),
            'token' => $keep_token,
            'file_name' => (string) $stored['original_name'],
            'file_size' => (int) $stored['size'],
            'file_sha256' => (string) $stored['sha256'],
            'checked_at' => current_time('mysql'),
            'report' => $report,
            'preview' => $preview,
        ], 30 * MINUTE_IN_SECONDS);

        $has_security_block = false;
        foreach ((array) ($report['errors'] ?? []) as $err_item) {
            $ec = (string) ($err_item['code'] ?? '');
            if (($err_item['severity'] ?? '') === 'security' || strpos($ec, 'security_') === 0) {
                $has_security_block = true;
                break;
            }
        }

        if ($has_security_block) {
            $status = 'excel_security_blocked';
        } elseif (empty($report['valid']) || (is_array($preview) && !empty($preview['blocking_errors']))) {
            $status = 'excel_invalid';
        } elseif (is_array($preview) && !empty($preview['already_imported'])) {
            $status = 'excel_already_imported';
        } else {
            $status = 'excel_validated';
        }
        wp_safe_redirect(add_query_arg('status', $status, $redirect_base));
        exit;
    }
    add_action('admin_post_dashd_excel_validate', 'dashd_handle_excel_validate');
}

if (!function_exists('dashd_handle_excel_refresh_preview')) {
    function dashd_handle_excel_refresh_preview() {
        dashd_enforce_http_method('POST');
        dashd_require_shared_data_access();
        if (!current_user_can('dashd_manage_data') && !current_user_can('manage_options')) {
            dashd_forbidden_response();
        }
        check_admin_referer('dashd_excel_refresh_preview', 'dashd_excel_refresh_preview_nonce');

        $redirect_base = admin_url('admin.php?page=dashd-settings&tab=excel_import');
        $tkey = dashd_excel_validation_transient_key();
        $state = get_transient($tkey);

        if (!is_array($state) || empty($state['token'])) {
            wp_safe_redirect(add_query_arg('status', 'excel_preview_expired', $redirect_base));
            exit;
        }

        $token = (string) $state['token'];
        $config = dashd_excel_get_validator_config();
        $run = DashD_Excel_Storage::with_readable_xlsx($token, static function ($readable_path) use ($config) {
            return DashD_Excel_Validator::validate_file($readable_path, $config);
        });

        if (empty($run['ok']) || !is_array($run['result'])) {
            DashD_Excel_Storage::delete_token($token);
            delete_transient($tkey);
            wp_safe_redirect(add_query_arg('status', 'excel_preview_expired', $redirect_base));
            exit;
        }

        global $wpdb;
        $report = $run['result'];
        $preview = DashD_Excel_Preview_Service::build_preview($wpdb, $report, [
            'file_token' => $token,
            'file_name' => (string) ($state['file_name'] ?? ''),
            'file_sha256' => (string) ($state['file_sha256'] ?? ''),
        ]);

        if (empty($report['valid']) || empty($preview['can_apply'])) {
            DashD_Excel_Storage::delete_token($token);
            $state['token'] = '';
            $preview['file_token'] = '';
        }

        $state['ok'] = !empty($report['valid']);
        $state['checked_at'] = current_time('mysql');
        $state['report'] = $report;
        $state['preview'] = $preview;
        set_transient($tkey, $state, 30 * MINUTE_IN_SECONDS);

        if (!empty($preview['already_imported'])) {
            $status = 'excel_already_imported';
        } elseif (!empty($preview['blocking_errors'])) {
            $status = 'excel_invalid';
        } else {
            $status = 'excel_preview_refreshed';
        }
        wp_safe_redirect(add_query_arg('status', $status, $redirect_base));
        exit;
    }
    add_action('admin_post_dashd_excel_refresh_preview', 'dashd_handle_excel_refresh_preview');
}

if (!function_exists('dashd_handle_excel_save_mapping')) {
    function dashd_handle_excel_save_mapping() {
        dashd_enforce_http_method('POST');
        dashd_require_shared_data_access();
        if (!current_user_can('dashd_manage_data') && !current_user_can('manage_options')) {
            dashd_forbidden_response();
        }
        check_admin_referer('dashd_excel_save_mapping', 'dashd_excel_save_mapping_nonce');

        $defaults = DashD_Excel_Validator::default_indicator_mappings();
        $posted_aliases = isset($_POST['indicator_aliases']) && is_array($_POST['indicator_aliases'])
            ? wp_unslash($_POST['indicator_aliases'])
            : [];

        $updated = [];
        foreach ($defaults as $idx => $def) {
            $raw_lines = isset($posted_aliases[$idx]) && is_scalar($posted_aliases[$idx])
                ? (string) $posted_aliases[$idx]
                : '';
            $parts = preg_split('/[\r\n]+/', $raw_lines);
            $clean_aliases = [];
            if (is_array($parts)) {
                foreach ($parts as $part) {
                    $label = sanitize_text_field(trim((string) $part));
                    if ($label !== '' && !in_array($label, $clean_aliases, true)) {
                        $clean_aliases[] = $label;
                    }
                }
            }
            if (empty($clean_aliases)) {
                $clean_aliases = $def['aliases'];
            }
            $updated[] = [
                'source_key' => $def['source_key'],
                'indicator_name' => $def['indicator_name'],
                'aliases' => $clean_aliases,
            ];
        }

        dashd_update_data_option('dashd_excel_indicator_mapping', $updated);
        wp_safe_redirect(admin_url('admin.php?page=dashd-settings&tab=excel_import&status=excel_mapping_saved'));
        exit;
    }
    add_action('admin_post_dashd_excel_save_mapping', 'dashd_handle_excel_save_mapping');
}

if (!function_exists('dashd_render_excel_import_tab')) {
    function dashd_render_excel_import_tab() {
        if (!dashd_can_manage_shared_data()) {
            wp_die(esc_html__('You do not have permission to manage Excel imports.', 'dashd-analytics-pro'), 403);
        }

        $max_bytes = (int) apply_filters('dashd_excel_max_file_bytes', DashD_Xlsx_Reader::DEFAULT_MAX_FILE_BYTES);
        $max_mb = round($max_bytes / 1048576, 1);
        $validation = get_transient(dashd_excel_validation_transient_key());
        $mappings = dashd_excel_get_indicator_mappings();
        ?>
        <div class="dashd-card" style="margin-top: 12px;">
            <h3 style="margin-top:0;"><?php esc_html_e('Upload & Validate Client Excel (.xlsx)', 'dashd-analytics-pro'); ?></h3>
            <p style="color:#646970; margin-bottom:14px;">
                <?php esc_html_e('Upload a macro-free client Fact Sheet Total (.xlsx) file. Only the first worksheet is analyzed (additional sheets are ignored). Files containing macros, ActiveX, embedded objects, external links, or dangerous formulas are rejected and deleted automatically. Validation is strictly read-only.', 'dashd-analytics-pro'); ?>
            </p>
            <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" enctype="multipart/form-data" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                <input type="hidden" name="action" value="dashd_excel_validate">
                <?php wp_nonce_field('dashd_excel_validate', 'dashd_excel_validate_nonce'); ?>
                <div>
                    <label for="dashd-excel-file" style="display:block; font-weight:600; margin-bottom:4px;">
                        <?php esc_html_e('Excel File (.xlsx)', 'dashd-analytics-pro'); ?>
                    </label>
                    <input id="dashd-excel-file" type="file" name="excel_file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                    <div style="font-size:12px; color:#646970; margin-top:4px;">
                        <?php printf(esc_html__('Max size: %s MB. Macro-free .xlsx only; stored privately outside direct web access.', 'dashd-analytics-pro'), esc_html((string) $max_mb)); ?>
                    </div>
                </div>
                <div>
                    <button type="submit" class="button button-primary dashd-admin-action-button">
                        <span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e('Validate XLSX (Read-Only)', 'dashd-analytics-pro'); ?>
                    </button>
                </div>
            </form>
        </div>

        <?php if (is_array($validation) && isset($validation['report']) && is_array($validation['report'])):
            $report = $validation['report'];
            $meta = is_array($report['meta'] ?? null) ? $report['meta'] : null;
            $errors = is_array($report['errors'] ?? null) ? $report['errors'] : [];
            $warnings = is_array($report['warnings'] ?? null) ? $report['warnings'] : [];
            $records = is_array($report['records'] ?? null) ? $report['records'] : [];
            $is_valid = !empty($report['valid']);
            $has_security_error = false;
            foreach ($errors as $e_item) {
                if (($e_item['severity'] ?? '') === 'security' || strpos((string) ($e_item['code'] ?? ''), 'security_') === 0) {
                    $has_security_error = true;
                    break;
                }
            }
        ?>
        <?php if ($has_security_error): ?>
            <div class="notice notice-error" style="margin:16px 0 0; border-left-width:4px; background:#fef2f2;">
                <p style="margin:10px 0;">
                    <strong><?php esc_html_e('Security Alert: Potentially unsafe Excel file rejected and deleted.', 'dashd-analytics-pro'); ?></strong>
                    <?php esc_html_e('Macros, ActiveX controls, embedded objects, external links, and dangerous formulas are never executed and are strictly blocked.', 'dashd-analytics-pro'); ?>
                </p>
            </div>
        <?php endif; ?>
        <div class="dashd-card" style="margin-top: 16px; border-left: 4px solid <?php echo $is_valid ? '#10b981' : '#d63638'; ?>;">
            <h3 style="margin-top:0;">
                <?php echo $is_valid
                    ? esc_html__('Validation Passed (Read-Only)', 'dashd-analytics-pro')
                    : esc_html__('Validation Failed — Fix Errors Before Import', 'dashd-analytics-pro'); ?>
            </h3>

            <p style="color:#646970; margin-top:0;">
                <strong><?php esc_html_e('File:', 'dashd-analytics-pro'); ?></strong> <?php echo esc_html((string) ($validation['file_name'] ?? '')); ?>
                <?php if (!empty($validation['checked_at'])): ?>
                    &nbsp;|&nbsp; <strong><?php esc_html_e('Checked:', 'dashd-analytics-pro'); ?></strong> <?php echo esc_html((string) $validation['checked_at']); ?>
                <?php endif; ?>
                <?php if ($meta && !empty($meta['sheet_name'])): ?>
                    &nbsp;|&nbsp; <strong><?php esc_html_e('Sheet:', 'dashd-analytics-pro'); ?></strong> <?php echo esc_html((string) $meta['sheet_name']); ?>
                <?php endif; ?>
                <?php if ($meta && !empty($meta['period_label'])): ?>
                    &nbsp;|&nbsp; <strong><?php esc_html_e('Detected Period:', 'dashd-analytics-pro'); ?></strong> <code><?php echo esc_html((string) $meta['period_label']); ?></code>
                <?php endif; ?>
            </p>

            <?php if ($meta): ?>
                <div style="display:flex; flex-wrap:wrap; gap:12px; margin-bottom:14px;">
                    <span class="dashd-badge" style="background:#eff6ff; color:#1d4ed8;">
                        <?php printf(esc_html__('Countries: %s', 'dashd-analytics-pro'), esc_html(implode(', ', (array) ($meta['countries_mapped'] ?? [])))); ?>
                    </span>
                    <?php if (!empty($meta['countries_ignored'])): ?>
                        <span class="dashd-badge" style="background:#f3f4f6; color:#4b5563;">
                            <?php printf(esc_html__('Ignored columns: %s', 'dashd-analytics-pro'), esc_html(implode(', ', (array) $meta['countries_ignored']))); ?>
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($meta['ignored_sheets'])): ?>
                        <span class="dashd-badge" style="background:#fffbeb; color:#92400e;">
                            <?php printf(esc_html__('Ignored extra sheets: %s', 'dashd-analytics-pro'), esc_html(implode(', ', (array) $meta['ignored_sheets']))); ?>
                        </span>
                    <?php endif; ?>
                    <span class="dashd-badge" style="background:#ecfdf5; color:#047857;">
                        <?php printf(esc_html__('Indicators: %d / %d', 'dashd-analytics-pro'), (int) ($meta['indicators_mapped'] ?? 0), (int) ($meta['indicators_expected'] ?? 0)); ?>
                    </span>
                    <span class="dashd-badge" style="background:#f8fafc; color:#334155;">
                        <?php
                        $cs = (array) ($meta['cell_stats'] ?? []);
                        printf(
                            esc_html__('Cells: %d numeric (%d zero, %d formula) | %d empty | %d missing | %d invalid', 'dashd-analytics-pro'),
                            (int) ($cs['numeric'] ?? 0),
                            (int) ($cs['zero'] ?? 0),
                            (int) ($cs['from_formula'] ?? 0),
                            (int) ($cs['empty'] ?? 0),
                            (int) ($cs['missing'] ?? 0),
                            (int) ($cs['invalid'] ?? 0)
                        );
                        ?>
                    </span>
                </div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <h4 style="color:#d63638; margin-bottom:8px;">
                    <?php printf(esc_html__('Errors (%d)', 'dashd-analytics-pro'), count($errors)); ?>
                </h4>
                <div class="dashd-table-container" style="margin-bottom:16px;">
                    <table class="dashd-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th style="text-align:left;"><?php esc_html_e('Sheet', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Row', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Cell', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Code', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Details', 'dashd-analytics-pro'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($errors as $err): ?>
                                <tr>
                                    <td><?php echo esc_html((string) ($err['sheet'] ?? '—')); ?></td>
                                    <td><?php echo $err['row'] !== null ? (int) $err['row'] : '—'; ?></td>
                                    <td><code><?php echo esc_html((string) ($err['cell'] ?? '—')); ?></code></td>
                                    <td><code><?php echo esc_html((string) ($err['code'] ?? '')); ?></code></td>
                                    <td><?php echo esc_html((string) ($err['message'] ?? '')); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (!empty($warnings)): ?>
                <h4 style="color:#b45309; margin-bottom:8px;">
                    <?php printf(esc_html__('Warnings (%d)', 'dashd-analytics-pro'), count($warnings)); ?>
                </h4>
                <div class="dashd-table-container" style="margin-bottom:16px;">
                    <table class="dashd-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th style="text-align:left;"><?php esc_html_e('Sheet', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Row', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Cell', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Details', 'dashd-analytics-pro'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($warnings as $warn): ?>
                                <tr>
                                    <td><?php echo esc_html((string) ($warn['sheet'] ?? '—')); ?></td>
                                    <td><?php echo $warn['row'] !== null ? (int) $warn['row'] : '—'; ?></td>
                                    <td><code><?php echo esc_html((string) ($warn['cell'] ?? '—')); ?></code></td>
                                    <td><?php echo esc_html((string) ($warn['message'] ?? '')); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php
            $preview = is_array($validation['preview'] ?? null) ? $validation['preview'] : null;
            $preview_rows = is_array($preview['rows'] ?? null) ? $preview['rows'] : [];
            $preview_summary = is_array($preview['summary'] ?? null) ? $preview['summary'] : null;
            $preview_errors = is_array($preview['blocking_errors'] ?? null) ? $preview['blocking_errors'] : [];
            $preview_warnings = is_array($preview['warnings'] ?? null) ? $preview['warnings'] : [];
            $freshness = null;
            if ($preview && !empty($preview['baseline_revision']) && !empty($preview['source_keys'])) {
                global $wpdb;
                $freshness = DashD_Excel_Preview_Service::verify_preview_freshness($wpdb, $preview);
            }
            ?>

            <?php if ($preview && !empty($preview['already_imported'])): ?>
                <div class="notice notice-info inline" style="margin:12px 0;">
                    <p>
                        <strong><?php esc_html_e('Data already uploaded earlier:', 'dashd-analytics-pro'); ?></strong>
                        <?php
                        printf(
                            esc_html__('All %d records for %s already match existing database values (0 new, 0 updated). No import is needed.', 'dashd-analytics-pro'),
                            (int) ($preview_summary['total'] ?? count($preview_rows)),
                            esc_html((string) ($preview['period']['label'] ?? ''))
                        );
                        ?>
                    </p>
                </div>
            <?php endif; ?>

            <?php if ($freshness && empty($freshness['fresh'])): ?>
                <div class="notice notice-warning inline" style="margin:12px 0;">
                    <p style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px;">
                        <span>
                            <strong><?php esc_html_e('Preview is stale:', 'dashd-analytics-pro'); ?></strong>
                            <?php esc_html_e('Target database data changed after this preview was generated. Re-check before applying.', 'dashd-analytics-pro'); ?>
                        </span>
                        <?php if (!empty($validation['token'])): ?>
                            <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" style="margin:0;">
                                <input type="hidden" name="action" value="dashd_excel_refresh_preview">
                                <?php wp_nonce_field('dashd_excel_refresh_preview', 'dashd_excel_refresh_preview_nonce'); ?>
                                <button type="submit" class="button button-secondary">
                                    <span class="dashicons dashicons-update"></span> <?php esc_html_e('Re-check Preview', 'dashd-analytics-pro'); ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </p>
                </div>
            <?php endif; ?>

            <?php
            $db_only_errors = array_values(array_filter($preview_errors, static function ($e) use ($errors) {
                return !in_array($e, $errors, true);
            }));
            if (!empty($db_only_errors)):
            ?>
                <h4 style="color:#d63638; margin-bottom:8px;">
                    <?php printf(esc_html__('Database Compatibility Errors (%d)', 'dashd-analytics-pro'), count($db_only_errors)); ?>
                </h4>
                <div class="dashd-table-container" style="margin-bottom:16px;">
                    <table class="dashd-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th style="text-align:left;"><?php esc_html_e('Code', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Details', 'dashd-analytics-pro'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($db_only_errors as $err): ?>
                                <tr>
                                    <td><code><?php echo esc_html((string) ($err['code'] ?? '')); ?></code></td>
                                    <td><?php echo esc_html((string) ($err['message'] ?? '')); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php
            $preview_only_warnings = array_values(array_filter($preview_warnings, static function ($w) use ($warnings) {
                return !in_array($w, $warnings, true);
            }));
            if (!empty($preview_only_warnings)):
            ?>
                <h4 style="color:#b45309; margin-bottom:8px;">
                    <?php printf(esc_html__('Change Preview Notices (%d)', 'dashd-analytics-pro'), count($preview_only_warnings)); ?>
                </h4>
                <ul style="margin:0 0 16px 18px; list-style:disc; color:#78350f;">
                    <?php foreach ($preview_only_warnings as $pw): ?>
                        <li><?php echo esc_html((string) ($pw['message'] ?? '')); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($preview && $preview_summary && !empty($preview_rows)): ?>
                <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; margin-bottom:12px;">
                    <span class="dashd-badge" style="background:#dcfce7; color:#166534;">
                        <?php printf(esc_html__('New: +%d', 'dashd-analytics-pro'), (int) ($preview_summary['new'] ?? 0)); ?>
                    </span>
                    <span class="dashd-badge" style="background:#fef3c7; color:#92400e;">
                        <?php printf(esc_html__('Updated: ~%d', 'dashd-analytics-pro'), (int) ($preview_summary['updated'] ?? 0)); ?>
                    </span>
                    <span class="dashd-badge" style="background:#f1f5f9; color:#475569;">
                        <?php printf(esc_html__('Unchanged: %d', 'dashd-analytics-pro'), (int) ($preview_summary['unchanged'] ?? 0)); ?>
                    </span>
                    <?php if (!empty($preview_summary['negative_deltas'])): ?>
                        <span class="dashd-badge" style="background:#fee2e2; color:#991b1b;">
                            <?php printf(esc_html__('Negative deltas: %d', 'dashd-analytics-pro'), (int) $preview_summary['negative_deltas']); ?>
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($preview['baseline_revision'])): ?>
                        <span class="dashd-badge" style="background:<?php echo ($freshness && !empty($freshness['fresh'])) ? '#ecfeff' : '#fef2f2'; ?>; color:<?php echo ($freshness && !empty($freshness['fresh'])) ? '#155e75' : '#991b1b'; ?>;">
                            <?php
                            printf(
                                esc_html__('Baseline Rev: %s (%s)', 'dashd-analytics-pro'),
                                esc_html(substr((string) $preview['baseline_revision'], 0, 12)),
                                ($freshness && !empty($freshness['fresh']))
                                    ? esc_html__('fresh', 'dashd-analytics-pro')
                                    : esc_html__('stale', 'dashd-analytics-pro')
                            );
                            ?>
                        </span>
                    <?php endif; ?>
                </div>

                <h4 style="margin-bottom:8px;">
                    <?php
                    printf(
                        esc_html__('Change Preview for %s (%d records — read-only)', 'dashd-analytics-pro'),
                        esc_html((string) ($preview['period']['label'] ?? '')),
                        count($preview_rows)
                    );
                    ?>
                </h4>
                <div class="dashd-table-container">
                    <table class="dashd-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th style="text-align:left;"><?php esc_html_e('Source', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Indicator', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Country', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:right;"><?php esc_html_e('Prior Cumulative', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:right;"><?php esc_html_e('File Cumulative', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:right;"><?php esc_html_e('Current DB (Period)', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:right;"><?php esc_html_e('Delta to Write', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Change & Date Rule', 'dashd-analytics-pro'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($preview_rows as $pr):
                                $ctype = (string) ($pr['change_type'] ?? 'unchanged');
                                $row_bg = $ctype === 'new' ? '#f0fdf4' : ($ctype === 'updated' ? '#fffbeb' : '');
                            ?>
                                <tr style="<?php echo $row_bg !== '' ? 'background:' . esc_attr($row_bg) . ';' : ''; ?>">
                                    <td><code><?php echo esc_html((string) $pr['source_key']); ?></code></td>
                                    <td><?php echo esc_html((string) $pr['indicator_name']); ?></td>
                                    <td><?php echo esc_html((string) $pr['country_name']); ?></td>
                                    <td style="text-align:right; font-variant-numeric:tabular-nums;">
                                        <?php echo esc_html(number_format((float) $pr['baseline_cumulative'], 2, '.', ' ')); ?>
                                        <div style="font-size:11px; color:#646970;"><?php echo esc_html((string) ($pr['baseline_label'] ?? '')); ?></div>
                                    </td>
                                    <td style="text-align:right; font-variant-numeric:tabular-nums;">
                                        <?php echo esc_html(number_format((float) $pr['uploaded_cumulative'], 2, '.', ' ')); ?>
                                        <?php if (!empty($pr['from_formula'])): ?>
                                            <span style="font-size:11px; color:#2563eb;" title="<?php esc_attr_e('Cached formula value', 'dashd-analytics-pro'); ?>">[fx]</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align:right; font-variant-numeric:tabular-nums;">
                                        <?php if ($pr['existing_value'] !== null): ?>
                                            <?php echo esc_html(number_format((float) $pr['existing_value'], 2, '.', ' ')); ?>
                                            <?php if (!empty($pr['existing_record_date'])): ?>
                                                <div style="font-size:11px; color:#646970;"><?php echo esc_html((string) $pr['existing_record_date']); ?></div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span style="color:#94a3b8;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align:right; font-variant-numeric:tabular-nums; font-weight:600; color:<?php echo !empty($pr['is_negative']) ? '#b91c1c' : '#0f172a'; ?>;">
                                        <?php echo esc_html(number_format((float) $pr['calculated_delta'], 2, '.', ' ')); ?>
                                        <?php if (!empty($pr['is_negative'])): ?>
                                            <div style="font-size:11px; color:#b91c1c; font-weight:400;"><?php esc_html_e('negative adjustment', 'dashd-analytics-pro'); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($ctype === 'new'): ?>
                                            <span style="color:#166534; font-weight:600;"><?php esc_html_e('New', 'dashd-analytics-pro'); ?></span>
                                            <div style="font-size:11px; color:#646970;"><?php esc_html_e('Sets initial upload date', 'dashd-analytics-pro'); ?></div>
                                        <?php elseif ($ctype === 'updated'): ?>
                                            <span style="color:#92400e; font-weight:600;"><?php esc_html_e('Updated', 'dashd-analytics-pro'); ?></span>
                                            <div style="font-size:11px; color:#646970;"><?php esc_html_e('Keeps original record date', 'dashd-analytics-pro'); ?></div>
                                        <?php else: ?>
                                            <span style="color:#64748b;"><?php esc_html_e('Unchanged', 'dashd-analytics-pro'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php elseif (!empty($records)): ?>
                <h4 style="margin-bottom:8px;">
                    <?php printf(esc_html__('Validated Cumulative Values (%d cells)', 'dashd-analytics-pro'), count($records)); ?>
                </h4>
                <div class="dashd-table-container">
                    <table class="dashd-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th style="text-align:left;"><?php esc_html_e('Source', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Indicator', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Excel Row Label', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Country', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:right;"><?php esc_html_e('Cumulative Value', 'dashd-analytics-pro'); ?></th>
                                <th style="text-align:left;"><?php esc_html_e('Cell', 'dashd-analytics-pro'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($records as $rec): ?>
                                <tr>
                                    <td><code><?php echo esc_html((string) $rec['source_key']); ?></code></td>
                                    <td><?php echo esc_html((string) $rec['indicator_name']); ?></td>
                                    <td style="color:#646970;"><?php echo esc_html((string) $rec['excel_label']); ?></td>
                                    <td><?php echo esc_html((string) $rec['country_name']); ?></td>
                                    <td style="text-align:right; font-variant-numeric:tabular-nums;">
                                        <?php echo esc_html(number_format((float) $rec['cumulative_value'], 2, '.', ' ')); ?>
                                        <?php if (!empty($rec['from_formula'])): ?>
                                            <span style="font-size:11px; color:#2563eb;" title="<?php esc_attr_e('Cached formula value', 'dashd-analytics-pro'); ?>">[fx]</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><code><?php echo esc_html((string) $rec['cell_ref']); ?></code></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="dashd-card" style="margin-top: 16px;">
            <details>
                <summary style="cursor:pointer; font-weight:600; font-size:14px;">
                    <?php esc_html_e('Indicator Label Mapping & Aliases (7 indicators, Azerbaijan ignored)', 'dashd-analytics-pro'); ?>
                </summary>
                <p style="color:#646970; margin:10px 0 12px;">
                    <?php esc_html_e('One Excel row label per line. Matching is case-insensitive and normalizes whitespace, N°/No, and CO₂/CO2.', 'dashd-analytics-pro'); ?>
                </p>
                <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
                    <input type="hidden" name="action" value="dashd_excel_save_mapping">
                    <?php wp_nonce_field('dashd_excel_save_mapping', 'dashd_excel_save_mapping_nonce'); ?>
                    <div class="dashd-table-container">
                        <table class="dashd-table" style="width:100%;">
                            <thead>
                                <tr>
                                    <th style="text-align:left; width:110px;"><?php esc_html_e('Source', 'dashd-analytics-pro'); ?></th>
                                    <th style="text-align:left; width:260px;"><?php esc_html_e('DashD Indicator', 'dashd-analytics-pro'); ?></th>
                                    <th style="text-align:left;"><?php esc_html_e('Accepted Excel Labels (one per line)', 'dashd-analytics-pro'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($mappings as $idx => $entry): ?>
                                    <tr>
                                        <td><code><?php echo esc_html((string) $entry['source_key']); ?></code></td>
                                        <td><strong><?php echo esc_html((string) $entry['indicator_name']); ?></strong></td>
                                        <td>
                                            <textarea name="indicator_aliases[<?php echo (int) $idx; ?>]" rows="3" style="width:100%; font-family:monospace; font-size:12px;"><?php echo esc_textarea(implode("\n", (array) ($entry['aliases'] ?? []))); ?></textarea>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p style="margin-top:12px; margin-bottom:0;">
                        <button type="submit" class="button button-secondary">
                            <?php esc_html_e('Save Label Aliases', 'dashd-analytics-pro'); ?>
                        </button>
                    </p>
                </form>
            </details>
        </div>
        <?php
    }
}
