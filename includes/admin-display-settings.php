<?php
/** Widget display settings and authenticated date preview. */
if (!defined('ABSPATH')) exit;

function dashd_read_date_format_input() {
    if (!isset($_POST['date_format']) || !is_string($_POST['date_format'])) {
        return new WP_Error('invalid_format');
    }
    return dashd_validate_date_format(wp_unslash($_POST['date_format']));
}

function dashd_read_date_month_case_input() {
    $case = $_POST['month_case'] ?? get_option('dashd_last_update_month_case', 'locale');
    return in_array($case, ['locale', 'lowercase'], true) ? $case : new WP_Error('invalid_month_case');
}

add_action('admin_post_dashd_save_display_settings', 'dashd_save_display_settings');
function dashd_save_display_settings() {
    dashd_enforce_http_method('POST');
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Access denied', 'dashd-analytics-pro'), '', ['response' => 403]);
    }
    check_admin_referer('dashd_display_settings', 'dashd_display_nonce');
    $format = dashd_read_date_format_input();
    $month_case = dashd_read_date_month_case_input();
    $status = 'display_invalid';
    if (!is_wp_error($format) && !is_wp_error($month_case)) {
        update_option('dashd_last_update_format', $format, false);
        update_option('dashd_last_update_month_case', $month_case, false);
        $status = get_option('dashd_last_update_format') === $format
            && get_option('dashd_last_update_month_case') === $month_case ? 'display_saved' : 'display_failed';
        if ($status === 'display_saved') {
            if (function_exists('dashd_can_manage_shared_data') && dashd_can_manage_shared_data()) {
                dashd_clear_all_caches();
            } else {
                update_option('dashd_local_cache_ver', wp_generate_uuid4(), false);
            }
        }
    }
    wp_safe_redirect(admin_url('admin.php?page=dashd-settings&tab=display&status=' . $status));
    exit;
}

add_action('wp_ajax_dashd_preview_update_date', 'dashd_preview_update_date');
function dashd_preview_update_date() {
    dashd_enforce_http_method('POST', true);
    if (!current_user_can('manage_options')) {
        wp_send_json_error([], 403);
    }
    check_ajax_referer('dashd_display_settings', 'nonce');
    $format = dashd_read_date_format_input();
    $month_case = dashd_read_date_month_case_input();
    if (is_wp_error($format) || is_wp_error($month_case)) {
        wp_send_json_error([], 400);
    }
    wp_send_json_success(['preview' => dashd_format_update_date(current_time('mysql'), $format, null, $month_case)]);
}

add_action('admin_enqueue_scripts', function () {
    if (($_GET['page'] ?? '') !== 'dashd-settings') {
        return;
    }
    $tab = sanitize_key((string) ($_GET['tab'] ?? ''));
    $is_display_tab = ($tab === 'display')
        || ($tab === '' && function_exists('dashd_can_manage_shared_data') && !dashd_can_manage_shared_data());
    if ($is_display_tab) {
        wp_enqueue_script('dashd-display-settings', DASHD_URL . 'assets/admin-display-settings.js', [], DASHD_VERSION, true);
    }
});

function dashd_render_display_tab() {
    $format = (string) get_option('dashd_last_update_format', 'd.m.Y H:i');
    $month_case = dashd_last_update_month_case();
    $presets = ['', 'd.m.Y H:i', 'd.m.Y', 'j F Y', 'd F Y', 'j M Y', 'F j, Y', 'Y-m-d', 'j F Y, H:i'];
    $preset = in_array($format, $presets, true) ? $format : 'custom';
    $now = current_time('mysql');
    ?>
    <div class="dashd-card dashd-date-settings">
        <h3><?php esc_html_e('Last updated: date format', 'dashd-analytics-pro'); ?></h3>
        <p><?php esc_html_e('Choose how the last data update is displayed in all charts and PDF reports.', 'dashd-analytics-pro'); ?></p>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" id="dashd-date-format-form"
              data-preview-error="<?php esc_attr_e('Preview unavailable. Check the format or try again.', 'dashd-analytics-pro'); ?>">
            <input type="hidden" name="action" value="dashd_save_display_settings">
            <?php wp_nonce_field('dashd_display_settings', 'dashd_display_nonce'); ?>
            <div class="dashd-date-field">
                <label for="dashd-date-preset"><?php esc_html_e('Date format', 'dashd-analytics-pro'); ?></label>
                <select id="dashd-date-preset">
                    <?php foreach ($presets as $value): ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($preset, $value); ?>><?php echo esc_html($value === '' ? __('WordPress date and time settings', 'dashd-analytics-pro') : $value . ' (' . dashd_format_update_date($now, $value, null, $month_case) . ')'); ?></option>
                    <?php endforeach; ?>
                    <option value="custom" <?php selected($preset, 'custom'); ?>><?php esc_html_e('Custom format', 'dashd-analytics-pro'); ?></option>
                </select>
            </div>
            <div class="dashd-date-field">
                <label for="dashd-date-format"><?php esc_html_e('Format template', 'dashd-analytics-pro'); ?></label>
                <input type="text" class="regular-text" id="dashd-date-format" name="date_format" maxlength="100" value="<?php echo esc_attr($format); ?>" placeholder="j F Y" aria-describedby="dashd-date-help">
                <p class="description" id="dashd-date-help"><?php esc_html_e('j: day; d: day with leading zero; F: full month; M: short month; Y: year; H:i: hours and minutes. Leave empty to use WordPress settings.', 'dashd-analytics-pro'); ?></p>
            </div>
            <div class="dashd-date-field">
                <label for="dashd-date-month-case"><?php esc_html_e('Month name', 'dashd-analytics-pro'); ?></label>
                <select id="dashd-date-month-case" name="month_case">
                    <option value="locale" <?php selected($month_case, 'locale'); ?>><?php esc_html_e('As in the page language', 'dashd-analytics-pro'); ?></option>
                    <option value="lowercase" <?php selected($month_case, 'lowercase'); ?>><?php esc_html_e('Lowercase (october / oct)', 'dashd-analytics-pro'); ?></option>
                </select>
                <p class="description"><?php esc_html_e('Applies to full and abbreviated month names. Charts can override these defaults in their own settings.', 'dashd-analytics-pro'); ?></p>
            </div>
            <div class="dashd-date-preview">
                <strong><?php esc_html_e('Preview:', 'dashd-analytics-pro'); ?></strong>
                <output id="dashd-date-preview" aria-live="polite"><?php echo esc_html(dashd_format_update_date($now, $format, null, $month_case)); ?></output>
            </div>
            <p class="description"><?php esc_html_e('The preview uses today\'s date and your admin language. Charts use the page language when its WordPress language pack is installed. All times use the WordPress timezone.', 'dashd-analytics-pro'); ?></p>
            <p><button type="submit" class="button button-primary dashd-admin-action-button"><?php esc_html_e('Save date format', 'dashd-analytics-pro'); ?></button></p>
        </form>
    </div>
    <?php
}
