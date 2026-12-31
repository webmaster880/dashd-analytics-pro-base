<?php
/** wp --skip-plugins --skip-themes eval-file; session-only analytical fixtures. */
if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI) exit;
if (function_exists('dashd_api_is_allowed_source')) WP_CLI::error('Run with --skip-plugins --skip-themes.');
require dirname(__DIR__) . '/includes/network-storage.php';
require dirname(__DIR__) . '/includes/date-format.php';
require dirname(__DIR__) . '/includes/analytics-api.php';
require dirname(__DIR__) . '/includes/services/class-dashd-api-read-service.php';
require dirname(__DIR__) . '/includes/admin-ui.php';
require dirname(__DIR__) . '/includes/admin-settings.php';
function dashd_normalize_source_key($source, $fallback = '') { return sanitize_key($source) ?: $fallback; }
function dashd_clear_all_caches() { dashd_update_data_option('dashd_cache_ver', wp_generate_uuid4()); }

global $wpdb;
$prefix = $wpdb->prefix;
$wpdb->prefix = 'dashd_pub_smoke_' . bin2hex(random_bytes(6)) . '_';
$tables = [];
$cached = [];
$checks = 0;
$policy = [];
$revision = 'fixture';
$user = get_current_user_id();
$expect = static function ($ok, $label) use (&$checks) { if (!$ok) throw new RuntimeException($label); $checks++; };
add_filter('pre_site_option_dashd_network_storage', static function () { return []; });
add_filter('pre_option_dashd_public_sources', static function () use (&$policy) { return $policy; });
add_filter('pre_update_option_dashd_public_sources', static function ($value, $old) use (&$policy) { $policy = $value; return $old; }, 10, 2);
add_filter('pre_option_dashd_cache_ver', static function () use (&$revision) { return $revision; });
add_filter('pre_update_option_dashd_cache_ver', static function ($value, $old) use (&$revision) { $revision = $value; return $old; }, 10, 2);
add_action('setted_transient', static function ($key) use (&$cached) { $cached[$key] = true; });
add_action('set_transient', static function ($key) use (&$cached) { $cached[$key] = true; });
$query = ['key' => 'table1', 'indicators' => 'table1:1', 'year' => 2026, 'q' => 'Q1', 'last_update_format' => 'Y-m-d'];
$methods = ['get_modern_data', 'get_periods_split'];
$denied = static function ($result, $status) { return is_wp_error($result) && ($result->get_error_data()['status'] ?? 0) === $status; };
try {
    foreach ([
        'settings' => "id int PRIMARY KEY, source_key varchar(32), source_label varchar(100) DEFAULT 'Fixture', source_url varchar(255) DEFAULT 'https://example.test/source.csv', source_type varchar(20) DEFAULT 'csv', api_method varchar(10) DEFAULT 'GET', api_headers text",
        'indicators' => 'id int PRIMARY KEY, name_en varchar(100), sort_order int DEFAULT 0',
        'countries' => 'id int PRIMARY KEY, name_en varchar(100), flag_url varchar(255), sort_order int DEFAULT 0',
        'data_records' => 'id int AUTO_INCREMENT PRIMARY KEY, source_key varchar(32), indicator_id int, country_id int, data_year int, data_quarter varchar(2), val double, record_date datetime',
    ] as $suffix => $columns) {
        $table = $wpdb->prefix . 'dashd_' . $suffix;
        if ($wpdb->query("CREATE TEMPORARY TABLE {$table} ({$columns})") === false) throw new RuntimeException($wpdb->last_error);
        $tables[] = $table;
    }
    foreach ([1=>'table1', 2=>'table2'] as $id=>$source) $wpdb->insert(dashd_table('settings'), ['id'=>$id, 'source_key'=>$source]);
    $wpdb->insert(dashd_table('indicators'), ['id'=>1,'name_en'=>'Indicator']);
    $wpdb->insert(dashd_table('countries'), ['id'=>1,'name_en'=>'Country','flag_url'=>'']);
    foreach (['table1','table2','orphan'] as $source) $wpdb->insert(dashd_table('data_records'), ['source_key'=>$source,'indicator_id'=>1,'country_id'=>1,'data_year'=>2026,'data_quarter'=>'Q1','val'=>10,'record_date'=>'2026-01-02 12:00:00']);
    wp_set_current_user(0);
    foreach ($methods as $method) {
        $expect($denied(DashD_Api_Read_Service::$method($query),403), "$method: default deny");
        $expect($denied(DashD_Api_Read_Service::$method(array_merge($query,['key'=>'orphan','indicators'=>''])),403), "$method: orphan denied");
    }
    $policy = ['table1'=>1];
    foreach ($methods as $method) {
        $result=DashD_Api_Read_Service::$method($query);
        $expect(!is_wp_error($result), "$method: published control");
        $expect(!is_wp_error(DashD_Api_Read_Service::$method($query)), "$method: cached control");
        foreach (['table1:1,table2:1',['table1:1','table2:1'],'table2:1'] as $selection) {
            $expect($denied(DashD_Api_Read_Service::$method(array_merge($query,['indicators'=>$selection])),403), "$method: mixed/private denied");
        }
        foreach (['bad', 'table1:0', ['table1:1',[]], implode(',',range(1,41))] as $selection) {
            $expect($denied(DashD_Api_Read_Service::$method(array_merge($query,['indicators'=>$selection])),400), "$method: malformed rejected");
        }
        $expect(!is_wp_error(DashD_Api_Read_Service::$method(array_merge($query,['indicators'=>'1']))), "$method: numeric selection uses authorized key");
    }
    $policy=[]; // Do not change revision: cached success must still be denied.
    foreach ($methods as $method) $expect($denied(DashD_Api_Read_Service::$method($query),403), "$method: revoke before warm cache");
    $policy=['table1'=>1,'orphan'=>999];
    $expect(!dashd_api_is_allowed_source('orphan'), 'Orphan grant denied');
    $wpdb->update(dashd_table('settings'),['id'=>3],['id'=>1]);
    foreach ($methods as $method) $expect($denied(DashD_Api_Read_Service::$method($query),403), "$method: recreated source denied");
    $policy=[];
    $admin=get_user_by('login',get_super_admins()[0] ?? '');
    if (!$admin) throw new RuntimeException('Super administrator required.');
    wp_set_current_user($admin->ID);
    $nonce=dashd_source_preview_nonce();
    $expect($nonce !== '', 'Manager gets preview nonce');
    foreach ($methods as $method) {
        $expect($denied(DashD_Api_Read_Service::$method(array_merge($query,['source_preview_nonce'=>'bad'])),403), "$method: invalid nonce denied");
        $expect(!is_wp_error(DashD_Api_Read_Service::$method(array_merge($query,['source_preview_nonce'=>$nonce,'indicators'=>'table1:1,table2:1']))), "$method: private manager preview");
    }
    $before=$revision;
    $expect(dashd_set_source_publication('table1',true) === true, 'Manager publishes');
    $expect($revision !== $before && dashd_api_is_allowed_source('table1'), 'Publication invalidates cache');
    $expect(dashd_set_source_publication('table1',false) === true && !dashd_api_is_allowed_source('table1'), 'Manager revokes');
    wp_set_current_user(0);
    foreach ($methods as $method) $expect($denied(DashD_Api_Read_Service::$method(array_merge($query,['source_preview_nonce'=>$nonce])),403), "$method: leaked nonce/preview cache denied to guest");
    $expect(is_wp_error(dashd_set_source_publication('table1',true)), 'Guest cannot publish');
    wp_set_current_user($admin->ID);
    $wpdb->insert(dashd_table('settings'), ['id'=>4,'source_key'=>'123']);
    $expect(dashd_set_source_publication('123',true) === true && dashd_api_is_allowed_source('123'), 'Numeric source key can be published');
    $bulk = dashd_set_sources_publication(['table1', 'table2', 'unknown']);
    $expect(is_array($bulk) && $bulk['public'] === ['table1', 'table2'] && in_array('123', $bulk['private'], true), 'Bulk visibility updates selected sources');
    $expect(dashd_api_is_allowed_source('table1') && dashd_api_is_allowed_source('table2') && !dashd_api_is_allowed_source('123'), 'Bulk visibility applies grants accurately');
    $bulk_none = dashd_set_sources_publication([]);
    $expect(is_array($bulk_none) && empty($bulk_none['public']) && count($bulk_none['private']) === 3, 'Bulk unpublish sets all sources private');
    wp_set_current_user(0);
    $expect(is_wp_error(dashd_set_sources_publication(['table1'])), 'Guest cannot bulk update visibility');
    wp_set_current_user($admin->ID);
    ob_start();
    try {
        dashd_render_sources_tab($wpdb->get_results('SELECT * FROM '.dashd_table('settings')));
        $html=ob_get_contents();
        $expect(substr_count($html, '>Save visibility</button>') === 1, 'Single bulk Save visibility button renders in sources tab');
        $expect(strpos($html,'dashd-sources-visibility-form') !== false, 'Bulk visibility form renders in sources tab');
        $expect(strpos($html,'All data sources are currently private.') !== false, 'Private warning renders when all sources are private');
    } finally { ob_end_clean(); }
    WP_CLI::success("{$checks} publication checks passed.");
} finally {
    foreach (array_keys($cached) as $key) delete_transient($key);
    foreach ($tables as $table) $wpdb->query("DROP TEMPORARY TABLE IF EXISTS {$table}");
    $wpdb->prefix=$prefix;
    wp_set_current_user($user);
}
