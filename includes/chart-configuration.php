<?php
/** Shared chart rules. Builder storage formats are decoded without rewriting saved content. */
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;

final class DashD_Chart_Configuration {
    public static function presets() {
        return [
            'dashd_default' => '#336DFF, #AF9BE2, #3B82F6, #BEE00F, #7FD3F7',
            'professional_blue' => '#1E87F0, #3E95CD, #7EBAE6, #A5D2F3, #58595B',
            'emerald_nature' => '#10B981, #34D399, #6EE7B7, #A7F3D0, #064E3B',
            'sunset_warmth' => '#F59E0B, #FBBF24, #FCD34D, #FDE68A, #78350F',
            'vibrant_mix' => '#EC4899, #8B5CF6, #3B82F6, #10B981, #F59E0B',
            'ebrd_blue' => '#03045E, #0077B6, #00B4D8, #90E0EF, #CAF0F8',
            'sunset_fire' => '#FF7B00, #FF9500, #FFAA00, #FFC300, #FFDD00',
            'eco_greens' => '#2D6A4F, #40916C, #52B788, #74C69D, #95D5B2',
            'monochrome' => '#212529, #343A40, #495057, #6C757D, #ADB5BD',
        ];
    }

    public static function defaults() {
        return [
            'table' => '', 'indicators' => '', 'mode' => 'bar', 'scale' => 'linear',
            'colors' => self::presets()['dashd_default'], 'palette_mode' => 'legacy',
            'weight' => '3', 'height' => '420px', 'gated' => 'false',
            'show_view_toggle' => 'true', 'show_scale_toggle' => 'true', 'show_periods' => 'true',
            'show_data_warnings' => 'true', 'show_negative_values' => 'true',
            'bar_orientation' => 'horizontal', 'bar_stacked' => 'true', 'country_order' => '',
            'period_start' => '', 'period_end' => '', 'last_update_format' => '',
            'last_update_month_case' => 'inherit',
        ];
    }

    /** Canonical, unescaped shortcode attributes; no database reads or publication grants. */
    public static function normalize(array $input) {
        $defaults = self::defaults();
        $out = array_replace($defaults, array_intersect_key($input, $defaults));
        foreach ($out as $name => $value) {
            if ($name !== 'indicators') $out[$name] = is_scalar($value) ? (string) $value : $defaults[$name];
        }
        foreach (['mode' => ['bar','line','donut'], 'scale' => ['linear','logarithmic'],
            'bar_orientation' => ['horizontal','vertical'], 'palette_mode' => ['legacy','preset','custom'],
            'last_update_month_case' => ['inherit','locale','lowercase']] as $name => $values) {
            $value = strtolower(trim($out[$name]));
            $out[$name] = in_array($value, $values, true) ? $value : $defaults[$name];
        }
        foreach (['gated','show_view_toggle','show_scale_toggle','show_periods','show_data_warnings','show_negative_values','bar_stacked'] as $name) {
            $out[$name] = self::toggle($input[$name] ?? $defaults[$name], $defaults[$name]);
        }
        $out['table'] = preg_replace('/[^a-z0-9_\-]/', '', strtolower($out['table']));
        $out['indicators'] = self::indicators($out['indicators']);
        $out['colors'] = self::palette($out['colors']) ?: $defaults['colors'];
        $countries = [];
        foreach (preg_split('/[,\n;]+/', $out['country_order']) as $item) {
            $name = trim(function_exists('wp_strip_all_tags') ? wp_strip_all_tags($item) : strip_tags($item));
            if ($name !== '') $countries[$name] = $name;
            if (count($countries) >= 100) break;
        }
        $out['country_order'] = implode(', ', $countries);
        foreach (['period_start','period_end'] as $name) $out[$name] = self::period($out[$name]);
        $out['weight'] = (string) max(1, min(10, is_numeric($out['weight']) ? (float) $out['weight'] : 3));
        $out['height'] = trim($out['height']);
        if (!preg_match('/^\d+(?:\.\d+)?(?:px|em|rem|vh|vw|%)$/', $out['height'])) $out['height'] = $defaults['height'];
        // Date validation and entity decoding happen once at the renderer seam, after transport.
        return $out;
    }

    /** Only storage-format compatibility belongs in these adapters. */
    public static function from_builder(array $input, $builder) {
        $selection = is_scalar($input['palette_mode'] ?? null) ? (string) $input['palette_mode'] : '';
        $presets = self::presets();
        if ($builder === 'yootheme') {
            $selection = trim($selection);
            $input['table'] = $input['table'] ?? 'table1';
            // Historical YOOtheme gating used checkbox truthiness, even for stored strings.
            $input['gated'] = !empty($input['gated']) ? 'true' : 'false';
            $custom = [];
            for ($i = 1; $i <= 5; $i++) {
                $color = self::picker_color($input['custom_color_' . $i] ?? '');
                if ($color !== '') $custom[] = trim(explode(',', $color)[0]);
            }
            $custom = $custom ? implode(', ', $custom) : self::palette($input['colors_custom'] ?? '', 12);
            $input['palette_mode'] = $selection === 'custom' ? 'custom' : ($selection === '' ? 'legacy' : 'preset');
            if ($selection !== '' && $selection !== 'custom') {
                $input['colors'] = $presets[$selection] ?? self::palette($selection, 12);
            } elseif ($custom !== '') {
                $input['colors'] = $custom;
            }
        } else {
            if (isset($presets[$selection])) {
                $input['colors'] = $presets[$selection];
                $input['palette_mode'] = 'preset';
            } elseif ($selection === 'custom') {
                if ($builder === 'gutenberg' && self::text($input['custom_colors'] ?? '') !== '') {
                    $input['colors'] = $input['custom_colors'];
                }
            } else {
                $input['palette_mode'] = 'legacy';
            }
            if ($builder === 'elementor') {
                $input['table'] = $input['table'] ?? 'table1';
                foreach (['bar_stacked','gated','show_view_toggle','show_scale_toggle','show_periods'] as $name) {
                    // An empty Elementor switch means off; missing older switches also meant off.
                    if (empty($input[$name])) $input[$name] = 'false';
                }
                foreach (['show_data_warnings','show_negative_values'] as $name) {
                    if (array_key_exists($name, $input) && empty($input[$name])) $input[$name] = 'false';
                }
            }
        }
        if (in_array($builder, ['elementor','yootheme'], true)) {
            $input['colors'] = self::palette($input['colors'] ?? self::defaults()['colors'], 12);
        }
        $out = self::normalize($input);
        if (in_array($builder, ['elementor','yootheme'], true) && $out['table'] === '') $out['table'] = 'table1';
        return $out;
    }

    public static function shortcode(array $normalized) {
        $parts = [];
        foreach (self::defaults() as $name => $default) {
            $value = self::text($normalized[$name] ?? $default);
            $value = function_exists('esc_attr') ? esc_attr($value) : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            $value = str_replace(['\\', '[', ']'], ['&#92;', '&#91;', '&#93;'], $value);
            $parts[] = $name . '="' . $value . '"';
        }
        return '[dashd_widget ' . implode(' ', $parts) . ']';
    }

    private static function text($value) { return is_scalar($value) ? (string) $value : ''; }

    private static function toggle($value, $default) {
        if (is_bool($value)) return $value ? 'true' : 'false';
        $value = strtolower(trim(self::text($value)));
        if (in_array($value, ['1','true','yes','on'], true)) return 'true';
        if (in_array($value, ['0','false','no','off'], true)) return 'false';
        return $default;
    }

    private static function palette($value, $limit = 0) {
        $colors = [];
        foreach (explode(',', self::text($value)) as $color) {
            $color = trim($color);
            if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $color, $match)) {
                $colors[] = '#' . strtoupper($match[1]);
            }
            if ($limit > 0 && count($colors) >= $limit) break;
        }
        return implode(', ', $colors);
    }

    /** YOOtheme's native picker serializes alpha colors as rgba(), not HEX. */
    private static function picker_color($value) {
        $value = trim(self::text($value));
        if (!preg_match('/^(rgb|rgba)\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})(?:\s*,\s*(\d*\.?\d+))?\s*\)$/i', $value, $match)) {
            return preg_match('/^rgba?\(/i', $value) ? '' : self::palette($value, 1);
        }
        $alpha = isset($match[5]) ? (float) $match[5] : null;
        if ((strtolower($match[1]) === 'rgba') !== ($alpha !== null)
            || max((int) $match[2], (int) $match[3], (int) $match[4]) > 255
            || ($alpha !== null && ($alpha < 0 || $alpha > 1))) return '';
        $hex = sprintf('#%02X%02X%02X', (int) $match[2], (int) $match[3], (int) $match[4]);
        return $alpha === null ? $hex : $hex . sprintf('%02X', (int) round($alpha * 255));
    }

    private static function period($value) {
        $value = strtoupper(trim($value));
        if (preg_match('/^(\d{4})[-_\s]?(Q[1-4])$/', $value, $match)) return (int) $match[1] . '-' . $match[2];
        if (preg_match('/^(Q[1-4])[-_\s]?(\d{4})$/', $value, $match)) return (int) $match[2] . '-' . $match[1];
        return '';
    }

    private static function indicators($value) {
        $tokens = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            foreach (explode(',', self::text($item)) as $token) {
                $token = trim($token);
                if (preg_match('/^(?:([a-z0-9_\-]+):)?(\d+)$/i', $token, $match) && (int) $match[2] > 0) {
                    $key = ($match[1] !== '' ? strtolower($match[1]) . ':' : '') . (int) $match[2];
                    $tokens[$key] = $key;
                }
                if (count($tokens) >= 40) break 2;
            }
        }
        return implode(',', $tokens);
    }
}
