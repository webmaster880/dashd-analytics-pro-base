<?php
/** Exercise actual Elementor, Gutenberg and YOOtheme entrypoints without WordPress or a database. */
namespace Elementor {
    class Widget_Base {
        public $settings = [];
        public $controls = [];
        public function get_settings_for_display() { return $this->settings; }
        public function add_control($name, $control) { $this->controls[$name] = $control; }
        public function start_controls_section(...$args) {}
        public function end_controls_section() {}
        public function output() { ob_start(); $this->render(); return ob_get_clean(); }
        public function controls() { $this->register_controls(); return $this->controls; }
    }
    class Controls_Manager {
        const TAB_CONTENT='content', SELECT='select', SELECT2='select2', SWITCHER='switcher', TEXT='text';
    }
}
namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    define('ABSPATH', __DIR__ . '/');
    $hooks=[]; $block=[];
    function add_action($name,$callback,...$args) { $GLOBALS['hooks'][$name][]=$callback; }
    function register_block_type($name,$args) { $GLOBALS['block']=$args; }
    function __($value,...$args) { return $value; }
    function sanitize_text_field($value) { return strip_tags($value); }
    function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/','',strtolower($value)); }
    function dashd_integration_get_source_options() { return ['table1'=>'Financial']; }
    function dashd_integration_get_indicator_options() { return ['table1:1'=>'Indicator']; }
    function dashd_integration_get_period_options() { return ['2026-Q1'=>'Q1 2026']; }
    function do_shortcode($value) { return $value; }
    function dashd_render_front_widget($attributes) { return $attributes; }
    require dirname(__DIR__).'/includes/chart-configuration.php';
    require dirname(__DIR__).'/includes/integrations/elementor.php';
    require dirname(__DIR__).'/includes/integrations/gutenberg.php';
    require dirname(__DIR__).'/includes/integrations/dashd_widget/render-helpers.php';
    $manager=new class { public $widget; public function register($widget) { $this->widget=$widget; } };
    foreach($hooks['elementor/widgets/register'] as $callback) $callback($manager);
    foreach($hooks['init'] as $callback) $callback();
    $checks=0;
    $expect=static function($ok,$label) use (&$checks) { if(!$ok) throw new \RuntimeException($label);$checks++; };
    $settings=array_replace(DashD_Chart_Configuration::defaults(),['indicators'=>['table1:1'],'palette_mode'=>'custom','colors'=>'1234, #ABCDEF','custom_colors'=>'1234, #ABCDEF','colors_custom'=>'1234, #ABCDEF','show_periods'=>'false']);
    $manager->widget->settings=$settings;
    $elementor=$manager->widget->output();
    $yootheme=dashd_yootheme_render_widget_output($settings);
    $gutenberg=$block['render_callback']($settings);
    foreach (['colors'=>'#1234, #ABCDEF','show_periods'=>'false','indicators'=>'table1:1','palette_mode'=>'custom'] as $key=>$value) {
        $expect(str_contains($elementor,$key.'="'.$value.'"'), 'Elementor output: '.$key);
        $expect(str_contains($yootheme,$key.'="'.$value.'"'), 'YOOtheme output: '.$key);
        $expect($gutenberg[$key]===$value,'Gutenberg output: '.$key);
    }
    $controls=$manager->widget->controls();
    foreach (DashD_Chart_Configuration::defaults() as $key=>$default) {
        if(isset($controls[$key]['default']) && $key!=='table') $expect($controls[$key]['default']===$default,'Elementor control default: '.$key);
        if($key!=='indicators') $expect($block['attributes'][$key]['default']===$default,'Gutenberg default: '.$key);
    }
    $definition=require dirname(__DIR__).'/includes/integrations/dashd_widget/element.php';
    $expect($definition['defaults']['show_periods']===true,'YOOtheme checkbox schema remains boolean');
    $expect($definition['defaults']['palette_mode']==='','YOOtheme saved palette sentinel');
    $expect($definition['defaults']['indicators']===[],'YOOtheme multiple-selection schema');
    $expect(isset($definition['fields']['css'],$definition['fields']['transform']),'YOOtheme advanced controls intact');
    $picker_output=dashd_yootheme_render_widget_output([
        'palette_mode'=>'custom', 'custom_color_1'=>'rgba(17, 34, 51, 0.27)', 'custom_color_2'=>'#ABCDEF',
    ]);
    $expect(str_contains($picker_output,'colors="#11223345, #ABCDEF"'),'YOOtheme native alpha picker reaches shortcode without shifting countries');
    echo "OK: $checks actual builder adapter checks passed.\n";
}
