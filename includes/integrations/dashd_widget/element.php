<?php
/**
 * DashD Analytics Widget element configuration for YOOtheme Pro.
 */
namespace YOOtheme;

if (!defined('ABSPATH')) {
    return;
}

$table_options = [];
if (\function_exists('dashd_integration_get_source_options')) {
    $source_options = \dashd_integration_get_source_options();
    foreach ($source_options as $source_key => $source_label) {
        $key = \function_exists('dashd_normalize_source_key')
            ? \dashd_normalize_source_key((string) $source_key)
            : \sanitize_key((string) $source_key);
        if ($key === '') {
            continue;
        }
        $label = \sanitize_text_field((string) $source_label);
        if ($label === '') {
            $label = $key;
        }
        $table_options[$label] = $key;
    }
}
if (empty($table_options)) {
    $table_options[\__('Default Table (table1)', 'dashd-analytics-pro')] = 'table1';
}

$indicator_options = [];
if (\function_exists('dashd_integration_get_indicator_options')) {
    foreach (\dashd_integration_get_indicator_options() as $token => $label) {
        $token = \sanitize_text_field((string) $token);
        $label = \sanitize_text_field((string) $label);
        if ($token === '' || $label === '') {
            continue;
        }
        $indicator_options[$label] = $token;
    }
}
if (empty($indicator_options)) {
    $indicator_options[\__('No indicators available', 'dashd-analytics-pro')] = '';
}

$presets = \DashD_Chart_Configuration::presets();
$color_presets = [
    \__('DashD Default', 'dashd-analytics-pro') => $presets['dashd_default'],
    \__('EBRD Blue Theme', 'dashd-analytics-pro') => $presets['ebrd_blue'],
    \__('Sunset Fire', 'dashd-analytics-pro') => $presets['sunset_fire'],
    \__('Eco Greens', 'dashd-analytics-pro') => $presets['eco_greens'],
    \__('Strict Monochrome', 'dashd-analytics-pro') => $presets['monochrome'],
];

$period_options = [\__('All', 'dashd-analytics-pro') => ''];
if (\function_exists('dashd_integration_get_period_options')) {
    foreach (\dashd_integration_get_period_options() as $period_value => $period_label) {
        $period_value = \sanitize_text_field((string) $period_value);
        $period_label = \sanitize_text_field((string) $period_label);
        if ($period_value === '' || $period_label === '') {
            continue;
        }
        $period_options[$period_label] = $period_value;
    }
}

$defaults = \DashD_Chart_Configuration::defaults();
foreach (['bar_stacked','gated','show_view_toggle','show_scale_toggle','show_periods','show_data_warnings','show_negative_values'] as $name) {
    $defaults[$name] = $defaults[$name] === 'true';
}
$defaults['indicators'] = [];
$defaults['palette_mode'] = '';
$defaults['colors_custom'] = '';
for ($i = 1; $i <= 5; $i++) $defaults['custom_color_' . $i] = '';

return [
    'defaults' => $defaults,
    'fields' => [
        'indicators' => [
            'label' => \__('Indicators (Data Source)', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => $indicator_options,
            'attrs' => [
                'multiple' => true,
                'size' => 8,
            ],
        ],
        'table' => [
            'label' => \__('Legacy Source (fallback)', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => $table_options,
        ],
        'mode' => [
            'label' => \__('Mode', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => [
                \__('Bar', 'dashd-analytics-pro') => 'bar',
                \__('Line', 'dashd-analytics-pro') => 'line',
                \__('Donut', 'dashd-analytics-pro') => 'donut',
            ],
        ],
        'scale' => [
            'label' => \__('Scale', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => [
                \__('Linear', 'dashd-analytics-pro') => 'linear',
                \__('Logarithmic', 'dashd-analytics-pro') => 'logarithmic',
            ],
        ],
        'bar_orientation' => [
            'label' => \__('Bar Orientation', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => [
                \__('Horizontal', 'dashd-analytics-pro') => 'horizontal',
                \__('Vertical', 'dashd-analytics-pro') => 'vertical',
            ],
            'default' => $defaults['bar_orientation'],
        ],
        'bar_stacked' => [
            'label' => \__('Bar Type', 'dashd-analytics-pro'),
            'type' => 'checkbox',
            'text' => \__('Stacked', 'dashd-analytics-pro'),
            'default' => $defaults['bar_stacked'],
        ],
        'period_start' => [
            'label' => \__('Period Start', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => $period_options,
            'description' => \__('Optional lower bound for chart periods.', 'dashd-analytics-pro'),
            'source' => true,
        ],
        'period_end' => [
            'label' => \__('Period End', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => $period_options,
            'description' => \__('Optional upper bound for chart periods.', 'dashd-analytics-pro'),
            'source' => true,
        ],
        'gated' => [
            'label' => \__('Gated Content', 'dashd-analytics-pro'),
            'type' => 'checkbox',
            'text' => \__('Require Email', 'dashd-analytics-pro'),
        ],
        'show_view_toggle' => [
            'label' => \__('Show View Switch', 'dashd-analytics-pro'),
            'type' => 'checkbox',
            'text' => \__('Show Bar / Line / Donut', 'dashd-analytics-pro'),
            'default' => $defaults['show_view_toggle'],
        ],
        'show_scale_toggle' => [
            'label' => \__('Show Scale Switch', 'dashd-analytics-pro'),
            'type' => 'checkbox',
            'text' => \__('Show Lin / Log', 'dashd-analytics-pro'),
            'default' => $defaults['show_scale_toggle'],
        ],
        'show_periods' => [
            'label' => \__('Show Period Controls', 'dashd-analytics-pro'),
            'type' => 'checkbox',
            'text' => \__('Show Year / Quarter', 'dashd-analytics-pro'),
            'default' => $defaults['show_periods'],
        ],
        'show_data_warnings' => [
            'label' => \__('Show Data Quality Warnings', 'dashd-analytics-pro'),
            'type' => 'checkbox',
            'text' => \__('Show negative / invalid data warnings', 'dashd-analytics-pro'),
            'description' => \__('Controls frontend warning badges, warning borders, tooltips, and fallback notices for problematic data.', 'dashd-analytics-pro'),
            'default' => $defaults['show_data_warnings'],
        ],
        'show_negative_values' => [
            'label' => \__('Show Negative Values', 'dashd-analytics-pro'),
            'type' => 'checkbox',
            'text' => \__('Include negative values in charts and tables', 'dashd-analytics-pro'),
            'description' => \__('When disabled, negative values are omitted from charts, tables, and exports.', 'dashd-analytics-pro'),
            'default' => $defaults['show_negative_values'],
        ],
        'last_update_format' => [
            'label' => \__('Last updated: date format', 'dashd-analytics-pro'),
            'type' => 'text',
            'attrs' => ['placeholder' => 'd F Y', 'maxlength' => 100],
            'description' => \__('WordPress format, e.g. d F Y or j M Y. Leave empty to use Settings > Display.', 'dashd-analytics-pro'),
            'source' => true,
        ],
        'last_update_month_case' => [
            'label' => \__('Month name', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => [
                \__('Use Settings > Display', 'dashd-analytics-pro') => 'inherit',
                \__('As in the page language', 'dashd-analytics-pro') => 'locale',
                \__('Lowercase (october / oct)', 'dashd-analytics-pro') => 'lowercase',
            ],
            'default' => $defaults['last_update_month_case'],
        ],
        'country_order' => [
            'label' => \__('Country Display Order', 'dashd-analytics-pro'),
            'type' => 'text',
            'description' => \__('Optional comma-separated names (e.g. Ukraine, Moldova, Georgia, Armenia).', 'dashd-analytics-pro'),
            'source' => true,
        ],
        'palette_mode' => [
            'label' => \__('Color Palette', 'dashd-analytics-pro'),
            'type' => 'select',
            'options' => array_merge([\__('Saved palette (existing elements)', 'dashd-analytics-pro') => ''], $color_presets, [\__('Custom Palette', 'dashd-analytics-pro') => 'custom']),
        ],
        'custom_color_1' => [
            'label' => '#1',
            'type' => 'color',
            'source' => true,
        ],
        'custom_color_2' => [
            'label' => '#2',
            'type' => 'color',
            'source' => true,
        ],
        'custom_color_3' => [
            'label' => '#3',
            'type' => 'color',
            'source' => true,
        ],
        'custom_color_4' => [
            'label' => '#4',
            'type' => 'color',
            'source' => true,
        ],
        'custom_color_5' => [
            'label' => '#5',
            'type' => 'color',
            'source' => true,
        ],
        'colors_custom' => [
            // Legacy fallback for backward compatibility with already saved nodes.
            'type' => 'text',
            'source' => true,
        ],
        'name' => [
            'label' => \__('Name', 'dashd-analytics-pro'),
            'description' => \__('Define a name to easily identify this element inside the builder.', 'dashd-analytics-pro'),
            'source' => true,
        ],
        'status' => [
            'label' => \__('Status', 'dashd-analytics-pro'),
            'description' => \__('Disable the element and publish it later.', 'dashd-analytics-pro'),
            'type' => 'checkbox',
            'text' => \__('Disable element', 'dashd-analytics-pro'),
            'attrs' => [
                'true-value' => 'disabled',
                'false-value' => '',
            ],
        ],
        'source' => [
            'type' => 'fields',
            'fields' => [
                '_source' => [
                    'label' => \__('Dynamic Content', 'dashd-analytics-pro'),
                    'type' => 'source-select',
                    'description' => \__('Select a content source to make its fields available for mapping. Choose between sources of the current page or query a custom source.', 'dashd-analytics-pro'),
                ],
                '_sourceArgs' => [
                    'type' => 'source-query-args',
                ],
                '_sourceField' => [
                    'label' => \__('Multiple Items Source', 'dashd-analytics-pro'),
                    'type' => 'source-field-select',
                    'description' => \__('By default, fields of related sources with single items are available for mapping. Select a related source which has multiple items to map its fields.', 'dashd-analytics-pro'),
                    'show' => 'yootheme.builder.helpers.Source.showMultipleSelectField(this.builder.path(this.node))',
                ],
                '_sourceFieldArgs' => [
                    'type' => 'source-field-args',
                ],
                '_sourceFieldDirectives' => [
                    'type' => 'source-field-directives',
                ],
                '_sourceCondition' => [
                    'type' => 'fields',
                    'fields' => [
                        '_sourceConditionProp' => [
                            'label' => \__('Display Condition', 'dashd-analytics-pro'),
                            'prop' => '_condition',
                            'type' => 'source-prop-select',
                            'description' => \__('Show or hide the item depending on the content of a field.', 'dashd-analytics-pro'),
                            'options' => [
                                [
                                    'evaluate' => 'yootheme.builder.helpers.Source.getSourceField(this.builder.path(this.node)).type.kind === \'LIST\' ? yootheme.builder.sources.conditionMultipleOptions : []',
                                ],
                            ],
                        ],
                        '_sourceConditionArgs' => [
                            'type' => 'source-prop-filters',
                            'prop' => '_condition',
                            'fields' => [
                                '_grid' => [
                                    'type' => 'grid',
                                    'width' => '1-2',
                                    'fields' => [
                                        'condition' => [
                                            'label' => \__('Condition', 'dashd-analytics-pro'),
                                            'type' => 'select',
                                            'default' => '!!',
                                            'options' => [
                                                'Is empty' => '!',
                                                'Is not empty' => '!!',
                                                'Is equal to' => '=',
                                                'Is not equal to' => '!=',
                                                'Contains' => '~=',
                                                'Does not contain' => '!~=',
                                                'Less than' => '<',
                                                'Greater than' => '>',
                                                'Starts with' => '^=',
                                                'Does not start with' => '!^=',
                                                'Ends with' => '$=',
                                                'Does not end with' => '!$=',
                                                'Matches a RegExp' => 'regex',
                                            ],
                                            'enable' => '!show_empty',
                                        ],
                                        'condition_value' => [
                                            'label' => \__('Value', 'dashd-analytics-pro'),
                                            'enable' => '!show_empty && $match(condition, \'=|<|>|regex\')',
                                        ],
                                    ],
                                ],
                                'show_empty' => [
                                    'type' => 'checkbox',
                                    'text' => \__('Show element only if dynamic content is empty', 'dashd-analytics-pro'),
                                ],
                            ],
                            'show' => 'yootheme.builder.helpers.Source.getProp(this.node, \'_condition\').name',
                        ],
                    ],
                    'show' => 'yootheme.builder.helpers.Source.getSourceField(this.builder.path(this.node))',
                ],
            ],
        ],
        'id' => [
            'label' => \__('ID', 'dashd-analytics-pro'),
            'description' => \__('Define a unique identifier for the element.', 'dashd-analytics-pro'),
            'source' => true,
        ],
        'class' => [
            'label' => \__('Classes', 'dashd-analytics-pro'),
            'description' => \__('Define one or more class names for the element. Separate multiple classes with spaces.', 'dashd-analytics-pro'),
            'source' => true,
        ],
        'attributes' => [
            'label' => \__('Attributes', 'dashd-analytics-pro'),
            'description' => \__('Define one or more attributes for the element. Separate attribute name and value by <code>=</code> character. One attribute per line.', 'dashd-analytics-pro'),
            'type' => 'editor',
            'editor' => 'code',
            'attrs' => [
                'debounce' => 500,
            ],
            'source' => true,
        ],
        'css' => [
            'label' => \__('CSS', 'dashd-analytics-pro'),
            'description' => \__('Enter your own custom CSS. The following selectors will be prefixed automatically for this element: <code>.el-element</code>', 'dashd-analytics-pro'),
            'type' => 'editor',
            'editor' => 'code',
            'mode' => 'css',
            'attrs' => [
                'debounce' => 500,
                'hints' => ['.el-element'],
            ],
            'source' => true,
        ],
        'transform' => [
            'label' => \__('Transform', 'dashd-analytics-pro'),
            'description' => \__('Transform the element into another element while keeping its content and settings. Unused content and settings are removed. Transforming into a preset only keeps the content but adopts all preset settings.', 'dashd-analytics-pro'),
            'type' => 'button',
            'text' => \__('Select Element', 'dashd-analytics-pro'),
            'event' => 'transformBuilderElement',
        ],
    ],
    'fieldset' => [
        'default' => [
            'type' => 'tabs',
            'fields' => [
                [
                    'title' => \__('Settings', 'dashd-analytics-pro'),
                    'fields' => [
                        'indicators',
                        'mode',
                        'scale',
                        'bar_orientation',
                        'bar_stacked',
                        'period_start',
                        'period_end',
                        'gated',
                        'show_view_toggle',
                        'show_scale_toggle',
                        'show_periods',
                        'show_data_warnings',
                        'show_negative_values',
                        'last_update_format',
                        'last_update_month_case',
                        'country_order',
                        'palette_mode',
                        [
                            'label' => \__('Custom Color Palette', 'dashd-analytics-pro'),
                            'name' => '_custom_palette_grid',
                            'description' => \__('Colors follow Country Display Order: #1 is the first country, #2 the second, and so on.', 'dashd-analytics-pro'),
                            'type' => 'grid',
                            'width' => '1-5',
                            'show' => 'palette_mode == \'custom\'',
                            'fields' => ['custom_color_1', 'custom_color_2', 'custom_color_3', 'custom_color_4', 'custom_color_5'],
                        ],
                    ],
                ],
                [
                    'title' => \__('Advanced', 'dashd-analytics-pro'),
                    'fields' => ['name', 'status', 'source', 'id', 'class', 'attributes', 'css', 'transform'],
                ],
            ],
        ],
    ],
];
