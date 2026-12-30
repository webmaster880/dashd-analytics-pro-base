<?php if (!defined('ABSPATH')) exit; ?>    <div id="<?php echo esc_attr($uid); ?>" class="dashd-widget-container uk-margin-large-bottom"
        data-key="<?php echo esc_attr($table); ?>" data-indicators="<?php echo esc_attr(implode(',', $active_indicator_specs)); ?>" data-lang="<?php echo esc_attr($lang); ?>" style="background: #fff; padding: 25px; border-radius: 8px; position: relative;">

        <?php if ($gated === 'true'): ?>
        <div class="dashd-modal-overlay" id="gated-modal-<?php echo esc_attr($uid); ?>" data-html2canvas-ignore="true">
            <div class="dashd-modal-box">
                <span class="dashd-modal-close">&times;</span>
                <h4 style="margin-top:0; font-weight:600; margin-bottom:10px;"><?php esc_html_e('Download Report', 'dashd-analytics-pro'); ?></h4>
                <p style="font-size:13px; color:#666; margin-bottom:20px;"><?php esc_html_e('Please enter your email address to unlock the export functionality.', 'dashd-analytics-pro'); ?></p>
                <input type="text" id="gated-hp-<?php echo esc_attr($uid); ?>" style="display:none !important;" tabindex="-1" autocomplete="off">
                <input type="email" id="gated-email-<?php echo esc_attr($uid); ?>" placeholder="<?php esc_attr_e('your@email.com', 'dashd-analytics-pro'); ?>" style="width:100%; padding:10px; border-radius:6px; border:1px solid #cbd5e1; margin-bottom:5px; box-sizing:border-box;" required>
                <div id="gated-error-<?php echo esc_attr($uid); ?>" style="color:#ef4444; font-size:12px; margin-bottom:15px; display:none;"></div>
                <button class="dashd-ui-btn active-btn" id="gated-submit-<?php echo esc_attr($uid); ?>" style="width:100%; justify-content:center; padding:10px; font-size: 14px;"><?php esc_html_e('Unlock & Download', 'dashd-analytics-pro'); ?></button>
            </div>
        </div>
        <?php endif; ?>

        <?php if($watermark): ?>
        <div class="dashd-pdf-watermark" style="display:none; position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%) rotate(-45deg); font-size: 80px; color: rgba(0,0,0,0.05); font-weight: 800; white-space: nowrap; pointer-events: none; z-index: 10;">
            <?php echo $watermark; ?>
        </div>
        <?php endif; ?>

        <?php if($logo_html): ?>
        <div class="dashd-pdf-header" style="display:none; margin-bottom: 25px; text-align: right; border-bottom: 2px solid #f0f0f1; padding-bottom: 15px;">
            <?php echo $logo_html; ?>
        </div>
        <?php endif; ?>

        <div class="dashd-country-btns uk-margin-small-bottom uk-flex uk-flex-wrap" style="gap:5px;justify-content:center;"></div>

        <div class="uk-flex uk-flex-between uk-flex-middle uk-margin-bottom dashd-widget-topbar">
            <h3 class="uk-h4 uk-margin-remove dashd-widget-title" data-default-title="<?php echo esc_attr(__('Analytics Overview', 'dashd-analytics-pro')); ?>"><?php esc_html_e('Analytics Overview', 'dashd-analytics-pro'); ?></h3>
            <div class="uk-flex uk-flex-column dashd-controls-stack" style="align-items: flex-end; gap: 10px;">
                <div class="uk-flex uk-flex-middle dashd-controls-desktop" style="gap:10px;">
                    <div class="dashd-view-selector dashd-toggle-view" data-html2canvas-ignore="true" style="<?php echo !$show_view_toggle ? 'display:none;' : ''; ?>">
                        <div class="dashd-selector-label <?php echo $mode === 'bar' ? 'active' : ''; ?>" data-type="bar"><?php esc_html_e('Bar', 'dashd-analytics-pro'); ?></div>
                        <div class="dashd-selector-label <?php echo $mode === 'line' ? 'active' : ''; ?>" data-type="line"><?php esc_html_e('Line', 'dashd-analytics-pro'); ?></div>
                        <div class="dashd-selector-label <?php echo $mode === 'donut' ? 'active' : ''; ?>" data-type="donut"><?php esc_html_e('Donut', 'dashd-analytics-pro'); ?></div>
                    </div>
                    <div class="dashd-view-selector dashd-toggle-scale" data-html2canvas-ignore="true" style="<?php echo !$show_scale_toggle ? 'display:none;' : ''; ?>">
                        <div class="dashd-selector-label <?php echo $scale === 'linear' ? 'active' : ''; ?>" data-scale="linear"><?php esc_html_e('Lin', 'dashd-analytics-pro'); ?></div>
                        <div class="dashd-selector-label <?php echo $scale === 'logarithmic' ? 'active' : ''; ?>" data-scale="logarithmic"><?php esc_html_e('Log', 'dashd-analytics-pro'); ?></div>
                    </div>
                    <div class="dashd-view-selector dashd-toggle-orientation" data-html2canvas-ignore="true" style="<?php echo $show_bar_controls_ui ? '' : 'display:none;'; ?>">
                        <div class="dashd-selector-label <?php echo $bar_orientation === 'horizontal' ? 'active' : ''; ?>" data-orientation="horizontal"><?php esc_html_e('Horizontal', 'dashd-analytics-pro'); ?></div>
                        <div class="dashd-selector-label <?php echo $bar_orientation === 'vertical' ? 'active' : ''; ?>" data-orientation="vertical"><?php esc_html_e('Vertical', 'dashd-analytics-pro'); ?></div>
                    </div>
                    <div class="dashd-view-selector dashd-toggle-stacked" data-html2canvas-ignore="true" style="<?php echo $show_bar_controls_ui ? '' : 'display:none;'; ?>">
                        <div class="dashd-selector-label <?php echo $bar_stacked ? 'active' : ''; ?>" data-stacked="true"><?php esc_html_e('Stacked', 'dashd-analytics-pro'); ?></div>
                        <div class="dashd-selector-label <?php echo !$bar_stacked ? 'active' : ''; ?>" data-stacked="false"><?php esc_html_e('Normal', 'dashd-analytics-pro'); ?></div>
                    </div>
                </div>
                <div class="dashd-mobile-controls" data-html2canvas-ignore="true">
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
                <div class="dashd-periods-wrap uk-flex dashd-period-controls" style="gap:10px;<?php echo !$show_periods ? 'display:none;' : ''; ?>">
                    <div class="dashd-year-btns uk-flex dashd-period-buttons" style="gap:5px;"></div>
                    <div class="dashd-q-btns uk-flex dashd-period-buttons" style="gap:5px;"></div>
                </div>
            </div>
        </div>

        <div class="dashd-chart-box" style="height:<?php echo esc_attr($height); ?>; background:#fff; padding:15px; border-radius:8px; border:1px solid #f0f0f0; position:relative; overflow: hidden;">
            <div class="dashd-loader-overlay" style="display: flex; position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255,255,255,0.7); z-index: 10; align-items: center; justify-content: center; backdrop-filter: blur(2px); transition: opacity 0.3s ease;">
                <div style="width: 40px; height: 40px; border: 3px solid rgba(30, 135, 240, 0.2); border-radius: 50%; border-top-color: #1e87f0; animation: spin 1s ease-in-out infinite;"></div>
            </div>
            <div class="dashd-load-error" role="alert" style="display:none; position:absolute; inset:0; z-index:11; background:rgba(255,255,255,0.94); align-items:center; justify-content:center; flex-direction:column; gap:12px; padding:20px; text-align:center; color:#334155;">
                <span class="dashd-load-error-message"></span>
                <button type="button" class="dashd-load-retry uk-button uk-button-primary"><?php esc_html_e('Retry loading', 'dashd-analytics-pro'); ?></button>
            </div>
            <canvas class="dashd-canvas"></canvas>
        </div>
        <div class="dashd-html-legend" data-html2canvas-ignore="false"></div>
        <div class="dashd-data-quality-warning" style="display:none; margin-top:10px; padding:8px 12px; border:1px solid #fed7aa; border-radius:8px; background:#fff7ed; color:#9a3412; font-size:12px; font-weight:600;"></div>

        <div class="uk-flex uk-flex-between uk-flex-middle uk-margin-top">
            <div style="display: flex; gap: 15px; font-size: 13px;" data-html2canvas-ignore="true">
                <span class="dashd-export-csv" style="cursor:pointer; color:#1e87f0; display:flex; align-items:center; gap:4px; font-weight:600;" title="<?php esc_attr_e('Download Data as CSV', 'dashd-analytics-pro'); ?>">
                    <span class="dashicons dashicons-media-spreadsheet" style="font-size:16px; line-height:1;"></span> CSV
                </span>
                <span class="dashd-export-pdf" style="cursor:pointer; color:#1e87f0; display:flex; align-items:center; gap:4px; font-weight:600;" title="<?php esc_attr_e('Download Dashboard as PDF', 'dashd-analytics-pro'); ?>">
                    <span class="dashicons dashicons-pdf" style="font-size:16px; line-height:1;"></span> PDF
                </span>
            </div>

            <div id="toggle-<?php echo esc_attr($uid); ?>" style="cursor:pointer; user-select:none; display:flex; align-items:center; gap:10px;" data-html2canvas-ignore="true">
                <div class="dashd-hamburger"><span></span><span></span><span></span></div>
                <div style="font-weight: 600; color: #1e87f0;"><?php esc_html_e('View Detailed Table', 'dashd-analytics-pro'); ?></div>
            </div>
        </div>

        <div id="tb-<?php echo esc_attr($uid); ?>" class="dashd-table-wrapper uk-margin-top" style="display: none;">
            <div class="dashd-table-scroll-container">
                <table class="dashd-table">
                    <thead><tr class="dashd-thead"></tr></thead>
                    <tbody class="dashd-tbody"></tbody>
                </table>
            </div>
        </div>

        <div class="dashd-last-sync-time" style="font-size: 11px; color: #94a3b8; text-align: right; margin-top: 10px; font-style: italic;"></div>

        <?php if($signature): ?>
        <div class="dashd-pdf-footer" style="display:none; margin-top: 30px; padding-top: 15px; border-top: 1px solid #e5e5e5; font-size: 11px; color: #646970; text-align: center;">
            <?php echo $signature; ?>
        </div>
        <?php endif; ?>
    </div>

<script data-dashd-widget-boot="1">
<?php require __DIR__ . '/widget-controller.php'; ?></script>
    <style>
        @keyframes spin { 100% { transform: rotate(360deg); } }
    </style>
    