<?php
/**
 * GitHub-based plugin update checker for DashD.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('DashD_Github_Updater')) {
    class DashD_Github_Updater {
        /** @var string */
        private $plugin_file;
        /** @var string */
        private $plugin_basename;
        /** @var string */
        private $plugin_slug;
        /** @var string */
        private $current_version;
        /** @var string */
        private $repo;
        /** @var string */
        private $branch;
        /** @var string */
        private $token;

        /**
         * @param string $plugin_file
         * @param string $current_version
         * @param string $repo
         * @param string $branch
         * @param string $token
         */
        public function __construct($plugin_file, $current_version, $repo, $branch = 'main', $token = '') {
            $this->plugin_file = (string) $plugin_file;
            $this->plugin_basename = plugin_basename($this->plugin_file);
            $this->plugin_slug = dirname($this->plugin_basename);
            if ($this->plugin_slug === '.' || $this->plugin_slug === '') {
                $this->plugin_slug = basename((string) $this->plugin_basename, '.php');
            }

            $this->current_version = (string) $current_version;
            $this->repo = trim((string) $repo);
            $this->branch = trim((string) $branch) !== '' ? trim((string) $branch) : 'main';
            $this->token = trim((string) $token);
        }

        /**
         * Register hooks.
         */
        public function hooks() {
            add_filter('pre_set_site_transient_update_plugins', [$this, 'filter_update_transient']);
            add_filter('plugins_api', [$this, 'filter_plugins_api'], 20, 3);
            add_filter('http_request_args', [$this, 'filter_http_request_args'], 10, 2);
            add_action('upgrader_process_complete', [$this, 'action_upgrader_process_complete'], 10, 2);
            add_action('wp_update_plugins', [$this, 'action_scheduled_update_check'], 20);
        }

        /** Check GitHub even when core omits its update callback on a Multisite subsite. */
        public function action_scheduled_update_check() {
            $release = $this->get_release_data();
            if (is_wp_error($release) || empty($release['version'])) {
                return;
            }

            $transient = get_site_transient('update_plugins');
            if (!is_object($transient)) {
                $transient = new stdClass();
            }
            if (!isset($transient->checked) || !is_array($transient->checked)) {
                $transient->checked = [];
            }
            $transient->checked[$this->plugin_basename] = $this->current_version;
            // Preserve core's last_checked time: this request checked only GitHub.
            set_site_transient('update_plugins', $this->filter_update_transient($transient));
        }

        /**
         * @param mixed $transient
         * @return mixed
         */
        public function filter_update_transient($transient) {
            if (!is_object($transient) || empty($transient->checked) || !is_array($transient->checked)) {
                return $transient;
            }

            $release = $this->get_release_data();
            if (is_wp_error($release) || empty($release['version'])) {
                return $transient;
            }

            $new_version = (string) $release['version'];
            if (version_compare($new_version, $this->current_version, '<=')) {
                if (isset($transient->response[$this->plugin_basename])) {
                    unset($transient->response[$this->plugin_basename]);
                }
                return $transient;
            }

            $item = (object) [
                'slug' => $this->plugin_slug,
                'plugin' => $this->plugin_basename,
                'new_version' => $new_version,
                'url' => (string) ($release['html_url'] ?? ''),
                'package' => (string) ($release['package'] ?? ''),
            ];

            if (!empty($release['requires'])) {
                $item->requires = (string) $release['requires'];
            }
            if (!empty($release['requires_php'])) {
                $item->requires_php = (string) $release['requires_php'];
            }
            if (!empty($release['tested'])) {
                $item->tested = (string) $release['tested'];
            }

            $transient->response[$this->plugin_basename] = $item;
            return $transient;
        }

        /**
         * @param false|object|array $result
         * @param string             $action
         * @param object             $args
         * @return false|object|array
         */
        public function filter_plugins_api($result, $action, $args) {
            if ($action !== 'plugin_information' || !is_object($args) || empty($args->slug)) {
                return $result;
            }

            if ((string) $args->slug !== (string) $this->plugin_slug) {
                return $result;
            }

            $release = $this->get_release_data();
            if (is_wp_error($release) || empty($release['version'])) {
                return $result;
            }

            $plugin_headers = get_file_data($this->plugin_file, [
                'Name' => 'Plugin Name',
                'Author' => 'Author',
                'AuthorURI' => 'Author URI',
                'RequiresWP' => 'Requires at least',
                'RequiresPHP' => 'Requires PHP',
            ]);

            $sections = [
                'description' => !empty($plugin_headers['Name'])
                    ? sprintf(__('Updates are delivered from GitHub repository %s.', 'dashd-analytics-pro'), esc_html($this->repo))
                    : '',
                'changelog' => $this->format_changelog((string) ($release['body'] ?? '')),
            ];

            $info = (object) [
                'name' => (string) ($plugin_headers['Name'] ?? 'DashD Analytics Pro Engine'),
                'slug' => $this->plugin_slug,
                'version' => (string) $release['version'],
                'author' => (string) ($plugin_headers['Author'] ?? ''),
                'author_profile' => (string) ($plugin_headers['AuthorURI'] ?? ''),
                'homepage' => (string) ($release['html_url'] ?? ''),
                'download_link' => (string) ($release['package'] ?? ''),
                'requires' => (string) ($release['requires'] ?? ($plugin_headers['RequiresWP'] ?? '')),
                'requires_php' => (string) ($release['requires_php'] ?? ($plugin_headers['RequiresPHP'] ?? '')),
                'tested' => (string) ($release['tested'] ?? ''),
                'last_updated' => (string) ($release['published_at'] ?? ''),
                'sections' => $sections,
            ];

            return $info;
        }

        /**
         * Add auth headers for private GitHub endpoints/download links.
         *
         * @param array<string,mixed> $args
         * @param string              $url
         * @return array<string,mixed>
         */
        public function filter_http_request_args($args, $url) {
            if ($this->token === '' || !$this->is_repo_related_url((string) $url)) {
                return $args;
            }

            if (!isset($args['headers']) || !is_array($args['headers'])) {
                $args['headers'] = [];
            }

            $args['headers']['Authorization'] = 'Bearer ' . $this->token;
            if (!isset($args['headers']['Accept'])) {
                $path = strtolower((string) wp_parse_url((string) $url, PHP_URL_PATH));
                $is_asset_download = strpos($path, '/releases/assets/') !== false;
                $args['headers']['Accept'] = $is_asset_download
                    ? 'application/octet-stream'
                    : 'application/vnd.github+json';
            }

            return $args;
        }

        /**
         * @param mixed                $upgrader
         * @param array<string,mixed>  $hook_extra
         */
        public function action_upgrader_process_complete($upgrader, $hook_extra) {
            if (!is_array($hook_extra) || empty($hook_extra['type']) || empty($hook_extra['action'])) {
                return;
            }
            if ($hook_extra['type'] !== 'plugin' || $hook_extra['action'] !== 'update') {
                return;
            }
            if (empty($hook_extra['plugins']) || !is_array($hook_extra['plugins'])) {
                return;
            }
            if (!in_array($this->plugin_basename, $hook_extra['plugins'], true)) {
                return;
            }

            dashd_github_delete_release_cache($this->release_cache_key());
        }

        /**
         * @return array<string,mixed>|WP_Error
         */
        private function get_release_data() {
            $cache_key = $this->release_cache_key();
            $cached = dashd_github_get_release_cache($cache_key);
            if (is_array($cached) && !empty($cached['version'])) {
                return $cached;
            }

            $repo_parts = explode('/', $this->repo, 2);
            if (count($repo_parts) !== 2) {
                return new WP_Error('dashd_github_release_repo', 'Invalid GitHub repository format.');
            }
            $api_url = sprintf(
                'https://api.github.com/repos/%s/%s/releases/latest',
                rawurlencode((string) $repo_parts[0]),
                rawurlencode((string) $repo_parts[1])
            );
            $response = wp_remote_get($api_url, $this->build_request_args(true));
            if (is_wp_error($response)) {
                return $response;
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status !== 200) {
                return new WP_Error(
                    'dashd_github_release_http_' . $status,
                    sprintf('GitHub release request failed with status code %d.', $status)
                );
            }

            $payload = json_decode((string) wp_remote_retrieve_body($response), true);
            if (!is_array($payload) || empty($payload['tag_name'])) {
                return new WP_Error('dashd_github_release_invalid', 'Invalid GitHub release payload.');
            }

            $version = ltrim((string) $payload['tag_name'], "vV \t\n\r\0\x0B");
            if ($version === '') {
                return new WP_Error('dashd_github_release_version', 'GitHub release version is empty.');
            }

            $package = $this->pick_release_package_url($payload, $version);
            if ($package === '') {
                return new WP_Error('dashd_github_runtime_package_missing', 'The GitHub release does not contain the installable DashD runtime ZIP.');
            }
            $data = [
                'version' => $version,
                'package' => $package,
                'html_url' => (string) ($payload['html_url'] ?? ''),
                'body' => (string) ($payload['body'] ?? ''),
                'published_at' => (string) ($payload['published_at'] ?? ''),
                'tested' => '',
                'requires' => '',
                'requires_php' => '',
            ];

            dashd_github_set_release_cache($cache_key, $data, dashd_github_updater_cache_ttl_seconds());
            return $data;
        }

        /** Fetch a release without the 12-24 hour cache for an explicit check. */
        public function check_release_now() {
            dashd_github_delete_release_cache($this->release_cache_key());
            return $this->get_release_data();
        }

        /**
         * @param array<string,mixed> $payload
         * @param string              $version
         * @return string
         */
        private function pick_release_package_url(array $payload, $version) {
            $assets = isset($payload['assets']) && is_array($payload['assets']) ? $payload['assets'] : [];
            $runtime_name = strtolower(basename($this->plugin_file, '.php') . '-v' . $version . '.zip');
            foreach ($assets as $asset) {
                if (!is_array($asset)) {
                    continue;
                }
                $name = strtolower((string) ($asset['name'] ?? ''));
                if ($name === '' || substr($name, -4) !== '.zip' || $name !== $runtime_name) {
                    continue;
                }
                if ($this->token !== '') {
                    $api_asset_url = (string) ($asset['url'] ?? '');
                    if ($api_asset_url !== '' && $this->is_repo_related_url($api_asset_url)) {
                        return $api_asset_url;
                    }
                }
                $url = (string) ($asset['browser_download_url'] ?? '');
                if ($url !== '') {
                    return $url;
                }
            }
            return '';
        }

        /**
         * @return string
         */
        private function release_cache_key() {
            return dashd_github_updater_cache_key($this->repo, $this->branch);
        }

        /**
         * @param bool $api
         * @return array<string,mixed>
         */
        private function build_request_args($api = false) {
            $headers = [
                'User-Agent' => 'DashD-Analytics-Pro/' . $this->current_version,
            ];
            if ($api) {
                $headers['Accept'] = 'application/vnd.github+json';
            }
            if ($this->token !== '') {
                $headers['Authorization'] = 'Bearer ' . $this->token;
            }

            return [
                'timeout' => 15,
                'redirection' => 3,
                'reject_unsafe_urls' => true,
                'headers' => $headers,
            ];
        }

        /**
         * Strictly verify that an outbound URL targets this plugin's GitHub repository over HTTPS.
         *
         * @param string $url
         * @return bool
         */
        private function is_repo_related_url($url) {
            $url = trim((string) $url);
            if ($url === '') {
                return false;
            }

            $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
            if ($scheme !== 'https') {
                return false;
            }

            $user = wp_parse_url($url, PHP_URL_USER);
            $pass = wp_parse_url($url, PHP_URL_PASS);
            if ($user !== null || $pass !== null) {
                return false;
            }

            $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
            $path = strtolower((string) wp_parse_url($url, PHP_URL_PATH));
            if ($host === '' || $path === '' || strpos($path, '..') !== false) {
                return false;
            }

            $repo_path = strtolower('/' . trim($this->repo, '/'));
            if ($repo_path === '/') {
                return false;
            }

            if ($host === 'api.github.com') {
                $prefix = '/repos' . $repo_path;
                return $path === $prefix || strpos($path, $prefix . '/') === 0;
            }

            if ($host === 'github.com') {
                $prefix = $repo_path . '/releases';
                return $path === $prefix || strpos($path, $prefix . '/') === 0;
            }

            if ($host === 'codeload.github.com') {
                $prefix = $repo_path . '/zip/';
                return strpos($path, $prefix) === 0;
            }

            return false;
        }

        /**
         * @param string $content
         * @return string
         */
        private function format_changelog($content) {
            $content = trim((string) $content);
            if ($content === '') {
                return __('No changelog provided in the latest GitHub release.', 'dashd-analytics-pro');
            }

            return wp_kses_post(wpautop($content));
        }
    }
}

if (!function_exists('dashd_register_github_updater')) {
    /**
     * Bootstrap GitHub update checker.
     *
     * @param string $plugin_file
     * @param string $current_version
     */
    function dashd_register_github_updater($plugin_file, $current_version) {
        $repo = defined('DASHD_GITHUB_REPO') ? (string) DASHD_GITHUB_REPO : '';
        $repo = (string) apply_filters('dashd_github_repo', $repo);
        $repo = trim($repo);
        if ($repo === '' || preg_match('/^[a-z0-9_.-]+\/[a-z0-9_.-]+$/i', $repo) !== 1) {
            return;
        }

        $branch = defined('DASHD_GITHUB_BRANCH') ? (string) DASHD_GITHUB_BRANCH : 'main';
        $branch = (string) apply_filters('dashd_github_branch', $branch);
        $branch = trim($branch) !== '' ? trim($branch) : 'main';

        $token = defined('DASHD_GITHUB_TOKEN') ? (string) DASHD_GITHUB_TOKEN : '';
        $token = (string) apply_filters('dashd_github_token', $token);

        $enabled = (bool) apply_filters('dashd_github_updater_enabled', true, $repo);
        if (!$enabled) {
            return;
        }

        $updater = new DashD_Github_Updater($plugin_file, (string) $current_version, $repo, $branch, $token);
        $updater->hooks();
    }
}

if (!function_exists('dashd_can_manage_plugin_updates')) {
    function dashd_can_manage_plugin_updates() {
        if (function_exists('is_multisite') && is_multisite()) {
            return current_user_can('manage_network_options');
        }
        return current_user_can('update_plugins');
    }
}

if (!function_exists('dashd_github_use_site_storage')) {
    function dashd_github_use_site_storage() {
        return function_exists('is_multisite') && is_multisite();
    }
}

if (!function_exists('dashd_github_get_release_cache')) {
    function dashd_github_get_release_cache($key) {
        return dashd_github_use_site_storage() && function_exists('get_site_transient')
            ? get_site_transient($key)
            : get_transient($key);
    }
}

if (!function_exists('dashd_github_set_release_cache')) {
    function dashd_github_set_release_cache($key, $value, $ttl) {
        return dashd_github_use_site_storage() && function_exists('set_site_transient')
            ? set_site_transient($key, $value, $ttl)
            : set_transient($key, $value, $ttl);
    }
}

if (!function_exists('dashd_github_delete_release_cache')) {
    function dashd_github_delete_release_cache($key) {
        return dashd_github_use_site_storage() && function_exists('delete_site_transient')
            ? delete_site_transient($key)
            : delete_transient($key);
    }
}

if (!function_exists('dashd_github_updater_cache_key')) {
    /**
     * Build cache key for GitHub release metadata.
     *
     * @param string $repo
     * @param string $branch
     * @return string
     */
    function dashd_github_updater_cache_key($repo, $branch = 'main') {
        $repo = trim((string) $repo);
        $branch = trim((string) $branch);
        if ($branch === '') {
            $branch = 'main';
        }
        return 'dashd_gh_release_' . md5($repo . '|' . $branch . '|runtime-only-v1');
    }
}

if (!function_exists('dashd_github_updater_check_now')) {
    /**
     * Force checks of both providers and return a verified result for the admin UI.
     *
     * @return array<string,mixed>|WP_Error
     */
    function dashd_github_updater_check_now() {
        $repo = defined('DASHD_GITHUB_REPO') ? (string) DASHD_GITHUB_REPO : '';
        $repo = trim((string) apply_filters('dashd_github_repo', $repo));
        if ($repo === '' || preg_match('/^[a-z0-9_.-]+\/[a-z0-9_.-]+$/i', $repo) !== 1) {
            return new WP_Error('dashd_github_repo_invalid', 'Invalid GitHub repository configuration.');
        }

        $branch = defined('DASHD_GITHUB_BRANCH') ? (string) DASHD_GITHUB_BRANCH : 'main';
        $branch = trim((string) apply_filters('dashd_github_branch', $branch));
        if ($branch === '') {
            $branch = 'main';
        }

        if (!(bool) apply_filters('dashd_github_updater_enabled', true, $repo)) {
            return new WP_Error('dashd_github_disabled', __('GitHub update checks are disabled by a filter.', 'dashd-analytics-pro'));
        }

        $token = defined('DASHD_GITHUB_TOKEN') ? (string) DASHD_GITHUB_TOKEN : '';
        $token = (string) apply_filters('dashd_github_token', $token);
        $updater = new DashD_Github_Updater(DASHD_FILE, DASHD_VERSION, $repo, $branch, $token);
        $release = $updater->check_release_now();

        if (function_exists('wp_clean_plugins_cache')) {
            wp_clean_plugins_cache(false);
        }

        if (!function_exists('wp_update_plugins')) {
            require_once ABSPATH . 'wp-includes/update.php';
        }
        if (!function_exists('wp_update_plugins')) {
            return new WP_Error('dashd_github_update_unavailable', __('Unable to run WordPress update checker.', 'dashd-analytics-pro'));
        }

        $core_result = null;
        $observe = static function ($response, $context, $class, $args, $url) use (&$core_result) {
            if ($context !== 'response' || wp_parse_url($url, PHP_URL_HOST) !== 'api.wordpress.org'
                || wp_parse_url($url, PHP_URL_PATH) !== '/plugins/update-check/1.1/') {
                return;
            }
            // The final attempt wins if WordPress retries a failed HTTPS request.
            if (is_wp_error($response)) {
                $core_result = new WP_Error('dashd_wp_update_network', sprintf(
                    __('WordPress.org update check failed: %s', 'dashd-analytics-pro'), $response->get_error_message()
                ));
                return;
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            $core_result = $status === 200 && is_array($body) && isset($body['plugins'], $body['no_update'])
                && is_array($body['plugins']) && is_array($body['no_update'])
                ? true
                : new WP_Error('dashd_wp_update_response', sprintf(
                    __('WordPress.org returned an invalid update response (HTTP %d).', 'dashd-analytics-pro'), $status
                ));
        };
        add_action('http_api_debug', $observe, 10, 5);
        try {
            // Extra stats bypass the core timeout without erasing other plugins' cached updates.
            wp_update_plugins(['dashd_manual_check' => true]);
        } finally {
            remove_action('http_api_debug', $observe, 10);
        }

        if (is_wp_error($release)) {
            return new WP_Error('dashd_github_check_failed', sprintf(
                __('GitHub update check failed: %s', 'dashd-analytics-pro'), $release->get_error_message()
            ));
        }
        if ($core_result !== true) {
            return is_wp_error($core_result) ? $core_result : new WP_Error(
                'dashd_wp_update_not_run', __('WordPress.org check did not run. The update result could not be confirmed.', 'dashd-analytics-pro')
            );
        }

        $transient = get_site_transient('update_plugins');
        return [
            'installed' => (string) DASHD_VERSION,
            'latest' => (string) $release['version'],
            'dashd_update_available' => version_compare((string) $release['version'], DASHD_VERSION, '>'),
            'updates_count' => count((array) ($transient->response ?? [])),
            'checked_at' => time(),
        ];
    }
}

if (!function_exists('dashd_github_updater_get_ttl_hours')) {
    function dashd_github_updater_get_ttl_hours() {
        $hours = 12;

        if (defined('DASHD_GITHUB_UPDATER_CACHE_TTL_HOURS') && is_numeric((string) DASHD_GITHUB_UPDATER_CACHE_TTL_HOURS)) {
            $hours = (int) DASHD_GITHUB_UPDATER_CACHE_TTL_HOURS;
        }

        $saved_hours = dashd_github_use_site_storage() && function_exists('get_site_option')
            ? get_site_option('dashd_github_updater_cache_ttl_hours', null)
            : null;
        if ($saved_hours === null) {
            $saved_hours = get_option('dashd_github_updater_cache_ttl_hours', null);
        }
        if ($saved_hours !== null && is_numeric((string) $saved_hours)) {
            $hours = (int) $saved_hours;
        }

        $hours = (int) apply_filters('dashd_github_updater_cache_ttl_hours', $hours);
        return max(12, min(24, $hours));
    }
}

if (!function_exists('dashd_github_updater_cache_ttl_seconds')) {
    /**
     * Resolve updater cache TTL in seconds (bounded to 12..24 hours).
     *
     * @return int
     */
    function dashd_github_updater_cache_ttl_seconds() {
        $hours = dashd_github_updater_get_ttl_hours();

        $seconds = $hours * HOUR_IN_SECONDS;
        $seconds = (int) apply_filters('dashd_github_updater_cache_ttl', $seconds, $hours);
        $min_seconds = 12 * HOUR_IN_SECONDS;
        $max_seconds = 24 * HOUR_IN_SECONDS;

        if ($seconds < $min_seconds) {
            $seconds = $min_seconds;
        } elseif ($seconds > $max_seconds) {
            $seconds = $max_seconds;
        }

        return $seconds;
    }
}
