<?php
/**
 * Plugin Name: DashD Analytics Pro Engine
 * Description: Реляционная система. Добавлена поддержка локализации (.mo/.po файлов).
 * Version: 11.10.10-beta.4
 * Text Domain: dashd-analytics-pro
 * Domain Path: /languages
 * Author: Yury Vdovychenko
 * Author URI: https://toyidea.info/
 * Requires at least: 6.2
 * Requires PHP: 8.0
 *
 * @package DashD_Analytics_Pro
 */

if (!defined('ABSPATH')) exit;

define('DASHD_VERSION', '11.10.10-beta.4');
define('DASHD_DB_SCHEMA_VERSION', '11.1.0');
define('DASHD_FILE', __FILE__);
define('DASHD_PATH', plugin_dir_path(__FILE__));
define('DASHD_URL', plugin_dir_url(__FILE__));

if (!defined('DASHD_GITHUB_REPO')) {
    define('DASHD_GITHUB_REPO', 'webmaster880/dashd-analytics-pro-base');
}
if (!defined('DASHD_GITHUB_BRANCH')) {
    define('DASHD_GITHUB_BRANCH', 'main');
}
if (!defined('DASHD_GITHUB_TOKEN')) {
    define('DASHD_GITHUB_TOKEN', '');
}

// Загрузка локализации
add_action('plugins_loaded', 'dashd_load_textdomain');
function dashd_load_textdomain() {
    load_plugin_textdomain('dashd-analytics-pro', false, dirname(plugin_basename(__FILE__)) . '/languages');
}


require_once DASHD_PATH . 'includes/helpers.php';
require_once DASHD_PATH . 'includes/database.php';
require_once DASHD_PATH . 'includes/network-storage.php';
require_once DASHD_PATH . 'includes/date-format.php';
require_once DASHD_PATH . 'includes/chart-configuration.php';
require_once DASHD_PATH . 'includes/repositories/class-dashd-lead-repository.php';
require_once DASHD_PATH . 'includes/services/class-dashd-api-read-service.php';
require_once DASHD_PATH . 'includes/services/class-dashd-lead-notifier-service.php';
require_once DASHD_PATH . 'includes/services/class-dashd-lead-capture-service.php';
require_once DASHD_PATH . 'includes/services/class-dashd-sync-dictionary-service.php';
require_once DASHD_PATH . 'includes/services/class-dashd-sync-source-record-store.php';
require_once DASHD_PATH . 'includes/services/class-dashd-xlsx-reader.php';
require_once DASHD_PATH . 'includes/services/class-dashd-excel-storage.php';
require_once DASHD_PATH . 'includes/services/class-dashd-excel-validator.php';
require_once DASHD_PATH . 'includes/services/class-dashd-excel-preview-service.php';
require_once DASHD_PATH . 'includes/services/class-dashd-excel-import-service.php';
require_once DASHD_PATH . 'includes/sync-engine.php';
require_once DASHD_PATH . 'includes/admin-ui.php';
require_once DASHD_PATH . 'includes/admin-excel-import.php';
require_once DASHD_PATH . 'includes/admin-settings.php';
require_once DASHD_PATH . 'includes/admin-display-settings.php';
require_once DASHD_PATH . 'includes/integration-helpers.php';
require_once DASHD_PATH . 'includes/admin-constructor.php';
require_once DASHD_PATH . 'includes/analytics-api.php';
require_once DASHD_PATH . 'includes/widget-renderer.php';
require_once DASHD_PATH . 'includes/github-updater.php';

dashd_register_shared_data_guards();

if (function_exists('dashd_register_github_updater')) {
    dashd_register_github_updater(DASHD_FILE, DASHD_VERSION);
}

add_shortcode('dashd_widget', 'dashd_render_front_widget');
register_activation_hook(__FILE__, 'dashd_init_analytical_db');


if (dashd_is_data_owner_site() && !wp_next_scheduled('dashd_daily_sync_event')) {
    wp_schedule_event(time(), 'daily', 'dashd_daily_sync_event');
}
add_action('dashd_daily_sync_event', function() {
    if (dashd_is_data_owner_site() && dashd_data_option('dashd_auto_sync') === 'enabled') dashd_sync_repository(false);
});
register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('dashd_daily_sync_event');
});

// =========================================================
// РЕГИСТРАЦИЯ И ПОДКЛЮЧЕНИЕ СКРИПТОВ
// =========================================================

// 1. Регистрируем локальные стили и скрипты глобально (подключаются только там, где нужны)
add_action('init', function() {
    wp_register_style('dashd-style', DASHD_URL . 'assets/widget.css', [], DASHD_VERSION);
    wp_register_style('dashd-admin-style', DASHD_URL . 'assets/admin.css', [], DASHD_VERSION);
    wp_register_script('dashd-chart-js', DASHD_URL . 'assets/vendors/chart.min.js', [], '4.4.0', true);
    wp_register_script('dashd-widget-requests', DASHD_URL . 'assets/widget-request-cache.js', [], DASHD_VERSION, true);
    wp_register_script('dashd-widget-runtime', DASHD_URL . 'assets/widget-runtime.js', ['dashd-widget-requests'], DASHD_VERSION, true);
});

// 2. Скрипты и стили только для страниц плагина в админке
add_action('admin_enqueue_scripts', function() {
    $page = isset($_GET['page']) ? sanitize_key((string) $_GET['page']) : '';
    if (!in_array($page, ['dashd-main', 'dashd-constructor', 'dashd-settings'], true)) {
        return;
    }

    wp_enqueue_style('dashd-admin-style');

    if ($page === 'dashd-settings' && isset($_GET['tab']) && sanitize_key((string) $_GET['tab']) === 'branding') {
        wp_enqueue_media();
    }
    if ($page === 'dashd-constructor') {
        wp_enqueue_style('dashd-style');
        if (!wp_script_is('chart-js', 'enqueued') && !wp_script_is('chartjs', 'enqueued')) {
            wp_enqueue_script('dashd-chart-js');
        }
        wp_enqueue_script('dashd-widget-runtime');
    }
});

add_action('admin_menu', function() {
    add_menu_page(__('Analytics Pro', 'dashd-analytics-pro'), __('Analytics Pro', 'dashd-analytics-pro'), 'manage_options', 'dashd-main', 'dashd_admin_main_page', 'dashicons-chart-bar', 25);
    add_submenu_page('dashd-main', __('Widget Constructor', 'dashd-analytics-pro'), __('Constructor 🎨', 'dashd-analytics-pro'), 'manage_options', 'dashd-constructor', 'dashd_admin_constructor_page');
    add_submenu_page('dashd-main', __('Settings', 'dashd-analytics-pro'), __('Settings', 'dashd-analytics-pro'), 'manage_options', 'dashd-settings', 'dashd_admin_settings_page');
});

add_action('wp_ajax_dashd_render_preview', function() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST', true);
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(true);
        }
        wp_die();
    }
    check_ajax_referer('dashd_render_preview', 'nonce');

    $raw_shortcode = isset($_POST['shortcode']) ? wp_unslash((string) $_POST['shortcode']) : '';
    if (!preg_match('/^\s*\[dashd_widget\s*([^\]]*)\]\s*$/i', $raw_shortcode, $m)) {
        wp_die(
            esc_html__('Invalid preview request.', 'dashd-analytics-pro'),
            '',
            ['response' => 400]
        );
    }

    $parsed_atts = shortcode_parse_atts((string) ($m[1] ?? ''));
    if (!is_array($parsed_atts)) {
        $parsed_atts = [];
    }

    $preview_atts = class_exists('DashD_Chart_Configuration')
        ? DashD_Chart_Configuration::normalize(shortcode_atts(DashD_Chart_Configuration::defaults(), $parsed_atts))
        : $parsed_atts;

    if (function_exists('dashd_render_front_widget')) {
        echo dashd_render_front_widget($preview_atts);
    }

    wp_die();
});

add_action('admin_post_dashd_manual_sync', function() {
    if (function_exists('dashd_enforce_http_method')) {
        dashd_enforce_http_method('POST');
    }

    if (!current_user_can('manage_options')) {
        if (function_exists('dashd_forbidden_response')) {
            dashd_forbidden_response(false);
        }
        wp_die('Access denied');
    }
    check_admin_referer('dashd_manual_sync', 'dashd_manual_sync_nonce');
    $status = dashd_sync_repository(true) ? 'synced' : 'sync_busy';
    wp_redirect(admin_url('admin.php?page=dashd-settings&tab=sources&status=' . $status));
    exit;
});

// 1. РАЗРЕШАЕМ ЗАГРУЗКУ SVG (Только для Администраторов)
// =========================================================
add_filter('upload_mimes', function($mimes) {
    if (current_user_can('manage_options')) {
        $mimes['svg'] = 'image/svg+xml';
    }
    return $mimes;
});

add_filter('wp_handle_upload_prefilter', 'dashd_svg_upload_prefilter');

// =========================================================
// 2. АВТОМАТИЧЕСКИЙ КОПИРАЙТ ВО ФРОНТЕНДЕ (только на страницах с виджетом)
// =========================================================
add_action('wp_footer', function() {
    if (is_admin() || empty($GLOBALS['dashd_has_rendered_widget'])) {
        return;
    }
    ?>
    <script>
    (function() {
        var noteId = 'dashd-powered-by-note';
        var placePoweredByNote = function() {
            var widgets = document.querySelectorAll('.dashd-widget-container');
            if (!widgets.length) return;
            var lastWidget = widgets[widgets.length - 1];
            var note = document.getElementById(noteId);
            if (!note) {
                note = document.createElement('div');
                note.id = noteId;
                note.style.cssText = 'text-align:right;font-size:11px;color:#a7aaad;margin-top:20px;font-family:sans-serif;';
                note.innerHTML = 'Powered by <strong>DashD Analytics Pro v<?php echo esc_html((string) DASHD_VERSION); ?></strong> &copy; <?php echo esc_html((string) current_time("Y")); ?> All rights reserved.';
            }
            if (lastWidget.nextElementSibling !== note) {
                lastWidget.insertAdjacentElement('afterend', note);
            }
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', placePoweredByNote, { once: true });
        } else {
            placePoweredByNote();
        }
    })();
    </script>
    <?php
});

// =========================================================
// ИНТЕГРАЦИИ (GUTENBERG, ELEMENTOR, YOOTHEME)
// =========================================================

require_once DASHD_PATH . 'includes/integrations/gutenberg.php';
require_once DASHD_PATH . 'includes/integrations/elementor.php';
require_once DASHD_PATH . 'includes/integrations/yootheme.php';
