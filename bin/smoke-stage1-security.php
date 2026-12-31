<?php
/**
 * Standalone regression checks for Stage 1 security, parsing, and Excel/Updater hardening.
 * Usage: php bin/smoke-stage1-security.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/../');
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}
if (!function_exists('__')) {
    function __($s, $d = '') { return $s; }
}
if (!function_exists('plugin_basename')) {
    function plugin_basename($f) { return 'dashd-analytics-pro/dashd-analytics-pro.php'; }
}
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
}

require_once __DIR__ . '/../includes/github-updater.php';
require_once __DIR__ . '/../includes/services/class-dashd-xlsx-reader.php';
require_once __DIR__ . '/../includes/services/class-dashd-excel-validator.php';

// Load dashd_parse_numeric_value without executing full plugin bootstrap.
$main_src = file_get_contents(__DIR__ . '/../dashd-analytics-pro.php');
if (!preg_match("/if \\(!function_exists\\('dashd_parse_numeric_value'\\)\\) \\{(.*?)\\n\\}\\n\\nif \\(!function_exists\\('dashd_normalize_calc_formula'\\)\\)/s", $main_src, $m)) {
    fwrite(STDERR, "FAIL: Could not extract dashd_parse_numeric_value\n");
    exit(1);
}
eval("if (!function_exists('dashd_parse_numeric_value')) {" . $m[1] . "\n}");

$passed = 0;
$failed = 0;
function s1_assert($cond, $label) {
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function s1_build_xlsx(array $entries) {
    $path = tempnam(sys_get_temp_dir(), 'dashd_s1_') . '.xlsx';
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create temp XLSX');
    }
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    return $path;
}

$tmp_files = [];

try {
    // 1. GitHub Updater token exfiltration guard & cache key consistency.
    $updater = new DashD_Github_Updater(__DIR__ . '/../dashd-analytics-pro.php', '11.10.9', 'webmaster880/dashd-analytics-pro-base', 'main', 'ghp_secret_token');

    $good_api = $updater->filter_http_request_args(['headers' => []], 'https://api.github.com/repos/webmaster880/dashd-analytics-pro-base/releases/latest');
    s1_assert(($good_api['headers']['Authorization'] ?? '') === 'Bearer ghp_secret_token', 'Attaches token to exact HTTPS GitHub API repo URL');
    s1_assert(($good_api['headers']['Accept'] ?? '') === 'application/vnd.github+json', 'Uses JSON Accept header for release metadata');

    $good_asset = $updater->filter_http_request_args(['headers' => []], 'https://api.github.com/repos/webmaster880/dashd-analytics-pro-base/releases/assets/12345');
    s1_assert(($good_asset['headers']['Authorization'] ?? '') === 'Bearer ghp_secret_token', 'Attaches token to exact GitHub API asset URL');
    s1_assert(($good_asset['headers']['Accept'] ?? '') === 'application/octet-stream', 'Uses octet-stream Accept header for private release asset');

    foreach ([
        'https://evil.example/?x=github.com/webmaster880/dashd-analytics-pro-base/releases',
        'https://evil.example/api.github.com/repos/webmaster880/dashd-analytics-pro-base/releases/latest',
        'http://api.github.com/repos/webmaster880/dashd-analytics-pro-base/releases/latest',
        'https://user@api.github.com/repos/webmaster880/dashd-analytics-pro-base/releases/latest',
        'https://api.github.com/repos/webmaster880/dashd-analytics-pro-base-evil/releases/latest',
        'https://api.github.com/repos/webmaster880/dashd-analytics-pro-base/../../other/repo',
    ] as $bad_url) {
        $res = $updater->filter_http_request_args(['headers' => []], $bad_url);
        s1_assert(!isset($res['headers']['Authorization']), 'Blocks token leak to spoofed URL: ' . $bad_url);
    }

    $ref_method = new ReflectionMethod($updater, 'release_cache_key');
    if (PHP_VERSION_ID < 80100) {
        $ref_method->setAccessible(true);
    }
    s1_assert(
        $ref_method->invoke($updater) === dashd_github_updater_cache_key('webmaster880/dashd-analytics-pro-base', 'main'),
        'DashD_Github_Updater::release_cache_key matches dashd_github_updater_cache_key()'
    );

    // 2. Numeric parser edge cases.
    s1_assert(abs(dashd_parse_numeric_value('1,234,567.89') - 1234567.89) < 1e-6, 'Parses Anglo thousands + decimal point');
    s1_assert(abs(dashd_parse_numeric_value('1.234.567,89') - 1234567.89) < 1e-6, 'Parses EU thousands + decimal comma');
    s1_assert(abs(dashd_parse_numeric_value('1,234,567') - 1234567.0) < 1e-6, 'Parses multi-group comma thousands');
    s1_assert(abs(dashd_parse_numeric_value('1 234,5') - 1234.5) < 1e-6, 'Parses space thousands + decimal comma');
    s1_assert(abs(dashd_parse_numeric_value('-42.5') - (-42.5)) < 1e-6, 'Parses negative float');
    s1_assert(dashd_parse_numeric_value('0') === 0.0, 'Parses explicit zero as 0.0');
    s1_assert(dashd_parse_numeric_value('') === null, 'Empty string returns null (never silent 0)');
    s1_assert(dashd_parse_numeric_value('N/A') === null, 'N/A returns null (never silent 0)');
    s1_assert(dashd_parse_numeric_value('-') === null, 'Dash placeholder returns null');
    s1_assert(dashd_parse_numeric_value('#REF!') === null, 'Formula error text returns null');
    s1_assert(dashd_parse_numeric_value('1e20') === null, 'Out-of-range value returns null');

    // 3. XLSX forged cell row coordinate DoS blocked immediately.
    $base_wb = '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Main" sheetId="1" r:id="rId1"/></sheets></workbook>';
    $base_rels = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>';
    $dos_sheet = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A999999999" t="inlineStr"><is><t>boom</t></is></c></row></sheetData></worksheet>';
    $dos_file = s1_build_xlsx([
        'xl/workbook.xml' => $base_wb,
        'xl/_rels/workbook.xml.rels' => $base_rels,
        'xl/worksheets/sheet1.xml' => $dos_sheet,
    ]);
    $tmp_files[] = $dos_file;
    $dos_res = DashD_Xlsx_Reader::read_file($dos_file, ['max_rows' => 100]);
    s1_assert(!$dos_res['ok'] && ($dos_res['error_code'] ?? '') === 'sheet_row_index_limit', 'Blocks forged <c r="A999999999"> cell row DoS');

    // 4. Benign HTTPS hyperlink allowed; dangerous file:// and non-hyperlink external targets blocked.
    $ok_sheet = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Hello</t></is></c></row></sheetData></worksheet>';
    $benign_link_file = s1_build_xlsx([
        'xl/workbook.xml' => $base_wb,
        'xl/_rels/workbook.xml.rels' => $base_rels,
        'xl/worksheets/sheet1.xml' => $ok_sheet,
        'xl/worksheets/_rels/sheet1.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://www.ebrd.com/report" TargetMode="External"/></Relationships>',
    ]);
    $tmp_files[] = $benign_link_file;
    $benign_res = DashD_Xlsx_Reader::read_file($benign_link_file);
    s1_assert($benign_res['ok'] === true, 'Allows benign HTTPS worksheet hyperlink');

    $ext_img_file = s1_build_xlsx([
        'xl/workbook.xml' => $base_wb,
        'xl/_rels/workbook.xml.rels' => $base_rels,
        'xl/worksheets/sheet1.xml' => $ok_sheet,
        'xl/worksheets/_rels/sheet1.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="https://evil.example/tracker.png" TargetMode="External"/></Relationships>',
    ]);
    $tmp_files[] = $ext_img_file;
    $ext_img_res = DashD_Xlsx_Reader::read_file($ext_img_file);
    s1_assert(!$ext_img_res['ok'] && ($ext_img_res['error_code'] ?? '') === 'security_external_links', 'Blocks external non-hyperlink relationship (tracking image)');

    // 5. First-sheet-only skips oversized secondary sheet while keeping sheet name stub.
    $two_wb = '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Main" sheetId="1" r:id="rId1"/><sheet name="HugeBackup" sheetId="2" r:id="rId2"/></sheets></workbook>';
    $two_rels = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>';
    $two_file = s1_build_xlsx([
        'xl/workbook.xml' => $two_wb,
        'xl/_rels/workbook.xml.rels' => $two_rels,
        'xl/worksheets/sheet1.xml' => $ok_sheet,
        'xl/worksheets/sheet2.xml' => $dos_sheet, // Would exceed max_rows=100 if parsed!
    ]);
    $tmp_files[] = $two_file;
    $two_res = DashD_Xlsx_Reader::read_file($two_file, ['max_rows' => 100, 'first_sheet_only' => true]);
    s1_assert($two_res['ok'] === true && count($two_res['sheets']) === 2 && $two_res['sheets'][1]['name'] === 'HugeBackup' && !empty($two_res['sheets'][1]['skipped']), 'Skips oversized secondary sheet when first_sheet_only=true');

    // 6. Phonetic <rPh> runs are excluded from shared strings.
    $sst_xml = '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Ukraine</t><rPh sb="0" eb="1"><t>PHONETIC</t></rPh></si></sst>';
    $sst_sheet = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>';
    $sst_file = s1_build_xlsx([
        'xl/workbook.xml' => $base_wb,
        'xl/_rels/workbook.xml.rels' => $base_rels,
        'xl/sharedStrings.xml' => $sst_xml,
        'xl/worksheets/sheet1.xml' => $sst_sheet,
    ]);
    $tmp_files[] = $sst_file;
    $sst_res = DashD_Xlsx_Reader::read_file($sst_file);
    s1_assert(($sst_res['sheets'][0]['rows'][1][1]['value'] ?? '') === 'Ukraine', 'Excludes <rPh> phonetic text from shared strings');

    // 7. Ignored countries (Azerbaijan) take precedence even if passed in countries array.
    $fake_sheet = [
        'name' => 'FactSheet',
        'max_row' => 5,
        'max_col' => 6,
        'rows' => [
            1 => [1 => ['ref' => 'A1', 'col' => 1, 'row' => 1, 'kind' => 'string', 'value' => 'Fact Sheet Total Q1 2026', 'formula' => null]],
            2 => [
                1 => ['ref' => 'A2', 'col' => 1, 'row' => 2, 'kind' => 'string', 'value' => 'Indicator', 'formula' => null],
                2 => ['ref' => 'B2', 'col' => 2, 'row' => 2, 'kind' => 'string', 'value' => 'Armenia', 'formula' => null],
                3 => ['ref' => 'C2', 'col' => 3, 'row' => 2, 'kind' => 'string', 'value' => 'Georgia', 'formula' => null],
                4 => ['ref' => 'D2', 'col' => 4, 'row' => 2, 'kind' => 'string', 'value' => 'Moldova', 'formula' => null],
                5 => ['ref' => 'E2', 'col' => 5, 'row' => 2, 'kind' => 'string', 'value' => 'Ukraine', 'formula' => null],
                6 => ['ref' => 'F2', 'col' => 6, 'row' => 2, 'kind' => 'string', 'value' => 'Azerbaijan', 'formula' => null],
            ],
            3 => [
                1 => ['ref' => 'A3', 'col' => 1, 'row' => 3, 'kind' => 'string', 'value' => 'Committed', 'formula' => null],
                2 => ['ref' => 'B3', 'col' => 2, 'row' => 3, 'kind' => 'number', 'value' => 10.0, 'formula' => null],
                3 => ['ref' => 'C3', 'col' => 3, 'row' => 3, 'kind' => 'number', 'value' => 20.0, 'formula' => null],
                4 => ['ref' => 'D3', 'col' => 4, 'row' => 3, 'kind' => 'number', 'value' => 30.0, 'formula' => null],
                5 => ['ref' => 'E3', 'col' => 5, 'row' => 3, 'kind' => 'number', 'value' => 40.0, 'formula' => null],
                6 => ['ref' => 'F3', 'col' => 6, 'row' => 3, 'kind' => 'number', 'value' => 999.0, 'formula' => null],
            ],
        ],
    ];
    $val_res = DashD_Excel_Validator::validate_workbook([$fake_sheet], [
        'countries' => ['Armenia', 'Georgia', 'Moldova', 'Ukraine', 'Azerbaijan'],
        'ignored_countries' => ['Azerbaijan'],
        'indicator_mappings' => [
            ['indicator_name' => 'Committed', 'source_key' => 'table1', 'aliases' => ['Committed']],
        ],
    ]);
    s1_assert($val_res['valid'] === true && count($val_res['records']) === 4, 'Ignored country Azerbaijan is excluded even if present in required countries list');
} finally {
    foreach ($tmp_files as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
}

echo "Stage 1 security & integrity checks: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
