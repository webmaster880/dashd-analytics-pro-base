<?php
/** Pure annual/quarterly display rules. Inputs must already be scoped to authorized records. */
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;

final class DashD_Period_Model {
    /** Normalize optional bounds; reversed bounds are swapped, invalid bounds are open. */
    public static function range($start_raw, $end_raw) {
        $start = self::normalize_period_bound($start_raw);
        $end = self::normalize_period_bound($end_raw);

        if (is_array($start) && is_array($end) && $start['rank'] > $end['rank']) {
            [$start, $end] = [$end, $start];
        }

        return [
            'start' => $start,
            'end' => $end,
            'start_key' => is_array($start) ? $start['key'] : '',
            'end_key' => is_array($end) ? $end['key'] : '',
        ];
    }

    /**
     * Map raw year/quarter objects to display points and their summation keys.
     * Q4 marks a completed year, regardless of wall-clock date. A range is applied
     * by the read adapter before this call; missing quarters are never synthesized.
     */
    public static function display($period_rows, $direction = 'asc') {
        $by_year = [];
        foreach ((array) $period_rows as $row) {
            $year = (int) ($row->data_year ?? 0);
            $quarter = self::normalize_quarter((string) ($row->data_quarter ?? ''));
            if ($year <= 0 || $quarter === '') {
                continue;
            }
            if (!isset($by_year[$year])) {
                $by_year[$year] = [];
            }
            $by_year[$year][$quarter] = true;
        }

        $years = array_keys($by_year);
        sort($years, SORT_NUMERIC);
        if ($direction === 'desc') {
            $years = array_reverse($years);
        }

        $display_periods = [];
        foreach ($years as $year) {
            $quarters = array_keys($by_year[$year]);
            usort($quarters, static function ($a, $b) use ($direction) {
                $rank_a = self::quarter_rank((string) $a);
                $rank_b = self::quarter_rank((string) $b);
                return $direction === 'desc' ? ($rank_b <=> $rank_a) : ($rank_a <=> $rank_b);
            });

            if (isset($by_year[$year]['Q4'])) {
                $source_keys = [];
                foreach ($quarters as $quarter) {
                    $source_keys[] = self::source_key((int) $year, (string) $quarter);
                }
                $display_periods[] = [
                    'label' => (string) $year,
                    'type' => 'annual',
                    'year' => (int) $year,
                    'quarter' => 'Q4',
                    'source_key' => self::source_key((int) $year, 'Q4'),
                    'source_keys' => $source_keys,
                ];
                continue;
            }

            foreach ($quarters as $quarter) {
                $display_periods[] = [
                    'label' => $quarter . ' ' . $year,
                    'type' => 'quarter',
                    'year' => (int) $year,
                    'quarter' => (string) $quarter,
                    'source_key' => self::source_key((int) $year, (string) $quarter),
                    'source_keys' => [self::source_key((int) $year, (string) $quarter)],
                ];
            }
        }

        return $display_periods;
    }

    /** Stable key shared by the display plan and raw values; not an authorization key. */
    public static function source_key($year, $quarter) {
        $quarter = self::normalize_quarter((string) $quarter);
        return $quarter !== '' ? $quarter . ' ' . (int) $year : '';
    }

    /** Raw quarters to sum for a selected display period; absent quarters are not invented. */
    public static function quarters_for($quarter, array $available) {
        $quarter = self::normalize_quarter((string) $quarter) ?: 'Q4';
        if ($quarter !== 'Q4') return [$quarter];
        $quarters = [];
        foreach ($available as $value) {
            $value = self::normalize_quarter((string) $value);
            if ($value !== '' && !in_array($value, $quarters, true)) $quarters[] = $value;
        }
        if (!in_array('Q4', $quarters, true)) return [$quarter];
        usort($quarters, static function ($a, $b) { return self::quarter_rank($a) <=> self::quarter_rank($b); });
        return array_values($quarters);
    }

    /** Available controls and latest display period from already scoped raw periods. */
    public static function controls(array $rows) {
        $year_quarters = [];
        foreach ($rows as $row) {
            $year = (string) ($row->data_year ?? '');
            $quarter = self::normalize_quarter((string) ($row->data_quarter ?? ''));
            if ($year === '' || $quarter === '') continue;
            if (!isset($year_quarters[$year])) $year_quarters[$year] = [];
            if (!in_array($quarter, $year_quarters[$year], true)) $year_quarters[$year][] = $quarter;
        }
        foreach ($year_quarters as $year => $quarters) {
            if (in_array('Q4', $quarters, true)) {
                $year_quarters[$year] = ['Q4'];
            } else {
                usort($quarters, static function ($a, $b) { return self::quarter_rank($b) <=> self::quarter_rank($a); });
                $year_quarters[$year] = array_values($quarters);
            }
        }
        $periods = self::display($rows, 'desc');
        $latest = empty($periods) ? ['year' => null, 'quarter' => null] : [
            'year' => (string) $periods[0]['year'], 'quarter' => (string) $periods[0]['quarter'],
        ];
        return ['year_quarters' => $year_quarters, 'latest' => $latest];
    }

    private static function normalize_period_bound($value) {
        $value = strtoupper(trim((string) (is_scalar($value) ? $value : '')));
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{4})[-_\s]?(Q[1-4])$/', $value, $matches) !== 1
            && preg_match('/^(Q[1-4])[-_\s]?(\d{4})$/', $value, $matches) === 1) {
            $matches = [$matches[0], $matches[2], $matches[1]];
        }

        if (empty($matches[1]) || empty($matches[2])) {
            return null;
        }

        $year = (int) $matches[1];
        $quarter = self::normalize_quarter((string) $matches[2]);
        if ($year <= 0 || $quarter === '') {
            return null;
        }

        $rank = ($year * 10) + self::quarter_rank($quarter);
        return [
            'year' => $year,
            'quarter' => $quarter,
            'rank' => $rank,
            'key' => sprintf('%d-%s', $year, $quarter),
        ];
    }

    private static function normalize_quarter($quarter) {
        $quarter = strtoupper(trim((string) $quarter));
        return in_array($quarter, ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $quarter : '';
    }

    private static function quarter_rank($quarter) {
        $rank = ['Q1' => 1, 'Q2' => 2, 'Q3' => 3, 'Q4' => 4];
        $quarter = self::normalize_quarter((string) $quarter);
        return $rank[$quarter] ?? 0;
    }
}
