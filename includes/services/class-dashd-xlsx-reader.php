<?php
/**
 * Safe zero-dependency OOXML (.xlsx) reader.
 *
 * Uses PHP's built-in ZipArchive + DOMDocument/SimpleXML with strict XXE,
 * zip-bomb, entry-count, row, and column limits. Distinguishes numeric zero,
 * empty cells, missing cells, cached formula values, and formula errors.
 */

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

if (!class_exists('DashD_Xlsx_Reader')) {
    final class DashD_Xlsx_Reader {
        const DEFAULT_MAX_FILE_BYTES = 5242880; // 5 MB
        const DEFAULT_MAX_UNCOMPRESSED_BYTES = 26214400; // 25 MB
        const DEFAULT_MAX_ENTRIES = 200;
        const DEFAULT_MAX_ROWS = 5000;
        const DEFAULT_MAX_COLS = 100;

        /**
         * Read an .xlsx file into a structured array of sheets and typed cells.
         *
         * @param string $file_path
         * @param array  $options
         * @return array{ok:bool, error_code?:string, error?:string, sheets?:array<int,array>}
         */
        public static function read_file($file_path, array $options = []) {
            if (!class_exists('ZipArchive')) {
                return self::fail('zip_unavailable', 'PHP ZipArchive extension is not available on this server.');
            }
            if (!class_exists('DOMDocument')) {
                return self::fail('xml_unavailable', 'PHP DOMDocument extension is not available on this server.');
            }

            $file_path = (string) $file_path;
            if ($file_path === '' || !is_file($file_path) || !is_readable($file_path)) {
                return self::fail('file_unreadable', 'Uploaded XLSX file could not be read.');
            }

            $max_file_bytes = max(1024, (int) ($options['max_file_bytes'] ?? self::DEFAULT_MAX_FILE_BYTES));
            $max_uncompressed = max(4096, (int) ($options['max_uncompressed_bytes'] ?? self::DEFAULT_MAX_UNCOMPRESSED_BYTES));
            $max_entries = max(10, (int) ($options['max_entries'] ?? self::DEFAULT_MAX_ENTRIES));
            $max_rows = max(1, (int) ($options['max_rows'] ?? self::DEFAULT_MAX_ROWS));
            $max_cols = max(1, (int) ($options['max_cols'] ?? self::DEFAULT_MAX_COLS));

            $file_size = @filesize($file_path);
            if ($file_size === false || $file_size <= 0) {
                return self::fail('file_empty', 'Uploaded XLSX file is empty.');
            }
            if ($file_size > $max_file_bytes) {
                return self::fail(
                    'file_too_large',
                    sprintf('File exceeds the maximum allowed size (%d bytes).', $max_file_bytes)
                );
            }

            // Verify ZIP local file header magic bytes (PK\x03\x04); flag legacy binary OLE2 (.xls) explicitly.
            $fh = @fopen($file_path, 'rb');
            $magic = $fh ? fread($fh, 8) : '';
            if ($fh) {
                fclose($fh);
            }
            if (substr($magic, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
                return self::fail(
                    'security_legacy_binary',
                    'Legacy binary Excel (.xls / OLE2) files are blocked for security reasons because they can contain hidden macros. Re-save as a macro-free .xlsx file.'
                );
            }
            if (substr($magic, 0, 4) !== "PK\x03\x04") {
                return self::fail('invalid_xlsx_signature', 'File is not a valid XLSX (ZIP) archive.');
            }

            $zip = new ZipArchive();
            $opened = $zip->open($file_path, ZipArchive::RDONLY);
            if ($opened !== true) {
                return self::fail('zip_open_failed', 'Unable to open XLSX archive.');
            }

            try {
                if ($zip->numFiles > $max_entries) {
                    return self::fail(
                        'zip_too_many_entries',
                        sprintf('XLSX archive contains too many entries (%d; limit %d).', $zip->numFiles, $max_entries)
                    );
                }

                $total_uncompressed = 0;
                $entry_names = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (!is_array($stat)) {
                        continue;
                    }
                    $entry_name = (string) ($stat['name'] ?? '');
                    if (self::has_unsafe_zip_path($entry_name)) {
                        return self::fail('zip_unsafe_path', 'XLSX archive contains an unsafe entry path.');
                    }
                    $entry_size = (int) ($stat['size'] ?? 0);
                    if ($entry_size < 0) {
                        return self::fail('zip_corrupt_entry', 'XLSX archive contains a corrupt entry size.');
                    }
                    $total_uncompressed += $entry_size;
                    if ($total_uncompressed > $max_uncompressed) {
                        return self::fail(
                            'zip_uncompressed_limit',
                            sprintf('XLSX uncompressed content exceeds the safety limit (%d bytes).', $max_uncompressed)
                        );
                    }
                    $entry_names[] = str_replace('\\', '/', $entry_name);
                }

                // Security audit across the entire archive (blocks VBA/XLM macros, ActiveX, OLE embeddings, external links, dangerous .rels).
                $sec = self::scan_archive_security($zip, $entry_names, $max_uncompressed);
                if (!$sec['ok']) {
                    return $sec;
                }

                $workbook_xml = self::read_zip_entry($zip, 'xl/workbook.xml', $max_uncompressed);
                if ($workbook_xml === null) {
                    return self::fail('missing_workbook', 'Archive is missing xl/workbook.xml.');
                }

                $workbook_dom = self::load_safe_xml($workbook_xml);
                if ($workbook_dom === null) {
                    return self::fail('invalid_workbook_xml', 'xl/workbook.xml could not be parsed safely.');
                }

                $rels_map = [];
                $rels_xml = self::read_zip_entry($zip, 'xl/_rels/workbook.xml.rels', $max_uncompressed);
                if ($rels_xml !== null) {
                    $rels_dom = self::load_safe_xml($rels_xml);
                    if ($rels_dom === null) {
                        return self::fail('invalid_rels_xml', 'xl/_rels/workbook.xml.rels could not be parsed safely.');
                    }
                    $rels_map = self::parse_relationships($rels_dom);
                }

                $shared_strings = [];
                $sst_xml = self::read_zip_entry($zip, 'xl/sharedStrings.xml', $max_uncompressed);
                if ($sst_xml !== null) {
                    $sst_dom = self::load_safe_xml($sst_xml);
                    if ($sst_dom === null) {
                        return self::fail('invalid_shared_strings', 'xl/sharedStrings.xml could not be parsed safely.');
                    }
                    $shared_strings = self::parse_shared_strings($sst_dom);
                }

                $sheet_defs = self::parse_sheet_definitions($workbook_dom, $rels_map);
                if (empty($sheet_defs)) {
                    return self::fail('no_sheets', 'Workbook does not contain any readable worksheets.');
                }

                $first_sheet_only = !empty($options['first_sheet_only']);
                $sheets = [];
                foreach ($sheet_defs as $sheet_index => $sheet_def) {
                    if ($first_sheet_only && $sheet_index > 0) {
                        $sheets[] = [
                            'name' => $sheet_def['name'],
                            'rows' => [],
                            'max_row' => 0,
                            'max_col' => 0,
                            'skipped' => true,
                        ];
                        continue;
                    }
                    $exceeded = false;
                    $sheet_xml = self::read_zip_entry($zip, $sheet_def['path'], $max_uncompressed, $exceeded);
                    if ($exceeded) {
                        return self::fail(
                            'zip_uncompressed_limit',
                            sprintf('XLSX uncompressed content exceeds the safety limit (%d bytes).', $max_uncompressed)
                        );
                    }
                    if ($sheet_xml === null) {
                        return self::fail(
                            'missing_sheet_xml',
                            sprintf('Worksheet "%s" XML entry (%s) is missing.', $sheet_def['name'], $sheet_def['path'])
                        );
                    }
                    $sheet_dom = self::load_safe_xml($sheet_xml);
                    if ($sheet_dom === null) {
                        return self::fail(
                            'invalid_sheet_xml',
                            sprintf('Worksheet "%s" XML could not be parsed safely.', $sheet_def['name'])
                        );
                    }

                    $parsed_sheet = self::parse_worksheet($sheet_dom, $sheet_def['name'], $shared_strings, $max_rows, $max_cols);
                    if (!$parsed_sheet['ok']) {
                        return $parsed_sheet;
                    }
                    $sheets[] = $parsed_sheet['sheet'];
                }

                return [
                    'ok' => true,
                    'sheets' => $sheets,
                ];
            } finally {
                $zip->close();
            }
        }

        /**
         * Inspect raw formula or string value for DDE / command-execution / exfiltration payloads.
         *
         * @param string|null $formula
         * @param string|null $text
         * @return string|null Matched dangerous token, or null if safe.
         */
        public static function detect_dangerous_formula($formula, $text = null) {
            if (is_string($formula) && trim($formula) !== '') {
                $f = trim($formula);
                if (preg_match('/\b(CALL|REGISTER|REGISTER\.ID|EXEC|SYSTEM|SHELL|WEBSERVICE|FILTERXML|RTD)\s*\(/i', $f, $m)) {
                    return strtoupper($m[1]) . '()';
                }
                if (preg_match('/\b(CMD|POWERSHELL|MSEXCEL|MSHTA|WSCRIPT|CSCRIPT|REGSVR32|RUNDLL32)\s*\|/i', $f, $m)) {
                    return strtoupper($m[1]) . '| (DDE)';
                }
                if (preg_match('/(?:file|smb|mhtml|javascript):\/\/|\\\\\\\\[a-z0-9_.-]+\\\\/i', $f, $m)) {
                    return trim($m[0]);
                }
            }

            if (is_string($text) && trim($text) !== '') {
                $t = ltrim($text);
                if ($t !== '' && in_array($t[0], ['=', '+', '-', '@'], true)) {
                    if (preg_match('/^[=+\-@]\s*(?:CMD|POWERSHELL|MSEXCEL|MSHTA|WSCRIPT|CSCRIPT|REGSVR32|RUNDLL32)\s*\|/i', $t, $m)) {
                        return 'DDE formula injection';
                    }
                    if (preg_match('/^[=+\-@]\s*(?:CALL|REGISTER|REGISTER\.ID|EXEC|SYSTEM|SHELL|WEBSERVICE|FILTERXML|RTD|HYPERLINK)\s*\(/i', $t, $m)) {
                        return 'Formula injection (' . trim($m[0]) . ')';
                    }
                }
            }

            return null;
        }

        /**
         * Scan the ZIP archive for macros, ActiveX, embedded objects, executables, and external links.
         *
         * @param ZipArchive $zip
         * @param string[]   $entry_names
         * @param int        $max_bytes
         * @return array{ok:bool, error_code?:string, error?:string}
         */
        private static function scan_archive_security(ZipArchive $zip, array $entry_names, $max_bytes) {
            foreach ($entry_names as $raw_name) {
                $name = ltrim($raw_name, '/');
                $lower = strtolower($name);

                // 1. VBA and Excel 4.0 XLM macros.
                if (
                    preg_match('#(^|/)vbaproject[^/]*$#i', $lower)
                    || preg_match('#(^|/)vbadata\.xml$#i', $lower)
                    || strpos($lower, 'xl/macrosheets/') === 0
                    || strpos($lower, 'xl/dialogsheets/') === 0
                    || (strpos($lower, 'xl/') === 0 && substr($lower, -4) === '.bin' && strpos($lower, 'xl/printersettings/') !== 0)
                ) {
                    return self::fail(
                        'security_macros_detected',
                        sprintf('Security block: Excel file contains macros or binary script payload (%s). Upload a macro-free .xlsx file.', $name)
                    );
                }

                // 2. ActiveX controls, embedded OLE objects, or executable files.
                if (
                    strpos($lower, 'xl/activex/') === 0
                    || strpos($lower, 'xl/embeddings/') === 0
                    || strpos($lower, 'xl/ctrlprops/') === 0
                    || preg_match('/\.(exe|dll|bat|cmd|ps1|vbs|vbe|js|jse|hta|scr|jar|com|msi|sh|php|phtml)$/i', $lower)
                ) {
                    return self::fail(
                        'security_embedded_objects',
                        sprintf('Security block: Excel file contains ActiveX or embedded executable/object (%s).', $name)
                    );
                }

                // 3. External links directory.
                if (strpos($lower, 'xl/externallinks/') === 0) {
                    return self::fail(
                        'security_external_links',
                        sprintf('Security block: Excel file contains external workbook links (%s). Break external links and re-save as static values.', $name)
                    );
                }
            }

            // 4. Inspect [Content_Types].xml for macro-enabled / ActiveX / OLE MIME types.
            $ct_xml = self::read_zip_entry($zip, '[Content_Types].xml', $max_bytes);
            if ($ct_xml !== null) {
                $ct_dom = self::load_safe_xml($ct_xml);
                if ($ct_dom === null) {
                    return self::fail('invalid_content_types_xml', '[Content_Types].xml could not be parsed safely.');
                }
                if (preg_match('/(vbaProject|macroEnabled|xlMacrosheet|activeX|oleObject)/i', $ct_xml, $m)) {
                    return self::fail(
                        'security_macros_detected',
                        sprintf('Security block: Excel content types declare unsafe macro/ActiveX content (%s).', $m[1])
                    );
                }
            }

            // 5. Inspect every .rels file in the archive for dangerous external targets or macro/OLE relationships.
            foreach ($entry_names as $raw_name) {
                $name = ltrim($raw_name, '/');
                if (strtolower(substr($name, -5)) !== '.rels') {
                    continue;
                }
                $rels_xml = self::read_zip_entry($zip, $name, $max_bytes);
                if ($rels_xml === null) {
                    continue;
                }
                $rels_dom = self::load_safe_xml($rels_xml);
                if ($rels_dom === null) {
                    return self::fail('invalid_rels_xml', sprintf('Relationship file "%s" could not be parsed safely.', $name));
                }
                $rels = $rels_dom->getElementsByTagName('Relationship');
                foreach ($rels as $rel) {
                    if (!$rel instanceof DOMElement) {
                        continue;
                    }
                    $rel_type = strtolower((string) $rel->getAttribute('Type'));
                    $target = trim((string) $rel->getAttribute('Target'));
                    $target_mode = strtolower(trim((string) $rel->getAttribute('TargetMode')));

                    if (preg_match('/(vbaproject|xlmacrosheet|activex|oleobject|attachedtemplate|externallink)/i', $rel_type, $m)) {
                        return self::fail(
                            'security_macros_detected',
                            sprintf('Security block: Excel file declares an unsafe relationship (%s in %s).', $m[1], $name)
                        );
                    }
                    if ($target_mode === 'external') {
                        $is_hyperlink_rel = substr($rel_type, -10) === '/hyperlink';
                        $is_benign_hyperlink = $is_hyperlink_rel
                            && $target !== ''
                            && preg_match('/[\x00-\x1F\x7F]/', $target) !== 1
                            && preg_match('/^(https?:\/\/|mailto:)/i', $target) === 1;
                        if (!$is_benign_hyperlink) {
                            return self::fail(
                                'security_external_links',
                                sprintf('Security block: Excel file contains an external relationship target (%s in %s).', $target, $name)
                            );
                        }
                    }
                }
            }

            return ['ok' => true];
        }

        /**
         * Convert Excel column letters (A, B, ..., AA) to 1-based column index.
         *
         * @param string $letters
         * @return int
         */
        public static function col_letters_to_index($letters) {
            $letters = strtoupper(trim((string) $letters));
            if ($letters === '' || !preg_match('/^[A-Z]+$/', $letters)) {
                return 0;
            }
            $index = 0;
            $len = strlen($letters);
            for ($i = 0; $i < $len; $i++) {
                $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
            }
            return $index;
        }

        /**
         * Convert 1-based column index to Excel column letters (1 -> A, 27 -> AA).
         *
         * @param int $index
         * @return string
         */
        public static function index_to_col_letters($index) {
            $index = (int) $index;
            if ($index <= 0) {
                return '';
            }
            $letters = '';
            while ($index > 0) {
                $rem = ($index - 1) % 26;
                $letters = chr(ord('A') + $rem) . $letters;
                $index = intdiv($index - 1, 26);
            }
            return $letters;
        }

        private static function fail($code, $message) {
            return [
                'ok' => false,
                'error_code' => (string) $code,
                'error' => (string) $message,
            ];
        }

        private static function has_unsafe_zip_path($entry_name) {
            $normalized = str_replace('\\', '/', (string) $entry_name);
            if ($normalized === '' || strpos($normalized, "\0") !== false) {
                return true;
            }
            if ($normalized[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $normalized)) {
                return true;
            }
            return false;
        }

        private static function read_zip_entry(ZipArchive $zip, $entry_name, $max_bytes, &$exceeded = false) {
            $exceeded = false;
            $entry_name = ltrim(str_replace('\\', '/', (string) $entry_name), '/');
            $index = $zip->locateName($entry_name, ZipArchive::FL_NOCASE);
            if ($index === false) {
                return null;
            }
            $stat = $zip->statIndex($index);
            if (is_array($stat) && isset($stat['size']) && (int) $stat['size'] > $max_bytes) {
                $exceeded = true;
                return null;
            }

            $actual_name = is_array($stat) && isset($stat['name']) ? (string) $stat['name'] : $entry_name;
            $stream = $zip->getStream($actual_name);
            if (is_resource($stream)) {
                $buffer = '';
                $total = 0;
                try {
                    while (!feof($stream)) {
                        $chunk = fread($stream, 65536);
                        if ($chunk === false) {
                            return null;
                        }
                        $total += strlen($chunk);
                        if ($total > $max_bytes) {
                            $exceeded = true;
                            return null;
                        }
                        $buffer .= $chunk;
                    }
                } finally {
                    fclose($stream);
                }
                return $buffer;
            }

            $contents = $zip->getFromIndex($index);
            if (!is_string($contents)) {
                return null;
            }
            if (strlen($contents) > $max_bytes) {
                $exceeded = true;
                return null;
            }
            return $contents;
        }

        private static function load_safe_xml($xml) {
            if (!is_string($xml) || trim($xml) === '') {
                return null;
            }
            // Reject DOCTYPE / ENTITY declarations to block XXE & Billion Laughs outright.
            if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml)) {
                return null;
            }

            $prev_errors = libxml_use_internal_errors(true);
            libxml_clear_errors();
            $dom = new DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $loaded = @$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            libxml_clear_errors();
            libxml_use_internal_errors($prev_errors);

            return $loaded ? $dom : null;
        }

        private static function parse_relationships(DOMDocument $rels_dom) {
            $map = [];
            $nodes = $rels_dom->getElementsByTagName('Relationship');
            foreach ($nodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                $id = (string) $node->getAttribute('Id');
                $target = (string) $node->getAttribute('Target');
                if ($id === '' || $target === '') {
                    continue;
                }
                $map[$id] = self::normalize_xl_target($target);
            }
            return $map;
        }

        private static function normalize_xl_target($target) {
            $target = str_replace('\\', '/', trim((string) $target));
            if ($target === '') {
                return '';
            }
            if ($target[0] === '/') {
                $target = ltrim($target, '/');
            } elseif (strpos($target, 'xl/') !== 0) {
                $target = 'xl/' . ltrim($target, './');
            }
            // Collapse any safe internal ./ segments.
            $parts = [];
            foreach (explode('/', $target) as $segment) {
                if ($segment === '' || $segment === '.') {
                    continue;
                }
                if ($segment === '..') {
                    array_pop($parts);
                    continue;
                }
                $parts[] = $segment;
            }
            return implode('/', $parts);
        }

        private static function parse_shared_strings(DOMDocument $sst_dom) {
            $strings = [];
            $items = $sst_dom->getElementsByTagName('si');
            foreach ($items as $si) {
                if (!$si instanceof DOMElement) {
                    continue;
                }
                $text = '';
                // Read direct <t> and rich-text <r><t> children only; skip <rPh> phonetic runs.
                foreach ($si->childNodes as $child) {
                    if (!$child instanceof DOMElement) {
                        continue;
                    }
                    if ($child->localName === 't') {
                        $text .= (string) $child->textContent;
                    } elseif ($child->localName === 'r') {
                        foreach ($child->childNodes as $r_child) {
                            if ($r_child instanceof DOMElement && $r_child->localName === 't') {
                                $text .= (string) $r_child->textContent;
                            }
                        }
                    }
                }
                $strings[] = $text;
            }
            return $strings;
        }

        private static function parse_sheet_definitions(DOMDocument $workbook_dom, array $rels_map) {
            $defs = [];
            $sheets = $workbook_dom->getElementsByTagName('sheet');
            $idx = 0;
            foreach ($sheets as $sheet) {
                if (!$sheet instanceof DOMElement) {
                    continue;
                }
                $idx++;
                $name = (string) $sheet->getAttribute('name');
                if ($name === '') {
                    $name = 'Sheet' . $idx;
                }
                $rel_id = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                if ($rel_id === '') {
                    $rel_id = (string) $sheet->getAttribute('r:id');
                }
                $path = ($rel_id !== '' && isset($rels_map[$rel_id]))
                    ? $rels_map[$rel_id]
                    : 'xl/worksheets/sheet' . $idx . '.xml';
                $defs[] = [
                    'name' => $name,
                    'path' => $path,
                ];
            }
            return $defs;
        }

        private static function parse_worksheet(DOMDocument $sheet_dom, $sheet_name, array $shared_strings, $max_rows, $max_cols) {
            $rows = [];
            $max_row_seen = 0;
            $max_col_seen = 0;
            $row_count = 0;

            $row_nodes = $sheet_dom->getElementsByTagName('row');
            foreach ($row_nodes as $row_node) {
                if (!$row_node instanceof DOMElement) {
                    continue;
                }
                $row_count++;
                if ($row_count > $max_rows) {
                    return self::fail(
                        'sheet_too_many_rows',
                        sprintf('Worksheet "%s" exceeds maximum allowed rows (%d).', $sheet_name, $max_rows)
                    );
                }

                $row_num = (int) $row_node->getAttribute('r');
                if ($row_num <= 0) {
                    $row_num = $max_row_seen + 1;
                }
                if ($row_num > $max_rows) {
                    return self::fail(
                        'sheet_row_index_limit',
                        sprintf('Worksheet "%s" row %d exceeds maximum allowed row index (%d).', $sheet_name, $row_num, $max_rows)
                    );
                }

                $cells = [];
                $auto_col = 0;
                foreach ($row_node->childNodes as $child) {
                    if (!$child instanceof DOMElement || $child->localName !== 'c') {
                        continue;
                    }
                    $ref = strtoupper(trim((string) $child->getAttribute('r')));
                    $col_index = 0;
                    if ($ref !== '' && preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) {
                        $col_index = self::col_letters_to_index($m[1]);
                        $cell_row = (int) $m[2];
                        if ($cell_row > 0) {
                            if ($cell_row > $max_rows) {
                                return self::fail(
                                    'sheet_row_index_limit',
                                    sprintf('Worksheet "%s" row %d exceeds maximum allowed row index (%d).', $sheet_name, $cell_row, $max_rows)
                                );
                            }
                            $row_num = $cell_row;
                        }
                        $auto_col = $col_index;
                    } else {
                        $auto_col++;
                        $col_index = $auto_col;
                        $ref = self::index_to_col_letters($col_index) . $row_num;
                    }

                    if ($col_index <= 0) {
                        continue;
                    }
                    if ($col_index > $max_cols) {
                        return self::fail(
                            'sheet_too_many_cols',
                            sprintf('Worksheet "%s" row %d exceeds maximum allowed columns (%d).', $sheet_name, $row_num, $max_cols)
                        );
                    }

                    $parsed_cell = self::parse_cell($child, $ref, $col_index, $row_num, $shared_strings);
                    $danger = self::detect_dangerous_formula(
                        $parsed_cell['formula'] ?? null,
                        ($parsed_cell['kind'] === 'string') ? (string) ($parsed_cell['value'] ?? '') : null
                    );
                    if ($danger !== null) {
                        return self::fail(
                            'security_dangerous_formula',
                            sprintf(
                                'Security block: Potentially malicious formula or DDE payload (%s) detected on sheet "%s", row %d, cell %s.',
                                $danger,
                                $sheet_name,
                                $row_num,
                                $ref
                            )
                        );
                    }
                    $cells[$col_index] = $parsed_cell;
                    if ($col_index > $max_col_seen) {
                        $max_col_seen = $col_index;
                    }
                }

                if (!empty($cells)) {
                    $rows[$row_num] = $cells;
                    if ($row_num > $max_row_seen) {
                        $max_row_seen = $row_num;
                    }
                }
            }

            ksort($rows, SORT_NUMERIC);

            return [
                'ok' => true,
                'sheet' => [
                    'name' => $sheet_name,
                    'max_row' => $max_row_seen,
                    'max_col' => $max_col_seen,
                    'rows' => $rows,
                ],
            ];
        }

        private static function parse_cell(DOMElement $cell, $ref, $col_index, $row_num, array $shared_strings) {
            $type = (string) $cell->getAttribute('t');
            $formula = null;
            $raw_v = null;
            $has_v = false;
            $inline_str = null;

            foreach ($cell->childNodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                if ($node->localName === 'f') {
                    $formula = (string) $node->textContent;
                } elseif ($node->localName === 'v') {
                    $raw_v = (string) $node->textContent;
                    $has_v = true;
                } elseif ($node->localName === 'is') {
                    $buf = '';
                    $t_nodes = $node->getElementsByTagName('t');
                    foreach ($t_nodes as $t_node) {
                        $buf .= (string) $t_node->textContent;
                    }
                    $inline_str = $buf;
                }
            }

            $is_formula = ($formula !== null);

            if ($type === 'e') {
                return [
                    'ref' => $ref,
                    'row' => $row_num,
                    'col' => $col_index,
                    'kind' => 'error',
                    'value' => $has_v ? trim($raw_v) : '#ERROR!',
                    'raw' => $raw_v,
                    'is_formula' => $is_formula,
                    'formula' => $formula,
                ];
            }

            if ($type === 's') {
                if (!$has_v || trim($raw_v) === '') {
                    return [
                        'ref' => $ref,
                        'row' => $row_num,
                        'col' => $col_index,
                        'kind' => 'empty',
                        'value' => null,
                        'raw' => '',
                        'is_formula' => $is_formula,
                        'formula' => $formula,
                    ];
                }
                $idx = (int) $raw_v;
                $str = isset($shared_strings[$idx]) ? $shared_strings[$idx] : '';
                if (trim($str) === '') {
                    return [
                        'ref' => $ref,
                        'row' => $row_num,
                        'col' => $col_index,
                        'kind' => 'empty',
                        'value' => null,
                        'raw' => $str,
                        'is_formula' => $is_formula,
                        'formula' => $formula,
                    ];
                }
                return [
                    'ref' => $ref,
                    'row' => $row_num,
                    'col' => $col_index,
                    'kind' => 'string',
                    'value' => $str,
                    'raw' => $str,
                    'is_formula' => $is_formula,
                    'formula' => $formula,
                ];
            }

            if ($type === 'inlineStr') {
                $str = $inline_str !== null ? $inline_str : '';
                if (trim($str) === '') {
                    return [
                        'ref' => $ref,
                        'row' => $row_num,
                        'col' => $col_index,
                        'kind' => 'empty',
                        'value' => null,
                        'raw' => $str,
                        'is_formula' => $is_formula,
                        'formula' => $formula,
                    ];
                }
                return [
                    'ref' => $ref,
                    'row' => $row_num,
                    'col' => $col_index,
                    'kind' => 'string',
                    'value' => $str,
                    'raw' => $str,
                    'is_formula' => $is_formula,
                    'formula' => $formula,
                ];
            }

            if ($type === 'str') {
                if (!$has_v || trim($raw_v) === '') {
                    return [
                        'ref' => $ref,
                        'row' => $row_num,
                        'col' => $col_index,
                        'kind' => $is_formula ? 'formula_uncached' : 'empty',
                        'value' => null,
                        'raw' => $raw_v,
                        'is_formula' => $is_formula,
                        'formula' => $formula,
                    ];
                }
                return [
                    'ref' => $ref,
                    'row' => $row_num,
                    'col' => $col_index,
                    'kind' => 'string',
                    'value' => $raw_v,
                    'raw' => $raw_v,
                    'is_formula' => $is_formula,
                    'formula' => $formula,
                ];
            }

            if ($type === 'b') {
                return [
                    'ref' => $ref,
                    'row' => $row_num,
                    'col' => $col_index,
                    'kind' => 'boolean',
                    'value' => ($has_v && trim($raw_v) === '1'),
                    'raw' => $raw_v,
                    'is_formula' => $is_formula,
                    'formula' => $formula,
                ];
            }

            // Default numeric / empty / uncached formula cell (t="" or t="n").
            if (!$has_v || trim($raw_v) === '') {
                return [
                    'ref' => $ref,
                    'row' => $row_num,
                    'col' => $col_index,
                    'kind' => $is_formula ? 'formula_uncached' : 'empty',
                    'value' => null,
                    'raw' => $raw_v,
                    'is_formula' => $is_formula,
                    'formula' => $formula,
                ];
            }

            $trimmed = trim($raw_v);
            if (is_numeric($trimmed)) {
                return [
                    'ref' => $ref,
                    'row' => $row_num,
                    'col' => $col_index,
                    'kind' => 'number',
                    'value' => (float) $trimmed,
                    'raw' => $trimmed,
                    'is_formula' => $is_formula,
                    'formula' => $formula,
                ];
            }

            return [
                'ref' => $ref,
                'row' => $row_num,
                'col' => $col_index,
                'kind' => 'string',
                'value' => $raw_v,
                'raw' => $raw_v,
                'is_formula' => $is_formula,
                'formula' => $formula,
            ];
        }
    }
}
