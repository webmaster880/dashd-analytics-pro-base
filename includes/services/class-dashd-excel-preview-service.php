<?php
/**
 * Read-only Preview & Baseline Revision Pinning service for Excel Import (XLS-03).
 *
 * Responsibilities:
 * - Compares validated cumulative Fact Sheet Total records (XLS-02) against existing
 *   analytical records and dictionaries without mutating any DB table.
 * - Computes period deltas: Delta(P) = Cumulative(P) - Baseline(P_prev), where
 *   Baseline(P_prev) comes from a stored prior Excel cumulative snapshot if available
 *   or from SUM(val) of dashd_data_records strictly prior to period P.
 * - Classifies every cell as new / updated / unchanged (with float epsilon 1e-6),
 *   detects already-imported no-op uploads, flags negative deltas and subsequent
 *   periods, and documents record_date semantics (set on initial insert, preserved on update).
 * - Pins a deterministic SHA-256 baseline_revision of the target dataset so stale
 *   previews are reliably rejected if target data changes before apply (XLS-04).
 */

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

if (!class_exists('DashD_Excel_Preview_Service')) {
    final class DashD_Excel_Preview_Service {
        const FLOAT_EPSILON = 1e-6;

        /**
         * Numeric rank for chronological period comparison (e.g. 2026 Q1 -> 20261).
         *
         * @param int    $year
         * @param string $quarter
         * @return int
         */
        public static function period_rank($year, $quarter) {
            $year = (int) $year;
            $q = strtoupper(trim((string) $quarter));
            $map = ['Q1' => 1, 'Q2' => 2, 'Q3' => 3, 'Q4' => 4];
            if ($year <= 0 || !isset($map[$q])) {
                return 0;
            }
            return ($year * 10) + $map[$q];
        }

        /**
         * Return immediately preceding quarter label & coordinates.
         *
         * @param int    $year
         * @param string $quarter
         * @return array{year:int, quarter:string, label:string}|null
         */
        public static function previous_period($year, $quarter) {
            $year = (int) $year;
            $q = strtoupper(trim((string) $quarter));
            switch ($q) {
                case 'Q4':
                    return ['year' => $year, 'quarter' => 'Q3', 'label' => 'Q3 ' . $year];
                case 'Q3':
                    return ['year' => $year, 'quarter' => 'Q2', 'label' => 'Q2 ' . $year];
                case 'Q2':
                    return ['year' => $year, 'quarter' => 'Q1', 'label' => 'Q1 ' . $year];
                case 'Q1':
                    return $year > 1 ? ['year' => $year - 1, 'quarter' => 'Q4', 'label' => 'Q4 ' . ($year - 1)] : null;
                default:
                    return null;
            }
        }

        /**
         * Compute a deterministic SHA-256 fingerprint of the current target dataset state.
         * Any insert, update, delete, timestamp edit, or dictionary change alters this hash.
         *
         * @param object   $wpdb
         * @param string[] $source_keys
         * @return string
         */
        public static function compute_dataset_revision($wpdb, array $source_keys) {
            $normalized_sources = [];
            foreach ($source_keys as $sk) {
                $sk = trim((string) $sk);
                if ($sk !== '' && !in_array($sk, $normalized_sources, true)) {
                    $normalized_sources[] = $sk;
                }
            }
            sort($normalized_sources, SORT_STRING);

            $records_table = self::table_name($wpdb, 'data_records');
            $countries_table = self::table_name($wpdb, 'countries');
            $indicators_table = self::table_name($wpdb, 'indicators');

            $records_rows = [];
            if (!empty($normalized_sources)) {
                $placeholders = implode(',', array_fill(0, count($normalized_sources), '%s'));
                $sql = "SELECT id, source_key, indicator_id, country_id, data_year, data_quarter, val, record_date
                        FROM {$records_table}
                        WHERE source_key IN ({$placeholders})
                        ORDER BY source_key ASC, indicator_id ASC, country_id ASC, data_year ASC, data_quarter ASC, id ASC";
                $prepared = $wpdb->prepare($sql, ...$normalized_sources);
                $fetched = $wpdb->get_results($prepared, ARRAY_A);
                if (is_array($fetched)) {
                    foreach ($fetched as $r) {
                        $records_rows[] = [
                            (int) ($r['id'] ?? 0),
                            (string) ($r['source_key'] ?? ''),
                            (int) ($r['indicator_id'] ?? 0),
                            (int) ($r['country_id'] ?? 0),
                            (int) ($r['data_year'] ?? 0),
                            strtoupper(trim((string) ($r['data_quarter'] ?? ''))),
                            sprintf('%.6F', (float) ($r['val'] ?? 0.0)),
                            (string) ($r['record_date'] ?? ''),
                        ];
                    }
                }
            }

            $countries = $wpdb->get_results(
                "SELECT id, name_en FROM {$countries_table} ORDER BY id ASC",
                ARRAY_A
            );
            $indicators = $wpdb->get_results(
                "SELECT id, name_en, is_calculated, formula FROM {$indicators_table} ORDER BY id ASC",
                ARRAY_A
            );

            $payload = json_encode([
                'sources' => $normalized_sources,
                'records' => $records_rows,
                'countries' => is_array($countries) ? $countries : [],
                'indicators' => is_array($indicators) ? $indicators : [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return hash('sha256', is_string($payload) ? $payload : serialize($records_rows));
        }

        /**
         * Verify whether a previously generated preview is still fresh against current DB state.
         *
         * @param object $wpdb
         * @param array  $preview
         * @return array{fresh:bool, code:string, message:string, expected_revision:string, current_revision:string}
         */
        public static function verify_preview_freshness($wpdb, array $preview) {
            $expected = (string) ($preview['baseline_revision'] ?? '');
            $source_keys = isset($preview['source_keys']) && is_array($preview['source_keys'])
                ? $preview['source_keys']
                : [];

            if ($expected === '' || empty($source_keys)) {
                return [
                    'fresh' => false,
                    'code' => 'invalid_preview_token',
                    'message' => 'Preview metadata is incomplete or expired. Please re-validate the Excel file.',
                    'expected_revision' => $expected,
                    'current_revision' => '',
                ];
            }

            $current = self::compute_dataset_revision($wpdb, $source_keys);
            if (!hash_equals($expected, $current)) {
                return [
                    'fresh' => false,
                    'code' => 'stale_preview',
                    'message' => 'Target analytical data changed after this preview was calculated. Re-check the file to generate an updated preview before applying.',
                    'expected_revision' => $expected,
                    'current_revision' => $current,
                ];
            }

            return [
                'fresh' => true,
                'code' => 'fresh',
                'message' => 'Preview matches current database revision.',
                'expected_revision' => $expected,
                'current_revision' => $current,
            ];
        }

        /**
         * Build a complete read-only preview diff for a validated Excel report.
         *
         * @param object $wpdb
         * @param array  $validation_report Output of DashD_Excel_Validator::validate_file()
         * @param array  $options           Optional: file_token, file_name, file_sha256, prior_cumulative_map
         * @return array
         */
        public static function build_preview($wpdb, array $validation_report, array $options = []) {
            $blocking_errors = [];
            $warnings = [];

            // Carry forward validator errors/warnings so preview shows the complete picture.
            foreach ((array) ($validation_report['errors'] ?? []) as $err) {
                $blocking_errors[] = $err;
            }
            foreach ((array) ($validation_report['warnings'] ?? []) as $warn) {
                $warnings[] = $warn;
            }

            $meta = is_array($validation_report['meta'] ?? null) ? $validation_report['meta'] : null;
            $records = is_array($validation_report['records'] ?? null) ? $validation_report['records'] : [];

            $target_year = $meta ? (int) ($meta['data_year'] ?? 0) : 0;
            $target_quarter = $meta ? strtoupper(trim((string) ($meta['data_quarter'] ?? ''))) : '';
            $target_rank = self::period_rank($target_year, $target_quarter);

            if (empty($validation_report['valid']) || $target_rank <= 0 || empty($records)) {
                return [
                    'ok' => false,
                    'can_apply' => false,
                    'already_imported' => false,
                    'has_changes' => false,
                    'preview_token' => '',
                    'baseline_revision' => '',
                    'source_keys' => [],
                    'period' => $target_rank > 0 ? [
                        'year' => $target_year,
                        'quarter' => $target_quarter,
                        'label' => $target_quarter . ' ' . $target_year,
                    ] : null,
                    'summary' => self::empty_summary(count($blocking_errors)),
                    'blocking_errors' => $blocking_errors,
                    'warnings' => $warnings,
                    'subsequent_periods' => [],
                    'rows' => [],
                    'file_token' => (string) ($options['file_token'] ?? ''),
                    'file_name' => (string) ($options['file_name'] ?? ''),
                    'file_sha256' => (string) ($options['file_sha256'] ?? ''),
                    'generated_at' => self::now_mysql(),
                ];
            }

            $settings_table = self::table_name($wpdb, 'settings');
            $countries_table = self::table_name($wpdb, 'countries');
            $indicators_table = self::table_name($wpdb, 'indicators');
            $records_table = self::table_name($wpdb, 'data_records');

            // Load current read-only dictionaries.
            $source_rows = $wpdb->get_results("SELECT source_key, source_label FROM {$settings_table}", ARRAY_A);
            $sources_by_key = [];
            if (is_array($source_rows)) {
                foreach ($source_rows as $sr) {
                    $sk = trim((string) ($sr['source_key'] ?? ''));
                    if ($sk !== '') {
                        $sources_by_key[$sk] = (string) ($sr['source_label'] ?? $sk);
                    }
                }
            }

            $country_rows = $wpdb->get_results("SELECT id, name_en FROM {$countries_table}", ARRAY_A);
            $countries_by_norm = [];
            if (is_array($country_rows)) {
                foreach ($country_rows as $cr) {
                    $norm = DashD_Excel_Validator::normalize_label((string) ($cr['name_en'] ?? ''));
                    if ($norm !== '') {
                        $countries_by_norm[$norm] = [
                            'id' => (int) $cr['id'],
                            'name_en' => (string) $cr['name_en'],
                        ];
                    }
                }
            }

            $indicator_rows = $wpdb->get_results("SELECT id, name_en, is_calculated FROM {$indicators_table}", ARRAY_A);
            $indicators_by_norm = [];
            if (is_array($indicator_rows)) {
                foreach ($indicator_rows as $ir) {
                    $norm = DashD_Excel_Validator::normalize_label((string) ($ir['name_en'] ?? ''));
                    if ($norm !== '') {
                        $indicators_by_norm[$norm] = [
                            'id' => (int) $ir['id'],
                            'name_en' => (string) $ir['name_en'],
                            'is_calculated' => (int) ($ir['is_calculated'] ?? 0),
                        ];
                    }
                }
            }

            // Determine involved source keys & validate dictionary resolution.
            $involved_sources = [];
            foreach ($records as $rec) {
                $sk = trim((string) ($rec['source_key'] ?? ''));
                if ($sk !== '' && !in_array($sk, $involved_sources, true)) {
                    $involved_sources[] = $sk;
                }
            }
            sort($involved_sources, SORT_STRING);

            $missing_sources = [];
            $missing_countries = [];
            $missing_indicators = [];
            $calculated_indicators = [];

            foreach ($involved_sources as $sk) {
                if (!isset($sources_by_key[$sk])) {
                    $missing_sources[$sk] = true;
                    $blocking_errors[] = [
                        'code' => 'unknown_db_source',
                        'severity' => 'error',
                        'message' => sprintf('Target source "%s" does not exist in dashd_settings.', $sk),
                        'sheet' => $meta['sheet_name'] ?? null,
                        'row' => null,
                        'cell' => null,
                    ];
                }
            }

            // Fetch all existing analytical records for the involved sources in one query.
            $existing_by_triplet = []; // "source|ind_id|cty_id" => list of rows
            $subsequent_periods_map = []; // rank => "Q# YYYY"
            if (!empty($involved_sources)) {
                $placeholders = implode(',', array_fill(0, count($involved_sources), '%s'));
                $sql = "SELECT id, source_key, indicator_id, country_id, data_year, data_quarter, val, record_date
                        FROM {$records_table}
                        WHERE source_key IN ({$placeholders})
                        ORDER BY data_year ASC, data_quarter ASC, id ASC";
                $db_rows = $wpdb->get_results($wpdb->prepare($sql, ...$involved_sources), ARRAY_A);
                if (is_array($db_rows)) {
                    foreach ($db_rows as $dr) {
                        $triplet = implode('|', [
                            (string) $dr['source_key'],
                            (int) $dr['indicator_id'],
                            (int) $dr['country_id'],
                        ]);
                        $row_year = (int) ($dr['data_year'] ?? 0);
                        $row_q = strtoupper(trim((string) ($dr['data_quarter'] ?? '')));
                        $row_rank = self::period_rank($row_year, $row_q);
                        if ($row_rank <= 0) {
                            continue;
                        }
                        if (!isset($existing_by_triplet[$triplet])) {
                            $existing_by_triplet[$triplet] = [];
                        }
                        $existing_by_triplet[$triplet][] = [
                            'id' => (int) ($dr['id'] ?? 0),
                            'year' => $row_year,
                            'quarter' => $row_q,
                            'rank' => $row_rank,
                            'val' => (float) ($dr['val'] ?? 0.0),
                            'record_date' => (string) ($dr['record_date'] ?? ''),
                        ];
                    }
                }
            }

            // Optional exact cumulative snapshot map for P_prev (from XLS-05 history table or test fixture).
            // Format: ["source_key|indicator_id|country_id" => ['value' => float, 'period_label' => 'Q1 2026']]
            $prior_cumulative_map = isset($options['prior_cumulative_map']) && is_array($options['prior_cumulative_map'])
                ? $options['prior_cumulative_map']
                : [];

            $preview_rows = [];
            $counts = [
                'total' => 0,
                'new' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'negative_deltas' => 0,
                'db_duplicates' => 0,
            ];

            foreach ($records as $rec) {
                $sk = trim((string) ($rec['source_key'] ?? ''));
                $ind_name = trim((string) ($rec['indicator_name'] ?? ''));
                $cty_name = trim((string) ($rec['country_name'] ?? ''));
                $cum_val = (float) ($rec['cumulative_value'] ?? 0.0);

                $ind_norm = DashD_Excel_Validator::normalize_label($ind_name);
                $cty_norm = DashD_Excel_Validator::normalize_label($cty_name);

                $ind_info = $indicators_by_norm[$ind_norm] ?? null;
                $cty_info = $countries_by_norm[$cty_norm] ?? null;

                if ($ind_info === null) {
                    if (!isset($missing_indicators[$ind_name])) {
                        $missing_indicators[$ind_name] = true;
                        $blocking_errors[] = [
                            'code' => 'unknown_db_indicator',
                            'severity' => 'error',
                            'message' => sprintf('Indicator "%s" was not found in dashd_indicators.', $ind_name),
                            'sheet' => $rec['sheet'] ?? null,
                            'row' => $rec['row'] ?? null,
                            'cell' => $rec['cell_ref'] ?? null,
                        ];
                    }
                    continue;
                }

                if (!empty($ind_info['is_calculated'])) {
                    if (!isset($calculated_indicators[$ind_name])) {
                        $calculated_indicators[$ind_name] = true;
                        $blocking_errors[] = [
                            'code' => 'calculated_indicator_target',
                            'severity' => 'error',
                            'message' => sprintf('Indicator "%s" is marked as calculated and cannot be overwritten directly by Excel import.', $ind_name),
                            'sheet' => $rec['sheet'] ?? null,
                            'row' => $rec['row'] ?? null,
                            'cell' => $rec['cell_ref'] ?? null,
                        ];
                    }
                    continue;
                }

                if ($cty_info === null) {
                    if (!isset($missing_countries[$cty_name])) {
                        $missing_countries[$cty_name] = true;
                        $blocking_errors[] = [
                            'code' => 'unknown_db_country',
                            'severity' => 'error',
                            'message' => sprintf('Country "%s" was not found in dashd_countries.', $cty_name),
                            'sheet' => $rec['sheet'] ?? null,
                            'row' => $rec['row'] ?? null,
                            'cell' => $rec['cell_ref'] ?? null,
                        ];
                    }
                    continue;
                }

                if (isset($missing_sources[$sk])) {
                    continue;
                }

                $ind_id = (int) $ind_info['id'];
                $cty_id = (int) $cty_info['id'];
                $triplet = implode('|', [$sk, $ind_id, $cty_id]);
                $triplet_rows = $existing_by_triplet[$triplet] ?? [];

                $prior_sum = 0.0;
                $prior_count = 0;
                $matching_target_rows = [];

                foreach ($triplet_rows as $tr) {
                    if ($tr['rank'] < $target_rank) {
                        $prior_sum += $tr['val'];
                        $prior_count++;
                    } elseif ($tr['rank'] === $target_rank) {
                        $matching_target_rows[] = $tr;
                    } else {
                        $subsequent_periods_map[$tr['rank']] = $tr['quarter'] . ' ' . $tr['year'];
                    }
                }

                if (count($matching_target_rows) > 1) {
                    $counts['db_duplicates']++;
                    $blocking_errors[] = [
                        'code' => 'db_duplicate_period_rows',
                        'severity' => 'error',
                        'message' => sprintf(
                            'Database already contains %d duplicate rows for %s / %s / %s (%s %d). Resolve duplicates before importing.',
                            count($matching_target_rows),
                            $sk,
                            $ind_info['name_en'],
                            $cty_info['name_en'],
                            $target_quarter,
                            $target_year
                        ),
                        'sheet' => $rec['sheet'] ?? null,
                        'row' => $rec['row'] ?? null,
                        'cell' => $rec['cell_ref'] ?? null,
                    ];
                }

                // Resolve baseline cumulative value prior to period P.
                if (isset($prior_cumulative_map[$triplet]) && is_array($prior_cumulative_map[$triplet]) && isset($prior_cumulative_map[$triplet]['value'])) {
                    $baseline_val = (float) $prior_cumulative_map[$triplet]['value'];
                    $baseline_source = 'excel_snapshot';
                    $baseline_label = (string) ($prior_cumulative_map[$triplet]['period_label'] ?? 'Excel snapshot');
                } else {
                    $baseline_val = self::clean_float($prior_sum);
                    $baseline_source = ($prior_count > 0) ? 'db_sum' : 'none';
                    $baseline_label = ($prior_count > 0)
                        ? sprintf('DB sum (%d prior periods)', $prior_count)
                        : 'Initial baseline (0)';
                }

                $delta_val = self::clean_float($cum_val - $baseline_val);
                $is_negative = ($delta_val < 0.0);

                $existing_row = !empty($matching_target_rows) ? $matching_target_rows[0] : null;
                $existing_id = $existing_row ? (int) $existing_row['id'] : null;
                $existing_val = $existing_row ? (float) $existing_row['val'] : null;
                $existing_date = $existing_row ? (string) $existing_row['record_date'] : null;

                if ($existing_row === null) {
                    $change_type = 'new';
                    $record_date_action = 'set_initial';
                    $counts['new']++;
                } elseif (abs($delta_val - $existing_val) < self::FLOAT_EPSILON) {
                    $change_type = 'unchanged';
                    $record_date_action = 'preserve';
                    $counts['unchanged']++;
                } else {
                    $change_type = 'updated';
                    // User contract: preserve original initial upload date when updating an existing period!
                    $record_date_action = 'preserve_initial';
                    $counts['updated']++;
                }

                if ($is_negative) {
                    $counts['negative_deltas']++;
                    $warnings[] = [
                        'code' => 'negative_delta',
                        'severity' => 'warning',
                        'message' => sprintf(
                            'Negative delta (%.2f) for %s / %s in %s %d (baseline %.2f -> file %.2f). It will be stored as a signed negative value.',
                            $delta_val,
                            $ind_info['name_en'],
                            $cty_info['name_en'],
                            $target_quarter,
                            $target_year,
                            $baseline_val,
                            $cum_val
                        ),
                        'sheet' => $rec['sheet'] ?? null,
                        'row' => $rec['row'] ?? null,
                        'cell' => $rec['cell_ref'] ?? null,
                    ];
                }

                $counts['total']++;
                $preview_rows[] = [
                    'source_key' => $sk,
                    'source_label' => $sources_by_key[$sk],
                    'indicator_id' => $ind_id,
                    'indicator_name' => $ind_info['name_en'],
                    'excel_label' => (string) ($rec['excel_label'] ?? ''),
                    'country_id' => $cty_id,
                    'country_name' => $cty_info['name_en'],
                    'data_year' => $target_year,
                    'data_quarter' => $target_quarter,
                    'baseline_cumulative' => $baseline_val,
                    'baseline_source' => $baseline_source,
                    'baseline_label' => $baseline_label,
                    'uploaded_cumulative' => self::clean_float($cum_val),
                    'from_formula' => !empty($rec['from_formula']),
                    'calculated_delta' => $delta_val,
                    'is_negative' => $is_negative,
                    'existing_id' => $existing_id,
                    'existing_value' => $existing_val,
                    'existing_record_date' => $existing_date,
                    'change_type' => $change_type, // 'new' | 'updated' | 'unchanged'
                    'record_date_action' => $record_date_action, // 'set_initial' | 'preserve_initial' | 'preserve'
                    'sheet' => $rec['sheet'] ?? null,
                    'row' => $rec['row'] ?? null,
                    'cell_ref' => $rec['cell_ref'] ?? null,
                ];
            }

            ksort($subsequent_periods_map, SORT_NUMERIC);
            $subsequent_periods = array_values($subsequent_periods_map);
            if (!empty($subsequent_periods)) {
                $warnings[] = [
                    'code' => 'subsequent_periods_exist',
                    'severity' => 'warning',
                    'message' => sprintf(
                        'Subsequent period(s) already exist in the database (%s). Only %s %d will be updated; later periods will NOT be recalculated.',
                        implode(', ', $subsequent_periods),
                        $target_quarter,
                        $target_year
                    ),
                    'sheet' => $meta['sheet_name'] ?? null,
                    'row' => null,
                    'cell' => null,
                ];
            }

            $has_changes = ($counts['new'] > 0 || $counts['updated'] > 0);
            $already_imported = (!$has_changes && empty($blocking_errors) && $counts['total'] > 0);

            if ($already_imported) {
                $warnings[] = [
                    'code' => 'already_imported_no_changes',
                    'severity' => 'info',
                    'message' => sprintf(
                        'Data for %s %d is identical to existing database records (0 new, 0 updated). No import is needed.',
                        $target_quarter,
                        $target_year
                    ),
                    'sheet' => $meta['sheet_name'] ?? null,
                    'row' => null,
                    'cell' => null,
                ];
            }

            $baseline_revision = self::compute_dataset_revision($wpdb, $involved_sources);
            $can_apply = (empty($blocking_errors) && $has_changes);
            $preview_token = $can_apply ? bin2hex(random_bytes(20)) : '';

            return [
                'ok' => empty($blocking_errors),
                'can_apply' => $can_apply,
                'already_imported' => $already_imported,
                'has_changes' => $has_changes,
                'preview_token' => $preview_token,
                'baseline_revision' => $baseline_revision,
                'source_keys' => $involved_sources,
                'period' => [
                    'year' => $target_year,
                    'quarter' => $target_quarter,
                    'label' => $target_quarter . ' ' . $target_year,
                ],
                'summary' => array_merge($counts, [
                    'blocking_errors' => count($blocking_errors),
                    'warnings' => count($warnings),
                ]),
                'blocking_errors' => $blocking_errors,
                'warnings' => $warnings,
                'subsequent_periods' => $subsequent_periods,
                'rows' => $preview_rows,
                'file_token' => (string) ($options['file_token'] ?? ''),
                'file_name' => (string) ($options['file_name'] ?? ''),
                'file_sha256' => (string) ($options['file_sha256'] ?? ''),
                'generated_at' => self::now_mysql(),
            ];
        }

        private static function clean_float($val) {
            $rounded = round((float) $val, 6);
            if (abs($rounded) < self::FLOAT_EPSILON) {
                return 0.0;
            }
            return $rounded;
        }

        private static function table_name($wpdb, $suffix) {
            if (function_exists('dashd_table')) {
                return dashd_table($suffix);
            }
            return $wpdb->prefix . 'dashd_' . $suffix;
        }

        private static function now_mysql() {
            if (function_exists('current_time')) {
                return (string) current_time('mysql');
            }
            return gmdate('Y-m-d H:i:s');
        }

        private static function empty_summary($blocking_error_count) {
            return [
                'total' => 0,
                'new' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'negative_deltas' => 0,
                'db_duplicates' => 0,
                'blocking_errors' => (int) $blocking_error_count,
                'warnings' => 0,
            ];
        }
    }
}
