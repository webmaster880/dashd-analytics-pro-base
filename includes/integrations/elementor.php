<?php
/**
 * Elementor Integration Widget
 */

if (!defined('ABSPATH')) exit;

// ИСПРАВЛЕНИЕ: Ждем инициализации виджетов Elementor
add_action('elementor/widgets/register', function($widgets_manager) {
    static $registered = false;
    if ($registered) {
        return;
    }
    
    // Защитная проверка: если класс Elementor не найден (плагин отключен), просто выходим
    if (!class_exists('\Elementor\Widget_Base')) {
        return;
    }

    // Объявляем класс только если уверены, что Elementor работает
    if (!class_exists('DashD_Elementor_Widget')) {
        class DashD_Elementor_Widget extends \Elementor\Widget_Base {

            public function get_name() { return 'dashd_analytics_widget'; }
            public function get_title() { return __('Analytics Pro', 'dashd-analytics-pro'); }
            public function get_icon() { return 'eicon-chart-bar'; }
            public function get_categories() { return ['general']; }
            public function get_style_depends() { return ['dashd-widget-style']; }
            public function get_script_depends() { return ['dashd-chart-js', 'dashd-widget-runtime']; }

            protected function register_controls() {
                $defaults = DashD_Chart_Configuration::defaults();
                $opts = function_exists('dashd_integration_get_source_options')
                    ? dashd_integration_get_source_options()
                    : ['table1' => 'Default Table (table1)'];
                $indicator_opts = function_exists('dashd_integration_get_indicator_options')
                    ? dashd_integration_get_indicator_options()
                    : [];
                $period_opts = function_exists('dashd_integration_get_period_options')
                    ? dashd_integration_get_period_options()
                    : [];

                $this->start_controls_section('content_section', [
                    'label' => __('Dashboard Settings', 'dashd-analytics-pro'),
                    'tab' => \Elementor\Controls_Manager::TAB_CONTENT,
                ]);

                $this->add_control('indicators', [
                    'label' => __('Indicators (Data Source)', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT2,
                    'multiple' => true,
                    'options' => $indicator_opts,
                    'label_block' => true,
                    'description' => __('Select one or more indicators. Source is resolved from indicator tokens.', 'dashd-analytics-pro'),
                ]);

                $this->add_control('table', [
                    'label' => __('Legacy Source (fallback)', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'options' => $opts,
                    'default' => !empty($opts) ? array_key_first($opts) : 'table1',
                    'separator' => 'before',
                ]);

                $this->add_control('mode', [
                    'label' => __('Default View Mode', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'options' => ['bar' => 'Bar', 'line' => 'Line', 'donut' => 'Donut'],
                    'default' => $defaults['mode'],
                ]);

                $this->add_control('scale', [
                    'label' => __('Axis Scale', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'options' => ['linear' => 'Linear', 'logarithmic' => 'Logarithmic'],
                    'default' => $defaults['scale'],
                ]);

                $this->add_control('bar_orientation', [
                    'label' => __('Bar Orientation', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'options' => ['horizontal' => 'Horizontal', 'vertical' => 'Vertical'],
                    'default' => $defaults['bar_orientation'],
                ]);

                $this->add_control('bar_stacked', [
                    'label' => __('Bar Type', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SWITCHER,
                    'return_value' => 'true',
                    'default' => $defaults['bar_stacked'],
                    'label_on' => __('Stacked', 'dashd-analytics-pro'),
                    'label_off' => __('Normal', 'dashd-analytics-pro'),
                ]);

                $this->add_control('period_start', [
                    'label' => __('Period Start', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'options' => array_merge(['' => __('Start: All', 'dashd-analytics-pro')], $period_opts),
                    'default' => $defaults['period_start'],
                    'description' => __('Optional lower bound for chart periods.', 'dashd-analytics-pro'),
                    'separator' => 'before',
                ]);

                $this->add_control('period_end', [
                    'label' => __('Period End', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'options' => array_merge(['' => __('End: All', 'dashd-analytics-pro')], $period_opts),
                    'default' => $defaults['period_end'],
                    'description' => __('Optional upper bound for chart periods.', 'dashd-analytics-pro'),
                ]);

                $this->add_control('gated', [
                    'label' => __('Gated Content (Require Email)', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SWITCHER,
                    'return_value' => 'true',
                    'default' => $defaults['gated'],
                ]);

                $this->add_control('show_view_toggle', [
                    'label' => __('Show Bar/Line/Donut Switch', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SWITCHER,
                    'return_value' => 'true',
                    'default' => $defaults['show_view_toggle'],
                ]);

                $this->add_control('show_scale_toggle', [
                    'label' => __('Show Lin/Log Switch', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SWITCHER,
                    'return_value' => 'true',
                    'default' => $defaults['show_scale_toggle'],
                ]);

                $this->add_control('show_periods', [
                    'label' => __('Show Year/Quarter Controls', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SWITCHER,
                    'return_value' => 'true',
                    'default' => $defaults['show_periods'],
                ]);

                $this->add_control('show_data_warnings', [
                    'label' => __('Show Data Quality Warnings', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SWITCHER,
                    'return_value' => 'true',
                    'default' => $defaults['show_data_warnings'],
                    'description' => __('Show warnings for negative or incorrect values on charts and tables.', 'dashd-analytics-pro'),
                ]);

                $this->add_control('show_negative_values', [
                    'label' => __('Show Negative Values', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SWITCHER,
                    'return_value' => 'true',
                    'default' => $defaults['show_negative_values'],
                    'description' => __('Include negative values in charts, tables, and exports.', 'dashd-analytics-pro'),
                ]);

                $this->add_control('last_update_format', [
                    'label' => __('Last updated: date format', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::TEXT,
                    'default' => $defaults['last_update_format'],
                    'placeholder' => 'd F Y',
                    'description' => __('WordPress format, e.g. d F Y or j M Y. Leave empty to use Settings > Display.', 'dashd-analytics-pro'),
                ]);

                $this->add_control('last_update_month_case', [
                    'label' => __('Month name', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'default' => $defaults['last_update_month_case'],
                    'options' => [
                        'inherit' => __('Use Settings > Display', 'dashd-analytics-pro'),
                        'locale' => __('As in the page language', 'dashd-analytics-pro'),
                        'lowercase' => __('Lowercase (october / oct)', 'dashd-analytics-pro'),
                    ],
                ]);

                $this->add_control('country_order', [
                    'label' => __('Country Display Order', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::TEXT,
                    'default' => $defaults['country_order'],
                    'description' => __('Optional comma-separated names (e.g. Ukraine, Moldova, Georgia, Armenia).', 'dashd-analytics-pro'),
                ]);

                $this->add_control('palette_mode', [
                    'label' => __('Color Palette', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'options' => [
                        'legacy' => __('Saved Colors (Existing Widgets)', 'dashd-analytics-pro'),
                        'dashd_default' => __('DashD Default', 'dashd-analytics-pro'),
                        'professional_blue' => __('Professional Blue', 'dashd-analytics-pro'),
                        'emerald_nature' => __('Emerald Nature', 'dashd-analytics-pro'),
                        'sunset_warmth' => __('Sunset Warmth', 'dashd-analytics-pro'),
                        'vibrant_mix' => __('Vibrant Mix', 'dashd-analytics-pro'),
                        'custom' => __('Custom Palette', 'dashd-analytics-pro'),
                    ],
                    'default' => $defaults['palette_mode'],
                ]);

                $this->add_control('colors', [
                    'label' => __('Custom Palette (HEX colors in country order)', 'dashd-analytics-pro'),
                    'type' => \Elementor\Controls_Manager::TEXT,
                    'default' => $defaults['colors'],
                    'condition' => ['palette_mode' => 'custom'],
                    'description' => __('First color belongs to the first country in Country Display Order.', 'dashd-analytics-pro'),
                ]);

                $this->end_controls_section();
            }

            protected function render() {
                $settings = $this->get_settings_for_display();
                $normalized = DashD_Chart_Configuration::from_builder($settings, 'elementor');
                echo do_shortcode(DashD_Chart_Configuration::shortcode($normalized));
            }

        }
    }

    // Регистрируем виджет
    $widgets_manager->register(new DashD_Elementor_Widget());
    $registered = true;
});
