<?php
/**
 * Atomic Excel Import Apply, History Audit, Safe Rollback & Source Priority Service (XLS-04 + XLS-05).
 *
 * Guarantees:
 * - Runs under shared network sync lock (dashd_network_sync_lock) to avoid races with CSV/JSON sync.
 * - Verifies preview freshness (baseline_revision) inside the lock before writing anything.
 * - Applies inserts/updates + audit history atomically inside a SQL transaction (zero partial updates on failure).
 * - Never writes on no-op uploads (0 new, 0 updated -> rejected as already_imported).
 * - Preserves original record_date on updates to existing periods; sets initial record_date only on first insert.
 * - Stores full before/after + cumulative snapshots in dedicated excel_imports table (never relies on truncated dashd_snapshots).
 * - Protects newer edits during rollback via per-row after-state conflict detection.
 * - Never alters dashd_public_sources (default-deny source visibility preserved).
 * - Supports Variant A source mode: sources managed by Excel pause CSV/API sync while preserving remote URLs.
 */

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

if (!function_exists('dashd_excel_get_managed_sources')) {
    /**
     * Return source keys currently managed by Excel import (CSV/API sync paused).
     *
     * @return string[]
     */
    function dashd_excel_get_managed_sources() {
        if (!function_exists('dashd_data_option')) {
            return [];
        }
        $raw = dashd_data_option('dashd_excel_managed_sources', []);
        if (!is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $key) {
            $norm = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key((string) $key)
                : strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $key));
            if ($norm !== '' && !in_array($norm, $clean, true)) {
                $clean[] = $norm;
            }
        }
        return $clean;
    }
}

if (!function_exists('dashd_excel_set_managed_sources')) {
    /**
     * Save source keys managed by Excel import (Variant A priority control).
     *
     * @param string[] $source_keys
     * @return bool
     */
    function dashd_excel_set_managed_sources(array $source_keys) {
        if (!function_exists('dashd_update_data_option')) {
            return false;
        }
        $clean = [];
        foreach ($source_keys as $key) {
            $norm = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key((string) $key)
                : strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $key));
            if ($norm !== '' && !in_array($norm, $clean, true)) {
                $clean[] = $norm;
            }
        }
        return (bool) dashd_update_data_option('dashd_excel_managed_sources', $clean);
    }
}

if (!function_exists('dashd_excel_is_source_managed')) {
    /**
     * Check whether a source is currently managed by Excel import (CSV/API sync paused).
     *
     * @param string $source_key
     * @return bool
     */
    function dashd_excel_is_source_managed($source_key) {
        $norm = function_exists('dashd_normalize_source_key')
            ? dashd_normalize_source_key((string) $source_key)
            : strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $source_key));
        if ($norm === '') {
            return false;
        }
        return in_array($norm, dashd_excel_get_managed_sources(), true);
    }
}

if (!class_exists('DashD_Excel_Import_Service')) {
    final class DashD_Excel_Import_Service {
        const FLOAT_EPSILON = 1e-6;

        /**
         * Load the latest applied Excel cumulative snapshot for the immediately preceding quarter P_prev.
         * Used by XLS-03 preview to compute zero-drift deltas once Excel history exists.
         *
         * @param object $wpdb
         * @param int    $target_year
         * @param string $target_quarter
         * @return array<string,array{value:float, period_label:string}>
         */
        public static function get_prior_cumulative_map($wpdb, $target_year, $target_quarter) {
            $prev = DashD_Excel_Preview_Service::previous_period($target_year, $target_quarter);
            if ($prev === null) {
                return [];
            }

            $history_table = self::table_name($wpdb, 'excel_imports');
            if (!self::table_exists($wpdb, $history_table)) {
                return [];
            }

            $sql = "SELECT cumulative_snapshot, data_year, data_quarter
                    FROM {$history_table}
                    WHERE status = %s AND data_year = %d AND data_quarter = %s
                    ORDER BY id DESC
                    LIMIT 1";
            $rows = $wpdb->get_results($wpdb->prepare($sql, 'applied', (int) $prev['year'], (string) $prev['quarter']), ARRAY_A);
            if (!is_array($rows) || empty($rows[0]['cumulative_snapshot'])) {
                return [];
            }

            $decoded = json_decode((string) $rows[0]['cumulative_snapshot'], true);
            if (!is_array($decoded)) {
                return [];
            }

            $map = [];
            $label = $prev['quarter'] . ' ' . $prev['year'];
            foreach ($decoded as $triplet => $entry) {
                if (is_array($entry) && isset($entry['cumulative_value'])) {
                    $map[(string) $triplet] = [
                        'value' => (float) $entry['cumulative_value'],
                        'period_label' => 'Excel ' . $label,
                    ];
                }
            }
            return $map;
        }

        /**
         * Atomically apply a validated, fresh preview under the shared sync lock.
         *
         * @param object $wpdb
         * @param array  $preview Output of DashD_Excel_Preview_Service::build_preview()
         * @param array  $context Optional: author_id, author_login, import_time, lock_fn, unlock_fn,
         *                        recalculate_fn, clear_cache_fn, before_row_write (test hook)
         * @return array
         */
        public static function apply_preview($wpdb, array $preview, array $context = []) {
            $lock_fn = $context['lock_fn'] ?? (function_exists('dashd_network_sync_lock') ? 'dashd_network_sync_lock' : null);
            $unlock_fn = $context['unlock_fn'] ?? (function_exists('dashd_network_sync_unlock') ? 'dashd_network_sync_unlock' : null);

            if (is_callable($lock_fn) && !call_user_func($lock_fn)) {
                return [
                    'ok' => false,
                    'code' => 'sync_busy',
                    'error' => 'Another synchronization or Excel import is currently running. Please try again in a moment.',
                ];
            }

            try {
                if (!empty($preview['blocking_errors']) || empty($preview['ok'])) {
                    return [
                        'ok' => false,
                        'code' => 'validation_failed',
                        'error' => 'Cannot apply preview with blocking validation or database errors.',
                    ];
                }

                if (!empty($preview['already_imported']) || empty($preview['has_changes']) || empty($preview['can_apply'])) {
                    return [
                        'ok' => false,
                        'code' => 'already_imported',
                        'error' => 'These data already match the database (0 changes). Repeated upload is not applied.',
                    ];
                }

                $freshness = DashD_Excel_Preview_Service::verify_preview_freshness($wpdb, $preview);
                if (empty($freshness['fresh'])) {
                    return [
                        'ok' => false,
                        'code' => (string) ($freshness['code'] ?? 'stale_preview'),
                        'error' => (string) ($freshness['message'] ?? 'Preview is stale and must be recalculated.'),
                    ];
                }

                $records_table = self::table_name($wpdb, 'data_records');
                $history_table = self::table_name($wpdb, 'excel_imports');
                if (function_exists('dashd_ensure_excel_imports_table') && !self::table_exists($wpdb, $history_table)) {
                    dashd_ensure_excel_imports_table();
                }

                $import_time = !empty($context['import_time'])
                    ? (string) $context['import_time']
                    : self::now_mysql();
                $author_id = (int) ($context['author_id'] ?? 0);
                $author_login = trim((string) ($context['author_login'] ?? ''));
                $source_keys = isset($preview['source_keys']) && is_array($preview['source_keys'])
                    ? array_values($preview['source_keys'])
                    : [];
                $period_year = (int) ($preview['period']['year'] ?? 0);
                $period_quarter = strtoupper(trim((string) ($preview['period']['quarter'] ?? '')));

                $before_snapshot = [];
                $after_snapshot = [];
                $cumulative_snapshot = [];
                $count_new = 0;
                $count_updated = 0;
                $count_unchanged = 0;

                if ($wpdb->query('BEGIN') === false) {
                    return [
                        'ok' => false,
                        'code' => 'transaction_start_failed',
                        'error' => 'Could not start database transaction for atomic Excel import.',
                    ];
                }

                $import_id = 0;
                try {
                    $write_index = 0;
                    foreach ((array) ($preview['rows'] ?? []) as $row) {
                        $sk = (string) ($row['source_key'] ?? '');
                        $ind_id = (int) ($row['indicator_id'] ?? 0);
                        $cty_id = (int) ($row['country_id'] ?? 0);
                        $year = (int) ($row['data_year'] ?? $period_year);
                        $quarter = strtoupper(trim((string) ($row['data_quarter'] ?? $period_quarter)));
                        $delta = (float) ($row['calculated_delta'] ?? 0.0);
                        $ctype = (string) ($row['change_type'] ?? 'unchanged');
                        $triplet = implode('|', [$sk, $ind_id, $cty_id]);

                        $cumulative_snapshot[$triplet] = [
                            'source_key' => $sk,
                            'indicator_id' => $ind_id,
                            'indicator_name' => (string) ($row['indicator_name'] ?? ''),
                            'country_id' => $cty_id,
                            'country_name' => (string) ($row['country_name'] ?? ''),
                            'cumulative_value' => (float) ($row['uploaded_cumulative'] ?? 0.0),
                        ];

                        if ($ctype === 'unchanged') {
                            $count_unchanged++;
                            continue;
                        }

                        $write_index++;
                        if (isset($context['before_row_write']) && is_callable($context['before_row_write'])) {
                            call_user_func($context['before_row_write'], $write_index, $row);
                        }

                        if ($ctype === 'new') {
                            $inserted = $wpdb->insert($records_table, [
                                'source_key' => $sk,
                                'indicator_id' => $ind_id,
                                'country_id' => $cty_id,
                                'val' => $delta,
                                'data_year' => $year,
                                'data_quarter' => $quarter,
                                'record_date' => $import_time, // Initial upload date fixed on first insert!
                            ]);
                            $new_id = (int) ($wpdb->insert_id ?? 0);
                            if ($inserted === false || $new_id <= 0) {
                                throw new RuntimeException(sprintf(
                                    'Insert failed for %s / %s / %s (%s %d): %s',
                                    $sk,
                                    (string) ($row['indicator_name'] ?? $ind_id),
                                    (string) ($row['country_name'] ?? $cty_id),
                                    $quarter,
                                    $year,
                                    (string) ($wpdb->last_error ?? 'unknown DB error')
                                ));
                            }

                            $before_snapshot[] = [
                                'existed' => false,
                                'id' => $new_id,
                                'source_key' => $sk,
                                'indicator_id' => $ind_id,
                                'indicator_name' => (string) ($row['indicator_name'] ?? ''),
                                'country_id' => $cty_id,
                                'country_name' => (string) ($row['country_name'] ?? ''),
                                'data_year' => $year,
                                'data_quarter' => $quarter,
                                'val' => null,
                                'record_date' => null,
                            ];
                            $after_snapshot[] = [
                                'action' => 'inserted',
                                'id' => $new_id,
                                'source_key' => $sk,
                                'indicator_id' => $ind_id,
                                'indicator_name' => (string) ($row['indicator_name'] ?? ''),
                                'country_id' => $cty_id,
                                'country_name' => (string) ($row['country_name'] ?? ''),
                                'data_year' => $year,
                                'data_quarter' => $quarter,
                                'val' => $delta,
                                'record_date' => $import_time,
                            ];
                            $count_new++;
                        } elseif ($ctype === 'updated') {
                            $existing_id = (int) ($row['existing_id'] ?? 0);
                            if ($existing_id <= 0) {
                                throw new RuntimeException(sprintf('Missing existing record ID for update on %s.', $triplet));
                            }
                            $curr_rows = $wpdb->get_results($wpdb->prepare(
                                "SELECT id, val, record_date FROM {$records_table} WHERE id = %d AND source_key = %s AND indicator_id = %d AND country_id = %d AND data_year = %d AND data_quarter = %s LIMIT 1",
                                $existing_id,
                                $sk,
                                $ind_id,
                                $cty_id,
                                $year,
                                $quarter
                            ), ARRAY_A);
                            if (!is_array($curr_rows) || empty($curr_rows[0])) {
                                throw new RuntimeException(sprintf('Target record #%d disappeared during update.', $existing_id));
                            }

                            $prev_val = (float) $curr_rows[0]['val'];
                            $prev_date = (string) $curr_rows[0]['record_date'];

                            // Update ONLY val — preserve original record_date per user contract!
                            $updated = $wpdb->update(
                                $records_table,
                                ['val' => $delta],
                                ['id' => $existing_id]
                            );
                            if ($updated === false) {
                                throw new RuntimeException(sprintf(
                                    'Update failed for record #%d (%s): %s',
                                    $existing_id,
                                    $triplet,
                                    (string) ($wpdb->last_error ?? 'unknown DB error')
                                ));
                            }

                            $before_snapshot[] = [
                                'existed' => true,
                                'id' => $existing_id,
                                'source_key' => $sk,
                                'indicator_id' => $ind_id,
                                'indicator_name' => (string) ($row['indicator_name'] ?? ''),
                                'country_id' => $cty_id,
                                'country_name' => (string) ($row['country_name'] ?? ''),
                                'data_year' => $year,
                                'data_quarter' => $quarter,
                                'val' => $prev_val,
                                'record_date' => $prev_date,
                            ];
                            $after_snapshot[] = [
                                'action' => 'updated',
                                'id' => $existing_id,
                                'source_key' => $sk,
                                'indicator_id' => $ind_id,
                                'indicator_name' => (string) ($row['indicator_name'] ?? ''),
                                'country_id' => $cty_id,
                                'country_name' => (string) ($row['country_name'] ?? ''),
                                'data_year' => $year,
                                'data_quarter' => $quarter,
                                'val' => $delta,
                                'record_date' => $prev_date,
                            ];
                            $count_updated++;
                        }
                    }

                    $after_revision = DashD_Excel_Preview_Service::compute_dataset_revision($wpdb, $source_keys);

                    $hist_inserted = $wpdb->insert($history_table, [
                        'status' => 'applied',
                        'data_year' => $period_year,
                        'data_quarter' => $period_quarter,
                        'file_name' => (string) ($preview['file_name'] ?? ''),
                        'file_sha256' => (string) ($preview['file_sha256'] ?? ''),
                        'file_token' => (string) ($preview['file_token'] ?? ''),
                        'author_id' => $author_id,
                        'author_login' => $author_login,
                        'baseline_revision' => (string) ($preview['baseline_revision'] ?? ''),
                        'after_revision' => $after_revision,
                        'source_keys' => json_encode($source_keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'records_new' => $count_new,
                        'records_updated' => $count_updated,
                        'records_unchanged' => $count_unchanged,
                        'before_snapshot' => json_encode($before_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'after_snapshot' => json_encode($after_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'cumulative_snapshot' => json_encode($cumulative_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'error_message' => '',
                        'imported_at' => $import_time,
                    ]);
                    $import_id = (int) ($wpdb->insert_id ?? 0);
                    if ($hist_inserted === false || $import_id <= 0) {
                        throw new RuntimeException('Failed to record Excel import audit history entry.');
                    }

                    if ($wpdb->query('COMMIT') === false) {
                        throw new RuntimeException('Failed to commit Excel import transaction.');
                    }
                } catch (Throwable $tx_err) {
                    $wpdb->query('ROLLBACK');
                    // Best-effort failed audit entry outside the rolled-back transaction so failure is logged explicitly.
                    if (self::table_exists($wpdb, $history_table)) {
                        @$wpdb->insert($history_table, [
                            'status' => 'failed',
                            'data_year' => $period_year,
                            'data_quarter' => $period_quarter,
                            'file_name' => (string) ($preview['file_name'] ?? ''),
                            'file_sha256' => (string) ($preview['file_sha256'] ?? ''),
                            'file_token' => '',
                            'author_id' => $author_id,
                            'author_login' => $author_login,
                            'baseline_revision' => (string) ($preview['baseline_revision'] ?? ''),
                            'after_revision' => '',
                            'source_keys' => json_encode($source_keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            'records_new' => 0,
                            'records_updated' => 0,
                            'records_unchanged' => 0,
                            'before_snapshot' => '[]',
                            'after_snapshot' => '[]',
                            'cumulative_snapshot' => '{}',
                            'error_message' => $tx_err->getMessage(),
                            'imported_at' => $import_time,
                        ]);
                    }
                    return [
                        'ok' => false,
                        'code' => 'apply_failed',
                        'error' => 'Import failed and was rolled back atomically (no partial data saved): ' . $tx_err->getMessage(),
                    ];
                }

                // Post-commit recalculation and network cache invalidation (still under shared lock).
                $calc_changes = self::run_post_write_hooks($import_time, $context);

                return [
                    'ok' => true,
                    'code' => 'applied',
                    'import_id' => $import_id,
                    'period' => $preview['period'] ?? null,
                    'records_new' => $count_new,
                    'records_updated' => $count_updated,
                    'records_unchanged' => $count_unchanged,
                    'calculated_changes' => $calc_changes,
                    'after_revision' => $after_revision,
                    'imported_at' => $import_time,
                ];
            } finally {
                if (is_callable($unlock_fn)) {
                    call_user_func($unlock_fn);
                }
            }
        }

        /**
         * Safely roll back a previously applied Excel import under the shared sync lock.
         * Protects newer edits: blocks rollback if any affected row has changed since the import.
         *
         * @param object $wpdb
         * @param int    $import_id
         * @param array  $context Optional: author_id, author_login, rollback_time, lock_fn, unlock_fn,
         *                        recalculate_fn, clear_cache_fn
         * @return array
         */
        public static function rollback_import($wpdb, $import_id, array $context = []) {
            $import_id = (int) $import_id;
            if ($import_id <= 0) {
                return ['ok' => false, 'code' => 'invalid_import_id', 'error' => 'Invalid import ID.'];
            }

            $lock_fn = $context['lock_fn'] ?? (function_exists('dashd_network_sync_lock') ? 'dashd_network_sync_lock' : null);
            $unlock_fn = $context['unlock_fn'] ?? (function_exists('dashd_network_sync_unlock') ? 'dashd_network_sync_unlock' : null);

            if (is_callable($lock_fn) && !call_user_func($lock_fn)) {
                return [
                    'ok' => false,
                    'code' => 'sync_busy',
                    'error' => 'Another synchronization or Excel import is currently running. Please try again.',
                ];
            }

            try {
                $records_table = self::table_name($wpdb, 'data_records');
                $history_table = self::table_name($wpdb, 'excel_imports');

                if (!self::table_exists($wpdb, $history_table)) {
                    return ['ok' => false, 'code' => 'history_missing', 'error' => 'Excel import history table does not exist.'];
                }

                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$history_table} WHERE id = %d LIMIT 1",
                    $import_id
                ), ARRAY_A);
                if (!is_array($rows) || empty($rows[0])) {
                    return ['ok' => false, 'code' => 'import_not_found', 'error' => 'Excel import record not found.'];
                }
                $record = $rows[0];
                if ((string) ($record['status'] ?? '') !== 'applied') {
                    return [
                        'ok' => false,
                        'code' => 'not_rollbackable',
                        'error' => sprintf('Import #%d cannot be rolled back because its status is "%s".', $import_id, (string) ($record['status'] ?? '')),
                    ];
                }

                $before_snapshot = json_decode((string) ($record['before_snapshot'] ?? '[]'), true);
                $after_snapshot = json_decode((string) ($record['after_snapshot'] ?? '[]'), true);
                if (!is_array($before_snapshot) || !is_array($after_snapshot) || count($before_snapshot) !== count($after_snapshot)) {
                    return ['ok' => false, 'code' => 'corrupt_snapshot', 'error' => 'Rollback snapshot data is corrupt or incomplete.'];
                }

                $rollback_time = !empty($context['rollback_time'])
                    ? (string) $context['rollback_time']
                    : self::now_mysql();
                $author_id = (int) ($context['author_id'] ?? 0);
                $author_login = trim((string) ($context['author_login'] ?? ''));

                if ($wpdb->query('BEGIN') === false) {
                    return ['ok' => false, 'code' => 'transaction_start_failed', 'error' => 'Could not start rollback transaction.'];
                }

                $deleted_count = 0;
                $restored_count = 0;
                try {
                    // Per-row conflict check inside the transaction with MySQL row-level locks (FOR UPDATE)
                    // so concurrent writers cannot slip between validation and restoration.
                    $lock_clause = (class_exists('wpdb', false) && $wpdb instanceof wpdb) ? ' FOR UPDATE' : '';
                    $conflicts = [];
                    foreach ($after_snapshot as $idx => $after) {
                        $rec_id = (int) ($after['id'] ?? 0);
                        $curr_rows = $wpdb->get_results($wpdb->prepare(
                            "SELECT id, val, record_date FROM {$records_table} WHERE id = %d AND source_key = %s AND indicator_id = %d AND country_id = %d AND data_year = %d AND data_quarter = %s LIMIT 1{$lock_clause}",
                            $rec_id,
                            (string) ($after['source_key'] ?? ''),
                            (int) ($after['indicator_id'] ?? 0),
                            (int) ($after['country_id'] ?? 0),
                            (int) ($after['data_year'] ?? 0),
                            (string) ($after['data_quarter'] ?? '')
                        ), ARRAY_A);

                        if (!is_array($curr_rows) || empty($curr_rows[0])) {
                            $conflicts[] = [
                                'id' => $rec_id,
                                'indicator_name' => (string) ($after['indicator_name'] ?? ''),
                                'country_name' => (string) ($after['country_name'] ?? ''),
                                'reason' => 'deleted_after_import',
                                'expected_val' => (float) ($after['val'] ?? 0.0),
                                'current_val' => null,
                            ];
                            continue;
                        }

                        $curr = $curr_rows[0];
                        $curr_val = (float) $curr['val'];
                        $expected_val = (float) ($after['val'] ?? 0.0);
                        $curr_date = (string) $curr['record_date'];
                        $expected_date = (string) ($after['record_date'] ?? '');

                        if (abs($curr_val - $expected_val) >= self::FLOAT_EPSILON || $curr_date !== $expected_date) {
                            $conflicts[] = [
                                'id' => $rec_id,
                                'indicator_name' => (string) ($after['indicator_name'] ?? ''),
                                'country_name' => (string) ($after['country_name'] ?? ''),
                                'reason' => 'modified_after_import',
                                'expected_val' => $expected_val,
                                'current_val' => $curr_val,
                                'expected_date' => $expected_date,
                                'current_date' => $curr_date,
                            ];
                        }
                    }

                    if (!empty($conflicts)) {
                        $wpdb->query('ROLLBACK');
                        return [
                            'ok' => false,
                            'code' => 'rollback_conflict',
                            'error' => sprintf(
                                'Rollback blocked to protect newer edits: %d record(s) touched by import #%d were modified or removed afterwards.',
                                count($conflicts),
                                $import_id
                            ),
                            'conflicts' => $conflicts,
                        ];
                    }

                    foreach ($before_snapshot as $before) {
                        $rec_id = (int) ($before['id'] ?? 0);
                        if (empty($before['existed'])) {
                            $del = $wpdb->query($wpdb->prepare(
                                "DELETE FROM {$records_table} WHERE id = %d",
                                $rec_id
                            ));
                            if ($del === false) {
                                throw new RuntimeException("Failed deleting inserted record #{$rec_id}.");
                            }
                            $deleted_count++;
                        } else {
                            $upd = $wpdb->update(
                                $records_table,
                                [
                                    'val' => (float) ($before['val'] ?? 0.0),
                                    'record_date' => (string) ($before['record_date'] ?? ''),
                                ],
                                ['id' => $rec_id]
                            );
                            if ($upd === false) {
                                throw new RuntimeException("Failed restoring updated record #{$rec_id}.");
                            }
                            $restored_count++;
                        }
                    }

                    $mark = $wpdb->update(
                        $history_table,
                        [
                            'status' => 'rolled_back',
                            'rolled_back_at' => $rollback_time,
                            'rolled_back_by' => $author_id,
                            'rolled_back_by_login' => $author_login,
                        ],
                        ['id' => $import_id]
                    );
                    if ($mark === false) {
                        throw new RuntimeException("Failed updating rollback status on import #{$import_id}.");
                    }

                    if ($wpdb->query('COMMIT') === false) {
                        throw new RuntimeException('Failed to commit rollback transaction.');
                    }
                } catch (Throwable $tx_err) {
                    $wpdb->query('ROLLBACK');
                    return [
                        'ok' => false,
                        'code' => 'rollback_failed',
                        'error' => 'Rollback failed and was aborted cleanly: ' . $tx_err->getMessage(),
                    ];
                }

                $calc_changes = self::run_post_write_hooks($rollback_time, $context);

                return [
                    'ok' => true,
                    'code' => 'rolled_back',
                    'import_id' => $import_id,
                    'deleted_records' => $deleted_count,
                    'restored_records' => $restored_count,
                    'calculated_changes' => $calc_changes,
                    'rolled_back_at' => $rollback_time,
                ];
            } finally {
                if (is_callable($unlock_fn)) {
                    call_user_func($unlock_fn);
                }
            }
        }

        /**
         * List recent Excel import history rows (lightweight metadata without heavy JSON dumps).
         *
         * @param object $wpdb
         * @param int    $limit
         * @return array<int,array<string,mixed>>
         */
        public static function list_history($wpdb, $limit = 50) {
            $history_table = self::table_name($wpdb, 'excel_imports');
            if (!self::table_exists($wpdb, $history_table)) {
                return [];
            }
            $limit = max(1, min(500, (int) $limit));
            $sql = "SELECT id, status, data_year, data_quarter, file_name, file_sha256, author_id, author_login,
                           baseline_revision, after_revision, source_keys, records_new, records_updated, records_unchanged,
                           error_message, imported_at, rolled_back_at, rolled_back_by_login
                    FROM {$history_table}
                    ORDER BY id DESC
                    LIMIT {$limit}";
            $rows = $wpdb->get_results($sql, ARRAY_A);
            return is_array($rows) ? $rows : [];
        }

        /**
         * Manual history & private file cleanup (never touches analytical dashd_data_records).
         *
         * Supported modes:
         * - 'keep_10': keep the 10 most recent history rows; remove older rows and their private files.
         * - 'keep_5': keep the 5 most recent history rows; remove older rows and their private files.
         * - 'delete_rolled_back': remove only rolled_back & failed rows and their private files.
         * - 'clear_all': remove all history rows and their private files.
         *
         * @param object      $wpdb
         * @param string      $mode
         * @param string|null $storage_dir
         * @return array{ok:bool, mode:string, deleted_rows:int, deleted_files:int, remaining_rows:int, error?:string}
         */
        public static function cleanup_history($wpdb, $mode, $storage_dir = null) {
            $mode = strtolower(trim((string) $mode));
            if (!in_array($mode, ['keep_10', 'keep_5', 'delete_rolled_back', 'clear_all'], true)) {
                return [
                    'ok' => false,
                    'mode' => $mode,
                    'deleted_rows' => 0,
                    'deleted_files' => 0,
                    'remaining_rows' => 0,
                    'error' => 'Invalid cleanup mode.',
                ];
            }

            $history_table = self::table_name($wpdb, 'excel_imports');
            if (!self::table_exists($wpdb, $history_table)) {
                return [
                    'ok' => true,
                    'mode' => $mode,
                    'deleted_rows' => 0,
                    'deleted_files' => 0,
                    'remaining_rows' => 0,
                ];
            }

            $lock_acquired = false;
            if (function_exists('dashd_network_sync_lock')) {
                if (!dashd_network_sync_lock()) {
                    return [
                        'ok' => false,
                        'mode' => $mode,
                        'deleted_rows' => 0,
                        'deleted_files' => 0,
                        'remaining_rows' => 0,
                        'error' => 'Another synchronization or Excel import is currently running. Please try again.',
                    ];
                }
                $lock_acquired = true;
            }

            try {
                $all = $wpdb->get_results("SELECT id, status, file_token FROM {$history_table} ORDER BY id DESC", ARRAY_A);
                $all = is_array($all) ? $all : [];

                $to_delete = [];
                if ($mode === 'clear_all') {
                    $to_delete = $all;
                } elseif ($mode === 'keep_10') {
                    $to_delete = array_slice($all, 10);
                } elseif ($mode === 'keep_5') {
                    $to_delete = array_slice($all, 5);
                } elseif ($mode === 'delete_rolled_back') {
                    foreach ($all as $row) {
                        if (in_array((string) ($row['status'] ?? ''), ['rolled_back', 'failed'], true)) {
                            $to_delete[] = $row;
                        }
                    }
                }

                $deleted_rows = 0;
                $deleted_files = 0;
                $ids = [];
                $tokens = [];
                foreach ($to_delete as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    if ($id > 0) {
                        $ids[] = $id;
                    }
                    $token = trim((string) ($row['file_token'] ?? ''));
                    if ($token !== '') {
                        $tokens[] = $token;
                    }
                }

                // Delete DB rows first so a DB error never leaves DB history pointing to missing files.
                if (!empty($ids)) {
                    $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                    $res = $wpdb->query($wpdb->prepare(
                        "DELETE FROM {$history_table} WHERE id IN ({$placeholders})",
                        ...$ids
                    ));
                    if ($res === false) {
                        return [
                            'ok' => false,
                            'mode' => $mode,
                            'deleted_rows' => 0,
                            'deleted_files' => 0,
                            'remaining_rows' => count($all),
                            'error' => 'Database error while cleaning Excel import history.',
                        ];
                    }
                    $deleted_rows = count($ids);
                }

                if (class_exists('DashD_Excel_Storage')) {
                    foreach ($tokens as $token) {
                        if (DashD_Excel_Storage::delete_token($token, $storage_dir)) {
                            $deleted_files++;
                        }
                    }
                }

                return [
                    'ok' => true,
                    'mode' => $mode,
                    'deleted_rows' => $deleted_rows,
                    'deleted_files' => $deleted_files,
                    'remaining_rows' => max(0, count($all) - $deleted_rows),
                ];
            } finally {
                if ($lock_acquired && function_exists('dashd_network_sync_unlock')) {
                    dashd_network_sync_unlock();
                }
            }
        }

        private static function run_post_write_hooks($timestamp, array $context) {
            $calc_changes = ['added' => 0, 'updated' => 0];
            $recalc_fn = $context['recalculate_fn']
                ?? (function_exists('dashd_process_calculated_indicators') ? 'dashd_process_calculated_indicators' : null);
            if (is_callable($recalc_fn)) {
                $res = call_user_func($recalc_fn, $timestamp);
                if (is_array($res)) {
                    $calc_changes = $res;
                }
            }

            $cache_fn = $context['clear_cache_fn']
                ?? (function_exists('dashd_clear_all_caches') ? 'dashd_clear_all_caches' : null);
            if (is_callable($cache_fn)) {
                call_user_func($cache_fn);
            }

            return $calc_changes;
        }

        private static function table_name($wpdb, $suffix) {
            if (function_exists('dashd_table')) {
                return dashd_table($suffix);
            }
            return $wpdb->prefix . 'dashd_' . $suffix;
        }

        private static function table_exists($wpdb, $table_name) {
            if (function_exists('dashd_table_exists')) {
                return dashd_table_exists($table_name);
            }
            $rows = @$wpdb->get_results("SELECT 1 FROM {$table_name} LIMIT 1", ARRAY_A);
            return is_array($rows);
        }

        private static function now_mysql() {
            if (function_exists('current_time')) {
                return (string) current_time('mysql');
            }
            return gmdate('Y-m-d H:i:s');
        }
    }
}
