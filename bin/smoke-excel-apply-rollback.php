<?php
/**
 * Isolated XLS-04 (Atomic Apply, Sync Lock, Recalc, Cache) & XLS-05 (History, Safe Rollback, Cleanup)
 * smoke tests on session-local temporary tables.
 *
 * Works in TWO modes:
 * 1) Standalone CLI: php bin/smoke-excel-apply-rollback.php (in-memory SQLite temporary tables)
 * 2) WP-CLI on MySQL: wp --skip-plugins --skip-themes eval-file bin/smoke-excel-apply-rollback.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

require_once __DIR__ . '/../includes/period-model.php';
require_once __DIR__ . '/../includes/services/class-dashd-xlsx-reader.php';
require_once __DIR__ . '/../includes/services/class-dashd-excel-storage.php';
require_once __DIR__ . '/../includes/services/class-dashd-excel-validator.php';
require_once __DIR__ . '/../includes/services/class-dashd-excel-preview-service.php';
require_once __DIR__ . '/../includes/services/class-dashd-excel-import-service.php';

$is_wp_cli = (defined('WP_CLI') && WP_CLI && isset($GLOBALS['wpdb']));

if (!$is_wp_cli) {
    final class DashD_SQLite_Apply_Wpdb {
        public $prefix = 'test_';
        public $last_error = '';
        public $insert_id = 0;
        /** @var PDO */
        private $pdo;

        public function __construct() {
            $this->pdo = new PDO('sqlite::memory:');
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }

        public function query($sql) {
            try {
                $upper = strtoupper(trim((string) $sql));
                if ($upper === 'BEGIN' || $upper === 'START TRANSACTION') {
                    return $this->pdo->beginTransaction();
                }
                if ($upper === 'COMMIT') {
                    return $this->pdo->commit();
                }
                if ($upper === 'ROLLBACK') {
                    return $this->pdo->inTransaction() ? $this->pdo->rollBack() : true;
                }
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

        public function get_var($sql) {
            $stmt = $this->pdo->query($sql);
            return $stmt ? $stmt->fetchColumn() : null;
        }

        public function insert($table, array $data) {
            try {
                $cols = array_keys($data);
                $placeholders = array_fill(0, count($cols), '?');
                $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $placeholders) . ')';
                $stmt = $this->pdo->prepare($sql);
                $ok = $stmt->execute(array_values($data));
                $this->insert_id = $ok ? (int) $this->pdo->lastInsertId() : 0;
                return $ok ? 1 : false;
            } catch (Throwable $e) {
                $this->last_error = $e->getMessage();
                $this->insert_id = 0;
                return false;
            }
        }

        public function update($table, array $data, array $where) {
            try {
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
            } catch (Throwable $e) {
                $this->last_error = $e->getMessage();
                return false;
            }
        }
    }

    $wpdb = new DashD_SQLite_Apply_Wpdb();
} else {
    require_once dirname(__DIR__) . '/includes/network-storage.php';
    add_filter('pre_site_option_dashd_network_storage', static fn() => []);
    global $wpdb;
}

$original_prefix = $wpdb->prefix;
$prefix = 'dashd_xls45_' . bin2hex(random_bytes(5)) . '_';
$tables = [];
$passed = 0;
$failed = 0;
$temp_storage_dir = sys_get_temp_dir() . '/dashd_xls45_priv_' . bin2hex(random_bytes(5));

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
        'excel_imports' => "id {$auto}, status VARCHAR(30), data_year INT, data_quarter VARCHAR(10), file_name VARCHAR(255), file_sha256 VARCHAR(64), file_token VARCHAR(64), author_id INT, author_login VARCHAR(100), baseline_revision VARCHAR(64), after_revision VARCHAR(64), source_keys TEXT, records_new INT, records_updated INT, records_unchanged INT, before_snapshot LONGTEXT, after_snapshot LONGTEXT, cumulative_snapshot LONGTEXT, error_message TEXT, imported_at VARCHAR(32), rolled_back_at VARCHAR(32) NULL, rolled_back_by INT NULL, rolled_back_by_login VARCHAR(100) NULL",
    ];
    foreach ($schema as $suffix => $cols) {
        $t = $prefix . 'dashd_' . $suffix;
        $sql = $is_wp_cli ? "CREATE TEMPORARY TABLE {$t} ({$cols})" : "CREATE TEMP TABLE {$t} ({$cols})";
        if ($wpdb->query($sql) === false) {
            throw new RuntimeException("Failed creating {$t}: " . $wpdb->last_error);
        }
        $tables[] = $t;
    }
    $wpdb->prefix = $prefix;
    $tbl = static function ($suffix) use ($wpdb) {
        return $wpdb->prefix . 'dashd_' . $suffix;
    };

    foreach ([['table1', 'Financial Indicators'], ['table2', 'Number Indicators']] as $s) {
        $wpdb->insert($tbl('settings'), ['source_key' => $s[0], 'source_label' => $s[1]]);
    }
    foreach ([1 => 'Armenia', 2 => 'Georgia', 3 => 'Moldova', 4 => 'Ukraine'] as $id => $name) {
        $wpdb->insert($tbl('countries'), ['id' => $id, 'name_en' => $name]);
    }
    $wpdb->insert($tbl('indicators'), ['id' => 1, 'name_en' => 'EBRD Funds Committed (EUR)', 'is_calculated' => 0, 'formula' => '']);
    $wpdb->insert($tbl('indicators'), ['id' => 5, 'name_en' => 'Jobs Sustained (FTE)', 'is_calculated' => 0, 'formula' => '']);

    // Seed 2025 Q4 + 2026 Q1 baseline records.
    foreach ([
        ['table1', 1, 1, 2025, 'Q4', 68862835.0, '2026-03-24 00:00:00'],
        ['table1', 1, 2, 2025, 'Q4', 248368752.04, '2026-03-24 00:00:00'],
        ['table1', 1, 3, 2025, 'Q4', 200000000.0, '2026-03-24 00:00:00'],
        ['table1', 1, 4, 2025, 'Q4', 796428175.0, '2026-03-24 00:00:00'],
        ['table1', 1, 1, 2026, 'Q1', 12000000.0, '2026-05-01 10:00:00'],
        ['table1', 1, 2, 2026, 'Q1', -7951062.22, '2026-05-01 10:00:00'],
        ['table1', 1, 3, 2026, 'Q1', 2500000.0, '2026-05-01 10:00:00'],
        ['table1', 1, 4, 2026, 'Q1', 92211825.0, '2026-05-01 10:00:00'],
        ['table2', 5, 1, 2025, 'Q4', 11557.0, '2026-03-24 00:00:00'],
        ['table2', 5, 2, 2025, 'Q4', 26949.0, '2026-03-24 00:00:00'],
        ['table2', 5, 3, 2025, 'Q4', 20219.0, '2026-03-24 00:00:00'],
        ['table2', 5, 4, 2025, 'Q4', 186162.0, '2026-03-24 00:00:00'],
        ['table2', 5, 1, 2026, 'Q1', 639.0, '2026-05-01 10:00:00'],
        ['table2', 5, 2, 2026, 'Q1', 9739.0, '2026-05-01 10:00:00'],
        ['table2', 5, 3, 2026, 'Q1', 8900.0, '2026-05-01 10:00:00'],
        ['table2', 5, 4, 2026, 'Q1', -3380.0, '2026-05-01 10:00:00'],
    ] as $r) {
        $wpdb->insert($tbl('data_records'), [
            'source_key' => $r[0], 'indicator_id' => $r[1], 'country_id' => $r[2],
            'data_year' => $r[3], 'data_quarter' => $r[4], 'val' => $r[5], 'record_date' => $r[6],
        ]);
    }

    $rev_initial = DashD_Excel_Preview_Service::compute_dataset_revision($wpdb, ['table1', 'table2']);

    $lock_calls = 0;
    $unlock_calls = 0;
    $recalc_calls = 0;
    $cache_calls = 0;
    $lock_allowed = true;

    $ctx = static function (array $extra = []) use (&$lock_calls, &$unlock_calls, &$recalc_calls, &$cache_calls, &$lock_allowed) {
        return array_merge([
            'author_id' => 1,
            'author_login' => 'superadmin',
            'import_time' => '2026-08-05 14:30:00',
            'rollback_time' => '2026-08-05 15:00:00',
            'lock_fn' => static function () use (&$lock_calls, &$lock_allowed) {
                $lock_calls++;
                return $lock_allowed;
            },
            'unlock_fn' => static function () use (&$unlock_calls) {
                $unlock_calls++;
            },
            'recalculate_fn' => static function () use (&$recalc_calls) {
                $recalc_calls++;
                return ['added' => 0, 'updated' => 0];
            },
            'clear_cache_fn' => static function () use (&$cache_calls) {
                $cache_calls++;
            },
        ], $extra);
    };

    // 1. Test sync lock contention -> sync_busy, 0 writes.
    $q2_report = $make_validation_report(2026, 'Q2', [
        'EBRD Funds Committed (EUR)' => [
            'Armenia' => 92075753.92,
            'Georgia' => 240417691.82,
            'Moldova' => 202500000.00,
            'Ukraine' => 1062928175.00,
        ],
        'Jobs Sustained (FTE)' => [
            'Armenia' => 12334,
            'Georgia' => 26627,  // -10,061
            'Moldova' => 20355,  // -8,764
            'Ukraine' => 193607,
        ],
    ]);
    $p_q2 = DashD_Excel_Preview_Service::build_preview($wpdb, $q2_report, ['file_name' => 'Data-2026-Q2.xlsx', 'file_sha256' => str_repeat('a', 64)]);

    $lock_allowed = false;
    $res_busy = DashD_Excel_Import_Service::apply_preview($wpdb, $p_q2, $ctx());
    $expect($res_busy['ok'] === false && $res_busy['code'] === 'sync_busy', 'Rejects apply when shared network sync lock is busy');
    $expect(DashD_Excel_Preview_Service::compute_dataset_revision($wpdb, ['table1', 'table2']) === $rev_initial, 'No writes on sync_busy');
    $lock_allowed = true;

    // 2. Test mid-way DB failure -> atomic SQL ROLLBACK (zero partial writes!) + failed audit logged.
    $res_fail = DashD_Excel_Import_Service::apply_preview($wpdb, $p_q2, $ctx([
        'before_row_write' => static function ($idx) {
            if ($idx === 3) {
                throw new RuntimeException('Simulated mid-transaction disk error');
            }
        },
    ]));
    $expect($res_fail['ok'] === false && $res_fail['code'] === 'apply_failed', 'Mid-way write error returns explicit apply_failed (never masked as no changes)');
    $expect(DashD_Excel_Preview_Service::compute_dataset_revision($wpdb, ['table1', 'table2']) === $rev_initial, 'Mid-way failure leaves zero partial rows in dashd_data_records');
    $hist_after_fail = DashD_Excel_Import_Service::list_history($wpdb);
    $expect(count($hist_after_fail) === 1 && $hist_after_fail[0]['status'] === 'failed', 'Failed apply is recorded in history with status=failed');

    // 3. Test successful atomic apply of Q2 2026.
    $res_q2 = DashD_Excel_Import_Service::apply_preview($wpdb, $p_q2, $ctx());
    $expect($res_q2['ok'] === true && $res_q2['code'] === 'applied', 'Atomic apply of Q2 2026 succeeds');
    $expect($res_q2['records_new'] === 8 && $res_q2['records_updated'] === 0 && $res_q2['records_unchanged'] === 0, 'Reports +8 new, 0 updated, 0 unchanged');
    $expect($recalc_calls === 1 && $cache_calls === 1, 'Triggers calculated indicators recalculation and network cache clear');
    $expect($unlock_calls >= 2, 'Always releases shared sync lock in finally');
    $q2_import_id = (int) $res_q2['import_id'];

    // Verify Period Model & exact DB rows (including negative delta and initial record_date!).
    $period_rows = array_map(static function ($r) {
        return (object) $r;
    }, $wpdb->get_results("SELECT DISTINCT data_year, data_quarter FROM {$tbl('data_records')} WHERE source_key='table1'", ARRAY_A));
    $display_periods = DashD_Period_Model::display($period_rows, 'asc');
    $expect(array_column($display_periods, 'label') === ['2025', 'Q1 2026', 'Q2 2026'], 'Period Model immediately reflects newly applied Q2 2026');

    $q2_ge_jobs = $wpdb->get_results("SELECT val, record_date FROM {$tbl('data_records')} WHERE source_key='table2' AND indicator_id=5 AND country_id=2 AND data_year=2026 AND data_quarter='Q2'", ARRAY_A);
    $expect(count($q2_ge_jobs) === 1 && (float) $q2_ge_jobs[0]['val'] === -10061.0 && $q2_ge_jobs[0]['record_date'] === '2026-08-05 14:30:00', 'Stores signed negative delta and fixes initial upload record_date');

    // 4. Test repeated upload of identical Q2 2026 -> blocked as already_imported (0 writes, no duplicates).
    $p_q2_dup = DashD_Excel_Preview_Service::build_preview($wpdb, $q2_report);
    $expect($p_q2_dup['already_imported'] === true && $p_q2_dup['can_apply'] === false, 'Re-upload of identical Q2 2026 flagged as already_imported');
    $res_dup = DashD_Excel_Import_Service::apply_preview($wpdb, $p_q2_dup, $ctx());
    $expect($res_dup['ok'] === false && $res_dup['code'] === 'already_imported', 'apply_preview rejects already_imported no-op upload');

    // 5. Test stale preview rejection (old $p_q2 now has outdated baseline_revision!).
    $res_stale = DashD_Excel_Import_Service::apply_preview($wpdb, $p_q2, $ctx());
    $expect($res_stale['ok'] === false && $res_stale['code'] === 'stale_preview', 'apply_preview rejects stale preview token after DB changed');

    // 6. Test prior Excel cumulative snapshot auto-lookup for Q3 2026 (0.00 drift!).
    $prior_q2 = DashD_Excel_Import_Service::get_prior_cumulative_map($wpdb, 2026, 'Q3');
    $expect(isset($prior_q2['table1|1|1']) && abs($prior_q2['table1|1|1']['value'] - 92075753.92) < 1e-4, 'Loads exact Q2 2026 Excel cumulative snapshot as baseline for Q3 2026');

    // 7. Test CORRECTION of existing Q1 2026 -> updates val ONLY, PRESERVES original record_date, leaves Q2 2026 untouched!
    $q1_corr_report = $make_validation_report(2026, 'Q1', [
        'EBRD Funds Committed (EUR)' => [
            'Armenia' => 81862835.0,     // +1,000,000 correction!
            'Georgia' => 240417689.82,   // unchanged
            'Moldova' => 202500000.0,    // unchanged
            'Ukraine' => 888640000.0,    // unchanged
        ],
    ]);
    $p_q1_corr = DashD_Excel_Preview_Service::build_preview($wpdb, $q1_corr_report, ['file_name' => 'Data-2026-Q1-fix.xlsx']);
    $res_q1_corr = DashD_Excel_Import_Service::apply_preview($wpdb, $p_q1_corr, $ctx(['import_time' => '2026-09-10 11:00:00']));
    $expect($res_q1_corr['ok'] === true && $res_q1_corr['records_updated'] === 1 && $res_q1_corr['records_unchanged'] === 3, 'Applies Q1 correction: 1 updated, 3 unchanged');
    $q1_corr_id = (int) $res_q1_corr['import_id'];

    $q1_am_after = $wpdb->get_results("SELECT val, record_date FROM {$tbl('data_records')} WHERE source_key='table1' AND indicator_id=1 AND country_id=1 AND data_year=2026 AND data_quarter='Q1'", ARRAY_A);
    $expect(count($q1_am_after) === 1 && (float) $q1_am_after[0]['val'] === 13000000.0, 'Updates Q1 2026 Armenia val to 13,000,000');
    $expect($q1_am_after[0]['record_date'] === '2026-05-01 10:00:00', 'PRESERVES original initial record_date on Q1 correction (never overwritten with 2026-09-10)');

    $q2_am_check = $wpdb->get_results("SELECT val FROM {$tbl('data_records')} WHERE source_key='table1' AND indicator_id=1 AND country_id=1 AND data_year=2026 AND data_quarter='Q2'", ARRAY_A);
    $expect(abs((float) $q2_am_check[0]['val'] - 11212918.92) < 1e-4, 'Subsequent Q2 2026 period remains completely untouched');

    // 8. Test SAFE ROLLBACK of Q1 correction -> restores original val (12,000,000) AND original record_date!
    $rb_q1 = DashD_Excel_Import_Service::rollback_import($wpdb, $q1_corr_id, $ctx());
    $expect($rb_q1['ok'] === true && $rb_q1['restored_records'] === 1 && $rb_q1['deleted_records'] === 0, 'Rolls back Q1 correction cleanly');
    $q1_am_restored = $wpdb->get_results("SELECT val, record_date FROM {$tbl('data_records')} WHERE source_key='table1' AND indicator_id=1 AND country_id=1 AND data_year=2026 AND data_quarter='Q1'", ARRAY_A);
    $expect((float) $q1_am_restored[0]['val'] === 12000000.0 && $q1_am_restored[0]['record_date'] === '2026-05-01 10:00:00', 'Restores exact pre-correction val and original record_date');

    // 9. Test ROLLBACK CONFLICT PROTECTION (newer edit on Q2 2026 prevents losing fresh adjustment!).
    $wpdb->update($tbl('data_records'), ['val' => 999999.0], ['source_key' => 'table1', 'indicator_id' => 1, 'country_id' => 1, 'data_year' => 2026, 'data_quarter' => 'Q2']);
    $rb_conflict = DashD_Excel_Import_Service::rollback_import($wpdb, $q2_import_id, $ctx());
    $expect($rb_conflict['ok'] === false && $rb_conflict['code'] === 'rollback_conflict' && count($rb_conflict['conflicts']) === 1, 'Blocks rollback when a newer edit modified an affected record');
    $q2_still_fresh = $wpdb->get_var("SELECT val FROM {$tbl('data_records')} WHERE source_key='table1' AND indicator_id=1 AND country_id=1 AND data_year=2026 AND data_quarter='Q2'");
    $expect((float) $q2_still_fresh === 999999.0, 'Newer manual edit is 100% preserved after conflict block');

    // Restore manual edit so we can verify full Q2 rollback returns DB to exact initial revision!
    $wpdb->update($tbl('data_records'), ['val' => 11212918.92], ['source_key' => 'table1', 'indicator_id' => 1, 'country_id' => 1, 'data_year' => 2026, 'data_quarter' => 'Q2']);
    $rb_q2 = DashD_Excel_Import_Service::rollback_import($wpdb, $q2_import_id, $ctx());
    $expect($rb_q2['ok'] === true && $rb_q2['deleted_records'] === 8 && $rb_q2['restored_records'] === 0, 'Full rollback of Q2 2026 deletes all 8 inserted rows');
    $expect(DashD_Excel_Preview_Service::compute_dataset_revision($wpdb, ['table1', 'table2']) === $rev_initial, 'DB dataset revision matches exact pre-Q2 baseline after rollback');
    $expect(DashD_Excel_Import_Service::get_prior_cumulative_map($wpdb, 2026, 'Q3') === [], 'Rolled-back Q2 2026 snapshot is no longer used as Q3 baseline');

    // 10. Test MANUAL HISTORY CLEANUP (keep_10, delete_rolled_back, clear_all) + private file cleanup!
    DashD_Excel_Storage::ensure_private_dir($temp_storage_dir);
    $dummy_zip_path = tempnam(sys_get_temp_dir(), 'dashd_z_') . '.xlsx';
    file_put_contents($dummy_zip_path, "PK\x03\x04dummy-xlsx-content");
    $seeded_tokens = [];
    for ($i = 1; $i <= 10; $i++) {
        $st = DashD_Excel_Storage::store_xlsx($dummy_zip_path, "hist-{$i}.xlsx", 5242880, $temp_storage_dir);
        $seeded_tokens[] = $st['token'];
        $wpdb->insert($tbl('excel_imports'), [
            'status' => ($i % 2 === 0) ? 'applied' : 'rolled_back',
            'data_year' => 2026, 'data_quarter' => 'Q1', 'file_name' => "hist-{$i}.xlsx",
            'file_sha256' => '', 'file_token' => $st['token'], 'author_id' => 1, 'author_login' => 'admin',
            'baseline_revision' => '', 'after_revision' => '', 'source_keys' => '["table1"]',
            'records_new' => 0, 'records_updated' => 0, 'records_unchanged' => 0,
            'before_snapshot' => '[]', 'after_snapshot' => '[]', 'cumulative_snapshot' => '{}',
            'error_message' => '', 'imported_at' => '2026-08-05 16:00:00',
        ]);
    }
    @unlink($dummy_zip_path);
    // Total history rows now: 3 from earlier (1 failed + 2 rolled_back) + 10 seeded = 13 rows!
    $cl_10 = DashD_Excel_Import_Service::cleanup_history($wpdb, 'keep_10', $temp_storage_dir);
    $expect($cl_10['ok'] === true && $cl_10['deleted_rows'] === 3 && $cl_10['remaining_rows'] === 10, 'cleanup_history(keep_10) retains latest 10 rows and deletes 3 oldest');

    $cl_rb = DashD_Excel_Import_Service::cleanup_history($wpdb, 'delete_rolled_back', $temp_storage_dir);
    $expect($cl_rb['ok'] === true && $cl_rb['deleted_rows'] === 5 && $cl_rb['deleted_files'] === 5 && $cl_rb['remaining_rows'] === 5, 'cleanup_history(delete_rolled_back) deletes rolled_back rows and their private files');

    $cl_all = DashD_Excel_Import_Service::cleanup_history($wpdb, 'clear_all', $temp_storage_dir);
    $expect($cl_all['ok'] === true && $cl_all['deleted_rows'] === 5 && $cl_all['deleted_files'] === 5 && $cl_all['remaining_rows'] === 0, 'cleanup_history(clear_all) empties remaining history and removes archived files');
    $expect(DashD_Excel_Preview_Service::compute_dataset_revision($wpdb, ['table1', 'table2']) === $rev_initial, 'History cleanup NEVER modifies analytical dashd_data_records');

    // 11. Static integration assertions (Variant A sync skip + Multisite 403 guards).
    $sync_code = file_get_contents(__DIR__ . '/../includes/sync-engine.php');
    $net_code = file_get_contents(__DIR__ . '/../includes/network-storage.php');
    $expect(strpos($sync_code, 'dashd_excel_is_source_managed') !== false, 'CSV/API sync engine skips Excel-managed sources (Variant A)');
    $expect(
        strpos($net_code, "'dashd_excel_apply'") !== false
        && strpos($net_code, "'dashd_excel_rollback'") !== false
        && strpos($net_code, "'dashd_excel_cleanup_history'") !== false
        && strpos($net_code, "'dashd_excel_save_source_modes'") !== false,
        'All XLS-04/XLS-05 admin_post actions are protected by Multisite 403 shared-data guards'
    );
} finally {
    $wpdb->prefix = $original_prefix;
    if ($is_wp_cli) {
        foreach ($tables as $t) {
            $wpdb->query("DROP TEMPORARY TABLE IF EXISTS {$t}");
        }
    }
    if (is_dir($temp_storage_dir)) {
        foreach (glob($temp_storage_dir . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($temp_storage_dir);
    }
}

echo "Excel apply & rollback smoke tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
