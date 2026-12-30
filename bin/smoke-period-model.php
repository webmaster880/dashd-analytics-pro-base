<?php
/** Database-free tests through the period model's public interface. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/includes/period-model.php';

$checks = 0;
$expect = static function ($actual, $expected, $label) use (&$checks) {
    $checks++;
    if ($actual !== $expected) throw new RuntimeException($label . ': ' . var_export($actual, true));
};
$rows = static function ($year, array $quarters) {
    return array_map(static fn($q) => (object) ['data_year' => $year, 'data_quarter' => $q], $quarters);
};

foreach (['2026-Q1', 'Q1 2026', '2026q1', ' q1_2026 '] as $bound) {
    $range = DashD_Period_Model::range($bound, '2025-Q4');
    $expect($range['start_key'], '2025-Q4', 'Reverse bounds are ordered');
    $expect($range['end_key'], '2026-Q1', 'Compatible bound spelling');
    $expect($range['end']['rank'], 20261, 'SQL adapter rank');
}
foreach (['', null, [], new stdClass(), '2026-Q5', '2026', '0000-Q1', 'Q0 2025'] as $bound) {
    $expect(DashD_Period_Model::range($bound, '')['start'], null, 'Invalid bound is absent');
}
$expect(DashD_Period_Model::range('2026-Q2', '')['end_key'], '', 'Open upper bound');
$expect(DashD_Period_Model::range('', '2026-Q2')['start_key'], '', 'Open lower bound');
$expect(DashD_Period_Model::source_key(2026, ' q2 '), 'Q2 2026', 'Raw period key');
$expect(DashD_Period_Model::source_key(2026, 'invalid'), '', 'Invalid raw quarter');
$expect(DashD_Period_Model::display([]), [], 'Empty display');
$expect(DashD_Period_Model::controls([]), ['year_quarters'=>[], 'latest'=>['year'=>null, 'quarter'=>null]], 'Empty controls');

// Every subset of quarters, including gaps, duplicate rows and unsorted input.
for ($mask = 0; $mask < 16; $mask++) {
    $quarters = [];
    foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $i=>$quarter) if ($mask & (1 << $i)) $quarters[] = $quarter;
    $input = $rows(2025, array_merge(array_reverse($quarters), $quarters, ['Q5', '']));
    $annual = in_array('Q4', $quarters, true);
    foreach (['asc', 'desc'] as $direction) {
        $ordered = $direction === 'asc' ? $quarters : array_reverse($quarters);
        $periods = DashD_Period_Model::display($input, $direction);
        $labels = $annual ? ['2025'] : array_map(static fn($q) => $q . ' 2025', $ordered);
        $expect(array_column($periods, 'label'), $labels, 'Display ordering and annual collapse');
        $keys = array_merge(...array_merge([[]], array_column($periods, 'source_keys')));
        $expect($keys, array_map(static fn($q) => $q . ' 2025', $ordered), 'Every raw quarter mapped once');
        $expect(array_column($periods, 'type'), array_fill(0, count($periods), $annual ? 'annual' : 'quarter'), 'Period types');
    }
    foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $requested) {
        $expected = $requested === 'Q4' && $annual ? $quarters : [$requested];
        $expect(DashD_Period_Model::quarters_for($requested, array_reverse($quarters)), $expected, 'Single-period query agrees with display');
    }
    $controls = DashD_Period_Model::controls($input);
    $available = $quarters ? [2025 => $annual ? ['Q4'] : array_reverse($quarters)] : [];
    $expect($controls['year_quarters'], $available, 'Year controls expose annual Q4 or available quarters');
    $expect($controls['latest'], $quarters ? ['year'=>'2025','quarter'=>end($quarters)] : ['year'=>null,'quarter'=>null], 'Latest available period');
}
$mixed = array_merge($rows(2026, ['Q3','Q1']), $rows(2024, ['Q4']), $rows(2025, ['Q2','Q4']), $rows(0, ['Q1']));
$expect(array_column(DashD_Period_Model::display($mixed), 'label'), ['2024','2025','Q1 2026','Q3 2026'], 'Multi-year ascending');
$expect(array_column(DashD_Period_Model::display($mixed, 'desc'), 'label'), ['Q3 2026','Q1 2026','2025','2024'], 'Multi-year descending');
$expect(DashD_Period_Model::controls($mixed)['latest'], ['year'=>'2026','quarter'=>'Q3'], 'Latest does not invent missing Q4');
$expect(DashD_Period_Model::quarters_for('', ['Q4','Q1','q1','invalid']), ['Q1','Q4'], 'Legacy default selection and deduplication');
$expect(DashD_Period_Model::quarters_for('Q4', ['Q1','Q3']), ['Q4'], 'Explicit absent Q4 does not pretend a year is complete');
echo "OK: $checks period model checks passed.\n";
