<?php
/**
 * Private file storage for uploaded Excel (.xlsx) files.
 *
 * Ensures uploaded files cannot be fetched by direct web URL on Apache, Nginx,
 * or IIS by combining:
 * 1) Dedicated private directory with .htaccess, web.config, and index.php.
 * 2) Random 256-bit hex tokens (no predictable filenames).
 * 3) PHP 403-guard prefix (.xlsx.php) so even if a reverse proxy ignores .htaccess,
 *    a direct HTTP request returns HTTP 403 with zero file bytes exposed.
 */

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

if (!class_exists('DashD_Excel_Storage')) {
    final class DashD_Excel_Storage {
        const GUARD_PREFIX = "<?php http_response_code(403); exit; ?>\n";
        const TOKEN_PATTERN = '/^[a-f0-9]{32,64}$/';

        /**
         * Resolve the private storage directory path.
         *
         * @return string
         */
        public static function get_storage_dir() {
            if (defined('DASHD_EXCEL_STORAGE_DIR') && is_string(DASHD_EXCEL_STORAGE_DIR) && DASHD_EXCEL_STORAGE_DIR !== '') {
                return rtrim(DASHD_EXCEL_STORAGE_DIR, '/\\');
            }
            if (function_exists('wp_upload_dir')) {
                $uploads = wp_upload_dir();
                if (!empty($uploads['basedir']) && is_string($uploads['basedir'])) {
                    return rtrim($uploads['basedir'], '/\\') . '/dashd-excel-private';
                }
            }
            return rtrim(sys_get_temp_dir(), '/\\') . '/dashd-excel-private';
        }

        /**
         * Ensure the private storage directory exists and has deny-all guard files.
         *
         * @param string|null $dir
         * @return array{ok:bool, dir?:string, error?:string}
         */
        public static function ensure_private_dir($dir = null) {
            $dir = $dir !== null ? rtrim((string) $dir, '/\\') : self::get_storage_dir();
            if ($dir === '') {
                return ['ok' => false, 'error' => 'Invalid private storage directory.'];
            }

            if (!is_dir($dir)) {
                $created = function_exists('wp_mkdir_p') ? wp_mkdir_p($dir) : @mkdir($dir, 0750, true);
                if (!$created && !is_dir($dir)) {
                    return ['ok' => false, 'error' => 'Could not create private Excel storage directory.'];
                }
            }

            @chmod($dir, 0750);

            $htaccess_path = $dir . '/.htaccess';
            if (!file_exists($htaccess_path)) {
                $htaccess = "# DashD private Excel staging/archive storage\n"
                    . "<IfModule mod_authz_core.c>\n"
                    . "    Require all denied\n"
                    . "</IfModule>\n"
                    . "<IfModule !mod_authz_core.c>\n"
                    . "    Order allow,deny\n"
                    . "    Deny from all\n"
                    . "</IfModule>\n";
                @file_put_contents($htaccess_path, $htaccess);
            }

            $webconfig_path = $dir . '/web.config';
            if (!file_exists($webconfig_path)) {
                $webconfig = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                    . "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n";
                @file_put_contents($webconfig_path, $webconfig);
            }

            $index_path = $dir . '/index.php';
            if (!file_exists($index_path)) {
                @file_put_contents($index_path, "<?php http_response_code(403); exit;\n");
            }

            if (!is_writable($dir)) {
                return ['ok' => false, 'error' => 'Private Excel storage directory is not writable.'];
            }

            return ['ok' => true, 'dir' => $dir];
        }

        /**
         * Store an uploaded .xlsx file privately with a PHP 403 guard header.
         *
         * @param string      $source_path
         * @param string      $original_name
         * @param int         $max_bytes
         * @param string|null $dir
         * @return array{ok:bool, token?:string, original_name?:string, size?:int, sha256?:string, stored_path?:string, error_code?:string, error?:string}
         */
        public static function store_xlsx($source_path, $original_name, $max_bytes = DashD_Xlsx_Reader::DEFAULT_MAX_FILE_BYTES, $dir = null) {
            $source_path = (string) $source_path;
            $original_name = self::sanitize_original_filename($original_name);

            if (preg_match('/\.(xlsm|xlsb|xltm|xlam|xls)$/i', $original_name)) {
                return [
                    'ok' => false,
                    'error_code' => 'security_macro_extension',
                    'error' => 'Security block: Macro-enabled or legacy binary Excel files (.xlsm, .xlsb, .xltm, .xlam, .xls) are rejected. Save as standard macro-free .xlsx.',
                ];
            }
            if (!preg_match('/\.xlsx$/i', $original_name)) {
                return [
                    'ok' => false,
                    'error_code' => 'invalid_extension',
                    'error' => 'Only standard .xlsx files are allowed.',
                ];
            }

            if ($source_path === '' || !is_file($source_path) || !is_readable($source_path)) {
                return [
                    'ok' => false,
                    'error_code' => 'upload_unreadable',
                    'error' => 'Uploaded file could not be read.',
                ];
            }

            $size = @filesize($source_path);
            $max_bytes = max(1024, (int) $max_bytes);
            if ($size === false || $size <= 0) {
                return [
                    'ok' => false,
                    'error_code' => 'file_empty',
                    'error' => 'Uploaded file is empty.',
                ];
            }
            if ($size > $max_bytes) {
                return [
                    'ok' => false,
                    'error_code' => 'file_too_large',
                    'error' => sprintf('Uploaded file exceeds the maximum allowed size (%d bytes).', $max_bytes),
                ];
            }

            $raw = @file_get_contents($source_path);
            if (!is_string($raw) || strlen($raw) < 4 || substr($raw, 0, 4) !== "PK\x03\x04") {
                return [
                    'ok' => false,
                    'error_code' => 'invalid_xlsx_signature',
                    'error' => 'Uploaded file is not a valid XLSX archive.',
                ];
            }

            $dir_res = self::ensure_private_dir($dir);
            if (empty($dir_res['ok'])) {
                return [
                    'ok' => false,
                    'error_code' => 'storage_unavailable',
                    'error' => (string) ($dir_res['error'] ?? 'Private storage unavailable.'),
                ];
            }

            $token = bin2hex(random_bytes(24));
            $stored_path = $dir_res['dir'] . '/excel-' . $token . '.xlsx.php';
            $payload = self::GUARD_PREFIX . $raw;

            if (@file_put_contents($stored_path, $payload, LOCK_EX) === false) {
                return [
                    'ok' => false,
                    'error_code' => 'storage_write_failed',
                    'error' => 'Failed to save uploaded file in private storage.',
                ];
            }
            @chmod($stored_path, 0600);

            return [
                'ok' => true,
                'token' => $token,
                'original_name' => $original_name,
                'size' => strlen($raw),
                'sha256' => hash('sha256', $raw),
                'stored_path' => $stored_path,
            ];
        }

        /**
         * Run a callback against a temporary clean .xlsx copy extracted from a guarded stored file.
         * Always removes the temporary copy in finally.
         *
         * @param string      $token
         * @param callable    $callback function(string $temp_xlsx_path)
         * @param string|null $dir
         * @return array{ok:bool, result?:mixed, error?:string}
         */
        public static function with_readable_xlsx($token, callable $callback, $dir = null) {
            $stored_path = self::resolve_token_path($token, $dir);
            if ($stored_path === null || !is_file($stored_path) || !is_readable($stored_path)) {
                return ['ok' => false, 'error' => 'Stored Excel file was not found.'];
            }

            $contents = @file_get_contents($stored_path);
            if (!is_string($contents) || strpos($contents, self::GUARD_PREFIX) !== 0) {
                return ['ok' => false, 'error' => 'Stored Excel file is corrupted or missing its protection header.'];
            }

            $raw_xlsx = substr($contents, strlen(self::GUARD_PREFIX));
            $tmp_path = tempnam(sys_get_temp_dir(), 'dashd_xlsx_');
            if ($tmp_path === false) {
                return ['ok' => false, 'error' => 'Could not allocate temporary file for XLSX reading.'];
            }

            try {
                if (@file_put_contents($tmp_path, $raw_xlsx, LOCK_EX) === false) {
                    return ['ok' => false, 'error' => 'Could not write temporary XLSX copy.'];
                }
                @chmod($tmp_path, 0600);
                return [
                    'ok' => true,
                    'result' => $callback($tmp_path),
                ];
            } finally {
                if (is_file($tmp_path)) {
                    @unlink($tmp_path);
                }
            }
        }

        /**
         * Delete a privately stored file by token.
         *
         * @param string      $token
         * @param string|null $dir
         * @return bool
         */
        public static function delete_token($token, $dir = null) {
            $stored_path = self::resolve_token_path($token, $dir);
            if ($stored_path === null || !is_file($stored_path)) {
                return false;
            }
            return @unlink($stored_path);
        }

        /**
         * Resolve a validated token to its guarded file path.
         *
         * @param string      $token
         * @param string|null $dir
         * @return string|null
         */
        public static function resolve_token_path($token, $dir = null) {
            $token = strtolower(trim((string) $token));
            if (!preg_match(self::TOKEN_PATTERN, $token)) {
                return null;
            }
            $base = $dir !== null ? rtrim((string) $dir, '/\\') : self::get_storage_dir();
            return $base . '/excel-' . $token . '.xlsx.php';
        }

        public static function sanitize_original_filename($name) {
            $name = basename(str_replace('\\', '/', (string) $name));
            $name = preg_replace('/[^\p{L}\p{N}._\-\s()]+/u', '_', $name);
            $name = trim((string) $name);
            if ($name === '') {
                return 'upload.xlsx';
            }
            return $name;
        }
    }
}
