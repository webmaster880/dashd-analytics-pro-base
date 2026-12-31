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

            // Verify ZIP magic signature without loading the entire file into memory.
            $src_fp = @fopen($source_path, 'rb');
            if (!is_resource($src_fp)) {
                return [
                    'ok' => false,
                    'error_code' => 'file_unreadable',
                    'error' => 'Uploaded file could not be opened.',
                ];
            }
            $sig = fread($src_fp, 4);
            if (!is_string($sig) || strlen($sig) < 4 || $sig !== "PK\x03\x04") {
                fclose($src_fp);
                return [
                    'ok' => false,
                    'error_code' => 'invalid_xlsx_signature',
                    'error' => 'Uploaded file is not a valid XLSX archive.',
                ];
            }

            $dir_res = self::ensure_private_dir($dir);
            if (empty($dir_res['ok'])) {
                fclose($src_fp);
                return [
                    'ok' => false,
                    'error_code' => 'storage_unavailable',
                    'error' => (string) ($dir_res['error'] ?? 'Private storage unavailable.'),
                ];
            }

            $token = bin2hex(random_bytes(24));
            $stored_path = $dir_res['dir'] . '/excel-' . $token . '.xlsx.php';
            $dst_fp = @fopen($stored_path, 'wb');
            if (!is_resource($dst_fp)) {
                fclose($src_fp);
                return [
                    'ok' => false,
                    'error_code' => 'storage_write_failed',
                    'error' => 'Failed to save uploaded file in private storage.',
                ];
            }

            $copied_bytes = 0;
            try {
                if (fwrite($dst_fp, self::GUARD_PREFIX) === false || fwrite($dst_fp, $sig) === false) {
                    throw new RuntimeException('write_failed');
                }
                $rest = stream_copy_to_stream($src_fp, $dst_fp);
                if ($rest === false) {
                    throw new RuntimeException('copy_failed');
                }
                $copied_bytes = 4 + (int) $rest;
            } catch (Throwable $e) {
                fclose($dst_fp);
                fclose($src_fp);
                @unlink($stored_path);
                return [
                    'ok' => false,
                    'error_code' => 'storage_write_failed',
                    'error' => 'Failed to save uploaded file in private storage.',
                ];
            }

            fclose($dst_fp);
            fclose($src_fp);
            @chmod($stored_path, 0600);
            $sha256 = (string) (@hash_file('sha256', $source_path) ?: '');

            return [
                'ok' => true,
                'token' => $token,
                'original_name' => $original_name,
                'size' => $copied_bytes,
                'sha256' => $sha256,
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

            $src_fp = @fopen($stored_path, 'rb');
            if (!is_resource($src_fp)) {
                return ['ok' => false, 'error' => 'Stored Excel file could not be opened.'];
            }

            $prefix_len = strlen(self::GUARD_PREFIX);
            $header = fread($src_fp, $prefix_len);
            if (!is_string($header) || $header !== self::GUARD_PREFIX) {
                fclose($src_fp);
                return ['ok' => false, 'error' => 'Stored Excel file is corrupted or missing its protection header.'];
            }

            $tmp_path = tempnam(sys_get_temp_dir(), 'dashd_xlsx_');
            if ($tmp_path === false) {
                fclose($src_fp);
                return ['ok' => false, 'error' => 'Could not allocate temporary file for XLSX reading.'];
            }

            try {
                $dst_fp = @fopen($tmp_path, 'wb');
                if (!is_resource($dst_fp)) {
                    return ['ok' => false, 'error' => 'Could not write temporary XLSX copy.'];
                }
                $copied = stream_copy_to_stream($src_fp, $dst_fp);
                fclose($dst_fp);
                if ($copied === false) {
                    return ['ok' => false, 'error' => 'Could not extract temporary XLSX copy.'];
                }
                @chmod($tmp_path, 0600);
                return [
                    'ok' => true,
                    'result' => $callback($tmp_path),
                ];
            } finally {
                fclose($src_fp);
                if (is_file($tmp_path)) {
                    @unlink($tmp_path);
                }
            }
        }

        /**
         * Remove abandoned staged .xlsx.php files older than $max_age_seconds that are not in $keep_tokens.
         *
         * @param array<int,string> $keep_tokens
         * @param int               $max_age_seconds
         * @param string|null       $dir
         * @return int Number of files deleted.
         */
        public static function prune_orphaned_files(array $keep_tokens, $max_age_seconds = 86400, $dir = null) {
            $base = $dir !== null ? rtrim((string) $dir, '/\\') : self::get_storage_dir();
            if (!is_dir($base)) {
                return 0;
            }
            $keep_map = [];
            foreach ($keep_tokens as $t) {
                $t = strtolower(trim((string) $t));
                if ($t !== '') {
                    $keep_map[$t] = true;
                }
            }
            $cutoff = time() - max(60, (int) $max_age_seconds);
            $deleted = 0;
            $files = @glob($base . '/excel-*.xlsx.php');
            if (!is_array($files)) {
                return 0;
            }
            foreach ($files as $path) {
                $name = basename($path);
                if (preg_match('/^excel-([a-f0-9]{48})\.xlsx\.php$/', $name, $m) !== 1) {
                    continue;
                }
                if (isset($keep_map[$m[1]])) {
                    continue;
                }
                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime < $cutoff && @unlink($path)) {
                    $deleted++;
                }
            }
            return $deleted;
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
