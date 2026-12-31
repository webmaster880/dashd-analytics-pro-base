<?php if (!defined('ABSPATH')) exit; ?>
<div id="<?php echo esc_attr($uid); ?>" class="dashd-widget-container"
    data-key="<?php echo esc_attr($table); ?>"
    data-indicators="<?php echo esc_attr(implode(',', $active_indicator_specs)); ?>"
    data-lang="<?php echo esc_attr($lang); ?>"
    data-dashd-config="<?php echo esc_attr(wp_json_encode($js_config, JSON_UNESCAPED_UNICODE)); ?>">

    <?php if ($gated === 'true'): ?>
    <div class="dashd-modal-overlay" id="gated-modal-<?php echo esc_attr($uid); ?>" role="dialog" aria-modal="true" aria-labelledby="gated-title-<?php echo esc_attr($uid); ?>">
        <div class="dashd-modal-box">
            <button type="button" class="dashd-modal-close" aria-label="<?php esc_attr_e('Close', 'dashd-analytics-pro'); ?>">&times;</button>
            <h4 id="gated-title-<?php echo esc_attr($uid); ?>" style="margin-top:0; font-weight:600; margin-bottom:10px;"><?php esc_html_e('Download Report', 'dashd-analytics-pro'); ?></h4>
            <p style="font-size:13px; color:#666; margin-bottom:20px;"><?php esc_html_e('Please enter your email address to unlock the export functionality.', 'dashd-analytics-pro'); ?></p>
            <form class="dashd-gated-form" novalidate>
                <input type="text" class="dashd-gated-hp" style="display:none !important;" tabindex="-1" autocomplete="off" aria-hidden="true">
                <input type="email" class="dashd-gated-email" placeholder="<?php esc_attr_e('your@email.com', 'dashd-analytics-pro'); ?>" aria-label="<?php esc_attr_e('Email address', 'dashd-analytics-pro'); ?>" style="width:100%; padding:10px; border-radius:6px; border:1px solid #cbd5e1; margin-bottom:5px; box-sizing:border-box;" required>
                <div class="dashd-gated-error" role="alert" style="color:#ef4444; font-size:12px; margin-bottom:15px; display:none;"></div>
                <button type="submit" class="dashd-ui-btn active-btn dashd-gated-submit" style="width:100%; justify-content:center; padding:10px; font-size: 14px;"><?php esc_html_e('Unlock & Download', 'dashd-analytics-pro'); ?></button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="dashd-country-btns"></div>

    <div class="dashd-widget-topbar">
        <h3 class="dashd-widget-title" data-default-title="<?php echo esc_attr(__('Analytics Overview', 'dashd-analytics-pro')); ?>"><?php esc_html_e('Analytics Overview', 'dashd-analytics-pro'); ?></h3>
        <div class="dashd-controls-stack">
            <div class="dashd-controls-desktop">
                <div class="dashd-view-selector dashd-toggle-view" style="<?php echo !$show_view_toggle ? 'display:none;' : ''; ?>">
                    <button type="button" class="dashd-selector-label <?php echo $mode === 'bar' ? 'active' : ''; ?>" data-type="bar" aria-pressed="<?php echo $mode === 'bar' ? 'true' : 'false'; ?>"><?php esc_html_e('Bar', 'dashd-analytics-pro'); ?></button>
                    <button type="button" class="dashd-selector-label <?php echo $mode === 'line' ? 'active' : ''; ?>" data-type="line" aria-pressed="<?php echo $mode === 'line' ? 'true' : 'false'; ?>"><?php esc_html_e('Line', 'dashd-analytics-pro'); ?></button>
                    <button type="button" class="dashd-selector-label <?php echo $mode === 'donut' ? 'active' : ''; ?>" data-type="donut" aria-pressed="<?php echo $mode === 'donut' ? 'true' : 'false'; ?>"><?php esc_html_e('Donut', 'dashd-analytics-pro'); ?></button>
                </div>
                <div class="dashd-view-selector dashd-toggle-scale" style="<?php echo !$show_scale_toggle ? 'display:none;' : ''; ?>">
                    <button type="button" class="dashd-selector-label <?php echo $scale === 'linear' ? 'active' : ''; ?>" data-scale="linear" aria-pressed="<?php echo $scale === 'linear' ? 'true' : 'false'; ?>"><?php esc_html_e('Lin', 'dashd-analytics-pro'); ?></button>
                    <button type="button" class="dashd-selector-label <?php echo $scale === 'logarithmic' ? 'active' : ''; ?>" data-scale="logarithmic" aria-pressed="<?php echo $scale === 'logarithmic' ? 'true' : 'false'; ?>"><?php esc_html_e('Log', 'dashd-analytics-pro'); ?></button>
                </div>
                <div class="dashd-view-selector dashd-toggle-orientation" style="<?php echo $show_bar_controls_ui ? '' : 'display:none;'; ?>">
                    <button type="button" class="dashd-selector-label <?php echo $bar_orientation === 'horizontal' ? 'active' : ''; ?>" data-orientation="horizontal" aria-pressed="<?php echo $bar_orientation === 'horizontal' ? 'true' : 'false'; ?>"><?php esc_html_e('Horizontal', 'dashd-analytics-pro'); ?></button>
                    <button type="button" class="dashd-selector-label <?php echo $bar_orientation === 'vertical' ? 'active' : ''; ?>" data-orientation="vertical" aria-pressed="<?php echo $bar_orientation === 'vertical' ? 'true' : 'false'; ?>"><?php esc_html_e('Vertical', 'dashd-analytics-pro'); ?></button>
                </div>
                <div class="dashd-view-selector dashd-toggle-stacked" style="<?php echo $show_bar_controls_ui ? '' : 'display:none;'; ?>">
                    <button type="button" class="dashd-selector-label <?php echo $bar_stacked ? 'active' : ''; ?>" data-stacked="true" aria-pressed="<?php echo $bar_stacked ? 'true' : 'false'; ?>"><?php esc_html_e('Stacked', 'dashd-analytics-pro'); ?></button>
                    <button type="button" class="dashd-selector-label <?php echo !$bar_stacked ? 'active' : ''; ?>" data-stacked="false" aria-pressed="<?php echo !$bar_stacked ? 'true' : 'false'; ?>"><?php esc_html_e('Normal', 'dashd-analytics-pro'); ?></button>
                </div>
            </div>
            <div class="dashd-mobile-controls">
                <label class="dashd-mobile-field dashd-mobile-field-view" style="<?php echo !$show_view_toggle ? 'display:none;' : ''; ?>">
                    <span><?php esc_html_e('View', 'dashd-analytics-pro'); ?></span>
                    <select class="dashd-mobile-select dashd-mobile-view">
                        <option value="bar" <?php selected($mode, 'bar'); ?>><?php esc_html_e('Bar', 'dashd-analytics-pro'); ?></option>
                        <option value="line" <?php selected($mode, 'line'); ?>><?php esc_html_e('Line', 'dashd-analytics-pro'); ?></option>
                        <option value="donut" <?php selected($mode, 'donut'); ?>><?php esc_html_e('Donut', 'dashd-analytics-pro'); ?></option>
                    </select>
                </label>
                <label class="dashd-mobile-field dashd-mobile-field-scale" style="<?php echo !$show_scale_toggle ? 'display:none;' : ''; ?>">
                    <span><?php esc_html_e('Scale', 'dashd-analytics-pro'); ?></span>
                    <select class="dashd-mobile-select dashd-mobile-scale">
                        <option value="linear" <?php selected($scale, 'linear'); ?>><?php esc_html_e('Linear', 'dashd-analytics-pro'); ?></option>
                        <option value="logarithmic" <?php selected($scale, 'logarithmic'); ?>><?php esc_html_e('Logarithmic', 'dashd-analytics-pro'); ?></option>
                    </select>
                </label>
                <label class="dashd-mobile-field dashd-mobile-field-orientation" style="<?php echo $show_bar_controls_ui ? '' : 'display:none;'; ?>">
                    <span><?php esc_html_e('Bars', 'dashd-analytics-pro'); ?></span>
                    <select class="dashd-mobile-select dashd-mobile-orientation">
                        <option value="horizontal" <?php selected($bar_orientation, 'horizontal'); ?>><?php esc_html_e('Horizontal', 'dashd-analytics-pro'); ?></option>
                        <option value="vertical" <?php selected($bar_orientation, 'vertical'); ?>><?php esc_html_e('Vertical', 'dashd-analytics-pro'); ?></option>
                    </select>
                </label>
                <label class="dashd-mobile-field dashd-mobile-field-stacked" style="<?php echo $show_bar_controls_ui ? '' : 'display:none;'; ?>">
                    <span><?php esc_html_e('Bar Type', 'dashd-analytics-pro'); ?></span>
                    <select class="dashd-mobile-select dashd-mobile-stacked">
                        <option value="true" <?php selected($bar_stacked, true); ?>><?php esc_html_e('Stacked', 'dashd-analytics-pro'); ?></option>
                        <option value="false" <?php selected($bar_stacked, false); ?>><?php esc_html_e('Normal', 'dashd-analytics-pro'); ?></option>
                    </select>
                </label>
                <label class="dashd-mobile-field dashd-mobile-field-year" style="<?php echo !$show_periods ? 'display:none;' : ''; ?>">
                    <span><?php esc_html_e('Year', 'dashd-analytics-pro'); ?></span>
                    <select class="dashd-mobile-select dashd-mobile-year"></select>
                </label>
                <label class="dashd-mobile-field dashd-mobile-field-quarter" style="<?php echo !$show_periods ? 'display:none;' : ''; ?>">
                    <span><?php esc_html_e('Quarter', 'dashd-analytics-pro'); ?></span>
                    <select class="dashd-mobile-select dashd-mobile-quarter"></select>
                </label>
            </div>
            <div class="dashd-periods-wrap dashd-period-controls" style="<?php echo !$show_periods ? 'display:none;' : ''; ?>">
                <div class="dashd-year-btns dashd-period-buttons"></div>
                <div class="dashd-q-btns dashd-period-buttons"></div>
            </div>
        </div>
    </div>

    <div class="dashd-chart-box" style="height:<?php echo esc_attr($height); ?>;">
        <div class="dashd-loader-overlay"><div class="dashd-spinner"></div></div>
        <div class="dashd-load-error" role="alert">
            <span class="dashd-load-error-message"></span>
            <button type="button" class="dashd-load-retry dashd-retry-btn"><?php esc_html_e('Retry loading', 'dashd-analytics-pro'); ?></button>
        </div>
        <canvas class="dashd-canvas" role="img" aria-label="<?php esc_attr_e('Analytics chart', 'dashd-analytics-pro'); ?>"></canvas>
    </div>
    <div class="dashd-html-legend"></div>
    <div class="dashd-data-quality-warning" role="status"></div>

    <div class="dashd-widget-footer-bar">
        <div class="dashd-export-actions">
            <button type="button" class="dashd-action-link dashd-export-csv" title="<?php esc_attr_e('Download Data as CSV', 'dashd-analytics-pro'); ?>">
                <svg class="dashd-icon-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/></svg>
                CSV
            </button>
            <button type="button" class="dashd-action-link dashd-export-pdf" title="<?php esc_attr_e('Download Dashboard as PDF', 'dashd-analytics-pro'); ?>">
                <svg class="dashd-icon-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M9 15h6"/><path d="M12 12v6"/></svg>
                PDF
            </button>
        </div>

        <button type="button" id="toggle-<?php echo esc_attr($uid); ?>" class="dashd-table-toggle" aria-expanded="false" aria-controls="tb-<?php echo esc_attr($uid); ?>">
            <span class="dashd-hamburger" aria-hidden="true"><span></span><span></span><span></span></span>
            <span><?php esc_html_e('View Detailed Table', 'dashd-analytics-pro'); ?></span>
        </button>
    </div>

    <div id="tb-<?php echo esc_attr($uid); ?>" class="dashd-table-wrapper" style="display: none;">
        <div class="dashd-table-scroll-container">
            <table class="dashd-table">
                <thead><tr class="dashd-thead"></tr></thead>
                <tbody class="dashd-tbody"></tbody>
            </table>
        </div>
    </div>

    <div class="dashd-last-sync-time"></div>
</div>
