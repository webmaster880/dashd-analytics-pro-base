<?php
/**
 * Isolated XLS-03 Preview & Stale Revision smoke tests on session-local temporary tables.
 *
 * Works in TWO modes:
 * 1) Standalone CLI: php bin/smoke-excel-preview.php (uses in-memory SQLite temporary tables)
 * 2) WP-CLI on MySQL: wp --skip-plugins --skip-themes eval-file bin/smoke-excel-preview.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

require_once __DIR__ . '/../includes/services/class-dashd-xlsx-reader.php';
require_once __DIR__ . '/../includes/services/class-dashd-excel-validator.php';
require_once __DIR__ . '/../includes/services/class-dashd-excel-preview-service.php';

$is_wp_cli = (defined('WP_CLI') && WP_CLI && isset($GLOBALS['wpdb']));

/**
 * Lightweight PDO SQLite $wpdb shim for standalone CLI execution (real SQL, real TEMP tables).
 */
if (!$is_wp_cli) {
    final class DashD_SQLite_Test_Wpdb {
        public $prefix = 'test_';
        public $last_error = '';
        /** @var PDO */
        private $pdo;

        public function __construct() {
            $this->pdo = new PDO('sqlite::memory:');
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }

        public function query($sql) {
            try {
                return $this->pdo->exec($sql);
            } catch (Throwable $e) {
                $this->last_error = $e->getMessage();
                return false;
            }
        }

        public function prepare($query, ...$args) {
            if (count($args) === 1 && is_array($args[0])) {
                $args = $args[0];
            }
            $idx = 0;
            return preg_replace_callback('/%(?:s|d|f)/', function ($m) use (&$idx, $args) {
                $val = $args[$idx++] ?? '';
                if ($m[0] === '%d') {
                    return (string) (int) $val;
                }
                if ($m[0] === '%f') {
                    return sprintf('%.6F', (float) $val);
                }
                return $this->pdo->quote((string) $val);
            }, $query);
        }

        public function get_results($sql, $output = ARRAY_A) {
            $stmt = $this->pdo->query($sql);
            return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        }

        public function insert($table, array $data) {
            $cols = array_keys($data);
            $placeholders = array_fill(0, count($cols), '?');
            $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $placeholders) . ')';
            $stmt = $this->pdo->prepare($sql);
            return $stmt->execute(array_values($data));
        }

        public function update($table, array $data, array $where) {
            $sets = [];
            $vals = [];
            foreach ($data as $k => $v) {
                $sets[] = "{$k} = ?";
                $vals[] = $v;
            }
            $conds = [];
            foreach ($where as $k => $v) {
                $conds[] = "{$k} = ?";
                $vals[] = $v;
            }
            $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $conds);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($vals);
            return $stmt->rowCount();
        }
    }

    $wpdb = new DashD_SQLite_Test_Wpdb();
} else {
    require_once dirname(__DIR__) . '/includes/network-storage.php';
    add_filter('pre_site_option_dashd_network_storage', static fn() => []);
    global $wpdb;
}

$original_prefix = $wpdb->prefix;
$prefix = 'dashd_xls3_' . bin2hex(random_bytes(5)) . '_';
$tables = [];
$passed = 0;
$failed = 0;

$expect = static function ($cond, $label) use (&$passed, &$failed) {
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
};

$make_validation_report = static function ($year, $quarter, array $cumulatives_by_ind) {
    $records = [];
    $sources = [
        'EBRD Funds Committed (EUR)' => 'table1',
        'Investment Incentives Paid (EUR)' => 'table1',
        'MSMEs Supported' => 'table2',
        'Projects Supported' => 'table2',
        'Jobs Sustained (FTE)' => 'table2',
        'Energy Savings (GJ/year)' => 'table3',
        'CO₂ Emissions Avoided (tCO₂/year)' => 'table3',
    ];
    $row_num = 5;
    foreach ($cumulatives_by_ind as $ind_name => $by_country) {
        foreach ($by_country as $cty => $val) {
            $records[] = [
                'source_key' => $sources[$ind_name],
                'indicator_name' => $ind_name,
                'excel_label' => $ind_name,
                'country_name' => $cty,
                'cumulative_value' => (float) $val,
                'is_zero' => ((float) $val == 0.0),
                'from_formula' => false,
                'sheet' => 'Лист1',
                'row' => $row_num,
                'cell_ref' => 'B' . $row_num,
            ];
        }
        $row_num++;
    }
    return [
        'valid' => true,
        'meta' => [
            'sheet_name' => 'Лист1',
            'data_year' => (int) $year,
            'data_quarter' => strtoupper($quarter),
            'period_label' => strtoupper($quarter) . ' ' . (int) $year,
        ],
        'errors' => [],
        'warnings' => [],
        'records' => $records,
        'ignored_rows' => [],
        'unknown_rows' => [],
        'mapped_countries' => ['Armenia', 'Georgia', 'Moldova', 'Ukraine'],
        'ignored_countries' => ['Azerbaijan'],
    ];
};

try {
    $auto = $is_wp_cli ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $schema = [
        'settings' => "id {$auto}, source_key VARCHAR(50), source_label VARCHAR(255)",
        'countries' => "id {$auto}, name_en VARCHAR(100)",
        'indicators' => "id {$auto}, name_en VARCHAR(150), is_calculated INT DEFAULT 0, formula VARCHAR(255) DEFAULT ''",
        'data_records' => "id {$auto}, source_key VARCHAR(50), indicator_id INT, country_id INT, data_year INT, data_quarter VARCHAR(10), val DOUBLE, record_date VARCHAR(32)",
    ];
    foreach ($schema as $suffix => $cols) {
        $t = $prefix . 'dashd_' . $suffix;
        $sql = $is_wp_cli
            ? "CREATE TEMPORARY TABLE {$t} ({$cols})"
            : "CREATE TEMP TABLE {$t} ({$cols})";
        if ($wpdb->query($sql) === false) {
            throw new RuntimeException("Failed creating {$t}: " . $wpdb->last_error);
        }
        $tables[] = $t;
    }
    $wpdb->prefix = $prefix;

    $tbl = static function ($suffix) use ($wpdb) {
        return $wpdb->prefix . 'dashd_' . $suffix;
    };

    // Seed sources, 4 countries, 7 indicators.
    foreach ([
        ['table1', 'Financial Indicators'],
        ['table2', 'Number Indicators'],
        ['table3', 'Quantitative indicators'],
    ] as $s) {
        $wpdb->insert($tbl('settings'), ['source_key' => $s[0], 'source_label' => $s[1]]);
    }
    foreach ([1 => 'Armenia', 2 => 'Georgia', 3 => 'Moldova', 4 => 'Ukraine'] as $id => $name) {
        $wpdb->insert($tbl('countries'), ['id' => $id, 'name_en' => $name]);
    }
    $inds = [
        1 => 'EBRD Funds Committed (EUR)',
        2 => 'Investment Incentives Paid (EUR)',
        3 => 'MSMEs Supported',
        4 => 'Projects Supported',
        5 => 'Jobs Sustained (FTE)',
        6 => 'Energy Savings (GJ/year)',
        7 => 'CO₂ Emissions Avoided (tCO₂/year)',
    ];
    foreach ($inds as $id => $name) {
        $wpdb->insert($tbl('indicators'), ['id' => $id, 'name_en' => $name, 'is_calculated' => 0, 'formula' => '']);
    }

    // Seed 2025 Q4 + 2026 Q1 realistic deltas (matching Stage DB!).
    $seed_rows = [
        // Committed (table1, ind 1)
        ['table1', 1, 1, 2025, 'Q4', 68862835.0, '2026-03-24 00:00:00'],
        ['table1', 1, 2, 2025, 'Q4', 248368752.04, '2026-03-24 00:00:00'],
        ['table1', 1, 3, 2025, 'Q4', 200000000.0, '2026-03-24 00:00:00'],
        ['table1', 1, 4, 2025, 'Q4', 796428175.0, '2026-03-24 00:00:00'],
        ['table1', 1, 1, 2026, 'Q1', 12000000.0, '2026-05-01 10:00:00'],
        ['table1', 1, 2, 2026, 'Q1', -7951062.22, '2026-05-01 10:00:00'],
        ['table1', 1, 3, 2026, 'Q1', 2500000.0, '2026-05-01 10:00:00'],
        ['table1', 1, 4, 2026, 'Q1', 92211825.0, '2026-05-01 10:00:00'],
        // Jobs (table2, ind 5)
        ['table2', 5, 1, 2025, 'Q4', 11557.0, '2026-03-24 00:00:00'],
        ['table2', 5, 2, 2025, 'Q4', 26949.0, '2026-03-24 00:00:00'],
        ['table2', 5, 3, 2025, 'Q4', 20219.0, '2026-03-24 00:00:00'],
        ['table2', 5, 4, 2025, 'Q4', 186162.0, '2026-03-24 00:00:00'],
        ['table2', 5, 1, 2026, 'Q1', 639.0, '2026-05-01 10:00:00'],
        ['table2', 5, 2, 2026, 'Q1', 9739.0, '2026-05-01 10:00:00'],
        ['table2', 5, 3, 2026, 'Q1', 8900.0, '2026-05-01 10:00:00'],
        ['table2', 5, 4, 2026, 'Q1', -3380.0, '2026-05-01 10:00:00'],
    ];
    foreach ($seed_rows as $r) {
        $wpdb->insert($tbl('data_records'), [
            'source_key' => $r[0],
            'indicator_id' => $r[1],
            'country_id' => $r[2],
            'data_year' => $r[3],
            'data_quarter' => $r[4],
            'val' => $r[5],
            'record_date' => $r[6],
        ]);
    }

    // 1. Test NEW quarter preview (Q2 2026) with positive, zero, and negative deltas.
    $rev_before = DashD_Excel_Preview_Service::compute_dataset_revision($wpdb, ['table1', 'table2']);
    $q2_report = $make_validation_report(2026, 'Q2', [
        'EBRD Funds Committed (EUR)' => [
            'Armenia' => 92075753.92,    // delta = +11,212,918.92
            'Georgia' => 240417691.82,   // delta = +2.00
            'Moldova' => 202500000.00,   // delta = 0.00
            'Ukraine' => 1062928175.00,  // delta = +174,288,175.00
        ],
        'Jobs Sustained (FTE)' => [
            'Armenia' => 12334,  // delta = +138
            'Georgia' => 26627,  // delta = -10,061 (negative!)
            'Moldova' => 20355,  // delta = -8,764 (negative!)
            'Ukraine' => 193607, // delta = +10,825
        ],
    ]);
    $p_q2 = DashD_Excel_Preview_Service::build_preview($wpdb, $q2_report, ['file_token' => 'tok1', 'file_name' => 'Data-2026-Q2.xlsx']);
    $rev_after = DashD_Excel_Preview_Service::compute_dataset_revision($wpdb, ['table1', 'table2']);

    $expect($rev_before === $rev_after, 'Preview calculation does not mutate analytical tables or dictionaries');
    $expect($p_q2['ok'] === true && $p_q2['can_apply'] === true && $p_q2['already_imported'] === false, 'New Q2 2026 preview is valid and applicable');
    $expect($p_q2['preview_token'] !== '' && $p_q2['baseline_revision'] === $rev_before, 'Preview issues token and pins exact baseline_revision');
    $expect(($p_q2['summary']['new'] ?? 0) === 8 && ($p_q2['summary']['updated'] ?? 0) === 0 && ($p_q2['summary']['unchanged'] ?? 0) === 0, 'Classifies all 8 Q2 rows as new');
    $expect(($p_q2['summary']['negative_deltas'] ?? 0) === 2, 'Counts 2 negative deltas (Georgia & Moldova Jobs)');

    $by_key = [];
    foreach ($p_q2['rows'] as $row) {
        $by_key[$row['indicator_name'] . '|' . $row['country_name']] = $row;
    }
    $expect(abs($by_key['EBRD Funds Committed (EUR)|Armenia']['calculated_delta'] - 11212918.92) < 1e-4, 'Armenia Committed Q2 delta = 11,212,918.92');
    $expect(abs($by_key['EBRD Funds Committed (EUR)|Georgia']['calculated_delta'] - 2.0) < 1e-4, 'Georgia Committed Q2 delta = 2.00');
    $expect($by_key['EBRD Funds Committed (EUR)|Moldova']['calculated_delta'] === 0.0, 'Moldova Committed Q2 delta = exact 0.0');
    $expect($by_key['Jobs Sustained (FTE)|Georgia']['calculated_delta'] === -10061.0 && $by_key['Jobs Sustained (FTE)|Georgia']['is_negative'] === true, 'Georgia Jobs Q2 negative delta = -10,061');
    $expect($by_key['Jobs Sustained (FTE)|Moldova']['calculated_delta'] === -8764.0, 'Moldova Jobs Q2 negative delta = -8,764');
    $expect($by_key['Jobs Sustained (FTE)|Armenia']['record_date_action'] === 'set_initial', 'New rows set initial record_date');

    // 2. Test DUPLICATE / ALREADY IMPORTED detection (re-uploading exact Q1 2026 cumulative).
    $q1_same = $make_validation_report(2026, 'Q1', [
        'EBRD Funds Committed (EUR)' => [
            'Armenia' => 80862835.0,
            'Georgia' => 240417689.82,
            'Moldova' => 202500000.0,
            'Ukraine' => 888640000.0,
        ],
        'Jobs Sustained (FTE)' => [
            'Armenia' => 12196,
            'Georgia' => 36688,
            'Moldova' => 29119,
            'Ukraine' => 182782,
        ],
    ]);
    $p_dup = DashD_Excel_Preview_Service::build_preview($wpdb, $q1_same);
    $expect($p_dup['ok'] === true, 'Duplicate upload has no blocking errors');
    $expect($p_dup['already_imported'] === true && $p_dup['has_changes'] === false, 'Identical Q1 2026 data flagged as already_imported');
    $expect($p_dup['can_apply'] === false && $p_dup['preview_token'] === '', 'Duplicate upload cannot be applied and issues no preview token');
    $expect(($p_dup['summary']['unchanged'] ?? 0) === 8 && ($p_dup['summary']['new'] ?? 0) === 0 && ($p_dup['summary']['updated'] ?? 0) === 0, 'All 8 duplicate cells marked unchanged');
    $expect(in_array('already_imported_no_changes', array_column($p_dup['warnings'], 'code'), true), 'Emits already_imported_no_changes notice');

    // 3. Test CORRECTION to existing Q1 2026 when Q2 2026 already exists (keeps original record_date, warns about Q2).
    $wpdb->insert($tbl('data_records'), [
        'source_key' => 'table1', 'indicator_id' => 1, 'country_id' => 1,
        'data_year' => 2026, 'data_quarter' => 'Q2', 'val' => 11212918.92, 'record_date' => '2026-08-01 09:00:00',
    ]);
    $q1_corrected = $make_validation_report(2026, 'Q1', [
        'EBRD Funds Committed (EUR)' => [
            'Armenia' => 81862835.0,     // +1,000,000 correction!
            'Georgia' => 240417689.82,   // unchanged
            'Moldova' => 202500000.0,    // unchanged
            'Ukraine' => 888640000.0,    // unchanged
        ],
    ]);
    $p_corr = DashD_Excel_Preview_Service::build_preview($wpdb, $q1_corrected);
    $expect($p_corr['can_apply'] === true && $p_corr['already_imported'] === false, 'Corrected Q1 2026 is applicable');
    $expect(($p_corr['summary']['updated'] ?? 0) === 1 && ($p_corr['summary']['unchanged'] ?? 0) === 3, 'Distinguishes 1 updated row from 3 unchanged rows');
    $expect($p_corr['subsequent_periods'] === ['Q2 2026'], 'Detects subsequent Q2 2026 period');
    $expect(in_array('subsequent_periods_exist', array_column($p_corr['warnings'], 'code'), true), 'Warns that subsequent Q2 2026 will NOT be recalculated');
    $am_corr = $p_corr['rows'][0];
    $expect($am_corr['change_type'] === 'updated' && $am_corr['calculated_delta'] === 13000000.0, 'Computes corrected Q1 delta = 13,000,000');
    $expect($am_corr['record_date_action'] === 'preserve_initial' && $am_corr['existing_record_date'] === '2026-05-01 10:00:00', 'Preserves original record_date on period correction');

    // 4. Test STALE PREVIEW rejection when target DB changes after preview generation!
    $fresh_now = DashD_Excel_Preview_Service::verify_preview_freshness($wpdb, $p_corr);
    $expect($fresh_now['fresh'] === true && $fresh_now['code'] === 'fresh', 'Fresh preview passes revision check immediately');

    // Simulate concurrent edit to dashd_data_records between preview and apply.
    $wpdb->update($tbl('data_records'), ['val' => 12500000.0], ['source_key' => 'table1', 'indicator_id' => 1, 'country_id' => 1, 'data_year' => 2026, 'data_quarter' => 'Q1']);
    $stale_check = DashD_Excel_Preview_Service::verify_preview_freshness($wpdb, $p_corr);
    $expect($stale_check['fresh'] === false && $stale_check['code'] === 'stale_preview', 'Mutating data_records invalidates preview as stale_preview');
    $expect($stale_check['expected_revision'] !== $stale_check['current_revision'], 'Stale check exposes differing expected vs current revisions');

    // Regenerate fresh preview -> passes again; then test dictionary mutation also invalidates preview!
    $p_refreshed = DashD_Excel_Preview_Service::build_preview($wpdb, $q1_corrected);
    $expect(DashD_Excel_Preview_Service::verify_preview_freshness($wpdb, $p_refreshed)['fresh'] === true, 'Refreshed preview is fresh again');
    $wpdb->update($tbl('indicators'), ['name_en' => 'EBRD Funds Committed Renamed'], ['id' => 1]);
    $stale_dict = DashD_Excel_Preview_Service::verify_preview_freshness($wpdb, $p_refreshed);
    $expect($stale_dict['fresh'] === false && $stale_dict['code'] === 'stale_preview', 'Mutating indicator dictionary also invalidates preview');
    $wpdb->update($tbl('indicators'), ['name_en' => 'EBRD Funds Committed (EUR)'], ['id' => 1]);

    // 5. Test prior Excel cumulative snapshot override (0.00 drift even if DB sum has old rounding offset).
    $p_snap = DashD_Excel_Preview_Service::build_preview($wpdb, $q2_report, [
        'prior_cumulative_map' => [
            'table1|1|1' => ['value' => 80862835.0, 'period_label' => 'Q1 2026'],
        ],
    ]);
    $snap_am = null;
    foreach ($p_snap['rows'] as $row) {
        if ($row['indicator_id'] === 1 && $row['country_id'] === 1) {
            $snap_am = $row;
        }
    }
    $expect($snap_am !== null && $snap_am['baseline_source'] === 'excel_snapshot' && abs($snap_am['calculated_delta'] - 11212918.92) < 1e-4, 'Prior Excel snapshot overrides DB sum cleanly with zero drift');

    // 6. Test DB duplicate period rows and calculated indicator target block apply.
    $wpdb->insert($tbl('data_records'), [
        'source_key' => 'table1', 'indicator_id' => 1, 'country_id' => 1,
        'data_year' => 2026, 'data_quarter' => 'Q1', 'val' => 100.0, 'record_date' => '2026-05-02 00:00:00',
    ]);
    $p_db_dup = DashD_Excel_Preview_Service::build_preview($wpdb, $q1_corrected);
    $expect($p_db_dup['can_apply'] === false && in_array('db_duplicate_period_rows', array_column($p_db_dup['blocking_errors'], 'code'), true), 'Blocks apply when DB contains duplicate rows for the target period');

    $wpdb->update($tbl('indicators'), ['is_calculated' => 1], ['id' => 5]);
    $p_calc = DashD_Excel_Preview_Service::build_preview($wpdb, $q2_report);
    $expect($p_calc['can_apply'] === false && in_array('calculated_indicator_target', array_column($p_calc['blocking_errors'], 'code'), true), 'Blocks apply when target indicator is marked calculated');
} finally {
    $wpdb->prefix = $original_prefix;
    if ($is_wp_cli) {
        foreach ($tables as $t) {
            $wpdb->query("DROP TEMPORARY TABLE IF EXISTS {$t}");
        }
    }
}

echo "Excel preview smoke tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
