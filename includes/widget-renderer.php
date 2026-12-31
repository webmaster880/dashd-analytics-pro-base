<?php
/**
 * Widget Renderer
 * Renders frontend chart widget markup and enqueues lightweight static assets on demand.
 */

if (!defined('ABSPATH')) exit;

if (!function_exists('dashd_parse_indicator_specs')) {
    /**
     * Parse indicator list tokens (`source_key:indicator_id` or `indicator_id`).
     *
     * @param mixed $raw
     * @return array<int,array{source:string,id:int}>
     */
    function dashd_parse_indicator_specs($raw) {
        $parts = [];
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (!is_scalar($item) || (string) $item === '') continue;
                foreach (explode(',', (string) $item) as $chunk) {
                    $parts[] = trim((string) $chunk);
                }
            }
        } elseif (is_scalar($raw)) {
            foreach (explode(',', (string) $raw) as $chunk) {
                $parts[] = trim((string) $chunk);
            }
        }

        $specs = [];
        $seen = [];
        foreach ($parts as $part) {
            if ($part === '') continue;

            $source = '';
            $id = 0;
            if (preg_match('/^([a-z0-9_\-]+):(\d+)$/i', $part, $m) === 1) {
                $source = function_exists('dashd_normalize_source_key')
                    ? dashd_normalize_source_key((string) $m[1])
                    : sanitize_key((string) $m[1]);
                $id = (int) $m[2];
            } elseif (preg_match('/^\d+$/', $part) === 1) {
                $id = (int) $part;
            }

            if ($id <= 0) continue;

            $dedupe = $source . ':' . $id;
            if (isset($seen[$dedupe])) continue;
            $seen[$dedupe] = true;
            $specs[] = ['source' => $source, 'id' => $id];
            if (count($specs) >= 40) break;
        }

        return $specs;
    }
}

if (!function_exists('dashd_get_indicator_source_map')) {
    /**
     * Map indicator IDs to source keys using target_source or stored records (cached per request).
     *
     * @param array<int,int> $indicator_ids
     * @return array<int,string>
     */
    function dashd_get_indicator_source_map(array $indicator_ids) {
        global $wpdb;
        static $cache = [];

        $ids = array_values(array_unique(array_filter(array_map('intval', $indicator_ids), static function ($v) {
            return $v > 0;
        })));
        if (empty($ids)) {
            return [];
        }

        $scope = dashd_table('indicators') . ':' . dashd_data_option('dashd_cache_ver', '0');
        if (!isset($cache[$scope])) {
            $cache[$scope] = [];
        }

        $uncached = [];
        foreach ($ids as $id) {
            if (!array_key_exists($id, $cache[$scope])) {
                $uncached[] = $id;
            }
        }

        if (!empty($uncached)) {
            foreach ($uncached as $id) {
                $cache[$scope][$id] = '';
            }

            $placeholders = implode(',', array_fill(0, count($uncached), '%d'));
            $target_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, target_source FROM " . dashd_table('indicators') . " WHERE id IN ($placeholders)",
                    ...$uncached
                )
            );
            if (is_array($target_rows)) {
                foreach ($target_rows as $row) {
                    $id = (int) ($row->id ?? 0);
                    if ($id <= 0) continue;
                    $src = function_exists('dashd_normalize_source_key')
                        ? dashd_normalize_source_key((string) ($row->target_source ?? ''))
                        : sanitize_key((string) ($row->target_source ?? ''));
                    if ($src !== '' && $src !== 'all') {
                        $cache[$scope][$id] = $src;
                    }
                }
            }

            $missing = [];
            foreach ($uncached as $id) {
                if ($cache[$scope][$id] === '') {
                    $missing[] = $id;
                }
            }

            if (!empty($missing)) {
                $sub_placeholders = implode(',', array_fill(0, count($missing), '%d'));
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT indicator_id, MIN(source_key) AS source_key
                         FROM " . dashd_table('data_records') . "
                         WHERE indicator_id IN ($sub_placeholders)
                         GROUP BY indicator_id",
                        ...$missing
                    )
                );
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        $id = (int) ($row->indicator_id ?? 0);
                        if ($id <= 0) continue;
                        $src = function_exists('dashd_normalize_source_key')
                            ? dashd_normalize_source_key((string) ($row->source_key ?? ''))
                            : sanitize_key((string) ($row->source_key ?? ''));
                        if ($src !== '') {
                            $cache[$scope][$id] = $src;
                        }
                    }
                }
            }
        }

        $result = [];
        foreach ($ids as $id) {
            if (!empty($cache[$scope][$id])) {
                $result[$id] = $cache[$scope][$id];
            }
        }
        return $result;
    }
}

function dashd_default_country_colors() {
    global $wpdb;
    static $cache = [];
    $scope = dashd_table('countries') . ':' . dashd_data_option('dashd_cache_ver', '0');
    if (isset($cache[$scope])) return $cache[$scope];
    $canonical = ['ukraine' => '#7FD3F7', 'armenia' => '#BEE00F', 'moldova' => '#AF9BE2', 'georgia' => '#336DFF'];
    $colors = $canonical;
    $rows = $wpdb->get_results('SELECT name_en, name_uk, name_hy, name_ro, name_ka FROM ' . dashd_table('countries'));
    foreach ((array) $rows as $row) {
        $color = $canonical[strtolower(trim((string) $row->name_en))] ?? null;
        if ($color === null) continue;
        foreach ((array) $row as $name) {
            $name = trim((string) $name);
            if ($name !== '') $colors[$name] = $color;
        }
    }
    return $cache[$scope] = $colors;
}

if (!function_exists('dashd_resolve_widget_lang')) {
    /**
     * Resolve active widget language (WPML -> ICL_LANGUAGE_CODE -> WordPress locale -> en).
     *
     * @return string
     */
    function dashd_resolve_widget_lang() {
        $supported = ['en', 'uk', 'hy', 'ro', 'ka'];
        $lang = '';
        if (function_exists('apply_filters')) {
            $wpml = apply_filters('wpml_current_language', null);
            if (is_string($wpml) && $wpml !== '') {
                $lang = strtolower($wpml);
            }
        }
        if ($lang === '' && defined('ICL_LANGUAGE_CODE')) {
            $lang = strtolower((string) ICL_LANGUAGE_CODE);
        }
        if ($lang === '' && function_exists('get_locale')) {
            $locale = strtolower((string) get_locale());
            $lang = substr($locale, 0, 2);
        }
        return in_array($lang, $supported, true) ? $lang : 'en';
    }
}

function dashd_render_front_widget($atts) {
    $a = DashD_Chart_Configuration::normalize(shortcode_atts(DashD_Chart_Configuration::defaults(), $atts));
    $default_colors = array_map('trim', explode(',', DashD_Chart_Configuration::presets()['dashd_default']));

    $table = function_exists('dashd_normalize_source_key')
        ? dashd_normalize_source_key((string) $a['table'])
        : sanitize_key((string) $a['table']);
    $indicator_specs = dashd_parse_indicator_specs($a['indicators'] ?? '');
    $indicator_ids = array_values(array_unique(array_map(static function ($spec) {
        return (int) ($spec['id'] ?? 0);
    }, $indicator_specs)));
    $indicator_source_map = dashd_get_indicator_source_map($indicator_ids);

    if (!empty($indicator_specs)) {
        $first_source = (string) ($indicator_specs[0]['source'] ?? '');
        if ($first_source === '') {
            $first_id = (int) ($indicator_specs[0]['id'] ?? 0);
            $first_source = (string) ($indicator_source_map[$first_id] ?? '');
        }
        if ($first_source !== '') {
            if ($table === '') {
                $table = $first_source;
            } elseif (
                $table !== $first_source
                && function_exists('dashd_api_is_allowed_source')
                && !dashd_api_is_allowed_source($table, false)
                && dashd_api_is_allowed_source($first_source, false)
            ) {
                $table = $first_source;
            }
        }
    }
    if ($table === '') {
        $table = 'table1';
    }

    $active_indicator_specs = [];
    foreach ($indicator_specs as $spec) {
        $id = (int) ($spec['id'] ?? 0);
        if ($id <= 0) continue;
        $spec_source = (string) ($spec['source'] ?? '');
        $mapped_source = (string) ($indicator_source_map[$id] ?? '');
        if ($spec_source === '' && $mapped_source !== '') {
            $spec_source = $mapped_source;
        }
        $token = ($spec_source !== '' ? $spec_source . ':' : '') . $id;
        $active_indicator_specs[$token] = $token;
    }
    $active_indicator_specs = array_values($active_indicator_specs);
    $active_indicator_ids = array_values(array_unique(array_map(static function ($token) {
        $token = (string) $token;
        if (strpos($token, ':') !== false) {
            $parts = explode(':', $token);
            return (int) end($parts);
        }
        return (int) $token;
    }, $active_indicator_specs)));

    $mode = $a['mode'];
    $scale = $a['scale'];
    $gated = $a['gated'];
    $show_view_toggle = $a['show_view_toggle'] === 'true';
    $show_scale_toggle = $a['show_scale_toggle'] === 'true';
    $show_periods = $a['show_periods'] === 'true';
    $show_data_warnings = $a['show_data_warnings'] === 'true';
    $show_negative_values = $a['show_negative_values'] === 'true';
    $last_update_format = dashd_validate_date_format(html_entity_decode($a['last_update_format'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if (is_wp_error($last_update_format)) $last_update_format = '';
    $last_update_month_case = $a['last_update_month_case'];
    $palette_mode = $a['palette_mode'];
    $bar_orientation = $a['bar_orientation'];
    $bar_stacked = $a['bar_stacked'] === 'true';
    $weight = (float) $a['weight'];
    $height = $a['height'];
    $colors = array_map('trim', explode(',', $a['colors']));
    $use_default_country_colors = $palette_mode !== 'custom' && $colors === $default_colors;
    $decoded_country_order = html_entity_decode((string) $a['country_order'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $country_order = $decoded_country_order !== ''
        ? array_values(array_filter(array_map('trim', explode(',', $decoded_country_order)), static function ($v) { return $v !== ''; }))
        : [];
    $period_start = $a['period_start'];
    $period_end = $a['period_end'];

    // Enqueue lightweight static widget styles & runtime only when a widget actually renders.
    // Heavy PDF libraries (jsPDF + DashDPdfReport) load lazily when the user clicks PDF.
    wp_enqueue_style('dashd-widget-style');
    if (!wp_script_is('chart.js', 'enqueued') && !wp_script_is('chart-js', 'enqueued') && !wp_script_is('chartjs', 'enqueued') && !wp_script_is('chart', 'enqueued')) {
        wp_enqueue_script('dashd-chart-js');
    }
    wp_enqueue_script('dashd-widget-runtime');
    $GLOBALS['dashd_has_rendered_widget'] = true;

    $uid = function_exists('wp_unique_id')
        ? wp_unique_id('dw_')
        : str_replace('.', '_', uniqid('dw_', true));
    $lang = dashd_resolve_widget_lang();
    $ajax_url = admin_url('admin-ajax.php');
    $show_bar_controls_ui = is_admin();

    $logo = esc_url_raw((string) get_option('dashd_pdf_logo', ''));
    $logo_width = max(20, min(1000, (int) get_option('dashd_pdf_logo_width', 150)));
    $brand_title = (string) get_option('dashd_pdf_brand_title', 'EU4Business EBRD Credit Line — Analytics Report');
    $signature_raw = (string) get_option('dashd_pdf_signature', '');
    $watermark_raw = (string) get_option('dashd_pdf_watermark', '');
    $pdf_show_growth = get_option('dashd_pdf_show_growth', '1') !== '0';

    $js_config = [
        'key'       => $table,
        'indicatorIds' => $active_indicator_ids,
        'indicatorSpecs' => $active_indicator_specs,
        'lang'      => $lang,
        'colors'    => $colors,
        'paletteMode' => $palette_mode,
        'defaultCountryColors' => $use_default_country_colors ? dashd_default_country_colors() : [],
        'weight'    => $weight,
        'ajax'      => $ajax_url,
        'viewMode'  => $mode,
        'scaleMode' => $scale,
        'isGated'   => ($gated === 'true'),
        'showViewToggle' => $show_view_toggle,
        'showScaleToggle' => $show_scale_toggle,
        'showPeriods' => $show_periods,
        'showDataWarnings' => $show_data_warnings,
        'showNegativeValues' => $show_negative_values,
        'showBarControlsUI' => $show_bar_controls_ui,
        'barOrientation' => $bar_orientation,
        'barStacked' => $bar_stacked,
        'countryOrder' => $country_order,
        'periodStart' => $period_start,
        'periodEnd' => $period_end,
        'lastUpdateFormat' => $last_update_format,
        'lastUpdateMonthCase' => $last_update_month_case,
        'leadNonce' => wp_create_nonce('dashd_capture_lead_' . $table),
        'sourcePreviewNonce' => dashd_source_preview_nonce(),
        'pdfScripts' => [
            'jspdf'  => DASHD_URL . 'assets/vendors/jspdf.umd.min.js?ver=2.5.1',
            'report' => DASHD_URL . 'assets/widget-pdf-report.js?ver=' . rawurlencode((string) DASHD_VERSION),
        ],
        'pdfBranding' => [
            'brandTitle'  => $brand_title,
            'logoUrl'     => $logo,
            'logoWidth'   => $logo_width,
            'signature'   => $signature_raw,
            'watermark'   => $watermark_raw,
            'showGrowth'  => $pdf_show_growth,
            'fontBaseUrl' => DASHD_URL . 'assets/vendors/fonts/',
        ],
        'i18n' => [
            'allCountries' => __('All Countries', 'dashd-analytics-pro'),
            'analyticsOverview' => __('Analytics Overview', 'dashd-analytics-pro'),
            'indicator' => __('Indicator', 'dashd-analytics-pro'),
            'trend' => __('Trend', 'dashd-analytics-pro'),
            'total' => __('Total', 'dashd-analytics-pro'),
            'lastUpdated' => __('Last updated:', 'dashd-analytics-pro'),
            'wait' => __('Wait...', 'dashd-analytics-pro'),
            'verifying' => __('Verifying...', 'dashd-analytics-pro'),
            'unlockAndDownload' => __('Unlock & Download', 'dashd-analytics-pro'),
            'invalidEmail' => __('Please enter a valid email address.', 'dashd-analytics-pro'),
            'pdfLibsLoading' => __('PDF libraries are still loading. Please try again in a second.', 'dashd-analytics-pro'),
            'errorPdf' => __('Error generating PDF.', 'dashd-analytics-pro'),
            'errorServer' => __('Server connection error.', 'dashd-analytics-pro'),
            'errorGeneral' => __('An error occurred.', 'dashd-analytics-pro'),
            'rateLimited' => __('Too many requests. Please retry in %d seconds.', 'dashd-analytics-pro'),
            'noPeriods' => __('No chart periods are available. Please try again.', 'dashd-analytics-pro'),
            'negativeValueWarning' => __('Some values are negative and should be verified with the data owner.', 'dashd-analytics-pro'),
            'negativeValueTooltip' => __('Warning: negative value, needs review.', 'dashd-analytics-pro'),
            'donutNegativeFallback' => __('Donut view is not suitable for negative values. Showing bar view instead.', 'dashd-analytics-pro'),
            'logNegativeFallback' => __('Log scale is not suitable for negative values. Showing linear scale instead.', 'dashd-analytics-pro'),
        ],
    ];

    ob_start();
    require __DIR__ . '/widget/widget-view.php';
    return ob_get_clean();
}
