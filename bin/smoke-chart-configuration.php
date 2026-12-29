<?php
/** Database-free behavior checks for the chart configuration interface and real builder adapters. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/includes/chart-configuration.php';
$checks = 0;
function chart_expect($actual, $expected, $label) {
    $GLOBALS['checks']++;
    if ($actual !== $expected) throw new RuntimeException($label . ': ' . var_export($actual, true));
}
$defaults = DashD_Chart_Configuration::defaults();
foreach (['elementor','gutenberg','yootheme'] as $adapter) {
    $input = array_replace($defaults, [
        'indicators'=>['table1:1','table2:2','table1:1'], 'gated'=>true, 'show_periods'=>false,
        'bar_stacked'=>'false', 'bar_orientation'=>'vertical', 'country_order'=>'Ukraine;Moldova;Ukraine',
        'period_start'=>'Q1 2025', 'period_end'=>'2026q2', 'palette_mode'=>'custom',
        'colors'=>'1234, #112233, bad-value, #12345678', 'custom_colors'=>'#1234,#112233,#12345678',
        'colors_custom'=>'#1234,#112233,#12345678',
    ]);
    $normalized = DashD_Chart_Configuration::from_builder($input, $adapter);
    foreach (['indicators'=>'table1:1,table2:2','gated'=>'true','show_periods'=>'false','bar_stacked'=>'false',
        'bar_orientation'=>'vertical','period_start'=>'2025-Q1','period_end'=>'2026-Q2',
        'country_order'=>'Ukraine, Moldova','palette_mode'=>'custom','colors'=>'#1234, #112233, #12345678'] as $key=>$expected) {
        chart_expect($normalized[$key],$expected,"$adapter: $key");
    }
    chart_expect(DashD_Chart_Configuration::normalize($normalized),$normalized,"$adapter: idempotent normalization");
}
chart_expect(DashD_Chart_Configuration::normalize([]),$defaults,'Default normalization');
foreach ([true,'true','1','yes','on'] as $value) chart_expect(DashD_Chart_Configuration::normalize(['show_periods'=>$value])['show_periods'],'true','Boolean on');
foreach ([false,'false','0','no','off'] as $value) chart_expect(DashD_Chart_Configuration::normalize(['show_periods'=>$value])['show_periods'],'false','Boolean off');
$elementor = DashD_Chart_Configuration::from_builder(['show_view_toggle'=>'','bar_stacked'=>''], 'elementor');
chart_expect($elementor['show_view_toggle'],'false','Elementor empty switch stays off');
chart_expect($elementor['bar_stacked'],'false','Elementor empty stacked stays off');
chart_expect($elementor['show_negative_values'],'true','Elementor missing newer switch inherits old behavior');
chart_expect($elementor['show_periods'],'false','Elementor missing old switch preserves behavior');
$yoo = DashD_Chart_Configuration::from_builder(['custom_color_1'=>'#010203','custom_color_2'=>'#ABC','colors_custom'=>'#F00'], 'yootheme');
chart_expect($yoo['colors'],'#010203, #ABC','YOOtheme saved pickers retain precedence');
chart_expect($yoo['palette_mode'],'legacy','YOOtheme old elements keep legacy mode');
foreach (['rgba(17, 34, 51, 0.27)'=>'#11223345', 'rgb(17, 34, 51)'=>'#112233',
    'rgba(0, 255, 128, 0)'=>'#00FF8000', 'rgba(0, 255, 128, 1)'=>'#00FF80FF'] as $picker=>$hex) {
    chart_expect(DashD_Chart_Configuration::from_builder([
        'palette_mode'=>'custom', 'custom_color_1'=>$picker, 'custom_color_2'=>'#ABCDEF',
    ], 'yootheme')['colors'], $hex . ', #ABCDEF', 'YOOtheme picker color keeps country position');
}
foreach (['rgba(256, 255, 128, 1)', 'rgba(0, 0, 0, 1.1)', 'rgb(-1, 255, 0)', 'rgba(0,255,0,NaN)', 'var(--color)'] as $picker) {
    chart_expect(DashD_Chart_Configuration::from_builder([
        'palette_mode'=>'custom', 'custom_color_1'=>$picker, 'custom_color_2'=>'#ABCDEF',
    ], 'yootheme')['colors'], '#ABCDEF', 'YOOtheme rejects malformed picker color');
}
chart_expect(DashD_Chart_Configuration::from_builder(['palette_mode'=>' custom ','custom_color_1'=>'#ABCDEF'], 'yootheme')['palette_mode'],'custom','YOOtheme trims stored palette selection');
chart_expect(DashD_Chart_Configuration::from_builder(['palette_mode'=>'  ','colors_custom'=>'#ABCDEF'], 'yootheme')['colors'],'#ABCDEF','YOOtheme blank selection keeps saved colors');
chart_expect(DashD_Chart_Configuration::from_builder(['palette_mode'=>'#03045E, #0077B6','custom_color_1'=>'#FF0000'], 'yootheme')['colors'],'#03045E, #0077B6','YOOtheme raw preset ignores stale pickers');
chart_expect(DashD_Chart_Configuration::from_builder(['colors_custom'=>'#ABCDEF'], 'yootheme')['colors'],'#ABCDEF','YOOtheme legacy text colors');
chart_expect(DashD_Chart_Configuration::from_builder(['gated'=>'false'], 'yootheme')['gated'],'true','Historical YOOtheme checkbox string truthiness retained');
chart_expect(DashD_Chart_Configuration::from_builder(['table'=>''], 'yootheme')['table'],'table1','YOOtheme empty source fallback');
chart_expect(DashD_Chart_Configuration::from_builder(['table'=>''], 'gutenberg')['table'],'','Gutenberg empty source can resolve from indicators');
chart_expect(DashD_Chart_Configuration::from_builder(['palette_mode'=>'custom','custom_colors'=>'#123456','colors'=>'#ABCDEF'], 'gutenberg')['colors'],'#123456','Gutenberg custom overrides saved colors');
foreach (['elementor','gutenberg'] as $adapter) {
    chart_expect(DashD_Chart_Configuration::from_builder(['palette_mode'=>'professional_blue','colors'=>'#FF0000'],$adapter)['colors'], DashD_Chart_Configuration::presets()['professional_blue'], "$adapter: named preset");
}
$invalid = DashD_Chart_Configuration::normalize(['mode'=>[],'colors'=>[],'indicators'=>[[], 'bad','0','TABLE1:01'],'country_order'=>[],'period_start'=>[],'show_periods'=>[]]);
chart_expect($invalid['mode'],'bar','Reject malformed enum');
chart_expect($invalid['indicators'],'table1:1','Indicator filtering and deduplication');
chart_expect($invalid['colors'],$defaults['colors'],'Invalid palette fallback');
chart_expect($invalid['period_start'],'','Malformed period');
$format = 'Y-m-d\\TH:i [F] "quoted" & <unsafe>';
$sc = DashD_Chart_Configuration::shortcode(DashD_Chart_Configuration::normalize(['last_update_format'=>$format]));
preg_match('/last_update_format="([^"]*)"/', $sc, $m);
chart_expect(html_entity_decode($m[1], ENT_QUOTES|ENT_HTML5, 'UTF-8'),$format,'Shortcode transport is lossless');
chart_expect(str_contains($m[1],'&#91;'),true,'Shortcode brackets escaped');
chart_expect(str_contains($m[1],'&#92;'),true,'Shortcode backslash escaped');
echo "OK: $checks chart configuration checks passed.\n";
