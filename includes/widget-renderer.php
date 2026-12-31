<?php
/**
 * Widget Renderer v9.8.2
 * ДОБАВЛЕНО: Интеграция с плагином WP Dark Mode (динамическое переключение графиков).
 */

if (!defined('ABSPATH')) exit;

if (!function_exists('dashd_resolve_upload_file_path')) {
    function dashd_resolve_upload_file_path($url) {
        if (!is_string($url) || $url === '') {
            return '';
        }

        $uploads = wp_get_upload_dir();
        $baseurl = isset($uploads['baseurl']) ? (string) $uploads['baseurl'] : '';
        $basedir = isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';

        if ($baseurl === '' || $basedir === '') {
            return '';
        }

        $clean_url = strtok($url, '?#');
        if (!is_string($clean_url) || $clean_url === '') {
            return '';
        }

        $relative = '';
        if (strpos($clean_url, $baseurl) === 0) {
            $relative = ltrim((string) substr($clean_url, strlen($baseurl)), '/');
        } else {
            // Fallback: compare only URL paths (handles http/https or host mismatch in local environments).
            $clean_path = (string) wp_parse_url($clean_url, PHP_URL_PATH);
            $base_path = (string) wp_parse_url($baseurl, PHP_URL_PATH);
            if ($clean_path === '' || $base_path === '' || strpos($clean_path, $base_path) !== 0) {
                return '';
            }
            $relative = ltrim((string) substr($clean_path, strlen($base_path)), '/');
        }

        $relative = wp_normalize_path(rawurldecode($relative));
        if ($relative === '') {
            return '';
        }

        $base = trailingslashit(wp_normalize_path($basedir));
        $candidate = wp_normalize_path($base . $relative);

        if (strpos($candidate, $base) !== 0) {
            return '';
        }

        return (is_file($candidate) && is_readable($candidate)) ? $candidate : '';
    }
}

if (!function_exists('dashd_parse_indicator_specs')) {
    /**
     * Parse indicator list tokens.
     * Supported token formats:
     * - source_key:indicator_id
     * - indicator_id
     *
     * @param mixed $raw
     * @return array<int,array{source:string,id:int}>
     */
    function dashd_parse_indicator_specs($raw) {
        $parts = [];
        if (is_array($raw)) {
            foreach ($raw as $item) {
                $item = is_scalar($item) ? (string) $item : '';
                if ($item === '') {
                    continue;
                }
                foreach (explode(',', $item) as $chunk) {
                    $parts[] = trim((string) $chunk);
                }
            }
        } else {
            $raw = is_scalar($raw) ? (string) $raw : '';
            foreach (explode(',', $raw) as $chunk) {
                $parts[] = trim((string) $chunk);
            }
        }

        $specs = [];
        $seen = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            $source = '';
            $id = 0;
            if (preg_match('/^([a-z0-9_\\-]+):(\\d+)$/i', $part, $m) === 1) {
                $source_raw = (string) $m[1];
                $source = function_exists('dashd_normalize_source_key')
                    ? dashd_normalize_source_key($source_raw)
                    : sanitize_key($source_raw);
                $id = (int) $m[2];
            } elseif (preg_match('/^\\d+$/', $part) === 1) {
                $id = (int) $part;
            }

            if ($id <= 0) {
                continue;
            }

            $dedupe = $source . ':' . $id;
            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = true;
            $specs[] = ['source' => $source, 'id' => $id];
            if (count($specs) >= 40) {
                break;
            }
        }

        return $specs;
    }
}

if (!function_exists('dashd_get_indicator_source_map')) {
    /**
     * Map indicator IDs to source keys using configured target_source or stored raw records.
     *
     * @param array<int,int> $indicator_ids
     * @return array<int,string>
     */
    function dashd_get_indicator_source_map(array $indicator_ids) {
        global $wpdb;

        $result = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $indicator_ids), static function($v) {
            return $v > 0;
        })));
        if (empty($ids)) {
            return $result;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        $target_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, target_source FROM " . dashd_table('indicators') . " WHERE id IN ($placeholders)",
                ...$ids
            )
        );
        if (is_array($target_rows)) {
            foreach ($target_rows as $row) {
                $id = (int) ($row->id ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $src_raw = (string) ($row->target_source ?? '');
                $src = function_exists('dashd_normalize_source_key')
                    ? dashd_normalize_source_key($src_raw)
                    : sanitize_key($src_raw);
                if ($src !== '' && $src !== 'all') {
                    $result[$id] = $src;
                }
            }
        }

        $missing = [];
        foreach ($ids as $id) {
            if (!isset($result[$id])) {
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
                    if ($id <= 0) {
                        continue;
                    }
                    $src_raw = (string) ($row->source_key ?? '');
                    $src = function_exists('dashd_normalize_source_key')
                        ? dashd_normalize_source_key($src_raw)
                        : sanitize_key($src_raw);
                    if ($src !== '') {
                        $result[$id] = $src;
                    }
                }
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

function dashd_render_front_widget($atts) {
    $a = DashD_Chart_Configuration::normalize(shortcode_atts(DashD_Chart_Configuration::defaults(), $atts));
    $default_colors = array_map('trim', explode(',', DashD_Chart_Configuration::presets()['dashd_default']));

    $table = function_exists('dashd_normalize_source_key')
        ? dashd_normalize_source_key((string) $a['table'])
        : sanitize_key((string) $a['table']);
    $indicator_specs = dashd_parse_indicator_specs($a['indicators'] ?? '');
    $indicator_ids = array_values(array_unique(array_map(static function($spec) {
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
        if ($id <= 0) {
            continue;
        }

        $spec_source = (string) ($spec['source'] ?? '');
        $mapped_source = (string) ($indicator_source_map[$id] ?? '');
        if ($spec_source === '' && $mapped_source !== '') {
            $spec_source = $mapped_source;
        }

        $token = ($spec_source !== '' ? $spec_source . ':' : '') . $id;
        if (!isset($active_indicator_specs[$token])) {
            $active_indicator_specs[$token] = $token;
        }
    }
    $active_indicator_specs = array_values($active_indicator_specs);
    $active_indicator_ids = array_values(array_unique(array_map(static function($token) {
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
    $country_order = $decoded_country_order !== '' ? array_values(array_filter(array_map('trim', explode(',', $decoded_country_order)), static function ($v) { return $v !== ''; })) : [];
    $period_start = $a['period_start'];
    $period_end = $a['period_end'];

    // Умная проверка и подключение локальных скриптов
    // Проверяем самые частые названия (handles), под которыми другие плагины могли загрузить Chart.js
    if (!wp_script_is('chart.js', 'enqueued') && !wp_script_is('chart-js', 'enqueued') && !wp_script_is('chartjs', 'enqueued') && !wp_script_is('chart', 'enqueued')) {
        wp_enqueue_script('dashd-chart-js');
    }

    if (!wp_script_is('html2canvas', 'enqueued') && !wp_script_is('html2canvas-js', 'enqueued')) {
        wp_enqueue_script('dashd-html2canvas');
    }

    if (!wp_script_is('jspdf', 'enqueued') && !wp_script_is('jspdf-js', 'enqueued')) {
        wp_enqueue_script('dashd-jspdf');
    }
    // Guaranteed runtime handle for inline widget bootstrap code.
    wp_enqueue_script('dashd-widget-runtime');

    $uid = function_exists('wp_unique_id')
        ? wp_unique_id('dw_')
        : str_replace('.', '_', uniqid('dw_', true));
    $lang = defined('ICL_LANGUAGE_CODE') ? ICL_LANGUAGE_CODE : 'en';
    $lang = in_array($lang, ['en', 'uk', 'hy', 'ro', 'ka'], true) ? $lang : 'en';
    $ajax_url = admin_url('admin-ajax.php');

    $show_bar_controls_ui = is_admin();

    $logo = esc_url_raw((string) get_option('dashd_pdf_logo', ''));
    $logo_width = (int) get_option('dashd_pdf_logo_width', 150);
    $logo_width = max(20, min(1000, $logo_width));
    $brand_title = (string) get_option('dashd_pdf_brand_title', 'EU4Business EBRD Credit Line — Analytics Report');
    $signature_raw = (string) get_option('dashd_pdf_signature', '');
    $watermark_raw = (string) get_option('dashd_pdf_watermark', '');
    $pdf_show_growth = get_option('dashd_pdf_show_growth', '1') !== '0';
    $signature = nl2br(esc_html($signature_raw));
    $watermark = esc_html($watermark_raw);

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
        'pdfBranding' => [
            'brandTitle'  => $brand_title,
            'logoUrl'     => $logo,
            'logoWidth'   => $logo_width,
            'signature'   => $signature_raw,
            'watermark'   => $watermark_raw,
            'showGrowth'  => $pdf_show_growth,
            'fontBaseUrl' => DASHD_URL . 'assets/vendors/fonts/',
        ],
    ];

    // Безопасная обработка логотипа: trusted uploads + URL rendering for better builder compatibility.
    $logo_html = '';
    if ($logo !== '') {
        $local_path = dashd_resolve_upload_file_path($logo);
        if ($local_path !== '') {
            $logo_html = '<img src="' . esc_url($logo) . '" style="width: ' . esc_attr($logo_width) . 'px; height: auto;" data-dashd-local-logo="1" crossorigin="anonymous" referrerpolicy="no-referrer" loading="eager" decoding="sync">';
        }

        if ($logo_html === '') {
            // External URL fallback.
            $logo_html = '<img src="' . esc_url($logo) . '" style="width: ' . esc_attr($logo_width) . 'px; height: auto;" crossorigin="anonymous" referrerpolicy="no-referrer" loading="eager" decoding="sync">';
        }
    }

    ob_start();
    require __DIR__ . '/widget/widget-view.php';
    $html = ob_get_clean();

    // YOOtheme and some builders may strip inline <script> tags from element markup.
    // Move widget boot JS into the script queue so it always executes on normal front-end render.
    // Keep inline <script> in AJAX preview responses used by the constructor.
    if (!wp_doing_ajax() && preg_match('#<script[^>]*data-dashd-widget-boot=["\']1["\'][^>]*>\s*(\(function\(\)\s*\{.*?\}\)\(\);\s*)</script>#s', $html, $matches) === 1) {
        $inline_boot_js = trim((string) $matches[1]);
        if ($inline_boot_js !== '') {
            wp_add_inline_script('dashd-widget-runtime', $inline_boot_js, 'after');
        }
        $html = preg_replace('#<script[^>]*data-dashd-widget-boot=["\']1["\'][^>]*>\s*\(function\(\)\s*\{.*?\}\)\(\);\s*</script>#s', '', $html, 1);
    }

    return $html;
}
