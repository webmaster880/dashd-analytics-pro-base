<?php
/**
 * Read API service for widget data endpoints.
 */

if (!defined('ABSPATH')) exit;

require_once dirname(__DIR__) . '/period-model.php';

if (!class_exists('DashD_Api_Read_Service')) {
    class DashD_Api_Read_Service {
        /**
         * @param array<string,mixed> $query
         * @return array<string,mixed>|WP_Error
         */
        public static function get_modern_data(array $query) {
            global $wpdb;
            $preview = function_exists('dashd_api_can_preview_sources') && dashd_api_can_preview_sources($query);

            $key = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key((string) ($query['key'] ?? 'table1'), 'table1')
                : sanitize_key((string) ($query['key'] ?? 'table1'));
            if ($key === '') {
                $key = 'table1';
            }

            $indicator_specs = self::parse_indicator_specs($query['indicators'] ?? '', $preview);
            if (is_wp_error($indicator_specs)) return $indicator_specs;

            // Require $key authorization whenever no explicit source-scoped indicators are given
            // or when at least one numeric-only indicator falls back to $key.
            $needs_key_source = empty($indicator_specs);
            foreach ($indicator_specs as $spec) {
                if ((string) ($spec['source'] ?? '') === '') {
                    $needs_key_source = true;
                    break;
                }
            }
            if ($needs_key_source) {
                if (!function_exists('dashd_api_is_allowed_source') || !dashd_api_is_allowed_source($key, $preview)) {
                    return self::error('source_not_public', 'This data source is not published.', 403);
                }
            } elseif (!function_exists('dashd_api_is_allowed_source') || !dashd_api_is_allowed_source($key, $preview)) {
                $key = (string) $indicator_specs[0]['source'];
            }

            $lang_raw = sanitize_key((string) ($query['lang'] ?? 'en'));
            $lang = in_array($lang_raw, ['en', 'uk', 'hy', 'ro', 'ka'], true) ? $lang_raw : 'en';
            $is_all = isset($query['all']) && $query['all'] === 'true';
            $fy = isset($query['year']) ? (int) $query['year'] : 0;

            $fq_raw = strtoupper((string) ($query['q'] ?? ''));
            $fq = in_array($fq_raw, ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $fq_raw : '';
            $period_range = DashD_Period_Model::range($query['period_start'] ?? '', $query['period_end'] ?? '');

            $date_format = dashd_validate_date_format($query['last_update_format'] ?? '');
            if (is_wp_error($date_format)) {
                return self::error('invalid_date_format', 'Invalid last updated date format.', 400);
            }
            $date_format = dashd_last_update_format($date_format !== '' ? $date_format : null);
            $month_case = dashd_last_update_month_case($query['last_update_month_case'] ?? null);
            $date_timezone = dashd_shared_data_timezone();

            $canonical_specs = $indicator_specs;
            usort($canonical_specs, static function ($a, $b) {
                $cmp = strcmp((string) ($a['source'] ?? ''), (string) ($b['source'] ?? ''));
                return $cmp !== 0 ? $cmp : ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
            });

            // Exclude date formatting parameters from transient key to prevent wp_options cache flood;
            // raw update dates are cached and formatted on read.
            $cache_key = function_exists('dashd_api_public_cache_key')
                ? dashd_api_public_cache_key('modern_data', [
                    'key' => $key,
                    'visibility' => $preview ? 'private_preview' : 'public',
                    'lang' => $lang,
                    'all' => $is_all ? 1 : 0,
                    'year' => $fy,
                    'q' => $fq,
                    'indicators' => $canonical_specs,
                    'period_start' => $period_range['start_key'],
                    'period_end' => $period_range['end_key'],
                    'period_model' => 'annual_q4_or_quarters_v1',
                    'update_date_model' => 'record_dates_v2',
                ])
                : '';
            if ($cache_key !== '') {
                $cached_entry = get_transient($cache_key);
                if (is_array($cached_entry) && isset($cached_entry['data']) && is_array($cached_entry['data'])) {
                    $cached_dates = isset($cached_entry['update_dates']) && is_array($cached_entry['update_dates'])
                        ? $cached_entry['update_dates']
                        : [];
                    return self::attach_update_dates($cached_entry['data'], $cached_dates, $date_format, $lang, $month_case, $date_timezone);
                }
            }

            if (!function_exists('dashd_api_public_rate_limit_check') || !dashd_api_public_rate_limit_check('modern_data')) {
                return self::error('rate_limited', 'Too many requests. Please try again later.', 429);
            }

            $col = 'name_' . $lang;
            $update_dates = [];

            if ($is_all) {
                $max_all_periods = function_exists('dashd_api_limit_int')
                    ? dashd_api_limit_int(apply_filters('dashd_api_all_max_periods', 120, $key), 120, 4, 500)
                    : 120;
                $max_all_rows = function_exists('dashd_api_limit_int')
                    ? dashd_api_limit_int(apply_filters('dashd_api_all_max_rows', 60000, $key), 60000, 1000, 500000)
                    : 60000;
                $max_all_countries = function_exists('dashd_api_limit_int')
                    ? dashd_api_limit_int(apply_filters('dashd_api_all_max_countries', 250, $key), 250, 1, 2000)
                    : 250;
                $max_all_indicators = function_exists('dashd_api_limit_int')
                    ? dashd_api_limit_int(apply_filters('dashd_api_all_max_indicators', 500, $key), 500, 1, 5000)
                    : 500;

                $periods_sql = "SELECT DISTINCT r.data_year, r.data_quarter
                     FROM " . dashd_table('data_records') . " r
                     WHERE 1=1";
                $periods_args = [];
                if (!empty($indicator_specs)) {
                    [$indicator_sql, $indicator_args] = self::build_indicator_filter_sql($indicator_specs, 'r', $key);
                    if ($indicator_sql !== '') {
                        $periods_sql .= " AND ({$indicator_sql})";
                        $periods_args = array_merge($periods_args, $indicator_args);
                    }
                } else {
                    $periods_sql .= " AND r.source_key=%s";
                    $periods_args[] = $key;
                }
                [$range_sql, $range_args] = self::build_period_range_sql('r', $period_range);
                if ($range_sql !== '') {
                    $periods_sql .= " AND {$range_sql}";
                    $periods_args = array_merge($periods_args, $range_args);
                }
                $periods_sql .= " ORDER BY r.data_year DESC, r.data_quarter DESC LIMIT %d";
                $periods_args[] = $max_all_periods;
                $periods = $wpdb->get_results($wpdb->prepare($periods_sql, ...$periods_args));
                $display_periods = DashD_Period_Model::display($periods, 'asc');
                $period_labels = array_map(static fn($p) => (string) $p['label'], $display_periods);
                $period_index_map = [];
                $periods_meta = [];
                foreach ($display_periods as $idx => $period) {
                    $source_keys = isset($period['source_keys']) && is_array($period['source_keys'])
                        ? $period['source_keys']
                        : [(string) ($period['source_key'] ?? '')];
                    foreach ($source_keys as $source_key) {
                        $source_key = (string) $source_key;
                        if ($source_key !== '') {
                            $period_index_map[$source_key] = $idx;
                        }
                    }
                    $periods_meta[] = [
                        'label' => (string) $period['label'],
                        'type' => (string) $period['type'],
                        'year' => (int) $period['year'],
                        'quarter' => (string) $period['quarter'],
                    ];
                }

                $all_sql = "
                    SELECT COALESCE(NULLIF(i.$col,''), i.name_en) as ind, COALESCE(NULLIF(c.$col,''), c.name_en) as cty, c.flag_url, r.val, r.data_year, r.data_quarter, r.record_date
                    FROM " . dashd_table('data_records') . " r
                    JOIN " . dashd_table('indicators') . " i ON r.indicator_id = i.id
                    JOIN " . dashd_table('countries') . " c ON r.country_id = c.id
                    WHERE 1=1";
                $all_args = [];
                if (!empty($indicator_specs)) {
                    [$indicator_sql, $indicator_args] = self::build_indicator_filter_sql($indicator_specs, 'r', $key);
                    if ($indicator_sql !== '') {
                        $all_sql .= " AND ({$indicator_sql})";
                        $all_args = array_merge($all_args, $indicator_args);
                    }
                } else {
                    $all_sql .= " AND r.source_key = %s";
                    $all_args[] = $key;
                }
                [$range_sql, $range_args] = self::build_period_range_sql('r', $period_range);
                if ($range_sql !== '') {
                    $all_sql .= " AND {$range_sql}";
                    $all_args = array_merge($all_args, $range_args);
                }
                $all_sql .= " ORDER BY i.sort_order ASC, i.id ASC, c.sort_order ASC, c.id ASC LIMIT %d";
                $all_args[] = $max_all_rows;
                $results = $wpdb->get_results($wpdb->prepare($all_sql, ...$all_args));

                $data = [
                    'periods' => $period_labels,
                    'periods_meta' => $periods_meta,
                    'countries' => [],
                    'country_flags' => [],
                    'indicators' => [],
                ];
                $country_set = [];
                $truncated = [
                    'countries' => false,
                    'indicators' => false,
                ];
                foreach ($results as $row) {
                    $ind_label = function_exists('dashd_api_safe_label') ? dashd_api_safe_label($row->ind ?? '') : sanitize_text_field((string) ($row->ind ?? ''));
                    $cty_label = function_exists('dashd_api_safe_label') ? dashd_api_safe_label($row->cty ?? '') : sanitize_text_field((string) ($row->cty ?? ''));
                    if ($ind_label === '' || $cty_label === '') continue;

                    $p_key = DashD_Period_Model::source_key((int) $row->data_year, (string) $row->data_quarter);
                    if (!isset($period_index_map[$p_key])) continue;
                    $p_idx = (int) $period_index_map[$p_key];

                    if (!isset($country_set[$cty_label])) {
                        if (count($country_set) >= $max_all_countries) {
                            $truncated['countries'] = true;
                            continue;
                        }
                        $country_set[$cty_label] = true;
                        $data['countries'][] = $cty_label;
                        $flag_url = esc_url_raw((string) ($row->flag_url ?? ''));
                        if ($flag_url !== '') {
                            $data['country_flags'][$cty_label] = $flag_url;
                        }
                    }

                    if (!isset($data['indicators'][$ind_label])) {
                        if (count($data['indicators']) >= $max_all_indicators) {
                            $truncated['indicators'] = true;
                            continue;
                        }
                        $data['indicators'][$ind_label] = [];
                    }
                    if (!isset($data['indicators'][$ind_label][$cty_label])) {
                        $data['indicators'][$ind_label][$cty_label] = array_fill(0, count($period_labels), 0);
                    }
                    $data['indicators'][$ind_label][$cty_label][$p_idx] += (float) $row->val;
                    self::remember_update_date($update_dates, $cty_label, $row->record_date ?? '');
                }
                if ($truncated['countries'] || $truncated['indicators']) {
                    $data['truncated'] = $truncated;
                }
                self::cache_if_needed($cache_key, ['data' => $data, 'update_dates' => $update_dates], 'modern_data');
                return self::attach_update_dates($data, $update_dates, $date_format, $lang, $month_case, $date_timezone);
            }

            if (!$fy || empty($fq)) {
                $last_sql = "SELECT r.data_year, r.data_quarter FROM " . dashd_table('data_records') . " r WHERE 1=1";
                $last_args = [];
                if (!empty($indicator_specs)) {
                    [$indicator_sql, $indicator_args] = self::build_indicator_filter_sql($indicator_specs, 'r', $key);
                    if ($indicator_sql !== '') {
                        $last_sql .= " AND ({$indicator_sql})";
                        $last_args = array_merge($last_args, $indicator_args);
                    }
                } else {
                    $last_sql .= " AND r.source_key=%s";
                    $last_args[] = $key;
                }
                [$range_sql, $range_args] = self::build_period_range_sql('r', $period_range);
                if ($range_sql !== '') {
                    $last_sql .= " AND {$range_sql}";
                    $last_args = array_merge($last_args, $range_args);
                }
                $last_sql .= " ORDER BY r.data_year DESC, r.data_quarter DESC LIMIT 1";
                $last = $wpdb->get_row($wpdb->prepare($last_sql, ...$last_args));
                if ($last) {
                    $fy = (int) $last->data_year;
                    $fq = (string) $last->data_quarter;
                }
            }

            $max_period_rows = function_exists('dashd_api_limit_int')
                ? dashd_api_limit_int(apply_filters('dashd_api_period_max_rows', 25000, $key, $fy, $fq), 25000, 1000, 300000)
                : 25000;
            $max_period_countries = function_exists('dashd_api_limit_int')
                ? dashd_api_limit_int(apply_filters('dashd_api_period_max_countries', 250, $key, $fy, $fq), 250, 1, 3000)
                : 250;
            $max_period_indicators = function_exists('dashd_api_limit_int')
                ? dashd_api_limit_int(apply_filters('dashd_api_period_max_indicators', 500, $key, $fy, $fq), 500, 1, 5000)
                : 500;

            $current = [];
            $previous = [];
            if ($fy > 0 && $fq !== '') {
                $current_quarters = self::resolve_period_query_quarters($key, $indicator_specs, $fy, $fq);
                $current_quarter_placeholders = implode(', ', array_fill(0, count($current_quarters), '%s'));

                $current_sql = "
                    SELECT COALESCE(NULLIF(i.$col,''), i.name_en) as ind, COALESCE(NULLIF(c.$col,''), c.name_en) as cty, c.flag_url, SUM(r.val) as val, MAX(r.record_date) as record_date
                    FROM " . dashd_table('data_records') . " r
                    JOIN " . dashd_table('indicators') . " i ON r.indicator_id = i.id
                    JOIN " . dashd_table('countries') . " c ON r.country_id = c.id
                    WHERE r.data_year=%d AND r.data_quarter IN ({$current_quarter_placeholders})";
                $current_args = array_merge([$fy], $current_quarters);
                if (!empty($indicator_specs)) {
                    [$indicator_sql, $indicator_args] = self::build_indicator_filter_sql($indicator_specs, 'r', $key);
                    if ($indicator_sql !== '') {
                        $current_sql .= " AND ({$indicator_sql})";
                        $current_args = array_merge($current_args, $indicator_args);
                    }
                } else {
                    $current_sql .= " AND r.source_key=%s";
                    $current_args[] = $key;
                }
                [$range_sql, $range_args] = self::build_period_range_sql('r', $period_range);
                if ($range_sql !== '') {
                    $current_sql .= " AND {$range_sql}";
                    $current_args = array_merge($current_args, $range_args);
                }
                $current_sql .= " GROUP BY ind, cty, c.flag_url, i.sort_order, i.id, c.sort_order, c.id ORDER BY i.sort_order ASC, i.id ASC, c.sort_order ASC, c.id ASC LIMIT %d";
                $current_args[] = $max_period_rows;
                $current = (array) $wpdb->get_results($wpdb->prepare($current_sql, ...$current_args));

                $prev_year = $fy - 1;
                if ($prev_year > 0) {
                    $previous_quarters = self::resolve_period_query_quarters($key, $indicator_specs, $prev_year, $fq);
                    $previous_quarter_placeholders = implode(', ', array_fill(0, count($previous_quarters), '%s'));
                    $previous_sql = "
                        SELECT COALESCE(NULLIF(i.$col,''), i.name_en) as ind, COALESCE(NULLIF(c.$col,''), c.name_en) as cty, c.flag_url, SUM(r.val) as val
                        FROM " . dashd_table('data_records') . " r
                        JOIN " . dashd_table('indicators') . " i ON r.indicator_id = i.id
                        JOIN " . dashd_table('countries') . " c ON r.country_id = c.id
                        WHERE r.data_year=%d AND r.data_quarter IN ({$previous_quarter_placeholders})";
                    $previous_args = array_merge([$prev_year], $previous_quarters);
                    if (!empty($indicator_specs)) {
                        [$indicator_sql, $indicator_args] = self::build_indicator_filter_sql($indicator_specs, 'r', $key);
                        if ($indicator_sql !== '') {
                            $previous_sql .= " AND ({$indicator_sql})";
                            $previous_args = array_merge($previous_args, $indicator_args);
                        }
                    } else {
                        $previous_sql .= " AND r.source_key=%s";
                        $previous_args[] = $key;
                    }
                    $previous_sql .= " GROUP BY ind, cty, c.flag_url, i.sort_order, i.id, c.sort_order, c.id ORDER BY i.sort_order ASC, i.id ASC, c.sort_order ASC, c.id ASC LIMIT %d";
                    $previous_args[] = $max_period_rows;
                    $previous = (array) $wpdb->get_results($wpdb->prepare($previous_sql, ...$previous_args));
                }
            }

            $country_set = [];
            $truncated = [
                'countries' => false,
                'indicators' => false,
            ];

            $data = [
                'countries' => [],
                'country_flags' => [],
                'indicators' => [],
                'previous' => [],
                'year' => $fy,
                'quarter' => $fq,
            ];

            foreach ($current as $row) {
                $ind_label = function_exists('dashd_api_safe_label') ? dashd_api_safe_label($row->ind ?? '') : sanitize_text_field((string) ($row->ind ?? ''));
                $cty_label = function_exists('dashd_api_safe_label') ? dashd_api_safe_label($row->cty ?? '') : sanitize_text_field((string) ($row->cty ?? ''));
                if ($ind_label === '' || $cty_label === '') continue;

                if (!isset($country_set[$cty_label])) {
                    if (count($country_set) >= $max_period_countries) {
                        $truncated['countries'] = true;
                        continue;
                    }
                    $country_set[$cty_label] = true;
                    $data['countries'][] = $cty_label;
                    $flag_url = esc_url_raw((string) ($row->flag_url ?? ''));
                    if ($flag_url !== '') {
                        $data['country_flags'][$cty_label] = $flag_url;
                    }
                }

                if (!isset($data['indicators'][$ind_label])) {
                    if (count($data['indicators']) >= $max_period_indicators) {
                        $truncated['indicators'] = true;
                        continue;
                    }
                    $data['indicators'][$ind_label] = [];
                }

                $data['indicators'][$ind_label][$cty_label] = (float) $row->val;
                self::remember_update_date($update_dates, $cty_label, $row->record_date ?? '');
            }

            foreach ($previous as $row) {
                $ind_label = function_exists('dashd_api_safe_label') ? dashd_api_safe_label($row->ind ?? '') : sanitize_text_field((string) ($row->ind ?? ''));
                $cty_label = function_exists('dashd_api_safe_label') ? dashd_api_safe_label($row->cty ?? '') : sanitize_text_field((string) ($row->cty ?? ''));
                if ($ind_label === '' || $cty_label === '') continue;
                if (!isset($country_set[$cty_label])) continue;
                if (!isset($data['indicators'][$ind_label])) continue;
                if (!isset($data['previous'][$ind_label])) {
                    $data['previous'][$ind_label] = [];
                }
                $data['previous'][$ind_label][$cty_label] = (float) $row->val;
            }

            if ($truncated['countries'] || $truncated['indicators']) {
                $data['truncated'] = $truncated;
            }

            self::cache_if_needed($cache_key, ['data' => $data, 'update_dates' => $update_dates], 'modern_data');
            return self::attach_update_dates($data, $update_dates, $date_format, $lang, $month_case, $date_timezone);
        }

        /**
         * @param array<string,mixed> $query
         * @return array<string,mixed>|WP_Error
         */
        public static function get_periods_split(array $query) {
            global $wpdb;
            $preview = function_exists('dashd_api_can_preview_sources') && dashd_api_can_preview_sources($query);

            $key = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key((string) ($query['key'] ?? 'table1'), 'table1')
                : sanitize_key((string) ($query['key'] ?? 'table1'));
            $indicator_specs = self::parse_indicator_specs($query['indicators'] ?? '', $preview);
            if (is_wp_error($indicator_specs)) return $indicator_specs;
            $period_range = DashD_Period_Model::range($query['period_start'] ?? '', $query['period_end'] ?? '');
            if ($key === '') {
                $key = 'table1';
            }
            $needs_key_source = empty($indicator_specs);
            foreach ($indicator_specs as $spec) {
                if ((string) ($spec['source'] ?? '') === '') {
                    $needs_key_source = true;
                    break;
                }
            }
            if ($needs_key_source) {
                if (!function_exists('dashd_api_is_allowed_source') || !dashd_api_is_allowed_source($key, $preview)) {
                    return self::error('source_not_public', 'This data source is not published.', 403);
                }
            } elseif (!function_exists('dashd_api_is_allowed_source') || !dashd_api_is_allowed_source($key, $preview)) {
                $key = (string) $indicator_specs[0]['source'];
            }

            $canonical_specs = $indicator_specs;
            usort($canonical_specs, static function ($a, $b) {
                $cmp = strcmp((string) ($a['source'] ?? ''), (string) ($b['source'] ?? ''));
                return $cmp !== 0 ? $cmp : ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
            });

            $cache_key = function_exists('dashd_api_public_cache_key')
                ? dashd_api_public_cache_key('periods_split', [
                    'key' => $key,
                    'visibility' => $preview ? 'private_preview' : 'public',
                    'indicators' => $canonical_specs,
                    'period_start' => $period_range['start_key'],
                    'period_end' => $period_range['end_key'],
                    'period_model' => 'annual_q4_or_quarters_v1',
                ])
                : '';
            if ($cache_key !== '') {
                $cached_data = get_transient($cache_key);
                if (is_array($cached_data)) {
                    return $cached_data;
                }
            }

            if (!function_exists('dashd_api_public_rate_limit_check') || !dashd_api_public_rate_limit_check('periods_split')) {
                return self::error('rate_limited', 'Too many requests. Please try again later.', 429);
            }

            $max_years = function_exists('dashd_api_limit_int')
                ? dashd_api_limit_int(apply_filters('dashd_api_periods_max_years', 80, $key), 80, 4, 500)
                : 80;
            $quarters = ['Q4', 'Q3', 'Q2', 'Q1'];

            // Single DISTINCT query provides both distinct years and year/quarter controls.
            $periods_sql = "SELECT DISTINCT r.data_year, r.data_quarter
                 FROM " . dashd_table('data_records') . " r
                 WHERE 1=1";
            $periods_args = [];
            if (!empty($indicator_specs)) {
                [$indicator_sql, $indicator_args] = self::build_indicator_filter_sql($indicator_specs, 'r', $key);
                if ($indicator_sql !== '') {
                    $periods_sql .= " AND ({$indicator_sql})";
                    $periods_args = array_merge($periods_args, $indicator_args);
                }
            } else {
                $periods_sql .= " AND r.source_key = %s";
                $periods_args[] = $key;
            }
            [$range_sql, $range_args] = self::build_period_range_sql('r', $period_range);
            if ($range_sql !== '') {
                $periods_sql .= " AND {$range_sql}";
                $periods_args = array_merge($periods_args, $range_args);
            }
            $periods_sql .= " ORDER BY r.data_year DESC, r.data_quarter DESC";
            $period_rows = (array) $wpdb->get_results($wpdb->prepare($periods_sql, ...$periods_args));

            $years_seen = [];
            foreach ($period_rows as $prow) {
                $y = (string) ($prow->data_year ?? '');
                if ($y !== '' && !isset($years_seen[$y])) {
                    $years_seen[$y] = true;
                    if (count($years_seen) >= $max_years) {
                        break;
                    }
                }
            }
            $years = array_keys($years_seen);

            $controls = DashD_Period_Model::controls($period_rows);

            $data = [
                'years' => $years,
                'quarters' => $quarters,
                'year_quarters' => $controls['year_quarters'],
                'latest' => $controls['latest'],
                'period_model' => 'annual_q4_or_quarters',
            ];

            self::cache_if_needed($cache_key, $data, 'periods_split');

            return $data;
        }

        /**
         * @param array<string,string> $dates
         */
        private static function remember_update_date(array &$dates, $country, $value) {
            $value = (string) $value;
            if (strlen($value) === 10) $value .= ' 00:00:00';
            if ($value === '' || $value <= ($dates[$country] ?? '') || (int) substr($value, 0, 4) < 1) return;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
            if ($date && $date->format('Y-m-d H:i:s') === $value) {
                $dates[$country] = $value;
            }
        }

        private static function attach_update_dates(array $data, array $dates, $format, $lang, $month_case, $timezone) {
            $latest = $dates ? max($dates) : '';
            $locale = dashd_date_locale($lang);
            $data['last_updated_at'] = $latest;
            // Keep the existing API field for older widget markup and PDF consumers.
            $data['last_sync'] = dashd_format_update_date($latest, $format, $locale, $month_case, $timezone);
            $data['last_updated_by_country'] = [];
            $formatted_dates = [$latest => $data['last_sync']];
            foreach ($dates as $country => $date) {
                if (!isset($formatted_dates[$date])) {
                    $formatted_dates[$date] = dashd_format_update_date($date, $format, $locale, $month_case, $timezone);
                }
                $data['last_updated_by_country'][$country] = $formatted_dates[$date];
            }
            return $data;
        }

        /** @param array<string,mixed> $data */
        private static function cache_if_needed($cache_key, array $data, $bucket) {
            if (!is_string($cache_key) || $cache_key === '') {
                return;
            }
            $ttl = function_exists('dashd_api_public_cache_ttl')
                ? dashd_api_public_cache_ttl((string) $bucket)
                : 0;
            if ($ttl > 0) {
                set_transient($cache_key, $data, $ttl);
            }
        }

        /**
         * @return WP_Error
         */
        private static function error($code, $message, $status) {
            return new WP_Error((string) $code, (string) $message, ['status' => (int) $status]);
        }

        /**
         * @param mixed $raw
         * @return array<int,array{source:string,id:int}>|WP_Error
         */
        private static function parse_indicator_specs($raw, $preview = false) {
            $parts = [];
            if (is_array($raw)) {
                foreach ($raw as $item) {
                    if (!is_scalar($item)) return self::error('invalid_indicators', 'Invalid indicator selection.', 400);
                    $parts[] = (string) $item;
                }
            } else {
                if (!is_scalar($raw)) return self::error('invalid_indicators', 'Invalid indicator selection.', 400);
                $parts[] = (string) $raw;
            }

            $specs = [];
            $seen = [];
            $checked_sources = [];
            foreach ($parts as $part) {
                foreach (explode(',', $part) as $chunk) {
                    $chunk = trim((string) $chunk);
                    if ($chunk === '') {
                        continue;
                    }

                    $source = '';
                    $id = 0;
                    if (preg_match('/^([a-z0-9_\\-]+):(\\d+)$/i', $chunk, $m) === 1) {
                        $source_raw = (string) $m[1];
                        $source = function_exists('dashd_normalize_source_key')
                            ? dashd_normalize_source_key($source_raw)
                            : sanitize_key($source_raw);
                        $id = (int) $m[2];
                    } elseif (preg_match('/^\\d+$/', $chunk) === 1) {
                        $id = (int) $chunk;
                    }

                    if ($id <= 0) {
                        return self::error('invalid_indicators', 'Invalid indicator selection.', 400);
                    }

                    if ($source !== '' && !isset($checked_sources[$source])) {
                        if (!function_exists('dashd_api_is_allowed_source') || !dashd_api_is_allowed_source($source, $preview)) {
                            return self::error('source_not_public', 'This data source is not published.', 403);
                        }
                        $checked_sources[$source] = true;
                    }

                    $token = ($source !== '' ? $source : '_') . ':' . $id;
                    if (isset($seen[$token])) {
                        continue;
                    }
                    $seen[$token] = true;
                    $specs[] = ['source' => $source, 'id' => $id];
                }
            }

            if (count($specs) > 40) {
                return self::error('invalid_indicators', 'Select no more than 40 indicators.', 400);
            }

            return $specs;
        }

        /**
         * Build SQL filter for selected indicators.
         *
         * @param array<int,array{source:string,id:int}> $specs
         * @return array{0:string,1:array<int,mixed>}
         */
        private static function build_indicator_filter_sql(array $specs, $alias, $fallback_source = '') {
            $alias = trim((string) $alias);
            if ($alias === '') {
                $alias = 'r';
            }

            $fallback_source = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key((string) $fallback_source)
                : sanitize_key((string) $fallback_source);

            // Group indicator IDs by source_key so SQL uses compact IN (...) clauses instead of long OR chains.
            $by_source = [];
            $unscoped_ids = [];
            foreach ($specs as $spec) {
                $id = (int) ($spec['id'] ?? 0);
                if ($id <= 0) continue;
                $source = (string) ($spec['source'] ?? '');
                if ($source === '') {
                    $source = $fallback_source;
                }
                if ($source !== '') {
                    $by_source[$source][$id] = $id;
                } else {
                    $unscoped_ids[$id] = $id;
                }
            }

            $clauses = [];
            $args = [];
            foreach ($by_source as $source => $ids_map) {
                $ids = array_values($ids_map);
                if (count($ids) === 1) {
                    $clauses[] = "({$alias}.source_key=%s AND {$alias}.indicator_id=%d)";
                    $args[] = $source;
                    $args[] = $ids[0];
                } else {
                    $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                    $clauses[] = "({$alias}.source_key=%s AND {$alias}.indicator_id IN ({$placeholders}))";
                    $args[] = $source;
                    $args = array_merge($args, $ids);
                }
            }
            if (!empty($unscoped_ids)) {
                $ids = array_values($unscoped_ids);
                if (count($ids) === 1) {
                    $clauses[] = "({$alias}.indicator_id=%d)";
                    $args[] = $ids[0];
                } else {
                    $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                    $clauses[] = "({$alias}.indicator_id IN ({$placeholders}))";
                    $args = array_merge($args, $ids);
                }
            }

            if (empty($clauses)) {
                return ['', []];
            }

            return [implode(' OR ', $clauses), $args];
        }

        /**
         * Build index-friendly (sargable) SQL filter for optional start/end period bounds.
         *
         * @param array<string,mixed> $range
         * @return array{0:string,1:array<int,mixed>}
         */
        private static function build_period_range_sql($alias, array $range) {
            $alias = trim((string) $alias);
            if ($alias === '') {
                $alias = 'r';
            }

            $clauses = [];
            $args = [];
            $start = is_array($range['start'] ?? null) ? $range['start'] : null;
            $end = is_array($range['end'] ?? null) ? $range['end'] : null;

            if ($start !== null && !empty($start['year']) && !empty($start['quarter'])) {
                $clauses[] = "({$alias}.data_year > %d OR ({$alias}.data_year = %d AND {$alias}.data_quarter IN ('Q1','Q2','Q3','Q4') AND {$alias}.data_quarter >= %s))";
                $args[] = (int) $start['year'];
                $args[] = (int) $start['year'];
                $args[] = (string) $start['quarter'];
            }
            if ($end !== null && !empty($end['year']) && !empty($end['quarter'])) {
                $clauses[] = "({$alias}.data_year < %d OR ({$alias}.data_year = %d AND ({$alias}.data_quarter NOT IN ('Q1','Q2','Q3','Q4') OR {$alias}.data_quarter <= %s)))";
                $args[] = (int) $end['year'];
                $args[] = (int) $end['year'];
                $args[] = (string) $end['quarter'];
            }

            if (empty($clauses)) {
                return ['', []];
            }

            return [implode(' AND ', $clauses), $args];
        }

        /**
         * Resolve raw quarters that should be aggregated for a requested display period.
         *
         * @param string                         $key
         * @param array<int,array{source:string,id:int}> $indicator_specs
         * @param int                            $year
         * @param string                         $quarter
         * @return array<int,string>
         */
        private static function resolve_period_query_quarters($key, array $indicator_specs, $year, $quarter) {
            global $wpdb;

            $quarter = DashD_Period_Model::quarters_for($quarter, [])[0];
            $year = (int) $year;
            if ($year <= 0 || $quarter !== 'Q4') {
                return [$quarter];
            }

            $sql = "SELECT DISTINCT r.data_quarter
                FROM " . dashd_table('data_records') . " r
                WHERE r.data_year = %d";
            $args = [$year];

            if (!empty($indicator_specs)) {
                [$indicator_sql, $indicator_args] = self::build_indicator_filter_sql($indicator_specs, 'r', $key);
                if ($indicator_sql !== '') {
                    $sql .= " AND ({$indicator_sql})";
                    $args = array_merge($args, $indicator_args);
                }
            } else {
                $sql .= " AND r.source_key = %s";
                $args[] = $key;
            }

            $rows = $wpdb->get_col($wpdb->prepare($sql, ...$args));
            return DashD_Period_Model::quarters_for($quarter, (array) $rows);
        }
    }
}
