<?php
/**
 * Gutenberg Block Integration (No-Build ServerSideRender)
 */

if (!defined('ABSPATH')) exit;

add_action('init', function() {
    register_block_type('dashd/analytics-widget', [
        'render_callback' => static function($attributes) {
            return dashd_render_front_widget(DashD_Chart_Configuration::from_builder($attributes, 'gutenberg'));
        },
        'attributes' => array_merge(
            array_map(static function ($default) { return ['type' => 'string', 'default' => $default]; }, DashD_Chart_Configuration::defaults()),
            [
                'indicators' => ['type' => 'array', 'default' => [], 'items' => ['type' => 'string']],
                'custom_colors' => ['type' => 'string', 'default' => ''],
            ]
        )
    ]);
});

add_action('enqueue_block_editor_assets', function() {
    wp_enqueue_style('dashd-widget-style');
    if (!wp_script_is('chart.js', 'enqueued') && !wp_script_is('chart-js', 'enqueued') && !wp_script_is('chartjs', 'enqueued') && !wp_script_is('chart', 'enqueued')) {
        wp_enqueue_script('dashd-chart-js');
    }
    wp_enqueue_script('dashd-widget-runtime');

    wp_enqueue_script(
        'dashd-gutenberg-block',
        DASHD_URL . 'assets/gutenberg-block.js',
        ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render'],
        DASHD_VERSION,
        true
    );

    global $wpdb;
    $sources = $wpdb->get_results("SELECT source_key, source_label FROM " . dashd_table('settings'));
    $indicator_options = function_exists('dashd_integration_get_indicator_options')
        ? dashd_integration_get_indicator_options()
        : [];
    $period_options = function_exists('dashd_integration_get_period_options')
        ? dashd_integration_get_period_options()
        : [];
    $indicators = [];
    foreach ($indicator_options as $token => $label) {
        $indicators[] = [
            'value' => (string) $token,
            'label' => (string) $label,
        ];
    }
    $periods = [];
    foreach ($period_options as $value => $label) {
        $periods[] = [
            'value' => (string) $value,
            'label' => (string) $label,
        ];
    }

    wp_localize_script('dashd-gutenberg-block', 'dashdBlocksInfo', [
        'sources' => $sources,
        'indicators' => $indicators,
        'periods' => $periods,
        'defaults' => DashD_Chart_Configuration::defaults(),
    ]);
});
