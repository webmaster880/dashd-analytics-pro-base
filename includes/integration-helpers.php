<?php
/**
 * Shared helper functions for external builder integrations.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('dashd_integration_get_source_options')) {
    /**
     * Return source options for builder integrations.
     *
     * @return array<string,string>
     */
    function dashd_integration_get_source_options() {
        global $wpdb;
        static $by_scope = [];
        $scope = dashd_table('data_records') . ':' . dashd_data_option('dashd_cache_ver', '0');
        if (isset($by_scope[$scope])) return $by_scope[$scope];

        $cached = [];
        $rows = $wpdb->get_results("SELECT source_key, source_label FROM " . dashd_table('settings') . " ORDER BY id ASC");
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $raw_key = (string) ($row->source_key ?? '');
                $source_key = function_exists('dashd_normalize_source_key')
                    ? dashd_normalize_source_key($raw_key)
                    : sanitize_key($raw_key);
                if ($source_key === '') {
                    continue;
                }

                $source_label = sanitize_text_field((string) ($row->source_label ?? ''));
                if ($source_label === '') {
                    $source_label = $source_key;
                }

                $cached[$source_key] = $source_label . ' (' . $source_key . ')';
            }
        }

        if (empty($cached)) {
            $cached['table1'] = 'Default Table (table1)';
        }

        return $by_scope[$scope] = $cached;
    }
}

if (!function_exists('dashd_integration_get_indicator_options')) {
    /**
     * Build indicator options mapped as token => human label.
     * Token format: source_key:indicator_id
     *
     * @return array<string,string>
     */
    function dashd_integration_get_indicator_options() {
        global $wpdb;
        static $by_scope = [];
        $scope = dashd_table('data_records') . ':' . dashd_data_option('dashd_cache_ver', '0');
        if (isset($by_scope[$scope])) return $by_scope[$scope];

        $transient_key = 'dashd_int_ind_' . md5($scope);
        if (function_exists('get_transient')) {
            $from_cache = get_transient($transient_key);
            if (is_array($from_cache)) {
                return $by_scope[$scope] = $from_cache;
            }
        }

        $cached = [];
        $source_options = dashd_integration_get_source_options();
        $allowed_sources = array_fill_keys(array_keys($source_options), true);
        $fallback_source = (string) (array_key_first($source_options) ?: 'table1');

        $source_map = [];
        $map_rows = $wpdb->get_results(
            "SELECT indicator_id, MIN(source_key) AS source_key FROM " . dashd_table('data_records') . " GROUP BY indicator_id"
        );
        if (is_array($map_rows)) {
            foreach ($map_rows as $row) {
                $id = (int) ($row->indicator_id ?? 0);
                if ($id <= 0) {
                    continue;
                }

                $src_raw = (string) ($row->source_key ?? '');
                $src = function_exists('dashd_normalize_source_key')
                    ? dashd_normalize_source_key($src_raw)
                    : sanitize_key($src_raw);
                if ($src !== '') {
                    $source_map[$id] = $src;
                }
            }
        }

        $rows = $wpdb->get_results(
            "SELECT id, name_en, target_source, sort_order FROM " . dashd_table('indicators') . " ORDER BY sort_order ASC, id ASC"
        );
        if (!is_array($rows)) {
            return $by_scope[$scope] = $cached;
        }

        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            if ($id <= 0) {
                continue;
            }

            $name = sanitize_text_field((string) ($row->name_en ?? ''));
            if ($name === '') {
                $name = 'Indicator #' . $id;
            }

            $target_source_raw = (string) ($row->target_source ?? '');
            $target_source = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key($target_source_raw)
                : sanitize_key($target_source_raw);

            $resolved_source = '';
            if ($target_source !== '' && $target_source !== 'all' && isset($allowed_sources[$target_source])) {
                $resolved_source = $target_source;
            } elseif (!empty($source_map[$id]) && isset($allowed_sources[$source_map[$id]])) {
                $resolved_source = (string) $source_map[$id];
            } else {
                $resolved_source = $fallback_source;
            }

            $token = $resolved_source . ':' . $id;
            $cached[$token] = sprintf('%s (%s)', $name, $resolved_source);
        }

        if (function_exists('set_transient')) {
            set_transient($transient_key, $cached, 5 * MINUTE_IN_SECONDS);
        }
        return $by_scope[$scope] = $cached;
    }
}

if (!function_exists('dashd_integration_get_period_options')) {
    /**
     * Return available raw period options mapped as YYYY-QN => QN YYYY.
     *
     * @return array<string,string>
     */
    function dashd_integration_get_period_options() {
        global $wpdb;
        static $by_scope = [];
        $scope = dashd_table('data_records') . ':' . dashd_data_option('dashd_cache_ver', '0');
        if (isset($by_scope[$scope])) return $by_scope[$scope];

        $transient_key = 'dashd_int_per_' . md5($scope);
        if (function_exists('get_transient')) {
            $from_cache = get_transient($transient_key);
            if (is_array($from_cache)) {
                return $by_scope[$scope] = $from_cache;
            }
        }

        $cached = [];
        $rows = $wpdb->get_results(
            "SELECT DISTINCT data_year, data_quarter
             FROM " . dashd_table('data_records') . "
             WHERE data_year > 0 AND data_quarter IN ('Q1', 'Q2', 'Q3', 'Q4')
             ORDER BY data_year ASC, FIELD(data_quarter, 'Q1', 'Q2', 'Q3', 'Q4') ASC"
        );

        foreach ((array) $rows as $row) {
            $year = (int) ($row->data_year ?? 0);
            $quarter = strtoupper(trim((string) ($row->data_quarter ?? '')));
            if ($year <= 0 || !in_array($quarter, ['Q1', 'Q2', 'Q3', 'Q4'], true)) {
                continue;
            }

            $cached[sprintf('%d-%s', $year, $quarter)] = sprintf('%s %d', $quarter, $year);
        }

        if (function_exists('set_transient')) {
            set_transient($transient_key, $cached, 5 * MINUTE_IN_SECONDS);
        }
        return $by_scope[$scope] = $cached;
    }
}
