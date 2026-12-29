<?php
/** wp --skip-plugins --skip-themes eval-file; only session-local temporary tables. */
if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI) exit;
if (class_exists('DashD_Api_Read_Service')) WP_CLI::error('Run with --skip-plugins --skip-themes.');
function dashd_api_is_allowed_source($source) { return in_array($source, ['table1', 'table2'], true); }
function dashd_api_public_rate_limit_check($bucket) { return true; }
function dashd_api_public_cache_key($bucket, array $args = []) { return ''; }
require dirname(__DIR__) . '/includes/date-format.php';
require dirname(__DIR__) . '/includes/network-storage.php';
require dirname(__DIR__) . '/includes/services/class-dashd-api-read-service.php';
add_filter('pre_site_option_dashd_network_storage', static fn() => []);

global $wpdb;
$original_prefix = $wpdb->prefix;
$prefix = 'dashd_period_smoke_' . bin2hex(random_bytes(6)) . '_';
$tables = [];
$checks = 0;
$expect = static function ($actual, $expected, $label) use (&$checks) {
    $checks++;
    if ($actual !== $expected) throw new RuntimeException($label . ': ' . var_export($actual, true));
};
$read = static function (array $query = [], $method = 'get_modern_data') {
    $result = DashD_Api_Read_Service::$method(array_replace([
        'key'=>'table1', 'indicators'=>'table1:1', 'lang'=>'en', 'last_update_format'=>'Y-m-d',
    ], $query));
    if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
    return $result;
};
try {
    foreach ([
        'indicators'=>'id int PRIMARY KEY, name_en varchar(100), sort_order int DEFAULT 0',
        'countries'=>'id int PRIMARY KEY, name_en varchar(100), flag_url varchar(255), sort_order int DEFAULT 0',
        'data_records'=>'id int AUTO_INCREMENT PRIMARY KEY, source_key varchar(32), indicator_id int, country_id int, data_year int, data_quarter varchar(2), val decimal(20,4), record_date datetime',
    ] as $suffix=>$definition) {
        $table = $prefix . 'dashd_' . $suffix;
        if ($wpdb->query("CREATE TEMPORARY TABLE {$table} ({$definition})") === false) throw new RuntimeException($wpdb->last_error);
        $tables[] = $table;
    }
    $wpdb->prefix = $prefix;
    foreach ([1=>'Funds', 2=>'Jobs', 3=>'Unselected'] as $id=>$name) $wpdb->insert(dashd_table('indicators'), ['id'=>$id,'name_en'=>$name]);
    foreach ([1=>'Ukraine', 2=>'Georgia'] as $id=>$name) $wpdb->insert(dashd_table('countries'), ['id'=>$id,'name_en'=>$name,'flag_url'=>'']);
    foreach ([
        ['table1',1,1,2024,'Q4',100],
        ['table1',1,1,2025,'Q1',10], ['table1',1,1,2025,'Q2',0],
        ['table1',1,1,2025,'Q3',-3], ['table1',1,1,2025,'Q4',8],
        ['table1',1,2,2025,'Q4',20],
        ['table1',1,1,2026,'Q1',-4], ['table1',1,2,2026,'Q1',0], ['table1',1,1,2026,'Q3',7],
        ['table2',2,1,2025,'Q4',200], ['table2',2,1,2026,'Q2',2],
        ['table2',1,1,2025,'Q4',999], ['table1',3,1,2026,'Q4',500],
    ] as $row) {
        $values = array_combine(['source_key','indicator_id','country_id','data_year','data_quarter','val'], $row);
        $values['record_date'] = '2026-10-01 12:00:00';
        if (!$wpdb->insert(dashd_table('data_records'), $values)) throw new RuntimeException($wpdb->last_error);
    }
    $all = $read(['all'=>'true']);
    $expect($all['periods'], ['2024','2025','Q1 2026','Q3 2026'], 'Annual and incomplete-year labels');
    $expect(array_column($all['periods_meta'], 'type'), ['annual','annual','quarter','quarter'], 'Metadata contract');
    $expect($all['indicators']['Funds']['Ukraine'], [100.0,15.0,-4.0,7.0], 'Annual sums retain zero and negative quarters');
    $expect($all['indicators']['Funds']['Georgia'], [0,20.0,0.0,0], 'Country gaps retain existing zero-fill semantics');
    $annual = $read(['year'=>2025,'q'=>'Q4']);
    $expect($annual['indicators']['Funds']['Ukraine'], 15.0, 'Selected annual value matches history');
    $expect($annual['indicators']['Funds']['Georgia'], 20.0, 'Country with only Q4 remains annual');
    $expect($annual['previous']['Funds']['Ukraine'], 100.0, 'Previous-year annual selection');
    $expect($read(['year'=>2024,'q'=>'Q4'])['indicators']['Funds']['Ukraine'], 100.0, 'Q4-only annual is not multiplied');
    $latest = $read();
    $expect([$latest['year'],$latest['quarter']], [2026,'Q3'], 'Default latest is selected-indicator scoped');
    $expect($latest['indicators']['Funds']['Ukraine'], 7.0, 'Latest quarter is not cumulative');
    $expect($read(['year'=>2026,'q'=>'Q1'])['indicators']['Funds']['Ukraine'], -4.0, 'Negative quarter remains signed');
    $expect($read(['year'=>2025,'q'=>'Q2'])['indicators']['Funds']['Ukraine'], 0.0, 'Zero quarter is present');
    $expect($read(['year'=>2026,'q'=>'Q4'])['indicators'], [], 'Absent requested Q4 stays empty');
    $controls = $read([], 'get_periods_split');
    $expect($controls['latest'], ['year'=>'2026','quarter'=>'Q3'], 'Controls and values agree on latest');
    $expect($controls['year_quarters'], [2026=>['Q3','Q1'],2025=>['Q4'],2024=>['Q4']], 'Annual controls collapse to Q4');
    $expect($controls['quarters'], ['Q4','Q3','Q2','Q1'], 'Existing API quarters order');
    $expect($controls['period_model'], 'annual_q4_or_quarters', 'Existing API model name');
    $range = ['all'=>'true','period_start'=>'2025-Q2','period_end'=>'2025-Q4'];
    $window = $read($range);
    $expect($window['periods'], ['2025'], 'Range with Q4 remains annual');
    $expect($window['indicators']['Funds']['Ukraine'], [5.0], 'Only quarters within range are summed');
    $expect($read(array_replace($range,['year'=>2025,'q'=>'Q4','all'=>'false']))['indicators']['Funds']['Ukraine'], 5.0, 'Selected annual honors same range');
    $expect($read(array_replace($range,['period_start'=>'2025-Q4','period_end'=>'2025-Q2'])), $window, 'Reversed range equivalence');
    $partial = $read(['all'=>'true','period_start'=>'2025-Q1','period_end'=>'2025-Q3']);
    $expect($partial['periods'], ['Q1 2025','Q2 2025','Q3 2025'], 'Range excluding Q4 shows quarters');
    $expect($partial['indicators']['Funds']['Ukraine'], [10.0,0.0,-3.0], 'Partial range does not invent annual total');
    $mixed = $read(['all'=>'true','indicators'=>'table1:1,table2:2']);
    $expect($mixed['periods'], ['2024','2025','Q1 2026','Q2 2026','Q3 2026'], 'Mixed sources share scoped display periods');
    $expect($mixed['indicators']['Jobs']['Ukraine'], [0,200.0,0,2.0,0], 'Second indicator does not leak first-source values');
    $jobs = $read(['key'=>'table2','indicators'=>'table2:2']);
    $expect([$jobs['year'],$jobs['quarter']], [2026,'Q2'], 'Other source resolves own latest quarter');
    $mixed_controls = $read(['indicators'=>'table1:1,table2:2'], 'get_periods_split');
    $expect($mixed_controls['year_quarters'][2026], ['Q3','Q2','Q1'], 'Mixed controls use same scoped quarter union');
    $empty_range = ['all'=>'true','period_start'=>'2028-Q1'];
    $expect($read($empty_range)['periods'], [], 'No data in selected range');
    $expect($read($empty_range,'get_periods_split')['latest'], ['year'=>null,'quarter'=>null], 'Empty latest has no fabricated period');
    $expect($read(['all'=>'true','period_start'=>'2025-Q4'])['last_updated_at'], '2026-10-01 12:00:00', 'Record update date contract unchanged');
    echo "OK: $checks period API checks passed using temporary tables.\n";
} finally {
    $wpdb->prefix = $original_prefix;
    foreach ($tables as $table) $wpdb->query("DROP TEMPORARY TABLE IF EXISTS {$table}");
}
