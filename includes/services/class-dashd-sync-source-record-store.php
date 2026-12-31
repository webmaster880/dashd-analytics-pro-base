<?php
/**
 * Sync source record store.
 * Loads existing source records, prepares snapshots and upserts rows.
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('DashD_Sync_Source_Record_Store')) {
    class DashD_Sync_Source_Record_Store {
        /** @var string */
        private $source_key = '';

        /** @var string */
        private $sync_time = '';

        /** @var array<int,array<string,mixed>> */
        private $existing_rows = [];

        /** @var array<string,int> */
        private $source_records_map = [];

        /** @var array<string,float> */
        private $source_record_values = [];

        public function __construct($source_key, $sync_time) {
            $this->source_key = function_exists('dashd_normalize_source_key')
                ? dashd_normalize_source_key((string) $source_key)
                : sanitize_key((string) $source_key);
            $this->sync_time = (string) $sync_time;
            $this->load_existing_rows();
        }

        private function load_existing_rows() {
            global $wpdb;

            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, indicator_id, country_id, data_year, data_quarter, val
                 FROM " . dashd_table('data_records') . "
                 WHERE source_key=%s",
                $this->source_key
            ), ARRAY_A);

            $this->existing_rows = is_array($rows) ? $rows : [];
            $this->source_records_map = [];
            $this->source_record_values = [];

            foreach ($this->existing_rows as $row) {
                $key = self::record_cache_key(
                    (int) ($row['indicator_id'] ?? 0),
                    (int) ($row['country_id'] ?? 0),
                    (int) ($row['data_year'] ?? 0),
                    (string) ($row['data_quarter'] ?? 'Q1')
                );
                $id = (int) ($row['id'] ?? 0);
                if ($id > 0) {
                    $this->source_records_map[$key] = $id;
                    $this->source_record_values[$key] = (float) $row['val'];
                }
            }
        }

        private static function record_cache_key($indicator_id, $country_id, $year, $quarter) {
            return implode('|', [
                (int) $indicator_id,
                (int) $country_id,
                (int) $year,
                dashd_sync_normalize_quarter((string) $quarter, 'Q1')
            ]);
        }

        public function get_existing_count() {
            return count($this->existing_rows);
        }

        /**
         * Return already loaded source values keyed by "indicator_id|country_id|year|quarter".
         *
         * @return array<string,float>
         */
        public function get_existing_values_map() {
            return $this->source_record_values;
        }

        public function prepare_snapshot($snapshot_max_records, $snapshot_max_bytes) {
            $existing_count = $this->get_existing_count();
            $snapshot_dump = '';
            $notice = '';

            if ($existing_count <= 0) {
                return [
                    'records_count' => 0,
                    'dump' => '',
                    'notice' => '',
                ];
            }

            if ((int) $snapshot_max_records > 0 && $existing_count <= (int) $snapshot_max_records) {
                // Reuse rows already loaded in __construct() instead of issuing a second full-table SELECT.
                $snapshot_rows = [];
                foreach ($this->existing_rows as $existing_row) {
                    $snapshot_rows[] = [
                        'indicator_id' => (int) ($existing_row['indicator_id'] ?? 0),
                        'country_id' => (int) ($existing_row['country_id'] ?? 0),
                        'val' => (float) ($existing_row['val'] ?? 0),
                        'data_year' => (int) ($existing_row['data_year'] ?? 0),
                        'data_quarter' => dashd_sync_normalize_quarter((string) ($existing_row['data_quarter'] ?? 'Q1'), 'Q1'),
                    ];
                }

                $snapshot_dump = wp_json_encode([
                    'meta' => ['mode' => 'full', 'records_count' => $existing_count],
                    'rows' => $snapshot_rows,
                ]);

                if (!is_string($snapshot_dump) || strlen($snapshot_dump) > (int) $snapshot_max_bytes) {
                    $snapshot_dump = wp_json_encode([
                        'meta' => [
                            'mode' => 'summary',
                            'records_count' => $existing_count,
                            'reason' => 'snapshot_size_limit_exceeded',
                        ],
                    ]);
                    $notice = 'size_limit';
                }
            } else {
                $snapshot_dump = wp_json_encode([
                    'meta' => [
                        'mode' => 'summary',
                        'records_count' => $existing_count,
                        'reason' => ((int) $snapshot_max_records > 0)
                            ? 'snapshot_record_limit_exceeded'
                            : 'snapshot_storage_disabled',
                    ],
                ]);
                $notice = 'record_limit';
            }

            if (!is_string($snapshot_dump) || $snapshot_dump === '') {
                $snapshot_dump = '{"meta":{"mode":"summary","reason":"snapshot_encode_failed"}}';
            }

            return [
                'records_count' => $existing_count,
                'dump' => $snapshot_dump,
                'notice' => $notice,
            ];
        }

        public function save_snapshot($records_count, $snapshot_dump) {
            global $wpdb;

            $table = dashd_table('snapshots');
            $inserted = $wpdb->insert($table, [
                'source_key'    => $this->source_key,
                'sync_date'     => current_time('mysql'),
                'records_count' => (int) $records_count,
                'data_dump'     => (string) $snapshot_dump
            ]);

            // Keep snapshot table bounded per source to prevent unbounded DB growth.
            $keep = function_exists('apply_filters')
                ? (int) apply_filters('dashd_sync_max_snapshots_per_source', 10, $this->source_key)
                : 10;
            if ($inserted !== false && $keep > 0) {
                $keep_ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT id FROM {$table} WHERE source_key = %s ORDER BY id DESC LIMIT %d",
                    $this->source_key,
                    $keep
                ));
                if (is_array($keep_ids) && count($keep_ids) === $keep) {
                    $oldest_kept_id = (int) min($keep_ids);
                    if ($oldest_kept_id > 0) {
                        $wpdb->query($wpdb->prepare(
                            "DELETE FROM {$table} WHERE source_key = %s AND id < %d",
                            $this->source_key,
                            $oldest_kept_id
                        ));
                    }
                }
            }

            return $inserted;
        }

        public function upsert_record($indicator_id, $country_id, $year, $quarter, $value) {
            global $wpdb;

            $indicator_id = (int) $indicator_id;
            $country_id = (int) $country_id;
            $year = (int) $year;
            $quarter = dashd_sync_normalize_quarter((string) $quarter, 'Q1');
            $value = (float) $value;

            if ($indicator_id <= 0 || $country_id <= 0 || $year <= 0 || $quarter === '') {
                return '';
            }

            $key = self::record_cache_key($indicator_id, $country_id, $year, $quarter);
            if (isset($this->source_records_map[$key]) && (int) $this->source_records_map[$key] > 0) {
                if (isset($this->source_record_values[$key]) && $this->source_record_values[$key] === $value) {
                    return '';
                }
                $updated = $wpdb->update(
                    dashd_table('data_records'),
                    ['val' => $value, 'record_date' => $this->sync_time],
                    ['id' => (int) $this->source_records_map[$key]]
                );
                if ($updated === false) {
                    return '';
                }
                if ((int) $updated > 0) {
                    $this->source_record_values[$key] = $value;
                    return 'updated';
                }
                return '';
            }

            $inserted = $wpdb->insert(dashd_table('data_records'), [
                'source_key' => $this->source_key,
                'indicator_id' => $indicator_id,
                'country_id' => $country_id,
                'val' => $value,
                'data_year' => $year,
                'data_quarter' => $quarter,
                'record_date' => $this->sync_time
            ]);
            if ($inserted !== false && (int) $wpdb->insert_id > 0) {
                $this->source_records_map[$key] = (int) $wpdb->insert_id;
                $this->source_record_values[$key] = $value;
                return 'inserted';
            }

            return '';
        }
    }
}
