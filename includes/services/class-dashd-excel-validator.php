<?php
/**
 * Read-only validator and normalizer for client Fact Sheet Total XLSX files.
 *
 * Implements XLS-01 contract & XLS-02 validation seam:
 * - Zero writes to analytical tables, dictionaries, or source publication state.
 * - Locates the Fact Sheet Total table regardless of sheet/file naming.
 * - Maps 4 active countries (Armenia, Georgia, Moldova, Ukraine) and ignores Azerbaijan.
 * - Maps 7 indicators to table1/table2/table3 with configurable typo/alias rules.
 * - Strictly distinguishes numeric zero (0), empty cell, missing cell, formula error,
 *   uncached formula, and unparseable text, reporting sheet + row + cell ref.
 */

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

if (!class_exists('DashD_Excel_Validator')) {
    final class DashD_Excel_Validator {
        /**
         * Default active DB countries (order matches DashD dictionary).
         *
         * @return string[]
         */
        public static function default_countries() {
            return ['Armenia', 'Georgia', 'Moldova', 'Ukraine'];
        }

        /**
         * Default ignored country columns present in client files.
         *
         * @return string[]
         */
        public static function default_ignored_countries() {
            return ['Azerbaijan'];
        }

        /**
         * Default indicator mapping rules matching XLS-01 contract.
         *
         * @return array<int,array{source_key:string, indicator_name:string, aliases:string[]}>
         */
        public static function default_indicator_mappings() {
            return [
                [
                    'source_key' => 'table1',
                    'indicator_name' => 'EBRD Funds Committed (EUR)',
                    'aliases' => [
                        'Committed',
                        'Committed Amount (EUR)',
                        'EBRD Funds Committed (EUR)',
                    ],
                ],
                [
                    'source_key' => 'table1',
                    'indicator_name' => 'Investment Incentives Paid (EUR)',
                    'aliases' => [
                        'Investment Incentives paid',
                        'Investment Incentives (EUR)',
                        'Investment Incentives Paid (EUR)',
                    ],
                ],
                [
                    'source_key' => 'table2',
                    'indicator_name' => 'MSMEs Supported',
                    'aliases' => [
                        'MSMEs Financed',
                        'MSMEs Supported',
                    ],
                ],
                [
                    'source_key' => 'table2',
                    'indicator_name' => 'Projects Supported',
                    'aliases' => [
                        'N° of Projects',
                        'No of Projects',
                        'Number of Projects',
                        'Projects Supported',
                    ],
                ],
                [
                    'source_key' => 'table2',
                    'indicator_name' => 'Jobs Sustained (FTE)',
                    'aliases' => [
                        'Jobs sustained',
                        'Jobs Sustained (FTE)',
                    ],
                ],
                [
                    'source_key' => 'table3',
                    'indicator_name' => 'Energy Savings (GJ/year)',
                    'aliases' => [
                        'Energy savings GJ',
                        'Energy Savings (GJ)',
                        'Energy Savings (GJ/year)',
                    ],
                ],
                [
                    'source_key' => 'table3',
                    'indicator_name' => 'CO₂ Emissions Avoided (tCO₂/year)',
                    'aliases' => [
                        'Co2 emssions avoided',
                        'CO2 emissions avoided',
                        'CO2 Emissions Avoided (t)',
                        'CO₂ Emissions Avoided (t)',
                        'CO₂ Emissions Avoided (tCO₂/year)',
                    ],
                ],
            ];
        }

        /**
         * Known Fact Sheet Total rows that are intentionally ignored unless mapped by admin.
         *
         * @return string[]
         */
        public static function default_ignored_indicators() {
            return [
                'Committed since 2022',
                'Number of PFIs',
                'N° of Sub-loans',
                'Financed Amount',
                'MSMEs VG Financed',
                'Outside of Capital',
                'GET Target',
                'Cars off the road',
                'Energy to houselholds',
                'Energy to households',
                'Investment Incentive VG',
            ];
        }

        /**
         * Normalize indicator/country labels for resilient matching (handles case,
         * whitespace, Unicode subscript 2, degree/masculine ordinal N°/Nº, etc.).
         *
         * @param string $label
         * @return string
         */
        public static function normalize_label($label) {
            $s = trim((string) $label);
            if ($s === '') {
                return '';
            }
            $s = str_replace(
                ["\xC2\xA0", '₂', 'º', '°', '№', '–', '—'],
                [' ', '2', 'o', 'o', 'no', '-', '-'],
                $s
            );
            $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
            $s = preg_replace('/\s+/u', ' ', $s);
            $s = trim((string) $s, " \t\n\r\0\x0B:;");
            return $s;
        }

        /**
         * Validate an .xlsx file on disk without touching any database tables.
         *
         * @param string $file_path
         * @param array  $config
         * @return array
         */
        public static function validate_file($file_path, array $config = []) {
            $read_options = isset($config['reader_options']) && is_array($config['reader_options'])
                ? $config['reader_options']
                : [];
            if (!array_key_exists('first_sheet_only', $read_options)) {
                $read_options['first_sheet_only'] = true;
            }
            $read = DashD_Xlsx_Reader::read_file($file_path, $read_options);
            if (empty($read['ok'])) {
                return self::build_error_report(
                    (string) ($read['error_code'] ?? 'read_failed'),
                    (string) ($read['error'] ?? 'Failed to read XLSX workbook.'),
                    null,
                    null,
                    null
                );
            }

            return self::validate_workbook($read['sheets'], $config);
        }

        /**
         * Validate already-parsed worksheet structures (pure, read-only).
         *
         * @param array $sheets
         * @param array $config
         * @return array
         */
        public static function validate_workbook(array $sheets, array $config = []) {
            $countries = !empty($config['countries']) && is_array($config['countries'])
                ? array_values($config['countries'])
                : self::default_countries();
            $ignored_countries = isset($config['ignored_countries']) && is_array($config['ignored_countries'])
                ? array_values($config['ignored_countries'])
                : self::default_ignored_countries();
            $mappings = !empty($config['indicator_mappings']) && is_array($config['indicator_mappings'])
                ? array_values($config['indicator_mappings'])
                : self::default_indicator_mappings();
            $ignored_indicators = isset($config['ignored_indicators']) && is_array($config['ignored_indicators'])
                ? array_values($config['ignored_indicators'])
                : self::default_ignored_indicators();

            $errors = [];
            $warnings = [];

            // Build lookup tables. Ignored countries always take precedence over required countries.
            $ignored_country_lookup = [];
            foreach ($ignored_countries as $country_name) {
                $norm = self::normalize_label($country_name);
                if ($norm !== '') {
                    $ignored_country_lookup[$norm] = (string) $country_name;
                }
            }
            $country_lookup = [];
            $effective_countries = [];
            foreach ($countries as $country_name) {
                $norm = self::normalize_label($country_name);
                if ($norm === '' || isset($ignored_country_lookup[$norm])) {
                    continue;
                }
                if (!isset($country_lookup[$norm])) {
                    $country_lookup[$norm] = (string) $country_name;
                    $effective_countries[] = (string) $country_name;
                }
            }
            $countries = $effective_countries;

            $indicator_lookup = [];
            $required_indicators = [];
            foreach ($mappings as $entry) {
                $ind_name = trim((string) ($entry['indicator_name'] ?? ''));
                $source_key = trim((string) ($entry['source_key'] ?? ''));
                if ($ind_name === '' || $source_key === '') {
                    continue;
                }
                $canonical = [
                    'source_key' => $source_key,
                    'indicator_name' => $ind_name,
                ];
                $required_indicators[$ind_name] = $canonical;

                $aliases = isset($entry['aliases']) && is_array($entry['aliases']) ? $entry['aliases'] : [];
                $aliases[] = $ind_name;
                foreach ($aliases as $alias) {
                    $norm = self::normalize_label($alias);
                    if ($norm !== '') {
                        $indicator_lookup[$norm] = $canonical;
                    }
                }
            }

            $ignored_indicator_lookup = [];
            foreach ($ignored_indicators as $label) {
                $norm = self::normalize_label($label);
                if ($norm !== '' && !isset($indicator_lookup[$norm])) {
                    $ignored_indicator_lookup[$norm] = (string) $label;
                }
            }

            if (empty($sheets)) {
                $errors[] = self::issue(
                    'no_sheets',
                    'Workbook does not contain any readable worksheets.',
                    null,
                    null,
                    null
                );
                return self::finalize_report(null, $errors, $warnings, [], [], [], [], []);
            }

            // Contract rule: validate ONLY the first worksheet; ignore additional sheets if present.
            $first_sheet = $sheets[0];
            $first_sheet_name = (string) ($first_sheet['name'] ?? 'Sheet1');
            $ignored_sheets = [];
            if (count($sheets) > 1) {
                for ($si = 1; $si < count($sheets); $si++) {
                    $ignored_sheets[] = (string) ($sheets[$si]['name'] ?? ('Sheet' . ($si + 1)));
                }
                $warnings[] = self::issue(
                    'extra_sheets_ignored',
                    sprintf(
                        'Only the first worksheet "%s" is validated; %d additional worksheet(s) ignored (%s).',
                        $first_sheet_name,
                        count($ignored_sheets),
                        implode(', ', $ignored_sheets)
                    ),
                    $first_sheet_name,
                    null,
                    null
                );
            }

            $selected = self::find_table_in_sheet($first_sheet, $country_lookup, $ignored_country_lookup);
            if ($selected === null) {
                $errors[] = self::issue(
                    'table_not_found_first_sheet',
                    sprintf(
                        'The required Fact Sheet Total table (country header row for Armenia, Georgia, Moldova, Ukraine) was not found on the first worksheet "%s". Place the table on the first worksheet.',
                        $first_sheet_name
                    ),
                    $first_sheet_name,
                    null,
                    null
                );
                return self::finalize_report(null, $errors, $warnings, [], [], [], [], []);
            }
            $sheet = $selected['sheet'];
            $sheet_name = (string) $sheet['name'];
            $header_row = (int) $selected['header_row'];
            $label_col = (int) $selected['label_col'];
            $period = $selected['period'];
            $period_row = $selected['period_row'];
            $period_raw = $selected['period_raw'];

            if ($period === null) {
                $errors[] = self::issue(
                    'period_not_found',
                    'Could not detect reporting quarter and year (expected header such as "Fact Sheet Total Q1 2026").',
                    $sheet_name,
                    $period_row ?: max(1, $header_row - 1),
                    null
                );
            }

            // Inspect country columns on the header row.
            $header_cells = $sheet['rows'][$header_row] ?? [];
            $active_country_cols = []; // col_index => country_name
            $seen_countries = [];
            $ignored_cols = [];

            foreach ($header_cells as $col_idx => $cell) {
                if ($col_idx <= $label_col) {
                    continue;
                }
                if ($cell['kind'] === 'empty') {
                    continue;
                }
                $raw_header = trim((string) ($cell['value'] ?? ''));
                if ($raw_header === '') {
                    continue;
                }
                $norm_header = self::normalize_label($raw_header);
                if (isset($country_lookup[$norm_header])) {
                    $canonical_country = $country_lookup[$norm_header];
                    if (isset($seen_countries[$canonical_country])) {
                        $errors[] = self::issue(
                            'duplicate_country_column',
                            sprintf('Duplicate country column "%s" (already mapped in column %s).', $canonical_country, DashD_Xlsx_Reader::index_to_col_letters($seen_countries[$canonical_country])),
                            $sheet_name,
                            $header_row,
                            $cell['ref']
                        );
                        continue;
                    }
                    $seen_countries[$canonical_country] = $col_idx;
                    $active_country_cols[$col_idx] = $canonical_country;
                } elseif (isset($ignored_country_lookup[$norm_header])) {
                    $ignored_cols[$col_idx] = $ignored_country_lookup[$norm_header];
                } else {
                    // Stop scanning horizontally if another side-by-side table begins far to the right.
                    if ($col_idx > ($selected['max_country_col'] + 1)) {
                        break;
                    }
                    $ignored_cols[$col_idx] = $raw_header;
                    $warnings[] = self::issue(
                        'unknown_country_column',
                        sprintf('Unmapped column "%s" will be ignored.', $raw_header),
                        $sheet_name,
                        $header_row,
                        $cell['ref']
                    );
                }
            }

            foreach ($countries as $required_country) {
                if (!isset($seen_countries[$required_country])) {
                    $errors[] = self::issue(
                        'missing_country_column',
                        sprintf('Required country column "%s" is missing from the header row.', $required_country),
                        $sheet_name,
                        $header_row,
                        null
                    );
                }
            }

            // Scan indicator rows immediately below the header row until an empty gap or another table.
            $mapped_records = [];
            $seen_indicators = []; // indicator_name => row_num
            $ignored_rows = [];
            $unknown_rows = [];
            $cell_stats = [
                'numeric' => 0,
                'zero' => 0,
                'from_formula' => 0,
                'empty' => 0,
                'missing' => 0,
                'invalid' => 0,
            ];

            $consecutive_empty_rows = 0;
            $max_row = (int) ($sheet['max_row'] ?? 0);

            for ($r = $header_row + 1; $r <= $max_row; $r++) {
                $row_cells = $sheet['rows'][$r] ?? null;
                if ($row_cells === null || self::is_table_row_blank($row_cells, $label_col, array_keys($active_country_cols))) {
                    $consecutive_empty_rows++;
                    // Stop when the table clearly ends (2 blank rows after we already parsed rows).
                    if ($consecutive_empty_rows >= 2 && (!empty($seen_indicators) || !empty($ignored_rows))) {
                        break;
                    }
                    continue;
                }
                $consecutive_empty_rows = 0;

                $label_cell = $row_cells[$label_col] ?? null;
                $label_raw = ($label_cell && isset($label_cell['value']) && $label_cell['kind'] !== 'empty')
                    ? trim((string) $label_cell['value'])
                    : '';

                if ($label_raw === '') {
                    // Row has values under country columns but no indicator label.
                    $errors[] = self::issue(
                        'missing_indicator_label',
                        'Data row contains values under country columns but has no indicator label.',
                        $sheet_name,
                        $r,
                        DashD_Xlsx_Reader::index_to_col_letters($label_col) . $r
                    );
                    continue;
                }

                // Stop if another section header begins below the Fact Sheet Total block (e.g. Google Sheet Summary).
                if (preg_match('/^fact\s+sheet\b/i', $label_raw) || preg_match('/^table\s+\d+/i', $label_raw)) {
                    break;
                }

                $norm_label = self::normalize_label($label_raw);
                if (!isset($indicator_lookup[$norm_label])) {
                    if (isset($ignored_indicator_lookup[$norm_label])) {
                        $ignored_rows[] = [
                            'row' => $r,
                            'label' => $label_raw,
                            'reason' => 'configured_ignored',
                        ];
                    } else {
                        $unknown_rows[] = [
                            'row' => $r,
                            'label' => $label_raw,
                        ];
                        $warnings[] = self::issue(
                            'unknown_indicator_row',
                            sprintf('Unmapped row "%s" will be skipped.', $label_raw),
                            $sheet_name,
                            $r,
                            $label_cell['ref'] ?? (DashD_Xlsx_Reader::index_to_col_letters($label_col) . $r)
                        );
                    }
                    continue;
                }

                $target = $indicator_lookup[$norm_label];
                $ind_name = $target['indicator_name'];
                $source_key = $target['source_key'];

                if (isset($seen_indicators[$ind_name])) {
                    $errors[] = self::issue(
                        'duplicate_indicator_row',
                        sprintf('Duplicate row for indicator "%s" (already mapped on row %d).', $ind_name, $seen_indicators[$ind_name]),
                        $sheet_name,
                        $r,
                        $label_cell['ref'] ?? (DashD_Xlsx_Reader::index_to_col_letters($label_col) . $r)
                    );
                    continue;
                }
                $seen_indicators[$ind_name] = $r;

                foreach ($active_country_cols as $col_idx => $country_name) {
                    $expected_ref = DashD_Xlsx_Reader::index_to_col_letters($col_idx) . $r;
                    $cell = $row_cells[$col_idx] ?? null;

                    // Case 1: Missing cell (absent from row XML completely).
                    if ($cell === null) {
                        $cell_stats['missing']++;
                        $errors[] = self::issue(
                            'missing_cell',
                            sprintf('Missing cell for indicator "%s" / country "%s" (cell is absent; numeric 0 must be explicit).', $ind_name, $country_name),
                            $sheet_name,
                            $r,
                            $expected_ref,
                            ['cell_state' => 'missing', 'indicator' => $ind_name, 'country' => $country_name]
                        );
                        continue;
                    }

                    // Case 2: Empty cell (present in XML, blank value).
                    if ($cell['kind'] === 'empty') {
                        $cell_stats['empty']++;
                        $errors[] = self::issue(
                            'empty_cell',
                            sprintf('Empty cell for indicator "%s" / country "%s" (blank cell is not treated as 0).', $ind_name, $country_name),
                            $sheet_name,
                            $r,
                            $cell['ref'],
                            ['cell_state' => 'empty', 'indicator' => $ind_name, 'country' => $country_name]
                        );
                        continue;
                    }

                    // Case 3: Excel formula error (#REF!, #DIV/0!, #VALUE!, etc.).
                    if ($cell['kind'] === 'error') {
                        $cell_stats['invalid']++;
                        $errors[] = self::issue(
                            'formula_error',
                            sprintf('Formula/cell error "%s" for indicator "%s" / country "%s".', (string) $cell['value'], $ind_name, $country_name),
                            $sheet_name,
                            $r,
                            $cell['ref'],
                            ['cell_state' => 'error', 'indicator' => $ind_name, 'country' => $country_name, 'formula' => $cell['formula']]
                        );
                        continue;
                    }

                    // Case 4: Formula cell without cached result value.
                    if ($cell['kind'] === 'formula_uncached') {
                        $cell_stats['invalid']++;
                        $errors[] = self::issue(
                            'formula_uncached',
                            sprintf('Formula cell for indicator "%s" / country "%s" has no cached value (re-save the workbook in Excel so formula results are saved).', $ind_name, $country_name),
                            $sheet_name,
                            $r,
                            $cell['ref'],
                            ['cell_state' => 'formula_uncached', 'indicator' => $ind_name, 'country' => $country_name, 'formula' => $cell['formula']]
                        );
                        continue;
                    }

                    // Case 5: Numeric cell (raw numeric or cached formula number) or formatted numeric string.
                    $parsed_num = self::extract_numeric_value($cell);
                    if ($parsed_num === null) {
                        $cell_stats['invalid']++;
                        $errors[] = self::issue(
                            'invalid_number',
                            sprintf('Non-numeric value "%s" for indicator "%s" / country "%s".', (string) ($cell['raw'] ?? ''), $ind_name, $country_name),
                            $sheet_name,
                            $r,
                            $cell['ref'],
                            ['cell_state' => 'invalid', 'indicator' => $ind_name, 'country' => $country_name]
                        );
                        continue;
                    }

                    $cell_stats['numeric']++;
                    if ($parsed_num == 0.0) {
                        $cell_stats['zero']++;
                    }
                    if (!empty($cell['is_formula'])) {
                        $cell_stats['from_formula']++;
                    }

                    $mapped_records[] = [
                        'source_key' => $source_key,
                        'indicator_name' => $ind_name,
                        'excel_label' => $label_raw,
                        'country_name' => $country_name,
                        'cumulative_value' => $parsed_num,
                        'is_zero' => ($parsed_num == 0.0),
                        'from_formula' => !empty($cell['is_formula']),
                        'sheet' => $sheet_name,
                        'row' => $r,
                        'cell_ref' => $cell['ref'],
                    ];
                }
            }

            foreach ($required_indicators as $ind_name => $meta) {
                if (!isset($seen_indicators[$ind_name])) {
                    $errors[] = self::issue(
                        'missing_indicator_row',
                        sprintf('Required indicator "%s" (%s) was not found on worksheet "%s".', $ind_name, $meta['source_key'], $sheet_name),
                        $sheet_name,
                        null,
                        null
                    );
                }
            }

            $meta = [
                'sheet_name' => $sheet_name,
                'ignored_sheets' => $ignored_sheets,
                'header_row' => $header_row,
                'period_row' => $period_row,
                'period_raw' => $period_raw,
                'data_year' => $period ? $period['year'] : null,
                'data_quarter' => $period ? $period['quarter'] : null,
                'period_label' => $period ? ($period['quarter'] . ' ' . $period['year']) : null,
                'countries_mapped' => array_values($active_country_cols),
                'countries_ignored' => array_values($ignored_cols),
                'indicators_mapped' => count($seen_indicators),
                'indicators_expected' => count($required_indicators),
                'records_count' => count($mapped_records),
                'cell_stats' => $cell_stats,
            ];

            return self::finalize_report(
                $meta,
                $errors,
                $warnings,
                $mapped_records,
                $ignored_rows,
                $unknown_rows,
                array_values($active_country_cols),
                array_values($ignored_cols)
            );
        }

        /**
         * Parse numeric value from a typed cell. Accepts real numbers (including 0)
         * and strictly formatted numeric strings (e.g. "80,862,835.00 €", "11 212 918,92").
         * Never coerces text like "N/A" or "-" to 0.
         *
         * @param array $cell
         * @return float|null
         */
        public static function extract_numeric_value(array $cell) {
            if ($cell['kind'] === 'number') {
                $val = (float) $cell['value'];
                return is_finite($val) ? $val : null;
            }

            if ($cell['kind'] !== 'string') {
                return null;
            }

            $s = trim((string) $cell['value']);
            if ($s === '') {
                return null;
            }

            // Strip currency symbols and NBSP/spaces used as thousands separators.
            $s = str_replace(["\xC2\xA0", '€', '$', '£', 'EUR', 'eur'], '', $s);
            $s = trim($s);

            // Reject bare dashes or text placeholders.
            if ($s === '' || !preg_match('/\d/', $s)) {
                return null;
            }

            // Remove internal spaces (e.g. "11 212 918,92").
            $s = preg_replace('/\s+/', '', $s);
            if (!is_string($s) || $s === '') {
                return null;
            }

            // Reject percentage strings for non-percentage cumulative indicators.
            if (strpos($s, '%') !== false) {
                return null;
            }

            // Normalize thousand/decimal separators cleanly.
            $has_comma = (strpos($s, ',') !== false);
            $has_dot = (strpos($s, '.') !== false);
            if ($has_comma && $has_dot) {
                // Determine decimal separator by last occurrence.
                if (strrpos($s, ',') > strrpos($s, '.')) {
                    // European: 1.234.567,89
                    $s = str_replace('.', '', $s);
                    $s = str_replace(',', '.', $s);
                } else {
                    // Anglo: 1,234,567.89
                    $s = str_replace(',', '', $s);
                }
            } elseif ($has_comma) {
                if (preg_match('/^-?\d{1,3}(,\d{3})+$/', $s)) {
                    $s = str_replace(',', '', $s);
                } elseif (substr_count($s, ',') === 1) {
                    $s = str_replace(',', '.', $s);
                } else {
                    return null;
                }
            }

            if (!preg_match('/^-?\d+(?:\.\d+)?$/', $s)) {
                return null;
            }

            $val = (float) $s;
            return is_finite($val) ? $val : null;
        }

        /**
         * Parse reporting quarter and year from header text like:
         * - "Fact Sheet Total Q1 2026"
         * - "Fact Sheet Total 2026 Q2"
         * - "Q3 2026" / "2026-Q4"
         *
         * @param string $text
         * @return array{year:int, quarter:string, explicit_fact_sheet:bool}|null
         */
        public static function parse_period_header($text) {
            $text = trim((string) $text);
            if ($text === '') {
                return null;
            }

            $explicit = (bool) preg_match('/fact\s+sheet\s+total/i', $text);
            // Ignore Diff tables when scanning multi-sheet workbooks.
            if (preg_match('/fact\s+sheet\s+diff/i', $text)) {
                return null;
            }

            if (preg_match('/\b(Q[1-4])\s*[-_\/ ]?\s*(20\d{2})\b/i', $text, $m)) {
                return [
                    'year' => (int) $m[2],
                    'quarter' => strtoupper($m[1]),
                    'explicit_fact_sheet' => $explicit,
                ];
            }
            if (preg_match('/\b(20\d{2})\s*[-_\/ ]?\s*(Q[1-4])\b/i', $text, $m)) {
                return [
                    'year' => (int) $m[1],
                    'quarter' => strtoupper($m[2]),
                    'explicit_fact_sheet' => $explicit,
                ];
            }

            return null;
        }

        private static function find_table_in_sheet(array $sheet, array $country_lookup, array $ignored_country_lookup) {
            $rows = $sheet['rows'] ?? [];
            $best = null;

            foreach ($rows as $row_num => $cells) {
                $matched_active = [];
                $matched_any = [];
                foreach ($cells as $col_idx => $cell) {
                    if ($cell['kind'] === 'empty') {
                        continue;
                    }
                    $norm = self::normalize_label((string) ($cell['value'] ?? ''));
                    if (isset($country_lookup[$norm])) {
                        $matched_active[$col_idx] = $country_lookup[$norm];
                        $matched_any[$col_idx] = $country_lookup[$norm];
                    } elseif (isset($ignored_country_lookup[$norm])) {
                        $matched_any[$col_idx] = $ignored_country_lookup[$norm];
                    }
                }

                if (count($matched_active) < 2) {
                    continue;
                }

                // Group country headers into contiguous horizontal blocks (handles side-by-side tables on Summary).
                $col_indices = array_keys($matched_any);
                sort($col_indices, SORT_NUMERIC);
                $blocks = [];
                $current_block = [$col_indices[0]];
                for ($i = 1; $i < count($col_indices); $i++) {
                    if (($col_indices[$i] - $col_indices[$i - 1]) <= 2) {
                        $current_block[] = $col_indices[$i];
                    } else {
                        $blocks[] = $current_block;
                        $current_block = [$col_indices[$i]];
                    }
                }
                $blocks[] = $current_block;

                foreach ($blocks as $block) {
                    $active_in_block = 0;
                    foreach ($block as $c) {
                        if (isset($matched_active[$c])) {
                            $active_in_block++;
                        }
                    }
                    if ($active_in_block < 2) {
                        continue;
                    }

                    $min_country_col = $block[0];
                    $max_country_col = $block[count($block) - 1];
                    $label_col = max(1, $min_country_col - 1);

                    // Search 1..3 rows above the header row within this horizontal block for the period title.
                    $period = null;
                    $period_row = null;
                    $period_raw = null;
                    $is_diff_block = false;

                    for ($pr = max(1, $row_num - 3); $pr <= $row_num; $pr++) {
                        $p_cells = $rows[$pr] ?? [];
                        foreach ($p_cells as $pc => $p_cell) {
                            if ($pc < $label_col || $pc > $max_country_col) {
                                continue;
                            }
                            if ($p_cell['kind'] === 'empty') {
                                continue;
                            }
                            $txt = trim((string) ($p_cell['value'] ?? ''));
                            if (preg_match('/fact\s+sheet\s+diff/i', $txt)) {
                                $is_diff_block = true;
                            }
                            $parsed = self::parse_period_header($txt);
                            if ($parsed !== null) {
                                if ($period === null || ($parsed['explicit_fact_sheet'] && !$period['explicit_fact_sheet'])) {
                                    $period = $parsed;
                                    $period_row = $pr;
                                    $period_raw = $txt;
                                }
                            }
                        }
                    }

                    if ($is_diff_block) {
                        continue;
                    }

                    $score = ($active_in_block * 10);
                    if ($period !== null) {
                        $score += $period['explicit_fact_sheet'] ? 100 : 30;
                    }
                    // Prefer leftmost/topmost table when tied.
                    if ($best === null || $score > $best['score']) {
                        $best = [
                            'sheet' => $sheet,
                            'header_row' => (int) $row_num,
                            'label_col' => $label_col,
                            'min_country_col' => $min_country_col,
                            'max_country_col' => $max_country_col,
                            'period' => $period,
                            'period_row' => $period_row,
                            'period_raw' => $period_raw,
                            'score' => $score,
                        ];
                    }
                }
            }

            return $best;
        }

        private static function is_table_row_blank(array $row_cells, $label_col, array $active_cols) {
            $cols_to_check = array_merge([$label_col], $active_cols);
            foreach ($cols_to_check as $col) {
                if (isset($row_cells[$col]) && $row_cells[$col]['kind'] !== 'empty') {
                    return false;
                }
            }
            return true;
        }

        private static function issue($code, $message, $sheet, $row, $cell_ref, array $extra = []) {
            $code = (string) $code;
            $is_security = (
                strpos($code, 'security_') === 0
                || $code === 'zip_unsafe_path'
                || $code === 'zip_uncompressed_limit'
                || $code === 'invalid_workbook_xml'
                || $code === 'invalid_content_types_xml'
                || $code === 'invalid_rels_xml'
            );
            return array_merge([
                'code' => $code,
                'severity' => $is_security ? 'security' : 'error',
                'message' => (string) $message,
                'sheet' => $sheet,
                'row' => $row !== null ? (int) $row : null,
                'cell' => $cell_ref,
            ], $extra);
        }

        private static function build_error_report($code, $message, $sheet, $row, $cell_ref) {
            return self::finalize_report(
                null,
                [self::issue($code, $message, $sheet, $row, $cell_ref)],
                [],
                [],
                [],
                [],
                [],
                []
            );
        }

        private static function finalize_report($meta, array $errors, array $warnings, array $records, array $ignored_rows, array $unknown_rows, array $mapped_countries, array $ignored_countries) {
            return [
                'valid' => empty($errors),
                'meta' => $meta,
                'errors' => $errors,
                'warnings' => $warnings,
                'records' => $records,
                'ignored_rows' => $ignored_rows,
                'unknown_rows' => $unknown_rows,
                'mapped_countries' => $mapped_countries,
                'ignored_countries' => $ignored_countries,
            ];
        }
    }
}
