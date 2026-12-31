<?php
/**
 * Core shared helpers: HTTP/SSRF guards, numeric/formula normalization, notifications, and SVG upload checks.
 */

if (!defined('ABSPATH')) exit;

if (!function_exists('dashd_is_public_ip')) {
    function dashd_is_public_ip($ip) {
        if (!is_string($ip) || $ip === '') {
            return false;
        }
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}

if (!function_exists('dashd_resolve_host_ips')) {
    /**
     * Resolve host to IPv4/IPv6 list (A and AAAA records).
     *
     * @return string[]
     */
    function dashd_resolve_host_ips($host) {
        $host = trim((string) $host);
        if ($host === '') {
            return [];
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = [];

        if (function_exists('dns_get_record')) {
            $a_records = @dns_get_record($host, DNS_A);
            if (is_array($a_records)) {
                foreach ($a_records as $record) {
                    if (!empty($record['ip']) && filter_var($record['ip'], FILTER_VALIDATE_IP)) {
                        $ips[] = (string) $record['ip'];
                    }
                }
            }

            if (defined('DNS_AAAA')) {
                $aaaa_records = @dns_get_record($host, DNS_AAAA);
                if (is_array($aaaa_records)) {
                    foreach ($aaaa_records as $record) {
                        if (!empty($record['ipv6']) && filter_var($record['ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                            $ips[] = (string) $record['ipv6'];
                        }
                    }
                }
            }
        }

        // Fallback for environments without dns_get_record / AAAA support.
        if (empty($ips) && function_exists('gethostbynamel')) {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                foreach ($resolved as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP)) {
                        $ips[] = (string) $ip;
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }
}

if (!function_exists('dashd_str_ends_with')) {
    function dashd_str_ends_with($haystack, $needle) {
        $haystack = (string) $haystack;
        $needle = (string) $needle;
        if ($needle === '') {
            return true;
        }
        $needle_len = strlen($needle);
        if ($needle_len > strlen($haystack)) {
            return false;
        }
        return substr($haystack, -$needle_len) === $needle;
    }
}

if (!function_exists('dashd_sanitize_webhook_url')) {
    /**
     * Allow only safe external HTTP(S) webhook URLs and block local/private targets.
     */
    function dashd_sanitize_webhook_url($url) {
        if (!is_scalar($url)) {
            return '';
        }

        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }

        $sanitized = esc_url_raw($url, ['http', 'https']);
        if ($sanitized === '' || !wp_http_validate_url($sanitized)) {
            return '';
        }

        $parts = wp_parse_url($sanitized);
        if (!is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        // Deny obvious local/internal hostnames.
        $blocked_suffixes = [
            '.localhost',
            '.local',
            '.internal',
            '.lan',
            '.home',
            '.test'
        ];
        if ($host === 'localhost') {
            return '';
        }
        foreach ($blocked_suffixes as $suffix) {
            if (dashd_str_ends_with($host, $suffix)) {
                return '';
            }
        }

        // Block direct private/reserved IPs.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return dashd_is_public_ip($host) ? $sanitized : '';
        }

        // Resolve DNS (A/AAAA) and deny hosts that resolve to private/reserved ranges.
        $resolved = function_exists('dashd_resolve_host_ips') ? dashd_resolve_host_ips($host) : [];
        if (empty($resolved)) {
            return '';
        }
        foreach ($resolved as $ip) {
            if (!dashd_is_public_ip($ip)) {
                return '';
            }
        }

        return $sanitized;
    }
}

if (!function_exists('dashd_normalize_source_type')) {
    function dashd_normalize_source_type($value) {
        $value = strtolower(trim((string) $value));
        return in_array($value, ['csv', 'json'], true) ? $value : 'csv';
    }
}

if (!function_exists('dashd_normalize_http_method')) {
    function dashd_normalize_http_method($value) {
        $value = strtoupper(trim((string) $value));
        return in_array($value, ['GET', 'POST'], true) ? $value : 'GET';
    }
}

if (!function_exists('dashd_enforce_http_method')) {
    /**
     * Enforce request HTTP method for sensitive actions.
     *
     * @param string $expected Expected method (GET/POST)
     * @param bool   $is_ajax  Whether this is an AJAX endpoint.
     */
    function dashd_enforce_http_method($expected = 'POST', $is_ajax = false) {
        $expected = function_exists('dashd_normalize_http_method')
            ? dashd_normalize_http_method($expected)
            : strtoupper(trim((string) $expected));

        if ($expected === '') {
            $expected = 'POST';
        }

        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        if ($method === $expected) {
            return true;
        }

        if ($is_ajax && function_exists('wp_send_json_error')) {
            wp_send_json_error(['msg' => __('Invalid request method.', 'dashd-analytics-pro')], 405);
        }

        wp_die(
            esc_html__('Invalid request method.', 'dashd-analytics-pro'),
            '',
            ['response' => 405]
        );
    }
}

if (!function_exists('dashd_forbidden_response')) {
    /**
     * Return a unified 403 response for unauthorized actions.
     *
     * @param bool $is_ajax Whether endpoint is AJAX.
     */
    function dashd_forbidden_response($is_ajax = false) {
        $message = __('Access denied.', 'dashd-analytics-pro');

        if ($is_ajax && function_exists('wp_send_json_error')) {
            wp_send_json_error(['msg' => $message], 403);
        }

        wp_die(
            esc_html($message),
            '',
            ['response' => 403]
        );
    }
}

if (!function_exists('dashd_normalize_source_key')) {
    /**
     * Normalize source key to DB-safe format (dashd_settings.source_key varchar(50)).
     */
    function dashd_normalize_source_key($value, $default = '') {
        $key = sanitize_key((string) $value);
        if ($key === '') {
            $key = sanitize_key((string) $default);
        }
        if ($key === '') {
            return '';
        }
        if (strlen($key) > 50) {
            $key = substr($key, 0, 50);
        }
        return $key;
    }
}

if (!function_exists('dashd_sanitize_source_headers')) {
    /**
     * Accept JSON object with safe HTTP headers only.
     */
    function dashd_sanitize_source_headers($raw_headers) {
        if (!is_scalar($raw_headers)) {
            return '';
        }

        $raw_headers = trim((string) $raw_headers);
        if ($raw_headers === '' || strlen($raw_headers) > 8000) {
            return '';
        }

        $decoded = json_decode($raw_headers, true);
        if (!is_array($decoded) || array_values($decoded) === $decoded) {
            return '';
        }

        $blocked_header_names = ['host', 'content-length', 'transfer-encoding', 'connection', 'expect'];
        $safe = [];

        foreach ($decoded as $name => $value) {
            $name = trim((string) $name);
            if ($name === '' || strlen($name) > 64) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9\-]+$/', $name) !== 1) {
                continue;
            }
            if (in_array(strtolower($name), $blocked_header_names, true)) {
                continue;
            }
            if (is_array($value) || is_object($value)) {
                continue;
            }

            $value = (string) $value;
            $value = preg_replace('/[\r\n]+/', ' ', $value);
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value === '' || strlen($value) > 2000) {
                continue;
            }

            $safe[$name] = $value;
            if (count($safe) >= 20) {
                break;
            }
        }

        if (empty($safe)) {
            return '';
        }

        $json = wp_json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? $json : '';
    }
}

if (!function_exists('dashd_sanitize_source_url')) {
    /**
     * Sanitize remote data source URL. By default, private/local targets are blocked.
     * Use filter `dashd_allow_private_source_urls` to allow local/private URLs.
     */
    function dashd_sanitize_source_url($url) {
        if (!is_scalar($url)) {
            return '';
        }

        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }

        $sanitized = esc_url_raw($url, ['http', 'https']);
        if ($sanitized === '' || !wp_http_validate_url($sanitized)) {
            return '';
        }

        $allow_private = (bool) apply_filters('dashd_allow_private_source_urls', false, $sanitized);
        if ($allow_private) {
            return $sanitized;
        }

        return function_exists('dashd_sanitize_webhook_url')
            ? dashd_sanitize_webhook_url($sanitized)
            : $sanitized;
    }
}

if (!function_exists('dashd_parse_numeric_value')) {
    /**
     * Strictly parse a numeric value from CSV/JSON/form input.
     * Returns float on success, or null when input is empty, non-numeric, non-finite, or out of bounds.
     *
     * Supports:
     * - Plain integers/floats and scientific notation
     * - Anglo thousands separators with decimal point (e.g. "1,234,567.89")
     * - European thousands dots with decimal comma (e.g. "1.234.567,89")
     * - Whitespace / NBSP thousands separators (e.g. "1 234,56")
     * - Multi-group comma thousands (e.g. "1,234,567")
     * - Single decimal comma (e.g. "123,45")
     *
     * @param mixed      $raw
     * @param float|null $max_abs
     * @return float|null
     */
    function dashd_parse_numeric_value($raw, $max_abs = null) {
        if ($max_abs === null) {
            $max_abs = function_exists('apply_filters')
                ? (float) apply_filters('dashd_max_raw_value_abs', 1e12)
                : 1e12;
        }
        if (!is_finite($max_abs) || $max_abs <= 0) {
            $max_abs = 1e12;
        }

        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
            return (is_finite($val) && abs($val) <= $max_abs) ? $val : null;
        }

        if (!is_scalar($raw)) {
            return null;
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        // Remove ASCII spaces, NBSP (U+00A0), and narrow NBSP (U+202F).
        $str = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $str);
        if (!is_string($str) || $str === '') {
            return null;
        }

        $has_comma = strpos($str, ',') !== false;
        $has_dot = strpos($str, '.') !== false;

        if ($has_comma && $has_dot) {
            // Whichever separator appears last is the decimal separator.
            if (strrpos($str, ',') > strrpos($str, '.')) {
                $str = str_replace('.', '', $str);
                $str = str_replace(',', '.', $str);
            } else {
                $str = str_replace(',', '', $str);
            }
        } elseif ($has_comma) {
            if (preg_match('/^[+-]?\d{1,3}(?:,\d{3}){2,}$/', $str) === 1) {
                // Multiple comma-separated 3-digit groups => thousands separators.
                $str = str_replace(',', '', $str);
            } else {
                // Single comma => treat as decimal separator (legacy EU compatibility).
                $str = str_replace(',', '.', $str);
            }
        } elseif ($has_dot && preg_match('/^[+-]?\d{1,3}(?:\.\d{3}){2,}$/', $str) === 1) {
            // Multiple dot-separated 3-digit groups => thousands separators.
            $str = str_replace('.', '', $str);
        }

        if (preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?$/', $str) !== 1) {
            return null;
        }

        $val = (float) $str;
        if (!is_finite($val) || abs($val) > $max_abs) {
            return null;
        }

        return $val;
    }
}

if (!function_exists('dashd_normalize_calc_formula')) {
    /**
     * Validate and normalize calculated indicator formula.
     * Supported format:
     *   IndID[:CountryID][:Offset] [operator IndID[:CountryID][:Offset]]
     * Examples:
     *   5
     *   5::-1Y
     *   5:2:-1Q
     *   5::-1Y+7
     *
     * Returns normalized compact uppercase formula or empty string when invalid.
     */
    function dashd_normalize_calc_formula($formula) {
        if (!is_scalar($formula)) {
            return '';
        }

        $formula = strtoupper(trim((string) $formula));
        if ($formula === '' || strlen($formula) > 96) {
            return '';
        }

        $formula = preg_replace('/\s+/', '', $formula);
        if (!is_string($formula) || $formula === '') {
            return '';
        }

        $operator_pos = null;
        $operator = '';
        $len = strlen($formula);
        for ($i = 0; $i < $len; $i++) {
            $char = $formula[$i];
            if (!in_array($char, ['+', '-', '*', '/'], true)) {
                continue;
            }

            // '+'/'-' right after ':' belongs to time offset (e.g. ::-1Y).
            $prev_char = ($i > 0) ? $formula[$i - 1] : '';
            if ($prev_char === ':') {
                continue;
            }

            if ($operator_pos !== null) {
                return '';
            }

            $operator_pos = $i;
            $operator = $char;
        }

        $operand_pattern = '/^([1-9][0-9]{0,5})(?::([1-9][0-9]{0,5})?)?(?::([+-]?[0-9]{1,3})([YQ]))?$/';
        $is_operand_valid = static function ($operand) use ($operand_pattern) {
            $operand = (string) $operand;
            if ($operand === '') {
                return false;
            }
            if (preg_match($operand_pattern, $operand, $m) !== 1) {
                return false;
            }

            $offset_num = isset($m[3]) ? (int) $m[3] : 0;
            $offset_unit = isset($m[4]) ? (string) $m[4] : '';

            if ($offset_unit === 'Y' && abs($offset_num) > 30) {
                return false;
            }
            if ($offset_unit === 'Q' && abs($offset_num) > 120) {
                return false;
            }

            return true;
        };

        if ($operator_pos === null) {
            return $is_operand_valid($formula) ? $formula : '';
        }

        $left = substr($formula, 0, $operator_pos);
        $right = substr($formula, $operator_pos + 1);
        if (!$is_operand_valid($left) || !$is_operand_valid($right)) {
            return '';
        }

        return $left . $operator . $right;
    }
}

if (!function_exists('dashd_get_sensitive_setting')) {
    /**
     * Read sensitive setting with priority: wp-config constant -> DB option.
     */
    function dashd_get_sensitive_setting($option_name, $constant_name = '') {
        $option_name = sanitize_key((string) $option_name);
        $constant_name = trim((string) $constant_name);

        $raw = '';
        if ($constant_name !== '' && defined($constant_name)) {
            $const_val = constant($constant_name);
            $raw = is_scalar($const_val) ? (string) $const_val : '';
        } else {
            $opt_val = get_option($option_name, '');
            $raw = is_scalar($opt_val) ? (string) $opt_val : '';
        }

        return trim($raw);
    }
}

if (!function_exists('dashd_update_sensitive_setting')) {
    /**
     * Persist sensitive setting and force autoload=no to reduce accidental exposure.
     */
    function dashd_update_sensitive_setting($option_name, $value) {
        global $wpdb;

        $option_name = sanitize_key((string) $option_name);
        if ($option_name === '') {
            return false;
        }

        $value = is_scalar($value) ? (string) $value : '';

        if (get_option($option_name, null) === null) {
            add_option($option_name, $value, '', 'no');
        } else {
            update_option($option_name, $value, false);
        }

        if (isset($wpdb->options) && is_string($wpdb->options) && $wpdb->options !== '') {
            $wpdb->update($wpdb->options, ['autoload' => 'no'], ['option_name' => $option_name], ['%s'], ['%s']);
        }

        return true;
    }
}

function dashd_notify($message, $is_error = false) {
    // Priority order: wp-config constants -> DB options.
    $token = function_exists('dashd_get_sensitive_setting')
        ? dashd_get_sensitive_setting('dashd_telegram_bot_token', 'DASHD_TELEGRAM_BOT_TOKEN')
        : (defined('DASHD_TELEGRAM_BOT_TOKEN') ? DASHD_TELEGRAM_BOT_TOKEN : get_option('dashd_telegram_bot_token', ''));
    $chat_id = function_exists('dashd_get_sensitive_setting')
        ? dashd_get_sensitive_setting('dashd_telegram_chat_id', 'DASHD_TELEGRAM_CHAT_ID')
        : (defined('DASHD_TELEGRAM_CHAT_ID') ? DASHD_TELEGRAM_CHAT_ID : get_option('dashd_telegram_chat_id', ''));

    $token = is_string($token) ? trim($token) : '';
    $chat_id = is_scalar($chat_id) ? trim((string) $chat_id) : '';

    // If Telegram is not configured, silently skip notifications.
    if ($token === '' || $chat_id === '') {
        return false;
    }

    $prefix = $is_error ? "⚠️ ERROR: " : "✅ SYNC: ";
    $full_message = $prefix . wp_strip_all_tags((string) $message) . "\nSite: " . get_bloginfo('url');

    $response = wp_safe_remote_post("https://api.telegram.org/bot{$token}/sendMessage", [
        'blocking' => false,
        'timeout'  => 5,
        'reject_unsafe_urls' => true,
        'body'     => [
            'chat_id' => $chat_id,
            'text'    => $full_message
        ]
    ]);

    return !is_wp_error($response);
}

// НОВАЯ ФУНКЦИЯ: Специальный алерт для аномалий
function dashd_send_anomaly_alert($anomalies) {
    if (empty($anomalies)) return;

    $message = "🚨 *URGENT: Data Anomalies Detected (>300%)* 🚨\n\n";
    $message .= implode("\n", array_slice($anomalies, 0, 10)); // Показываем до 10 штук
    if (count($anomalies) > 10) {
        $message .= "\n... and " . (count($anomalies) - 10) . " more.";
    }
    $message .= "\n\nPlease review the source data immediately.";

    // 1. Отправляем в Telegram (используем твою старую функцию, флаг true для ошибки)
    if (function_exists('dashd_notify')) {
        dashd_notify($message, true);
    }

    // 2. Отправляем в Slack/Discord, если вебхук настроен в админке
    $slack_webhook = function_exists('dashd_sanitize_webhook_url')
        ? dashd_sanitize_webhook_url((string) (function_exists('dashd_get_sensitive_setting')
            ? dashd_get_sensitive_setting('dashd_slack_webhook', 'DASHD_SLACK_WEBHOOK')
            : get_option('dashd_slack_webhook', '')))
        : trim((string) (function_exists('dashd_get_sensitive_setting')
            ? dashd_get_sensitive_setting('dashd_slack_webhook', 'DASHD_SLACK_WEBHOOK')
            : get_option('dashd_slack_webhook', '')));

    if ($slack_webhook !== '') {
        wp_safe_remote_post($slack_webhook, [
            'blocking' => false, // Асинхронно
            'timeout'  => 5,
            'redirection' => 2,
            'reject_unsafe_urls' => true,
            'headers'  => ['Content-Type' => 'application/json'],
            'body'     => wp_json_encode(['text' => $message])
        ]);
    }
}

function dashd_clear_all_caches() {
    dashd_update_data_option('dashd_cache_ver', wp_generate_uuid4());
}


if (!function_exists('dashd_svg_upload_prefilter')) {
    /**
     * Basic SVG hardening on upload: block common active-content vectors.
     */
    function dashd_svg_upload_prefilter($file) {
        $name = isset($file['name']) ? (string) $file['name'] : '';
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== 'svg') {
            return $file;
        }

        if (!current_user_can('manage_options')) {
            $file['error'] = __('SVG upload is allowed for administrators only.', 'dashd-analytics-pro');
            return $file;
        }

        $tmp = isset($file['tmp_name']) ? (string) $file['tmp_name'] : '';
        if ($tmp === '' || !is_readable($tmp)) {
            $file['error'] = __('Unable to validate SVG file.', 'dashd-analytics-pro');
            return $file;
        }

        $max_bytes = (int) apply_filters('dashd_svg_max_upload_bytes', 512000); // 500 KB
        if ($max_bytes < 1024) {
            $max_bytes = 1024;
        }

        $size = @filesize($tmp);
        if (is_int($size) && $size > $max_bytes) {
            $file['error'] = __('SVG file is too large.', 'dashd-analytics-pro');
            return $file;
        }

        $content = @file_get_contents($tmp, false, null, 0, $max_bytes + 1);
        if (!is_string($content) || $content === '') {
            $file['error'] = __('SVG file is empty or unreadable.', 'dashd-analytics-pro');
            return $file;
        }

        if (strlen($content) > $max_bytes) {
            $file['error'] = __('SVG file is too large.', 'dashd-analytics-pro');
            return $file;
        }

        if (stripos($content, '<svg') === false) {
            $file['error'] = __('Invalid SVG markup.', 'dashd-analytics-pro');
            return $file;
        }

        // Block active content and XML entity vectors commonly used in SVG XSS payloads.
        $dangerous_pattern = '/<script\b|<foreignObject\b|<iframe\b|<object\b|<embed\b|<!ENTITY|<!DOCTYPE|on[a-z]+\s*=|xlink:href\s*=\s*["\']\s*javascript:|href\s*=\s*["\']\s*javascript:/i';
        if (preg_match($dangerous_pattern, $content) === 1) {
            $file['error'] = __('Unsafe SVG content detected. Please upload a sanitized SVG.', 'dashd-analytics-pro');
            return $file;
        }

        return $file;
    }
}
