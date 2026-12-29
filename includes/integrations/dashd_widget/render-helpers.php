<?php
/** YOOtheme storage adapter and shortcode transport. */
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') return;
require_once dirname(__DIR__, 2) . '/chart-configuration.php';

function dashd_yootheme_normalize_widget_props($props) {
    return DashD_Chart_Configuration::from_builder(is_array($props) ? $props : [], 'yootheme');
}

function dashd_yootheme_build_shortcode(array $normalized) {
    return DashD_Chart_Configuration::shortcode($normalized);
}

function dashd_yootheme_render_widget_output($props) {
    $shortcode = dashd_yootheme_build_shortcode(dashd_yootheme_normalize_widget_props($props));
    return function_exists('do_shortcode') ? (string) do_shortcode($shortcode) : $shortcode;
}
