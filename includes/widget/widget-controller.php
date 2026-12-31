<?php if (!defined('ABSPATH')) exit; ?>(function() {
        const rootId = '<?php echo esc_js($uid); ?>';
        const config = <?php echo wp_json_encode($js_config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const startWidget = () => {
            const root = document.getElementById(rootId);
            if (!root) {
                return false;
            }
            if (root.dataset.dashdInited === '1') {
                return true;
            }
            root.dataset.dashdInited = '1';

        // One removal observer serves all widget instances on the page.
        const lifecycle = window.DashDWidgetLifecycle ||= (() => {
            const instances = new Map();
            const mounts = new WeakMap();
            const removalObserver = new MutationObserver((mutations) => {
                if (mutations.some(mutation => mutation.removedNodes.length)) {
                    for (const [element, dispose] of instances) {
                        if (!element.isConnected) dispose();
                    }
                }
                for (const mutation of mutations) {
                    for (const node of mutation.addedNodes) {
                        if (node.nodeType !== 1) continue;
                        const candidates = node.matches('.dashd-widget-container') ? [node] : [];
                        candidates.push(...node.querySelectorAll('.dashd-widget-container'));
                        for (const element of candidates) {
                            if (element.isConnected && !instances.has(element)) mounts.get(element)?.();
                        }
                    }
                }
            });
            removalObserver.observe(document.documentElement, { childList: true, subtree: true });
            return {
                register: (element, dispose, mount) => {
                    instances.set(element, dispose);
                    mounts.set(element, mount);
                },
                unregister: (element) => instances.delete(element)
            };
        })();

        const i18n = {
            allCountries: "<?php echo esc_js(__('All Countries', 'dashd-analytics-pro')); ?>",
            analyticsOverview: "<?php echo esc_js(__('Analytics Overview', 'dashd-analytics-pro')); ?>",
            indicator: "<?php echo esc_js(__('Indicator', 'dashd-analytics-pro')); ?>",
            trend: "<?php echo esc_js(__('Trend', 'dashd-analytics-pro')); ?>",
            total: "<?php echo esc_js(__('Total', 'dashd-analytics-pro')); ?>",
            lastUpdated: "<?php echo esc_js(__('Last updated:', 'dashd-analytics-pro')); ?>",
            wait: "<?php echo esc_js(__('Wait...', 'dashd-analytics-pro')); ?>",
            verifying: "<?php echo esc_js(__('Verifying...', 'dashd-analytics-pro')); ?>",
            unlockAndDownload: "<?php echo esc_js(__('Unlock & Download', 'dashd-analytics-pro')); ?>",
            invalidEmail: "<?php echo esc_js(__('Please enter a valid email address.', 'dashd-analytics-pro')); ?>",
            pdfLibsLoading: "<?php echo esc_js(__('PDF libraries are still loading. Please try again in a second.', 'dashd-analytics-pro')); ?>",
            errorPdf: "<?php echo esc_js(__('Error generating PDF.', 'dashd-analytics-pro')); ?>",
            errorServer: "<?php echo esc_js(__('Server connection error.', 'dashd-analytics-pro')); ?>",
            errorGeneral: "<?php echo esc_js(__('An error occurred.', 'dashd-analytics-pro')); ?>",
            rateLimited: "<?php echo esc_js(__('Too many requests. Please retry in %d seconds.', 'dashd-analytics-pro')); ?>",
            noPeriods: "<?php echo esc_js(__('No chart periods are available. Please try again.', 'dashd-analytics-pro')); ?>",
            negativeValueWarning: "<?php echo esc_js(__('Some values are negative and should be verified with the data owner.', 'dashd-analytics-pro')); ?>",
            negativeValueTooltip: "<?php echo esc_js(__('Warning: negative value, needs review.', 'dashd-analytics-pro')); ?>",
            donutNegativeFallback: "<?php echo esc_js(__('Donut view is not suitable for negative values. Showing bar view instead.', 'dashd-analytics-pro')); ?>",
            logNegativeFallback: "<?php echo esc_js(__('Log scale is not suitable for negative values. Showing linear scale instead.', 'dashd-analytics-pro')); ?>"
        };

        let chart = null, rawData = null, trendData = null,
            viewMode = config.viewMode, scaleMode = config.scaleMode,
            barOrientation = config.barOrientation || 'horizontal',
            barStacked = Boolean(config.barStacked),
            curCty = i18n.allCountries, curY = null, curQ = null;
        let periodYears = [];
        let periodQuarters = ['Q4', 'Q3', 'Q2', 'Q1'];
        let periodYearQuarterMap = {};
        let loadSequence = 0;
        let loadTimer = null;
        let sparklineTimer = null;
        let initPromise = null;
        let eventsBound = false;
        let destroyed = false;
        const widgetTimers = new Set();
        const widgetTimeout = (callback, delay) => {
            const timer = setTimeout(() => {
                widgetTimers.delete(timer);
                if (!destroyed && root.isConnected) callback();
            }, delay);
            widgetTimers.add(timer);
            return timer;
        };
        const cancelWidgetTimeout = (timer) => {
            if (timer === null) return;
            clearTimeout(timer);
            widgetTimers.delete(timer);
        };

        let sparklines = [];
        const hiddenLegendKeys = new Set();
        const controls = {
            periodsWrap: root.querySelector('.dashd-periods-wrap'),
            yearButtonsBox: root.querySelector('.dashd-year-btns'),
            quarterButtonsBox: root.querySelector('.dashd-q-btns'),
            desktopViewToggle: root.querySelector('.dashd-toggle-view'),
            desktopScaleToggle: root.querySelector('.dashd-toggle-scale'),
            desktopOrientationToggle: root.querySelector('.dashd-toggle-orientation'),
            desktopStackedToggle: root.querySelector('.dashd-toggle-stacked'),
            mobileViewSelect: root.querySelector('.dashd-mobile-view'),
            mobileScaleSelect: root.querySelector('.dashd-mobile-scale'),
            mobileOrientationSelect: root.querySelector('.dashd-mobile-orientation'),
            mobileStackedSelect: root.querySelector('.dashd-mobile-stacked'),
            mobileYearSelect: root.querySelector('.dashd-mobile-year'),
            mobileQuarterSelect: root.querySelector('.dashd-mobile-quarter'),
            mobileFieldView: root.querySelector('.dashd-mobile-field-view'),
            mobileFieldScale: root.querySelector('.dashd-mobile-field-scale'),
            mobileFieldOrientation: root.querySelector('.dashd-mobile-field-orientation'),
            mobileFieldStacked: root.querySelector('.dashd-mobile-field-stacked'),
            mobileFieldYear: root.querySelector('.dashd-mobile-field-year'),
            mobileFieldQuarter: root.querySelector('.dashd-mobile-field-quarter'),
            mobileControlsWrap: root.querySelector('.dashd-mobile-controls')
        };

        const getAvailableQuartersForYear = (year) => {
            const y = String(year ?? '');
            if (!y || !periodYearQuarterMap || typeof periodYearQuarterMap !== 'object') {
                return periodQuarters.slice();
            }
            const available = Array.isArray(periodYearQuarterMap[y])
                ? periodYearQuarterMap[y].map((q) => String(q || '').toUpperCase()).filter(Boolean)
                : [];
            const normalized = periodQuarters.filter((q) => available.includes(q));
            return normalized.length ? normalized : periodQuarters.slice();
        };

        const ensureValidQuarterForYear = () => {
            const available = getAvailableQuartersForYear(curY);
            if (!available.length) {
                curQ = null;
                return;
            }
            const current = String(curQ ?? '').toUpperCase();
            if (!current || !available.includes(current)) {
                curQ = available[0];
            }
        };

        const renderQuarterControlsForCurrentYear = () => {
            const available = getAvailableQuartersForYear(curY);
            const qBox = controls.quarterButtonsBox;
            if (qBox) {
                qBox.innerHTML = periodQuarters.map((q) => {
                    const isAvailable = available.includes(q);
                    const isActive = String(q) === String(curQ);
                    return `<button class="dashd-ui-btn ${isActive ? 'active-btn' : ''}" data-v="${escapeHtml(q)}"${isAvailable ? '' : ' disabled aria-disabled="true" style="opacity:.45;cursor:not-allowed;"'}>${escapeHtml(q)}</button>`;
                }).join('');
                qBox.querySelectorAll('button').forEach((b) => {
                    b.onclick = () => {
                        const nextQuarter = String(b.dataset.v || '');
                        if (!nextQuarter) return;
                        const allowed = getAvailableQuartersForYear(curY);
                        if (!allowed.includes(nextQuarter)) return;
                        curQ = nextQuarter;
                        syncPeriodButtons();
                        syncMobileSelectors();
                        scheduleLoadData();
                    };
                });
            }

            if (controls.mobileQuarterSelect) {
                controls.mobileQuarterSelect.innerHTML = available
                    .map((q) => `<option value="${escapeHtml(q)}">${escapeHtml(q)}</option>`)
                    .join('');
            }
        };

        const loader = root.querySelector('.dashd-loader-overlay');
        const errorBox = root.querySelector('.dashd-load-error');
        const showLoader = () => { if (loader) { loader.style.display = 'flex'; loader.style.opacity = '1'; } };
        const hideLoader = () => { if (loader) { loader.style.opacity = '0'; loader.style.display = 'none'; } };
        const hideError = () => { if (errorBox) errorBox.style.display = 'none'; };
        const showError = (error, retry) => {
            hideLoader();
            if (!errorBox) return;
            const retryAfter = Math.max(1, Number(error && error.retryAfter) || 10);
            const message = error && error.status === 429
                ? i18n.rateLimited.replace('%d', String(retryAfter))
                : (error && error.message && !String(error.message).startsWith('HTTP Error:') ? error.message : i18n.errorServer);
            errorBox.querySelector('.dashd-load-error-message').textContent = message;
            errorBox.querySelector('.dashd-load-retry').onclick = () => { hideError(); retry(); };
            errorBox.style.display = 'flex';
        };
        const requestJson = async (url) => {
            if (window.DashDWidgetRequests && typeof window.DashDWidgetRequests.get === 'function') {
                return window.DashDWidgetRequests.get(url);
            }
            const response = await fetch(url);
            if (!response.ok) {
                const error = new Error(`HTTP Error: ${response.status}`);
                error.status = response.status;
                if (response.status === 429) error.retryAfter = Number(response.headers.get('Retry-After')) || 10;
                throw error;
            }
            return response.json();
        };

        const formatNum = (value) => {
            if (value === null || value === undefined) return '';
            const locale = config.lang === 'en' ? 'en-US' : 'ru-RU';
            return new Intl.NumberFormat(locale).format(Number(value));
        };

        const escapeHtml = (value) => String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');

        const DATA_QUALITY_WARNING_COLOR = '#f97316';
        const dataWarningsEnabled = config.showDataWarnings !== false;
        const showNegativeValues = config.showNegativeValues !== false;
        const displayNumber = (value) => {
            if (value === null || value === undefined || value === '') return null;
            const number = Number(value);
            return Number.isFinite(number) && (!showNegativeValues && number < 0) ? null : value;
        };
        const filterNegativeValues = (data) => {
            if (showNegativeValues || !data || !data.indicators) return data;
            Object.values(data.indicators).forEach((series) => {
                Object.keys(series || {}).forEach((country) => {
                    const values = series[country];
                    series[country] = Array.isArray(values)
                        ? values.map(displayNumber)
                        : displayNumber(values);
                });
            });
            Object.values(data.previous || {}).forEach((series) => {
                Object.keys(series || {}).forEach((country) => {
                    series[country] = displayNumber(series[country]);
                });
            });
            return data;
        };
        const hasNegativeValues = (data) => {
            if (!data || !Array.isArray(data.datasets)) return false;
            return data.datasets.some((dataset) => {
                const values = Array.isArray(dataset?.data) ? dataset.data : [];
                return values.some((value) => {
                    const num = Number(value);
                    return Number.isFinite(num) && num < 0;
                });
            });
        };
        const isNegativeContextValue = (context) => {
            const raw = Number(context?.raw ?? 0);
            if (Number.isFinite(raw)) return raw < 0;
            const parsed = context?.parsed;
            if (typeof parsed === 'number') return parsed < 0;
            if (parsed && typeof parsed === 'object') {
                const x = Number(parsed.x);
                const y = Number(parsed.y);
                return (Number.isFinite(x) && x < 0) || (Number.isFinite(y) && y < 0);
            }
            return false;
        };
        const resolveDatasetColor = (color, context, fallback = '#1e87f0') => {
            if (typeof color === 'function') {
                try {
                    return color(context);
                } catch (e) {
                    return fallback;
                }
            }
            if (Array.isArray(color)) {
                const idx = Number(context?.dataIndex ?? 0);
                return color[Math.abs(idx) % color.length] || fallback;
            }
            return color || fallback;
        };
        const applyNegativeDatasetWarnings = (dataset, chartMode) => {
            const next = { ...dataset };
            if (!dataWarningsEnabled) {
                return next;
            }
            const existingBorderColor = dataset.borderColor || dataset.backgroundColor || config.colors;

            if (chartMode === 'line') {
                next.pointRadius = (ctx) => isNegativeContextValue(ctx) ? 5 : 3;
                next.pointHoverRadius = (ctx) => isNegativeContextValue(ctx) ? 7 : 5;
                next.pointBorderWidth = (ctx) => isNegativeContextValue(ctx) ? 3 : 1;
                next.pointBorderColor = (ctx) => isNegativeContextValue(ctx) ? DATA_QUALITY_WARNING_COLOR : (dataset.borderColor || '#fff');
                next.pointBackgroundColor = dataset.borderColor || dataset.backgroundColor || DATA_QUALITY_WARNING_COLOR;
                return next;
            }

            if (chartMode === 'bar') {
                next.borderColor = (ctx) => isNegativeContextValue(ctx) ? DATA_QUALITY_WARNING_COLOR : resolveDatasetColor(existingBorderColor, ctx);
                next.borderWidth = (ctx) => isNegativeContextValue(ctx) ? 2 : 0;
                next.hoverBorderColor = (ctx) => isNegativeContextValue(ctx) ? DATA_QUALITY_WARNING_COLOR : resolveDatasetColor(existingBorderColor, ctx);
                next.hoverBorderWidth = (ctx) => isNegativeContextValue(ctx) ? 3 : 1;
                return next;
            }

            return next;
        };
        const updateDataQualityWarning = (hasWarnings, details = []) => {
            const warning = root.querySelector('.dashd-data-quality-warning');
            if (!warning) return;
            if (!dataWarningsEnabled || !hasWarnings) {
                warning.style.display = 'none';
                warning.textContent = '';
                return;
            }

            const parts = [i18n.negativeValueWarning].concat(details.filter(Boolean));
            warning.textContent = parts.join(' ');
            warning.style.display = 'block';
        };
        const renderValueWithWarning = (value) => {
            if (!dataWarningsEnabled) {
                return `<div style="font-size:13px;">${formatNum(value)}</div>`;
            }
            const num = Number(value);
            const isNegative = Number.isFinite(num) && num < 0;
            const valueClass = isNegative ? 'dashd-cell-negative' : '';
            const badge = isNegative
                ? `<div class="dashd-cell-warning-badge">${escapeHtml(i18n.negativeValueTooltip)}</div>`
                : '';
            return `<div class="${valueClass}" style="font-size:13px;">${formatNum(value)}</div>${badge}`;
        };

        const normalizeCountryName = (value) => String(value ?? '')
            .toLowerCase()
            .replace(/\s+/g, ' ')
            .trim();

        const preferredCountryOrder = Array.isArray(config.countryOrder)
            ? config.countryOrder.map((name) => String(name ?? '').trim()).filter(Boolean)
            : [];
        const preferredCountryOrderMap = new Map(
            preferredCountryOrder.map((name, index) => [normalizeCountryName(name), index])
        );

        const sortCountriesByPreference = (countries) => {
            if (!Array.isArray(countries)) return [];
            if (!preferredCountryOrderMap.size) return countries.slice();

            return countries.slice().sort((a, b) => {
                const nameA = String(a ?? '');
                const nameB = String(b ?? '');
                const keyA = normalizeCountryName(nameA);
                const keyB = normalizeCountryName(nameB);
                const posA = preferredCountryOrderMap.has(keyA) ? preferredCountryOrderMap.get(keyA) : Number.POSITIVE_INFINITY;
                const posB = preferredCountryOrderMap.has(keyB) ? preferredCountryOrderMap.get(keyB) : Number.POSITIVE_INFINITY;

                if (posA !== posB) return posA - posB;
                return nameA.localeCompare(nameB, undefined, { sensitivity: 'base' });
            });
        };

        const appendPeriodRangeParams = (url) => {
            let nextUrl = String(url || '');
            if (config.periodStart) {
                nextUrl += `&period_start=${encodeURIComponent(config.periodStart)}`;
            }
            if (config.periodEnd) {
                nextUrl += `&period_end=${encodeURIComponent(config.periodEnd)}`;
            }
            return nextUrl;
        };

        const getCountryFlagUrl = (countryName) => {
            const sources = [
                rawData && rawData.country_flags ? rawData.country_flags : null,
                trendData && trendData.country_flags ? trendData.country_flags : null
            ];
            const directName = String(countryName ?? '').trim();
            const normalizedName = normalizeCountryName(directName);
            for (const source of sources) {
                if (!source || typeof source !== 'object') continue;
                if (source[directName]) return String(source[directName]);
                const matchedKey = Object.keys(source).find((key) => normalizeCountryName(key) === normalizedName);
                if (matchedKey && source[matchedKey]) return String(source[matchedKey]);
            }
            return '';
        };

        const getLegendItemColor = (dataset) => {
            const bg = dataset ? dataset.backgroundColor : '';
            if (Array.isArray(bg)) {
                return String(bg.find(Boolean) || '#94a3b8');
            }
            return String(bg || dataset?.borderColor || '#94a3b8');
        };

        const normalizeLegendColor = (color) => {
            const value = String(color || '').trim();
            if (/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test(value)) {
                return value;
            }
            if (/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/i.test(value)) {
                return value;
            }
            return '#94a3b8';
        };

        const getLegendTextColor = (color) => {
            const value = String(color || '').trim();
            const hex = value.match(/^#([0-9a-f]{6}|[0-9a-f]{8})$/i);
            if (!hex) return '#ffffff';

            const raw = hex[1];
            const r = parseInt(raw.slice(0, 2), 16);
            const g = parseInt(raw.slice(2, 4), 16);
            const b = parseInt(raw.slice(4, 6), 16);
            const luminance = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
            return luminance > 0.64 ? '#1f2937' : '#ffffff';
        };

        const shouldUseFlagLegend = (chartData) => {
            if (!chartData || !Array.isArray(chartData.datasets)) return false;
            return chartData.datasets.some((dataset) => getCountryFlagUrl(dataset?.label) !== '');
        };

        const renderFlagLegend = (chartData) => {
            const legendBox = root.querySelector('.dashd-html-legend');
            if (!legendBox) return;
            if (!chart || !shouldUseFlagLegend(chartData)) {
                legendBox.innerHTML = '';
                legendBox.style.display = 'none';
                return;
            }

            legendBox.style.display = 'flex';
            legendBox.innerHTML = chartData.datasets.map((dataset, datasetIndex) => {
                const label = String(dataset?.label ?? '');
                const flagUrl = getCountryFlagUrl(label);
                const color = normalizeLegendColor(getLegendItemColor(dataset));
                const textColor = getLegendTextColor(color);
                const hiddenClass = chart.isDatasetVisible(datasetIndex) ? '' : ' is-hidden';
                const marker = flagUrl
                    ? `<span class="dashd-legend-flag" style="display:inline-flex;width:20px;height:20px;border-radius:50%;overflow:hidden;border:0;background:rgba(255,255,255,0.25);flex:0 0 auto;"><img src="${escapeHtml(flagUrl)}" alt="" style="width:100%;height:100%;object-fit:cover;display:block;"></span>`
                    : `<span class="dashd-legend-color" style="display:inline-flex;width:20px;height:20px;border-radius:50%;background:rgba(255,255,255,0.88);box-shadow:inset 0 0 0 2px rgba(255,255,255,0.35);flex:0 0 auto;"></span>`;
                return `<button type="button" class="dashd-html-legend-item${hiddenClass}" data-dataset-index="${datasetIndex}" style="--dashd-legend-bg:${escapeHtml(color)};--dashd-legend-text:${escapeHtml(textColor)};background:${escapeHtml(color)};background-color:${escapeHtml(color)};color:${escapeHtml(textColor)};-webkit-print-color-adjust:exact;print-color-adjust:exact;">${marker}<span style="color:inherit;">${escapeHtml(label)}</span></button>`;
            }).join('');

            legendBox.querySelectorAll('.dashd-html-legend-item').forEach((button) => {
                button.addEventListener('click', () => {
                    const datasetIndex = Number(button.dataset.datasetIndex);
                    if (!Number.isInteger(datasetIndex) || !chart?.data?.datasets?.[datasetIndex]) return;
                    const dataset = chart.data.datasets[datasetIndex];
                    const legendKey = dataset._dashdLegendKey || `${viewMode}|${curCty}|${dataset.label || datasetIndex}`;
                    const shouldShow = !chart.isDatasetVisible(datasetIndex);

                    chart.setDatasetVisibility(datasetIndex, shouldShow);
                    if (shouldShow) hiddenLegendKeys.delete(legendKey);
                    else hiddenLegendKeys.add(legendKey);
                    button.classList.toggle('is-hidden', !shouldShow);
                    chart.update();
                });
            });
        };

        const countryColorMap = new Map();
        const defaultCountryColors = new Map(
            Object.entries(config.defaultCountryColors || {}).map(([name, color]) => [normalizeCountryName(name), color])
        );
        const hashString = (value) => {
            const input = String(value ?? '').toLowerCase().trim();
            let hash = 0;
            for (let i = 0; i < input.length; i++) {
                hash = ((hash << 5) - hash) + input.charCodeAt(i);
                hash |= 0;
            }
            return Math.abs(hash);
        };
        const getCountryColor = (countryName, fallbackIndex = 0) => {
            const palette = Array.isArray(config.colors) ? config.colors : [];
            if (!palette.length) return '#1e87f0';

            const key = String(countryName ?? '').trim();
            const defaultColor = defaultCountryColors.get(normalizeCountryName(key));
            if (config.paletteMode !== 'custom' && defaultColor) return defaultColor;
            if (config.paletteMode === 'custom') {
                const position = preferredCountryOrderMap.get(normalizeCountryName(key));
                if (position !== undefined) {
                    return (palette[position % palette.length] || '#1e87f0').trim();
                }
            }
            if (key === '') {
                return (palette[Math.abs(fallbackIndex) % palette.length] || '#1e87f0').trim();
            }
            if (countryColorMap.has(key)) {
                return countryColorMap.get(key);
            }

            let index = hashString(key) % palette.length;
            if (palette.length > countryColorMap.size) {
                const used = new Set(Array.from(countryColorMap.values()));
                let guard = 0;
                while (used.has((palette[index] || '').trim()) && guard < palette.length) {
                    index = (index + 1) % palette.length;
                    guard++;
                }
            }

            const color = (palette[index] || palette[Math.abs(fallbackIndex) % palette.length] || '#1e87f0').trim();
            countryColorMap.set(key, color);
            return color;
        };

        const BAR_RADIUS_BY_WIDTH_RATIO = 0.4;
        const BAR_RADIUS_MIN = 2;
        const BAR_RADIUS_MAX = 14;
        const GROUPED_CATEGORY_PERCENTAGE = 0.74;
        const GROUPED_BAR_PERCENTAGE = 0.86;

        const getAdaptiveBarRadius = (ctx) => {
            const chart = ctx?.chart;
            const datasetIndex = Number(ctx?.datasetIndex ?? -1);
            const dataIndex = Number(ctx?.dataIndex ?? -1);
            if (!chart || datasetIndex < 0 || dataIndex < 0) {
                return BAR_RADIUS_MIN;
            }

            const meta = chart.getDatasetMeta(datasetIndex);
            const element = meta?.data?.[dataIndex];
            if (!element) {
                return BAR_RADIUS_MIN;
            }

            // Bind radius to the bar width (column thickness), not value length.
            const indexAxis = String(chart?.options?.indexAxis || 'x');
            const explicitWidth = indexAxis === 'y' ? Number(element.height) : Number(element.width);
            const fallbackWidth = Math.min(
                Number.isFinite(Number(element.width)) ? Number(element.width) : Number.POSITIVE_INFINITY,
                Number.isFinite(Number(element.height)) ? Number(element.height) : Number.POSITIVE_INFINITY
            );
            const barWidth = Number.isFinite(explicitWidth) && explicitWidth > 0
                ? explicitWidth
                : (Number.isFinite(fallbackWidth) && fallbackWidth > 0 ? fallbackWidth : 0);

            if (!barWidth) {
                return BAR_RADIUS_MIN;
            }

            const radius = barWidth * BAR_RADIUS_BY_WIDTH_RATIO;
            return Math.max(BAR_RADIUS_MIN, Math.min(BAR_RADIUS_MAX, radius));
        };

        const getFullBarRadius = () => {
            return (ctx) => {
                const value = Number(ctx?.raw ?? 0);
                if (!Number.isFinite(value) || value === 0) {
                    return 0;
                }
                return getAdaptiveBarRadius(ctx);
            };
        };

        const getStackRadiusByEdge = (orientation, sign, edge, radius) => {
            const isVertical = orientation === 'vertical';
            if (isVertical && sign < 0 && edge === 'start') {
                return { topLeft: radius, bottomLeft: 0, topRight: radius, bottomRight: 0 };
            }
            if (isVertical && sign < 0 && edge === 'end') {
                return { topLeft: 0, bottomLeft: radius, topRight: 0, bottomRight: radius };
            }
            if (isVertical && edge === 'start') {
                return { topLeft: 0, bottomLeft: radius, topRight: 0, bottomRight: radius };
            }
            if (isVertical && edge === 'end') {
                return { topLeft: radius, bottomLeft: 0, topRight: radius, bottomRight: 0 };
            }
            if (sign < 0 && edge === 'start') {
                return { topLeft: 0, bottomLeft: 0, topRight: radius, bottomRight: radius };
            }
            if (sign < 0 && edge === 'end') {
                return { topLeft: radius, bottomLeft: radius, topRight: 0, bottomRight: 0 };
            }
            if (edge === 'start') {
                return { topLeft: radius, bottomLeft: radius, topRight: 0, bottomRight: 0 };
            }
            return { topLeft: 0, bottomLeft: 0, topRight: radius, bottomRight: radius };
        };

        const getStackSegmentRadius = (countryIndex, valuesByCountry, countries, orientation = 'horizontal') => {
            return (ctx) => {
                const pointIndex = Number(ctx?.dataIndex ?? -1);
                if (pointIndex < 0) return 0;

                const country = countries[countryIndex];
                const current = Number(valuesByCountry[country]?.[pointIndex] ?? 0);
                if (!Number.isFinite(current) || current === 0) {
                    return 0;
                }
                const currentSign = current < 0 ? -1 : 1;

                let firstVisible = -1;
                let lastVisible = -1;
                for (let i = 0; i < countries.length; i++) {
                    const cName = countries[i];
                    const v = Number(valuesByCountry[cName]?.[pointIndex] ?? 0);
                    if (!Number.isFinite(v) || v === 0 || (v < 0 ? -1 : 1) !== currentSign) continue;
                    if (firstVisible === -1) firstVisible = i;
                    lastVisible = i;
                }

                if (firstVisible === -1) return 0;
                const radius = getAdaptiveBarRadius(ctx);
                if (firstVisible === lastVisible) return radius;
                if (countryIndex === firstVisible) {
                    return getStackRadiusByEdge(orientation, currentSign, 'start', radius);
                }
                if (countryIndex === lastVisible) {
                    return getStackRadiusByEdge(orientation, currentSign, 'end', radius);
                }
                return 0;
            };
        };

        const getConfiguredIndicatorCount = () => {
            const source = (Array.isArray(config.indicatorSpecs) && config.indicatorSpecs.length)
                ? config.indicatorSpecs
                : (Array.isArray(config.indicatorIds) ? config.indicatorIds : []);
            return new Set(source.map((v) => String(v ?? '').trim()).filter(Boolean)).size;
        };

        const isSingleIndicatorYearMode = () => (viewMode === 'bar' && getConfiguredIndicatorCount() === 1);
        const syncWidgetTitle = () => {
            const titleEl = root.querySelector('.dashd-widget-title');
            if (!titleEl) return;

            let title = String(titleEl.dataset.defaultTitle || i18n.analyticsOverview || 'Analytics Overview');
            if (getConfiguredIndicatorCount() === 1) {
                let source = null;
                if (trendData && trendData.indicators) {
                    source = trendData.indicators;
                } else if (rawData && rawData.indicators) {
                    source = rawData.indicators;
                }
                if (source) {
                    const indicatorNames = Object.keys(source).filter(Boolean);
                    if (indicatorNames.length === 1) {
                        title = indicatorNames[0];
                    }
                }
            }

            titleEl.textContent = title;
        };

        const syncDesktopSelectors = () => {
            root.querySelectorAll('.dashd-toggle-view .dashd-selector-label').forEach((el) => {
                el.classList.toggle('active', el.dataset.type === viewMode);
            });
            root.querySelectorAll('.dashd-toggle-scale .dashd-selector-label').forEach((el) => {
                el.classList.toggle('active', el.dataset.scale === scaleMode);
            });
            root.querySelectorAll('.dashd-toggle-orientation .dashd-selector-label').forEach((el) => {
                el.classList.toggle('active', el.dataset.orientation === barOrientation);
            });
            root.querySelectorAll('.dashd-toggle-stacked .dashd-selector-label').forEach((el) => {
                el.classList.toggle('active', String(el.dataset.stacked) === String(barStacked));
            });
        };

        const syncPeriodButtons = () => {
            if (controls.yearButtonsBox) {
                controls.yearButtonsBox.querySelectorAll('button').forEach((btn) => {
                    btn.classList.toggle('active-btn', String(btn.dataset.v) === String(curY));
                });
            }
            if (controls.quarterButtonsBox) {
                controls.quarterButtonsBox.querySelectorAll('button').forEach((btn) => {
                    btn.classList.toggle('active-btn', String(btn.dataset.v) === String(curQ));
                });
            }
        };

        const syncMobileSelectors = () => {
            if (controls.mobileViewSelect) {
                controls.mobileViewSelect.value = viewMode;
            }
            if (controls.mobileScaleSelect) {
                controls.mobileScaleSelect.value = scaleMode;
            }
            if (controls.mobileOrientationSelect) {
                controls.mobileOrientationSelect.value = barOrientation;
            }
            if (controls.mobileStackedSelect) {
                controls.mobileStackedSelect.value = barStacked ? 'true' : 'false';
            }
            if (controls.mobileYearSelect && curY !== null) {
                controls.mobileYearSelect.value = String(curY);
            }
            if (controls.mobileQuarterSelect && curQ !== null) {
                controls.mobileQuarterSelect.value = String(curQ);
            }
        };

        const syncPeriodControlVisibility = () => {
            const hidePeriods = !Boolean(config.showPeriods) || (viewMode === 'line') || isSingleIndicatorYearMode();
            const yearField = controls.mobileFieldYear;
            const quarterField = controls.mobileFieldQuarter;

            if (controls.periodsWrap) {
                controls.periodsWrap.style.display = hidePeriods ? 'none' : 'flex';
            }
            if (yearField) {
                yearField.style.display = hidePeriods ? 'none' : 'flex';
            }
            if (quarterField) {
                quarterField.style.display = hidePeriods ? 'none' : 'flex';
            }
            if (controls.mobileYearSelect) {
                controls.mobileYearSelect.disabled = hidePeriods || controls.mobileYearSelect.options.length === 0;
            }
            if (controls.mobileQuarterSelect) {
                controls.mobileQuarterSelect.disabled = hidePeriods || controls.mobileQuarterSelect.options.length === 0;
            }

            if (controls.desktopViewToggle) {
                controls.desktopViewToggle.style.display = Boolean(config.showViewToggle) ? '' : 'none';
            }
            if (controls.desktopScaleToggle) {
                controls.desktopScaleToggle.style.display = Boolean(config.showScaleToggle) ? '' : 'none';
            }
            if (controls.mobileFieldView) {
                controls.mobileFieldView.style.display = Boolean(config.showViewToggle) ? 'flex' : 'none';
            }
            if (controls.mobileFieldScale) {
                controls.mobileFieldScale.style.display = Boolean(config.showScaleToggle) ? 'flex' : 'none';
            }

            const showBarControls = Boolean(config.showBarControlsUI) && viewMode === 'bar';
            if (controls.desktopOrientationToggle) {
                controls.desktopOrientationToggle.style.display = showBarControls ? '' : 'none';
            }
            if (controls.desktopStackedToggle) {
                controls.desktopStackedToggle.style.display = showBarControls ? '' : 'none';
            }
            if (controls.mobileFieldOrientation) {
                controls.mobileFieldOrientation.style.display = showBarControls ? 'flex' : 'none';
            }
            if (controls.mobileFieldStacked) {
                controls.mobileFieldStacked.style.display = showBarControls ? 'flex' : 'none';
            }

            const showDesktopControls = Boolean(config.showViewToggle) || Boolean(config.showScaleToggle) || showBarControls;
            const desktopControlsWrap = controls.desktopViewToggle ? controls.desktopViewToggle.parentNode : null;
            if (desktopControlsWrap) {
                desktopControlsWrap.style.display = showDesktopControls ? 'flex' : 'none';
            }

            const showMobileControls = Boolean(config.showViewToggle) || Boolean(config.showScaleToggle) || Boolean(config.showPeriods) || showBarControls;
            if (controls.mobileControlsWrap) {
                controls.mobileControlsWrap.style.display = showMobileControls ? '' : 'none';
            }
        };

        const axisDict = { en: { k: 'Thousands', m: 'Millions', b: 'Billions' }, uk: { k: 'Тисячі', m: 'Мільйони', b: 'Мільярди' }, ru: { k: 'Тысячи', m: 'Миллионы', b: 'Миллиарды' }, hy: { k: 'Հազարներ', m: 'Միլիոններ', b: 'Միլիարդներ' }, ro: { k: 'Mii', m: 'Milioane', b: 'Miliarde' }, ka: { k: 'ათასები', m: 'მილიონები', b: 'მილიარდები' } };

        const wrapAxisLabel = (rawValue) => {
            const text = String(rawValue ?? '').replace(/\s+/g, ' ').trim();
            if (!text) return '';

            const isMobile = window.matchMedia('(max-width: 640px) and (orientation: portrait)').matches;
            const maxCharsPerLine = isMobile ? 16 : 28;
            const maxLines = 3;

            const words = text.split(' ');
            const lines = [];
            let current = '';

            for (let i = 0; i < words.length; i++) {
                const word = words[i];
                const candidate = current ? `${current} ${word}` : word;
                if (candidate.length <= maxCharsPerLine) {
                    current = candidate;
                    continue;
                }

                if (current) {
                    lines.push(current);
                    current = '';
                }

                if (word.length <= maxCharsPerLine) {
                    current = word;
                } else {
                    // Hard-wrap single oversized token.
                    let rest = word;
                    while (rest.length > maxCharsPerLine) {
                        lines.push(rest.slice(0, maxCharsPerLine - 1) + '…');
                        rest = rest.slice(maxCharsPerLine - 1);
                        if (lines.length >= maxLines) break;
                    }
                    if (lines.length >= maxLines) break;
                    current = rest;
                }

                if (lines.length >= maxLines) break;
            }

            if (current && lines.length < maxLines) {
                lines.push(current);
            }

            if (lines.length === 1) {
                return lines[0];
            }

            if (lines.length > maxLines) {
                return lines.slice(0, maxLines);
            }

            return lines;
        };

        const syncUpdateDate = () => {
            const data = (viewMode === 'line' || isSingleIndicatorYearMode()) ? trendData : rawData;
            const label = root.querySelector('.dashd-last-sync-time');
            if (!label || !data) return;
            const date = curCty === i18n.allCountries || !data.last_updated_by_country
                ? data.last_sync
                : data.last_updated_by_country[curCty];
            label.innerText = `${i18n.lastUpdated} ${date || '--'}`;
        };

        const loadData = async () => {
            if (destroyed || !root.isConnected) return;
            const requestId = ++loadSequence;
            showLoader();
            hideError();
            syncPeriodControlVisibility();

            let url = `${config.ajax}?action=get_dashd_modern_data&key=${config.key}&lang=${config.lang}`;
            if (config.sourcePreviewNonce) url += `&source_preview_nonce=${encodeURIComponent(config.sourcePreviewNonce)}`;
            if (config.lastUpdateFormat) url += `&last_update_format=${encodeURIComponent(config.lastUpdateFormat)}`;
            if (config.lastUpdateMonthCase !== 'inherit') url += `&last_update_month_case=${encodeURIComponent(config.lastUpdateMonthCase)}`;
            if (Array.isArray(config.indicatorSpecs) && config.indicatorSpecs.length) {
                url += `&indicators=${encodeURIComponent(config.indicatorSpecs.join(','))}`;
            } else if (Array.isArray(config.indicatorIds) && config.indicatorIds.length) {
                url += `&indicators=${encodeURIComponent(config.indicatorIds.join(','))}`;
            }
            url = appendPeriodRangeParams(url);
            if (viewMode === 'line' || isSingleIndicatorYearMode()) {
                url += '&all=true';
            } else {
                if (curY && curQ) url += `&year=${curY}&q=${curQ}`;
            }

            try {
                const json = await requestJson(url);
                if (requestId !== loadSequence || !root.isConnected) return;

                if (json.success) {
                    if (json.data && Array.isArray(json.data.countries)) {
                        json.data.countries = sortCountriesByPreference(json.data.countries);
                    }
                    const displayData = filterNegativeValues(json.data);
                    if (viewMode === 'line' || isSingleIndicatorYearMode()) trendData = displayData; else rawData = displayData;
                    if (json.data.year) curY = json.data.year;
                    if (json.data.quarter) curQ = json.data.quarter;
                    syncPeriodButtons();
                    syncMobileSelectors();
                    render();
                } else {
                    console.error("DashD API Error:", json);
                    showError(new Error(json && json.data && json.data.msg ? json.data.msg : i18n.errorServer), loadData);
                }
            } catch (error) {
                if (requestId !== loadSequence || !root.isConnected) return;
                console.error("DashD Network/Parse Error in loadData:", error);
                showError(error, loadData);
            }
        };

        const scheduleLoadData = () => {
            if (destroyed) return;
            ++loadSequence;
            rawData = null;
            if (loadTimer) cancelWidgetTimeout(loadTimer);
            loadTimer = widgetTimeout(() => { loadTimer = null; loadData(); }, 180);
        };

        const showAvailableView = () => {
            if ((viewMode === 'line' || isSingleIndicatorYearMode()) ? trendData : rawData) {
                ++loadSequence;
                if (loadTimer) { cancelWidgetTimeout(loadTimer); loadTimer = null; }
                hideLoader();
                hideError();
                render();
            } else {
                scheduleLoadData();
            }
        };

<?php require __DIR__ . '/widget-chart.php'; ?>        const render = () => {
            syncDesktopSelectors();
            syncPeriodControlVisibility();
            syncMobileSelectors();
            syncWidgetTitle();
            syncUpdateDate();
            const cBox = root.querySelector('.dashd-country-btns'); let cList = [];
            if ((viewMode === 'line' || isSingleIndicatorYearMode()) && trendData && trendData.countries) {
                cList = trendData.countries;
            } else if (viewMode !== 'line' && rawData && rawData.countries) {
                cList = rawData.countries;
            }
            if (cBox && cList.length > 0) {
                if (curCty !== i18n.allCountries && !cList.includes(curCty)) {
                    curCty = i18n.allCountries;
                }
                cBox.style.display = 'flex';
                const frag = document.createDocumentFragment();
                const allCountriesList = [i18n.allCountries].concat(cList);
                allCountriesList.forEach((countryLabel) => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'dashd-ui-btn dashd-country-btn' + (curCty === countryLabel ? ' active-btn' : '');
                    btn.dataset.country = countryLabel;
                    btn.textContent = countryLabel;
                    btn.onclick = () => {
                        curCty = btn.dataset.country || i18n.allCountries;
                        cBox.querySelectorAll('button').forEach(x => x.classList.remove('active-btn'));
                        btn.classList.add('active-btn');
                        syncUpdateDate();
                        renderChart();
                        renderTable();
                    };
                    frag.appendChild(btn);
                });
                cBox.innerHTML = '';
                cBox.appendChild(frag);
            } else if (cBox) { cBox.style.display = 'none'; }
            renderChart(); renderTable();
        };

        const bindEvents = () => {
            root.querySelectorAll('.dashd-toggle-view .dashd-selector-label').forEach((el) => {
                el.onclick = function() {
                    const nextMode = String(this.dataset.type || '');
                    if (!nextMode || nextMode === viewMode) return;
                    viewMode = nextMode;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    showAvailableView();
                };
            });
            root.querySelectorAll('.dashd-toggle-scale .dashd-selector-label').forEach((el) => {
                el.onclick = function() {
                    const nextScale = String(this.dataset.scale || '');
                    if (!nextScale || nextScale === scaleMode) return;
                    scaleMode = nextScale;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            });
            root.querySelectorAll('.dashd-toggle-orientation .dashd-selector-label').forEach((el) => {
                el.onclick = function() {
                    const nextOrientation = String(this.dataset.orientation || '');
                    if (!nextOrientation || nextOrientation === barOrientation) return;
                    barOrientation = nextOrientation === 'vertical' ? 'vertical' : 'horizontal';
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            });
            root.querySelectorAll('.dashd-toggle-stacked .dashd-selector-label').forEach((el) => {
                el.onclick = function() {
                    const next = String(this.dataset.stacked || '');
                    const nextStacked = (next === 'true');
                    if (nextStacked === barStacked) return;
                    barStacked = nextStacked;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            });

            if (controls.mobileViewSelect) {
                controls.mobileViewSelect.onchange = function() {
                    const nextMode = String(this.value || '');
                    if (!nextMode || nextMode === viewMode) return;
                    viewMode = nextMode;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    showAvailableView();
                };
            }
            if (controls.mobileScaleSelect) {
                controls.mobileScaleSelect.onchange = function() {
                    const nextScale = String(this.value || '');
                    if (!nextScale || nextScale === scaleMode) return;
                    scaleMode = nextScale;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            }
            if (controls.mobileOrientationSelect) {
                controls.mobileOrientationSelect.onchange = function() {
                    const next = String(this.value || '');
                    const nextOrientation = next === 'vertical' ? 'vertical' : 'horizontal';
                    if (nextOrientation === barOrientation) return;
                    barOrientation = nextOrientation;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            }
            if (controls.mobileStackedSelect) {
                controls.mobileStackedSelect.onchange = function() {
                    const nextStacked = String(this.value || '') === 'true';
                    if (nextStacked === barStacked) return;
                    barStacked = nextStacked;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            }
            if (controls.mobileYearSelect) {
                controls.mobileYearSelect.onchange = function() {
                    const nextYear = String(this.value || '');
                    if (!nextYear || nextYear === String(curY)) return;
                    curY = nextYear;
                    ensureValidQuarterForYear();
                    renderQuarterControlsForCurrentYear();
                    syncPeriodButtons();
                    syncMobileSelectors();
                    scheduleLoadData();
                };
            }
            if (controls.mobileQuarterSelect) {
                controls.mobileQuarterSelect.onchange = function() {
                    const nextQuarter = String(this.value || '');
                    if (!nextQuarter || nextQuarter === String(curQ)) return;
                    const allowed = getAvailableQuartersForYear(curY);
                    if (!allowed.includes(nextQuarter)) {
                        ensureValidQuarterForYear();
                        renderQuarterControlsForCurrentYear();
                        syncPeriodButtons();
                        syncMobileSelectors();
                        return;
                    }
                    curQ = nextQuarter;
                    syncPeriodButtons();
                    syncMobileSelectors();
                    scheduleLoadData();
                };
            }

            const toggleBtn = document.getElementById('toggle-<?php echo esc_js($uid); ?>');
            if (toggleBtn) {
                toggleBtn.onclick = function() {
                    const tb = document.getElementById('tb-<?php echo esc_js($uid); ?>'); const ham = this.querySelector('.dashd-hamburger');
                    if (tb.style.display === 'none') { tb.style.display = 'block'; ham.classList.add('open'); } else { tb.style.display = 'none'; ham.classList.remove('open'); }
                };
            }

            const isGated = Boolean(config.isGated);
            let pendingAction = null;
            const modal = document.getElementById('gated-modal-<?php echo esc_js($uid); ?>');
            const errorDiv = document.getElementById('gated-error-<?php echo esc_js($uid); ?>');
            const emailInput = document.getElementById('gated-email-<?php echo esc_js($uid); ?>');
            const hpInput = document.getElementById('gated-hp-<?php echo esc_js($uid); ?>');
            const submitBtn = document.getElementById('gated-submit-<?php echo esc_js($uid); ?>');

            const execCsv = () => {
                let csv = []; const rows = root.querySelectorAll('.dashd-table tr'); let headerRow = [];
                if (!rows.length || !rows[0]) {
                    console.warn('DashD: CSV export aborted, table is empty.');
                    return;
                }
                const headers = rows[0].querySelectorAll('th');
                if (!headers.length) {
                    console.warn('DashD: CSV export aborted, no headers found.');
                    return;
                }

                const sanitizeCsvCell = (value) => {
                    const raw = String(value ?? '').replace(/\u0000/g, '');
                    const trimmed = raw.trimStart();
                    if (!trimmed) return raw;

                    const normalizedNumeric = trimmed.replace(',', '.');
                    const isNumericCell = /^-?\d+(\.\d+)?$/.test(normalizedNumeric);
                    if (isNumericCell) return raw;

                    if (/^[=+@]/.test(trimmed) || /^[\t\r\n]/.test(trimmed) || /^-/.test(trimmed)) {
                        return `'${raw}`;
                    }

                    return raw;
                };

                for (let j = 0; j < headers.length; j++) {
                    const cell = sanitizeCsvCell(headers[j].innerText.trim()).replace(/"/g, '""');
                    headerRow.push('"' + cell + '"');
                }
                csv.push(headerRow.join(','));

                for (let i = 1; i < rows.length; i++) {
                    let row = [], cols = rows[i].querySelectorAll('td');
                    for (let j = 0; j < cols.length; j++) {
                        let textDiv = cols[j].querySelector('div');
                        let data = textDiv ? textDiv.innerText : cols[j].innerText;
                        if (j > 0) data = data.replace(/\s/g, '');
                        data = sanitizeCsvCell(data).replace(/"/g, '""');
                        row.push('"' + data + '"');
                    }
                    csv.push(row.join(','));
                }
                const blob = new Blob(["\uFEFF" + csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
                const objectUrl = URL.createObjectURL(blob);
                const link = document.createElement('a');
                link.href = objectUrl;
                link.download = `analytics_export_${new Date().toISOString().slice(0,10)}.csv`;
                link.click();
                setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
            };

            const safeStorageGet = (storageKey) => {
                try { return window.localStorage ? window.localStorage.getItem(storageKey) : null; } catch (e) { return null; }
            };
            const safeStorageSet = (storageKey, storageVal) => {
                try { if (window.localStorage) window.localStorage.setItem(storageKey, storageVal); } catch (e) {}
            };

<?php require __DIR__ . '/widget-pdf.php'; ?>            const handleExport = (action, btn) => {
                if (!isGated || safeStorageGet('dashd_unlocked')) {
                    action === 'csv' ? execCsv() : execPdf(btn);
                } else {
                    pendingAction = action; modal.classList.add('active'); errorDiv.style.display = 'none';
                }
            };

            if (isGated && modal) {
                modal.querySelector('.dashd-modal-close').onclick = () => modal.classList.remove('active');

                submitBtn.onclick = async () => {
                    const em = emailInput.value.trim(); const hp = hpInput.value.trim();
                    if (!em || !em.includes('@')) { errorDiv.innerText = i18n.invalidEmail; errorDiv.style.display = 'block'; return; }

                    submitBtn.innerHTML = `<span class="dashicons dashicons-update" style="animation: spin 1s linear infinite;"></span> ${escapeHtml(i18n.verifying)}`;
                    submitBtn.style.opacity = '0.7'; submitBtn.style.pointerEvents = 'none'; errorDiv.style.display = 'none';

                    const fd = new FormData(); fd.append('action', 'dashd_capture_lead'); fd.append('email', em); fd.append('hp', hp); fd.append('type', pendingAction); fd.append('source', config.key); fd.append('nonce', config.leadNonce || '');

                    try {
                        const res = await fetch(config.ajax, { method: 'POST', body: fd }); const data = await res.json();
                        if (data && data.success) {
                            safeStorageSet('dashd_unlocked', '1'); modal.classList.remove('active');
                            pendingAction === 'csv' ? execCsv() : execPdf(root.querySelector('.dashd-export-pdf'));
                        } else {
                            errorDiv.innerText = (data && data.data && data.data.msg) ? data.data.msg : i18n.errorGeneral; errorDiv.style.display = 'block';
                        }
                    } catch(e) {
                        errorDiv.innerText = i18n.errorServer; errorDiv.style.display = 'block';
                    }

                    submitBtn.textContent = i18n.unlockAndDownload; submitBtn.style.opacity = '1'; submitBtn.style.pointerEvents = 'auto';
                };
            }

            const csvBtn = root.querySelector('.dashd-export-csv'); if(csvBtn) csvBtn.onclick = () => handleExport('csv', csvBtn);
            const pdfBtn = root.querySelector('.dashd-export-pdf'); if(pdfBtn) pdfBtn.onclick = () => handleExport('pdf', pdfBtn);
        };

        const isDarkChartTheme = () => document.documentElement.classList.contains('wp-dark-mode-active')
            || !!document.body?.classList.contains('wp-dark-mode-active');
        let chartThemeDark = isDarkChartTheme();

            const observer = new MutationObserver((mutations) => {
                if (destroyed || !root.isConnected) return;
                if (!mutations.some(mutation => mutation.attributeName === 'class')) return;
                const dark = isDarkChartTheme();
                if (dark === chartThemeDark) return;
                chartThemeDark = dark;
                if (chart) renderChart();
            });

            const init = async () => {
                showLoader();
                const bodyEl = document.body;
                chartThemeDark = isDarkChartTheme();

                observer.disconnect();
                observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
                if (bodyEl) {
                    observer.observe(bodyEl, { attributes: true, attributeFilter: ['class'] });
                }

                let attempts = 0;
                while (typeof Chart === 'undefined' && attempts < 20) { await new Promise(r => setTimeout(r, 100)); attempts++; }
                if (destroyed || !root.isConnected) return;
                if (typeof Chart === 'undefined') {
                    console.error('DashD: Chart.js is not available. Widget initialization aborted.');
                    showError(new Error(i18n.errorServer), runInit);
                    return;
                }

                if (!eventsBound) {
                    bindEvents();
                    eventsBound = true;
                }

                try {
                    let periodsUrl = `${config.ajax}?action=get_dashd_periods_split&key=${config.key}`;
                    if (config.sourcePreviewNonce) periodsUrl += `&source_preview_nonce=${encodeURIComponent(config.sourcePreviewNonce)}`;
                    if (Array.isArray(config.indicatorSpecs) && config.indicatorSpecs.length) {
                        periodsUrl += `&indicators=${encodeURIComponent(config.indicatorSpecs.join(','))}`;
                    } else if (Array.isArray(config.indicatorIds) && config.indicatorIds.length) {
                        periodsUrl += `&indicators=${encodeURIComponent(config.indicatorIds.join(','))}`;
                    }
                    periodsUrl = appendPeriodRangeParams(periodsUrl);
                    const pJson = await requestJson(periodsUrl);
                    if (destroyed || !root.isConnected) return;

                    if (pJson.success && pJson.data.years.length) {
                        periodYears = pJson.data.years
                            .slice()
                            .sort((a, b) => Number(b) - Number(a))
                            .map((v) => String(v));
                        periodQuarters = Array.isArray(pJson.data.quarters) && pJson.data.quarters.length
                            ? pJson.data.quarters
                                .slice()
                                .map((v) => String(v || '').toUpperCase())
                                .filter((v) => ['Q1', 'Q2', 'Q3', 'Q4'].includes(v))
                                .sort((a, b) => b.localeCompare(a))
                            : ['Q4', 'Q3', 'Q2', 'Q1'];
                        if (!periodQuarters.length) {
                            periodQuarters = ['Q4', 'Q3', 'Q2', 'Q1'];
                        }

                        const mapFromApi = (pJson.data.year_quarters && typeof pJson.data.year_quarters === 'object')
                            ? pJson.data.year_quarters
                            : {};
                        periodYearQuarterMap = {};
                        periodYears.forEach((year) => {
                            const fromMap = Array.isArray(mapFromApi[year])
                                ? mapFromApi[year].map((v) => String(v || '').toUpperCase())
                                : [];
                            const normalized = periodQuarters.filter((q) => fromMap.includes(q));
                            periodYearQuarterMap[year] = normalized.length ? normalized : periodQuarters.slice();
                        });

                        const latestFromApi = pJson.data.latest && typeof pJson.data.latest === 'object'
                            ? pJson.data.latest
                            : {};
                        const latestYear = String(latestFromApi.year || '');
                        const latestQuarter = String(latestFromApi.quarter || '').toUpperCase();
                        curY = periodYears.includes(latestYear) ? latestYear : (periodYears[0] || null);
                        const availableForCurrent = getAvailableQuartersForYear(curY);
                        curQ = availableForCurrent.includes(latestQuarter)
                            ? latestQuarter
                            : (availableForCurrent[0] || periodQuarters[0] || null);
                        ensureValidQuarterForYear();

                        const yBox = controls.yearButtonsBox;
                        const qBox = controls.quarterButtonsBox;
                        if (yBox && qBox) {
                            yBox.innerHTML = periodYears.map((y) => `<button class="dashd-ui-btn ${String(y)===String(curY)?'active-btn':''}" data-v="${escapeHtml(y)}">${escapeHtml(y)}</button>`).join('');
                            renderQuarterControlsForCurrentYear();

                            yBox.querySelectorAll('button').forEach((b) => {
                                b.onclick = () => {
                                    curY = String(b.dataset.v || '');
                                    if (!curY) return;
                                    ensureValidQuarterForYear();
                                    renderQuarterControlsForCurrentYear();
                                    syncPeriodButtons();
                                    syncMobileSelectors();
                                    scheduleLoadData();
                                };
                            });
                        }

                        if (controls.mobileYearSelect) {
                            controls.mobileYearSelect.innerHTML = periodYears.map((y) => `<option value="${escapeHtml(y)}">${escapeHtml(y)}</option>`).join('');
                        }
                        renderQuarterControlsForCurrentYear();
                        syncPeriodButtons();
                        syncMobileSelectors();
                        syncPeriodControlVisibility();
                        await loadData();
                    } else {
                        console.warn("DashD: No periods found or API returned success:false");
                        showError(new Error(i18n.noPeriods), runInit);
                    }
                } catch (error) {
                    if (destroyed || !root.isConnected) return;
                    console.error("DashD Network/Parse Error in init:", error);
                    showError(error, runInit);
                }
            };

            const runInit = () => {
                if (destroyed || !root.isConnected) return;
                if (initPromise) return initPromise;
                initPromise = init().catch((error) => {
                    if (destroyed || !root.isConnected) return;
                    console.error('DashD Unexpected init error:', error);
                    showError(error, runInit);
                }).finally(() => { initPromise = null; });
                return initPromise;
            };

            const dispose = () => {
                if (destroyed) return;
                destroyed = true;
                ++loadSequence;
                observer.disconnect();
                widgetTimers.forEach(timer => clearTimeout(timer));
                widgetTimers.clear();
                root.removeEventListener('dashd-reinit', runInit);
                if (chart) { chart.destroy(); chart = null; }
                sparklines.forEach(item => item.destroy());
                sparklines = [];
                lifecycle.unregister(root);
                delete root.dataset.dashdInited;
            };
            lifecycle.register(root, dispose, startWidget);
            root.addEventListener('dashd-reinit', runInit);
            runInit();

            return true;
        };

        if (!startWidget()) {
            document.addEventListener('DOMContentLoaded', startWidget, { once: true });
            window.addEventListener('load', startWidget, { once: true });
        }
    })();
