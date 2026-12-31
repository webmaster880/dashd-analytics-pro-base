(function () {
    'use strict';

    if (window.DashDWidgetRuntime) {
        return;
    }

    const DATA_QUALITY_WARNING_COLOR = '#f97316';
    const BAR_RADIUS_BY_WIDTH_RATIO = 0.4;
    const BAR_RADIUS_MIN = 2;
    const BAR_RADIUS_MAX = 14;
    const GROUPED_CATEGORY_PERCENTAGE = 0.74;
    const GROUPED_BAR_PERCENTAGE = 0.86;
    const AXIS_DICT = {
        en: { k: 'Thousands', m: 'Millions', b: 'Billions' },
        uk: { k: 'Тисячі', m: 'Мільйони', b: 'Мільярди' },
        hy: { k: 'Հազարներ', m: 'Միլիոններ', b: 'Միլիարդներ' },
        ro: { k: 'Mii', m: 'Milioane', b: 'Miliarde' },
        ka: { k: 'ათასები', m: 'მილიონები', b: 'მილიარდები' },
    };
    const SPINNER_SVG = '<svg class="dashd-icon-svg dashd-icon-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M21 12a9 9 0 1 1-6.22-8.56"/></svg>';

    // --- Pure shared helpers ---

    const escapeHtml = (value) => String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

    const normalizeCountryName = (value) => String(value ?? '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();

    const hashString = (value) => {
        const input = String(value ?? '').toLowerCase().trim();
        let hash = 0;
        for (let i = 0; i < input.length; i++) {
            hash = ((hash << 5) - hash) + input.charCodeAt(i);
            hash |= 0;
        }
        return Math.abs(hash);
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

    const getLegendItemColor = (dataset) => {
        if (dataset && typeof dataset._dashdLegendColor === 'string' && dataset._dashdLegendColor !== '') {
            return dataset._dashdLegendColor;
        }
        const bg = dataset ? dataset.backgroundColor : '';
        if (Array.isArray(bg)) {
            return String(bg.find(Boolean) || '#94a3b8');
        }
        const border = dataset && typeof dataset.borderColor === 'string' ? dataset.borderColor : '';
        return String(bg || border || '#94a3b8');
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

    const safeStorageGet = (key) => {
        try { return window.localStorage ? window.localStorage.getItem(key) : null; } catch (e) { return null; }
    };

    const safeStorageSet = (key, val) => {
        try { if (window.localStorage) window.localStorage.setItem(key, val); } catch (e) {}
    };

    const isNegativeContextValue = (context) => {
        const raw = Number(context && context.raw !== undefined ? context.raw : 0);
        if (Number.isFinite(raw)) return raw < 0;
        const parsed = context && context.parsed;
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
            try { return color(context); } catch (e) { return fallback; }
        }
        if (Array.isArray(color)) {
            const idx = Number(context && context.dataIndex !== undefined ? context.dataIndex : 0);
            return color[Math.abs(idx) % color.length] || fallback;
        }
        return color || fallback;
    };

    const getAdaptiveBarRadius = (ctx) => {
        const chart = ctx && ctx.chart;
        const datasetIndex = Number(ctx && ctx.datasetIndex !== undefined ? ctx.datasetIndex : -1);
        const dataIndex = Number(ctx && ctx.dataIndex !== undefined ? ctx.dataIndex : -1);
        if (!chart || datasetIndex < 0 || dataIndex < 0) return BAR_RADIUS_MIN;

        const meta = chart.getDatasetMeta(datasetIndex);
        const element = meta && meta.data ? meta.data[dataIndex] : null;
        if (!element) return BAR_RADIUS_MIN;

        const indexAxis = String((chart.options && chart.options.indexAxis) || 'x');
        const explicitWidth = indexAxis === 'y' ? Number(element.height) : Number(element.width);
        const fallbackWidth = Math.min(
            Number.isFinite(Number(element.width)) ? Number(element.width) : Number.POSITIVE_INFINITY,
            Number.isFinite(Number(element.height)) ? Number(element.height) : Number.POSITIVE_INFINITY
        );
        const barWidth = Number.isFinite(explicitWidth) && explicitWidth > 0
            ? explicitWidth
            : (Number.isFinite(fallbackWidth) && fallbackWidth > 0 ? fallbackWidth : 0);

        if (!barWidth) return BAR_RADIUS_MIN;
        return Math.max(BAR_RADIUS_MIN, Math.min(BAR_RADIUS_MAX, barWidth * BAR_RADIUS_BY_WIDTH_RATIO));
    };

    const getFullBarRadius = () => (ctx) => {
        const value = Number(ctx && ctx.raw !== undefined ? ctx.raw : 0);
        if (!Number.isFinite(value) || value === 0) return 0;
        return getAdaptiveBarRadius(ctx);
    };

    const getStackRadiusByEdge = (orientation, sign, edge, radius) => {
        const isVertical = orientation === 'vertical';
        if (isVertical && sign < 0 && edge === 'start') return { topLeft: radius, bottomLeft: 0, topRight: radius, bottomRight: 0 };
        if (isVertical && sign < 0 && edge === 'end') return { topLeft: 0, bottomLeft: radius, topRight: 0, bottomRight: radius };
        if (isVertical && edge === 'start') return { topLeft: 0, bottomLeft: radius, topRight: 0, bottomRight: radius };
        if (isVertical && edge === 'end') return { topLeft: radius, bottomLeft: 0, topRight: radius, bottomRight: 0 };
        if (sign < 0 && edge === 'start') return { topLeft: 0, bottomLeft: 0, topRight: radius, bottomRight: radius };
        if (sign < 0 && edge === 'end') return { topLeft: radius, bottomLeft: radius, topRight: 0, bottomRight: 0 };
        if (edge === 'start') return { topLeft: radius, bottomLeft: radius, topRight: 0, bottomRight: 0 };
        return { topLeft: 0, bottomLeft: 0, topRight: radius, bottomRight: radius };
    };

    const getStackSegmentRadius = (countryIndex, valuesByCountry, countries, orientation = 'horizontal') => (ctx) => {
        const pointIndex = Number(ctx && ctx.dataIndex !== undefined ? ctx.dataIndex : -1);
        if (pointIndex < 0) return 0;

        const country = countries[countryIndex];
        const current = Number((valuesByCountry[country] && valuesByCountry[country][pointIndex]) ?? 0);
        if (!Number.isFinite(current) || current === 0) return 0;
        const currentSign = current < 0 ? -1 : 1;

        let firstVisible = -1;
        let lastVisible = -1;
        for (let i = 0; i < countries.length; i++) {
            const v = Number((valuesByCountry[countries[i]] && valuesByCountry[countries[i]][pointIndex]) ?? 0);
            if (!Number.isFinite(v) || v === 0 || (v < 0 ? -1 : 1) !== currentSign) continue;
            if (firstVisible === -1) firstVisible = i;
            lastVisible = i;
        }

        if (firstVisible === -1) return 0;
        const radius = getAdaptiveBarRadius(ctx);
        if (firstVisible === lastVisible) return radius;
        if (countryIndex === firstVisible) return getStackRadiusByEdge(orientation, currentSign, 'start', radius);
        if (countryIndex === lastVisible) return getStackRadiusByEdge(orientation, currentSign, 'end', radius);
        return 0;
    };

    const wrapAxisLabel = (rawValue) => {
        const text = String(rawValue ?? '').replace(/\s+/g, ' ').trim();
        if (!text) return '';

        const isMobile = window.matchMedia('(max-width: 640px)').matches;
        const maxChars = isMobile ? 16 : 28;
        const maxLines = 3;
        const words = text.split(' ');
        const lines = [];
        let current = '';

        for (let i = 0; i < words.length; i++) {
            const word = words[i];
            const candidate = current ? `${current} ${word}` : word;
            if (candidate.length <= maxChars) {
                current = candidate;
                continue;
            }
            if (current) {
                lines.push(current);
                current = '';
            }
            if (word.length <= maxChars) {
                current = word;
            } else {
                let rest = word;
                while (rest.length > maxChars && lines.length < maxLines) {
                    lines.push(rest.slice(0, maxChars - 1) + '…');
                    rest = rest.slice(maxChars - 1);
                }
                if (lines.length >= maxLines) break;
                current = rest;
            }
            if (lines.length >= maxLines) break;
        }

        if (current && lines.length < maxLines) lines.push(current);
        return lines.length === 1 ? lines[0] : lines.slice(0, maxLines);
    };

    const sanitizeCsvCell = (value) => {
        const raw = String(value ?? '').replace(/\u0000/g, '');
        const trimmed = raw.trimStart();
        if (!trimmed) return raw;

        // Treat plain numbers, European decimals, and Anglo thousands (e.g. "-1,234.56") as safe numbers.
        const compact = trimmed.replace(/[\s\u00A0\u202F]/g, '');
        const isNumericCell = /^-?(?:\d+(?:[.,]\d+)?|\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d{1,3}(?:\.\d{3})+(?:,\d+)?)$/.test(compact);
        if (isNumericCell) return raw;

        if (/^[=+@-]/.test(trimmed) || /^[\t\r\n]/.test(trimmed)) {
            return `'${raw}`;
        }
        return raw;
    };

    // --- Lazy script loader (shared across all widgets for on-demand PDF libraries) ---

    const scriptPromises = new Map();
    const loadScriptOnce = (url) => {
        const src = String(url || '').trim();
        if (!src) return Promise.reject(new Error('Missing script URL'));
        if (scriptPromises.has(src)) return scriptPromises.get(src);

        const promise = new Promise((resolve, reject) => {
            const existing = document.querySelector(`script[src="${src.replace(/"/g, '\\"')}"]`);
            if (existing && existing.dataset.dashdLoaded === '1') {
                resolve();
                return;
            }
            const script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.onload = () => {
                script.dataset.dashdLoaded = '1';
                resolve();
            };
            script.onerror = () => {
                scriptPromises.delete(src);
                reject(new Error(`Failed to load script: ${src}`));
            };
            document.head.appendChild(script);
        });
        scriptPromises.set(src, promise);
        return promise;
    };

    const ensurePdfLibraries = async (pdfScripts) => {
        const scripts = pdfScripts && typeof pdfScripts === 'object' ? pdfScripts : {};
        const tasks = [];
        if (!window.jspdf || typeof window.jspdf.jsPDF !== 'function') {
            if (scripts.jspdf) tasks.push(loadScriptOnce(scripts.jspdf));
        }
        if (!window.DashDPdfReport) {
            if (scripts.report) tasks.push(loadScriptOnce(scripts.report));
        }
        if (tasks.length) {
            await Promise.all(tasks);
        }
        return Boolean(window.jspdf && typeof window.jspdf.jsPDF === 'function' && window.DashDPdfReport);
    };

    // --- Shared WP Dark Mode observer (one observer for the entire page) ---

    const isDarkChartTheme = () => document.documentElement.classList.contains('wp-dark-mode-active')
        || Boolean(document.body && document.body.classList.contains('wp-dark-mode-active'));

    const themeListeners = new Set();
    let currentDarkState = isDarkChartTheme();
    let themeObserverStarted = false;

    const ensureThemeObserver = () => {
        if (themeObserverStarted) return;
        themeObserverStarted = true;
        const notify = () => {
            const dark = isDarkChartTheme();
            if (dark === currentDarkState) return;
            currentDarkState = dark;
            themeListeners.forEach((cb) => {
                try { cb(dark); } catch (e) {}
            });
        };
        const obs = new MutationObserver((mutations) => {
            if (mutations.some((m) => m.attributeName === 'class')) notify();
        });
        obs.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        if (document.body) {
            obs.observe(document.body, { attributes: true, attributeFilter: ['class'] });
        } else {
            document.addEventListener('DOMContentLoaded', () => {
                if (document.body) obs.observe(document.body, { attributes: true, attributeFilter: ['class'] });
                notify();
            }, { once: true });
        }
    };

    // --- Shared mount / unmount lifecycle ---

    const instances = new Map();
    const lifecycle = window.DashDWidgetLifecycle || (() => {
        const obs = new MutationObserver((mutations) => {
            if (mutations.some((m) => m.removedNodes.length)) {
                for (const [element, dispose] of instances) {
                    if (!element.isConnected) dispose();
                }
            }
            for (const mutation of mutations) {
                for (const node of mutation.addedNodes) {
                    if (node.nodeType !== 1) continue;
                    if (node.matches('.dashd-widget-container[data-dashd-config]')) {
                        mountWidget(node);
                    }
                    const nested = node.querySelectorAll('.dashd-widget-container[data-dashd-config]');
                    nested.forEach((el) => mountWidget(el));
                }
            }
        });
        obs.observe(document.documentElement, { childList: true, subtree: true });
        return {
            register: (element, dispose) => instances.set(element, dispose),
            unregister: (element) => instances.delete(element),
        };
    })();
    window.DashDWidgetLifecycle = lifecycle;

    // --- Widget instance ---

    const mountWidget = (root) => {
        if (!root || !root.isConnected) return false;
        if (root.dataset.dashdInited === '1') return true;

        let config = null;
        try {
            config = JSON.parse(root.dataset.dashdConfig || '');
        } catch (e) {
            return false;
        }
        if (!config || typeof config !== 'object') return false;

        root.dataset.dashdInited = '1';
        ensureThemeObserver();

        const i18n = Object.assign({
            allCountries: 'All Countries',
            analyticsOverview: 'Analytics Overview',
            indicator: 'Indicator',
            trend: 'Trend',
            total: 'Total',
            lastUpdated: 'Last updated:',
            wait: 'Wait...',
            verifying: 'Verifying...',
            unlockAndDownload: 'Unlock & Download',
            invalidEmail: 'Please enter a valid email address.',
            pdfLibsLoading: 'PDF libraries are still loading. Please try again in a second.',
            errorPdf: 'Error generating PDF.',
            errorServer: 'Server connection error.',
            errorGeneral: 'An error occurred.',
            rateLimited: 'Too many requests. Please retry in %d seconds.',
            noPeriods: 'No chart periods are available. Please try again.',
            negativeValueWarning: 'Some values are negative and should be verified with the data owner.',
            negativeValueTooltip: 'Warning: negative value, needs review.',
            donutNegativeFallback: 'Donut view is not suitable for negative values. Showing bar view instead.',
            logNegativeFallback: 'Log scale is not suitable for negative values. Showing linear scale instead.',
        }, config.i18n || {});

        let chart = null;
        let rawData = null;
        let trendData = null;
        let viewMode = config.viewMode || 'bar';
        let scaleMode = config.scaleMode || 'linear';
        let barOrientation = config.barOrientation || 'horizontal';
        let barStacked = Boolean(config.barStacked);
        let curCty = i18n.allCountries;
        let curY = null;
        let curQ = null;
        let periodYears = [];
        let periodQuarters = ['Q4', 'Q3', 'Q2', 'Q1'];
        let periodYearQuarterMap = {};
        let loadSequence = 0;
        let loadTimer = null;
        let sparklineTimer = null;
        let initPromise = null;
        let eventsBound = false;
        let destroyed = false;
        let pdfExportInProgress = false;
        let chartThemeDark = isDarkChartTheme();
        let sparklines = [];

        const hiddenLegendKeys = new Set();
        const widgetTimers = new Set();
        const countryColorMap = new Map();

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
            mobileControlsWrap: root.querySelector('.dashd-mobile-controls'),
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
            let message = i18n.errorServer;
            if (error && error.status === 429) {
                message = i18n.rateLimited.replace('%d', String(retryAfter));
            } else if (error && error.userSafe && error.message) {
                message = error.message;
            }
            const msgEl = errorBox.querySelector('.dashd-load-error-message');
            const retryEl = errorBox.querySelector('.dashd-load-retry');
            if (msgEl) msgEl.textContent = message;
            if (retryEl) retryEl.onclick = () => { hideError(); retry(); };
            errorBox.style.display = 'flex';
        };

        const makeUserError = (msg) => {
            const err = new Error(msg);
            err.userSafe = true;
            return err;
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
                    series[country] = Array.isArray(values) ? values.map(displayNumber) : displayNumber(values);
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
            return data.datasets.some((dataset, idx) => {
                const labelPart = (typeof dataset?.label === 'string' && dataset.label !== '') ? dataset.label : String(idx);
                const legendKey = dataset?._dashdLegendKey || `${viewMode}|${curCty}|${labelPart}`;
                if (hiddenLegendKeys.has(legendKey)) return false;
                const values = Array.isArray(dataset && dataset.data) ? dataset.data : [];
                return values.some((value) => {
                    const num = Number(value);
                    return Number.isFinite(num) && num < 0;
                });
            });
        };

        const findMinPositiveValue = (data) => {
            if (!data || !Array.isArray(data.datasets)) return 0;
            let minPos = Number.POSITIVE_INFINITY;
            data.datasets.forEach((dataset) => {
                if (dataset && dataset.hidden) return;
                const values = Array.isArray(dataset && dataset.data) ? dataset.data : [];
                values.forEach((value) => {
                    const num = Number(value);
                    if (Number.isFinite(num) && num > 0 && num < minPos) {
                        minPos = num;
                    }
                });
            });
            return Number.isFinite(minPos) ? minPos : 0;
        };

        const applyNegativeDatasetWarnings = (dataset, chartMode) => {
            const next = { ...dataset };
            if (!dataWarningsEnabled) return next;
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
            warning.textContent = [i18n.negativeValueWarning].concat(details.filter(Boolean)).join(' ');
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
                const posA = preferredCountryOrderMap.has(normalizeCountryName(nameA)) ? preferredCountryOrderMap.get(normalizeCountryName(nameA)) : Number.POSITIVE_INFINITY;
                const posB = preferredCountryOrderMap.has(normalizeCountryName(nameB)) ? preferredCountryOrderMap.get(normalizeCountryName(nameB)) : Number.POSITIVE_INFINITY;
                if (posA !== posB) return posA - posB;
                return nameA.localeCompare(nameB, undefined, { sensitivity: 'base' });
            });
        };

        const appendPeriodRangeParams = (url) => {
            let nextUrl = String(url || '');
            if (config.periodStart) nextUrl += `&period_start=${encodeURIComponent(config.periodStart)}`;
            if (config.periodEnd) nextUrl += `&period_end=${encodeURIComponent(config.periodEnd)}`;
            return nextUrl;
        };

        const getCountryFlagUrl = (countryName) => {
            const sources = [
                rawData && rawData.country_flags ? rawData.country_flags : null,
                trendData && trendData.country_flags ? trendData.country_flags : null,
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

        const defaultCountryColors = new Map(
            Object.entries(config.defaultCountryColors || {}).map(([name, color]) => [normalizeCountryName(name), color])
        );

        const getCountryColor = (countryName, fallbackIndex = 0) => {
            const palette = Array.isArray(config.colors) ? config.colors : [];
            if (!palette.length) return '#1e87f0';

            const key = String(countryName ?? '').trim();
            const defaultColor = defaultCountryColors.get(normalizeCountryName(key));
            if (config.paletteMode !== 'custom' && defaultColor) return defaultColor;
            if (config.paletteMode === 'custom') {
                const position = preferredCountryOrderMap.get(normalizeCountryName(key));
                if (position !== undefined) return (palette[position % palette.length] || '#1e87f0').trim();
            }
            if (key === '') return (palette[Math.abs(fallbackIndex) % palette.length] || '#1e87f0').trim();
            if (countryColorMap.has(key)) return countryColorMap.get(key);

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

        const getConfiguredIndicatorCount = () => {
            const source = (Array.isArray(config.indicatorSpecs) && config.indicatorSpecs.length)
                ? config.indicatorSpecs
                : (Array.isArray(config.indicatorIds) ? config.indicatorIds : []);
            return new Set(source.map((v) => String(v ?? '').trim()).filter(Boolean)).size;
        };

        const isSingleIndicatorYearMode = () => (viewMode === 'bar' && getConfiguredIndicatorCount() === 1);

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
            if (!available.length) { curQ = null; return; }
            const current = String(curQ ?? '').toUpperCase();
            if (!current || !available.includes(current)) curQ = available[0];
        };

        const syncWidgetTitle = () => {
            const titleEl = root.querySelector('.dashd-widget-title');
            if (!titleEl) return;
            let title = String(titleEl.dataset.defaultTitle || i18n.analyticsOverview || 'Analytics Overview');
            if (getConfiguredIndicatorCount() === 1) {
                const source = (trendData && trendData.indicators) || (rawData && rawData.indicators) || null;
                if (source) {
                    const names = Object.keys(source).filter(Boolean);
                    if (names.length === 1) title = names[0];
                }
            }
            titleEl.textContent = title;
        };

        const syncDesktopSelectors = () => {
            root.querySelectorAll('.dashd-toggle-view .dashd-selector-label').forEach((el) => {
                const active = el.dataset.type === viewMode;
                el.classList.toggle('active', active);
                el.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            root.querySelectorAll('.dashd-toggle-scale .dashd-selector-label').forEach((el) => {
                const active = el.dataset.scale === scaleMode;
                el.classList.toggle('active', active);
                el.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            root.querySelectorAll('.dashd-toggle-orientation .dashd-selector-label').forEach((el) => {
                const active = el.dataset.orientation === barOrientation;
                el.classList.toggle('active', active);
                el.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            root.querySelectorAll('.dashd-toggle-stacked .dashd-selector-label').forEach((el) => {
                const active = String(el.dataset.stacked) === String(barStacked);
                el.classList.toggle('active', active);
                el.setAttribute('aria-pressed', active ? 'true' : 'false');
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
            if (controls.mobileViewSelect) controls.mobileViewSelect.value = viewMode;
            if (controls.mobileScaleSelect) controls.mobileScaleSelect.value = scaleMode;
            if (controls.mobileOrientationSelect) controls.mobileOrientationSelect.value = barOrientation;
            if (controls.mobileStackedSelect) controls.mobileStackedSelect.value = barStacked ? 'true' : 'false';
            if (controls.mobileYearSelect && curY !== null) controls.mobileYearSelect.value = String(curY);
            if (controls.mobileQuarterSelect && curQ !== null) controls.mobileQuarterSelect.value = String(curQ);
        };

        const syncPeriodControlVisibility = () => {
            const hidePeriods = !Boolean(config.showPeriods) || (viewMode === 'line') || isSingleIndicatorYearMode();
            if (controls.periodsWrap) controls.periodsWrap.style.display = hidePeriods ? 'none' : 'flex';
            if (controls.mobileFieldYear) controls.mobileFieldYear.style.display = hidePeriods ? 'none' : 'flex';
            if (controls.mobileFieldQuarter) controls.mobileFieldQuarter.style.display = hidePeriods ? 'none' : 'flex';
            if (controls.mobileYearSelect) controls.mobileYearSelect.disabled = hidePeriods || controls.mobileYearSelect.options.length === 0;
            if (controls.mobileQuarterSelect) controls.mobileQuarterSelect.disabled = hidePeriods || controls.mobileQuarterSelect.options.length === 0;

            if (controls.desktopViewToggle) controls.desktopViewToggle.style.display = Boolean(config.showViewToggle) ? '' : 'none';
            if (controls.desktopScaleToggle) controls.desktopScaleToggle.style.display = Boolean(config.showScaleToggle) ? '' : 'none';
            if (controls.mobileFieldView) controls.mobileFieldView.style.display = Boolean(config.showViewToggle) ? 'flex' : 'none';
            if (controls.mobileFieldScale) controls.mobileFieldScale.style.display = Boolean(config.showScaleToggle) ? 'flex' : 'none';

            const showBarControls = Boolean(config.showBarControlsUI) && viewMode === 'bar';
            if (controls.desktopOrientationToggle) controls.desktopOrientationToggle.style.display = showBarControls ? '' : 'none';
            if (controls.desktopStackedToggle) controls.desktopStackedToggle.style.display = showBarControls ? '' : 'none';
            if (controls.mobileFieldOrientation) controls.mobileFieldOrientation.style.display = showBarControls ? 'flex' : 'none';
            if (controls.mobileFieldStacked) controls.mobileFieldStacked.style.display = showBarControls ? 'flex' : 'none';

            const showDesktopControls = Boolean(config.showViewToggle) || Boolean(config.showScaleToggle) || showBarControls;
            const desktopControlsWrap = controls.desktopViewToggle ? controls.desktopViewToggle.parentNode : null;
            if (desktopControlsWrap) desktopControlsWrap.style.display = showDesktopControls ? 'flex' : 'none';

            const showMobileControls = Boolean(config.showViewToggle) || Boolean(config.showScaleToggle) || Boolean(config.showPeriods) || showBarControls;
            if (controls.mobileControlsWrap) controls.mobileControlsWrap.style.display = showMobileControls ? '' : 'none';
        };

        const renderQuarterControlsForCurrentYear = () => {
            const available = getAvailableQuartersForYear(curY);
            const qBox = controls.quarterButtonsBox;
            if (qBox) {
                qBox.innerHTML = periodQuarters.map((q) => {
                    const isAvailable = available.includes(q);
                    const isActive = String(q) === String(curQ);
                    return `<button type="button" class="dashd-ui-btn ${isActive ? 'active-btn' : ''}" data-v="${escapeHtml(q)}"${isAvailable ? '' : ' disabled aria-disabled="true" style="opacity:.45;cursor:not-allowed;"'}>${escapeHtml(q)}</button>`;
                }).join('');
                qBox.querySelectorAll('button').forEach((b) => {
                    b.onclick = () => {
                        const nextQuarter = String(b.dataset.v || '');
                        if (!nextQuarter || !getAvailableQuartersForYear(curY).includes(nextQuarter)) return;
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

        const syncUpdateDate = () => {
            const data = (viewMode === 'line' || isSingleIndicatorYearMode()) ? trendData : rawData;
            const label = root.querySelector('.dashd-last-sync-time');
            if (!label || !data) return;
            const date = (curCty === i18n.allCountries || !data.last_updated_by_country)
                ? data.last_sync
                : data.last_updated_by_country[curCty];
            label.textContent = `${i18n.lastUpdated} ${date || '--'}`;
        };

        const shouldUseFlagLegend = (chartData, mode) => {
            if (!chartData) return false;
            if (mode === 'donut') {
                return Array.isArray(chartData.labels) && chartData.labels.some((lbl) => getCountryFlagUrl(lbl) !== '');
            }
            if (!Array.isArray(chartData.datasets)) return false;
            return chartData.datasets.some((dataset) => getCountryFlagUrl(dataset && dataset.label) !== '');
        };

        const renderFlagLegend = (chartData, mode) => {
            const legendBox = root.querySelector('.dashd-html-legend');
            if (!legendBox) return;
            if (!chart || !shouldUseFlagLegend(chartData, mode)) {
                legendBox.innerHTML = '';
                legendBox.style.display = 'none';
                return;
            }

            legendBox.style.display = 'flex';
            if (mode === 'donut') {
                const labels = Array.isArray(chartData.labels) ? chartData.labels : [];
                const ds0 = Array.isArray(chartData.datasets) ? chartData.datasets[0] : null;
                const bgList = (ds0 && Array.isArray(ds0.backgroundColor)) ? ds0.backgroundColor : config.colors;
                legendBox.innerHTML = labels.map((rawLabel, sliceIndex) => {
                    const label = String(rawLabel ?? '');
                    const flagUrl = getCountryFlagUrl(label);
                    const color = normalizeLegendColor(bgList[sliceIndex % Math.max(1, bgList.length)] || '#94a3b8');
                    const textColor = getLegendTextColor(color);
                    const hiddenClass = chart.getDataVisibility(sliceIndex) ? '' : ' is-hidden';
                    const marker = flagUrl
                        ? `<span class="dashd-legend-flag"><img src="${escapeHtml(flagUrl)}" alt=""></span>`
                        : '<span class="dashd-legend-color"></span>';
                    return `<button type="button" class="dashd-html-legend-item${hiddenClass}" data-slice-index="${sliceIndex}" style="--dashd-legend-bg:${escapeHtml(color)};--dashd-legend-text:${escapeHtml(textColor)};background:${escapeHtml(color)};color:${escapeHtml(textColor)};">${marker}<span>${escapeHtml(label)}</span></button>`;
                }).join('');

                legendBox.querySelectorAll('.dashd-html-legend-item').forEach((button) => {
                    button.addEventListener('click', () => {
                        const sliceIndex = Number(button.dataset.sliceIndex);
                        if (!Number.isInteger(sliceIndex) || !chart) return;
                        chart.toggleDataVisibility(sliceIndex);
                        button.classList.toggle('is-hidden', !chart.getDataVisibility(sliceIndex));
                        chart.update();
                    });
                });
                return;
            }

            legendBox.innerHTML = chartData.datasets.map((dataset, datasetIndex) => {
                const label = String((dataset && dataset.label) ?? '');
                const flagUrl = getCountryFlagUrl(label);
                const color = normalizeLegendColor(getLegendItemColor(dataset));
                const textColor = getLegendTextColor(color);
                const hiddenClass = chart.isDatasetVisible(datasetIndex) ? '' : ' is-hidden';
                const marker = flagUrl
                    ? `<span class="dashd-legend-flag"><img src="${escapeHtml(flagUrl)}" alt=""></span>`
                    : '<span class="dashd-legend-color"></span>';
                return `<button type="button" class="dashd-html-legend-item${hiddenClass}" data-dataset-index="${datasetIndex}" style="--dashd-legend-bg:${escapeHtml(color)};--dashd-legend-text:${escapeHtml(textColor)};background:${escapeHtml(color)};color:${escapeHtml(textColor)};">${marker}<span>${escapeHtml(label)}</span></button>`;
            }).join('');

            legendBox.querySelectorAll('.dashd-html-legend-item').forEach((button) => {
                button.addEventListener('click', () => {
                    const datasetIndex = Number(button.dataset.datasetIndex);
                    if (!Number.isInteger(datasetIndex) || !chart || !chart.data || !chart.data.datasets[datasetIndex]) return;
                    const dataset = chart.data.datasets[datasetIndex];
                    const legendKey = dataset._dashdLegendKey || `${viewMode}|${curCty}|${dataset.label || datasetIndex}`;
                    const shouldShow = !chart.isDatasetVisible(datasetIndex);
                    if (shouldShow) hiddenLegendKeys.delete(legendKey);
                    else hiddenLegendKeys.add(legendKey);
                    if (scaleMode === 'logarithmic') {
                        renderChart();
                        return;
                    }
                    chart.setDatasetVisibility(datasetIndex, shouldShow);
                    button.classList.toggle('is-hidden', !shouldShow);
                    chart.update();
                });
            });
        };

        const getLineDataForCountry = (indName) => {
            let historyData = new Array(trendData.periods.length).fill(null);
            if (curCty === i18n.allCountries) {
                trendData.countries.forEach((c) => {
                    if (trendData.indicators[indName][c]) {
                        trendData.indicators[indName][c].forEach((val, idx) => {
                            if (val !== null && val !== undefined) {
                                historyData[idx] = (historyData[idx] ?? 0) + Number(val);
                            }
                        });
                    }
                });
            } else if (trendData.indicators[indName][curCty]) {
                historyData = trendData.indicators[indName][curCty];
            }
            return historyData;
        };

        const buildSingleIndicatorYearData = () => {
            if (!trendData || !trendData.periods || !trendData.indicators) return null;
            const indicatorNames = Object.keys(trendData.indicators || {});
            if (indicatorNames.length !== 1) return null;
            const indicatorName = indicatorNames[0];
            const countries = Array.isArray(trendData.countries) ? trendData.countries : [];
            const periods = Array.isArray(trendData.periods) ? trendData.periods : [];
            if (!countries.length || !periods.length) return null;

            const periodsMeta = Array.isArray(trendData.periods_meta) ? trendData.periods_meta : [];
            const periodKeys = periods.map((_, idx) => idx);
            const periodLabels = periods.map((periodLabel, idx) => {
                const meta = periodsMeta[idx] && typeof periodsMeta[idx] === 'object' ? periodsMeta[idx] : null;
                if (meta && String(meta.type || '') === 'annual' && meta.year) return String(meta.year);
                if (meta && meta.year && meta.quarter) return `${String(meta.quarter).toUpperCase()} ${String(meta.year)}`;
                const fallback = String(periodLabel || '').trim();
                const match = fallback.match(/^(Q[1-4])\s+(\d{4})$/i);
                return (match && String(match[1]).toUpperCase() === 'Q4') ? String(match[2]) : fallback;
            });

            const valuesByCountry = {};
            countries.forEach((country) => {
                const series = (trendData.indicators[indicatorName] && trendData.indicators[indicatorName][country]) || [];
                valuesByCountry[country] = periodKeys.map((periodIdx) => {
                    if (series[periodIdx] === null) return null;
                    const raw = Number(series[periodIdx] ?? 0);
                    return Number.isFinite(raw) ? raw : 0;
                });
            });

            return { indicatorName, yearsAsc: periodKeys, yearLabels: periodLabels, countries, valuesByCountry };
        };

        const renderChart = () => {
            if (typeof Chart === 'undefined') { hideLoader(); return; }
            if (chart) { chart.destroy(); chart = null; }
            const htmlLegend = root.querySelector('.dashd-html-legend');
            if (htmlLegend) { htmlLegend.innerHTML = ''; htmlLegend.style.display = 'none'; }
            const canvas = root.querySelector('.dashd-canvas');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            const d = { labels: [], datasets: [] };

            let maxVal = 0;
            let y1Max = 0;
            let useSecondaryAxis = false;
            const isStackedBar = (viewMode === 'bar' && curCty === i18n.allCountries && barStacked);
            const isYearMode = isSingleIndicatorYearMode();
            const isHorizontalYearLayout = isYearMode && barOrientation === 'horizontal';
            const barIndexAxis = viewMode === 'bar'
                ? (isYearMode ? (isHorizontalYearLayout ? 'x' : 'y') : (barOrientation === 'vertical' ? 'x' : 'y'))
                : 'x';
            const isBarVertical = (viewMode === 'bar' && barIndexAxis === 'x');
            const stackedSegmentOrientation = isBarVertical ? 'vertical' : 'horizontal';
            const reverseCategoryAxis = (viewMode === 'bar' && isYearMode && barOrientation === 'vertical');

            if (viewMode === 'line' && trendData) {
                d.labels = trendData.periods;
                const lineIndicatorNames = Object.keys(trendData.indicators || {});
                const lineCountries = Array.isArray(trendData.countries) ? trendData.countries : [];

                if (lineIndicatorNames.length === 1 && lineCountries.length > 0) {
                    const singleInd = lineIndicatorNames[0];
                    const targetCountries = (curCty === i18n.allCountries)
                        ? lineCountries
                        : (lineCountries.includes(curCty) ? [curCty] : []);
                    const multiCountryLine = targetCountries.length > 1;
                    targetCountries.forEach((country, countryIdx) => {
                        const rawSeries = (trendData.indicators[singleInd] && trendData.indicators[singleInd][country]) || [];
                        const hData = trendData.periods.map((_, idx) => {
                            const rawVal = rawSeries[idx];
                            if (rawVal === null || rawVal === undefined) return null;
                            const num = Number(rawVal);
                            return Number.isFinite(num) ? num : 0;
                        });
                        hData.forEach((v) => {
                            if (v !== null && Math.abs(v) > maxVal) maxVal = Math.abs(v);
                        });
                        const colorHex = getCountryColor(country, countryIdx);
                        const bgColor = (colorHex.length === 7) ? colorHex + (multiCountryLine ? '22' : '44') : colorHex;
                        d.datasets.push({
                            label: country,
                            data: hData,
                            borderColor: colorHex,
                            backgroundColor: bgColor,
                            _dashdLegendColor: colorHex,
                            borderWidth: config.weight,
                            fill: !multiCountryLine,
                            tension: 0.3,
                            yAxisID: 'y',
                        });
                    });
                } else {
                    const lineMetas = lineIndicatorNames.map((ind, idx) => {
                        const hData = getLineDataForCountry(ind);
                        const dsMax = Math.max(...hData.map((v) => Math.abs(Number(v) || 0)));
                        return { ind, idx, hData, dsMax };
                    });

                    const secondarySet = new Set();
                    const positiveMetas = lineMetas.filter((m) => m.dsMax > 0);
                    if (lineMetas.length > 3 && positiveMetas.length >= 2) {
                        const sorted = positiveMetas.slice().sort((a, b) => a.dsMax === b.dsMax
                            ? String(a.ind).localeCompare(String(b.ind))
                            : a.dsMax - b.dsMax);
                        const spreadRatio = sorted[0].dsMax > 0 ? (sorted[sorted.length - 1].dsMax / sorted[0].dsMax) : 1;
                        let bestGap = 0;
                        let bestSplitIdx = -1;
                        for (let i = 0; i < sorted.length - 1; i++) {
                            const gap = Math.log10(Math.max(sorted[i + 1].dsMax, 1e-12)) - Math.log10(Math.max(sorted[i].dsMax, 1e-12));
                            if (gap > bestGap) { bestGap = gap; bestSplitIdx = i; }
                        }
                        if (spreadRatio >= 20 && bestGap >= 0.6 && bestSplitIdx >= 0) {
                            const lowCluster = sorted.slice(0, bestSplitIdx + 1);
                            if (lowCluster.length > 0 && sorted.length - lowCluster.length > 0) {
                                lowCluster.forEach((m) => secondarySet.add(m.ind));
                            }
                        }
                    }

                    useSecondaryAxis = secondarySet.size > 0;
                    lineMetas.forEach((meta) => {
                        const onSecondary = secondarySet.has(meta.ind);
                        if (onSecondary) { if (meta.dsMax > y1Max) y1Max = meta.dsMax; }
                        else if (meta.dsMax > maxVal) maxVal = meta.dsMax;

                        const colorHex = config.colors[meta.idx % config.colors.length].trim();
                        const bgColor = (colorHex.length === 7) ? colorHex + '66' : colorHex;
                        d.datasets.push({
                            label: meta.ind,
                            data: meta.hData,
                            borderColor: colorHex,
                            backgroundColor: bgColor,
                            _dashdLegendColor: colorHex,
                            borderWidth: config.weight,
                            fill: true,
                            tension: 0.3,
                            yAxisID: onSecondary ? 'y1' : 'y',
                        });
                    });
                }
            } else if (isSingleIndicatorYearMode() && trendData && trendData.indicators) {
                const annual = buildSingleIndicatorYearData();
                if (annual) {
                    d.labels = annual.yearLabels && annual.yearLabels.length ? annual.yearLabels : annual.yearsAsc.map(String);
                    const isStackedYear = (curCty === i18n.allCountries && barStacked);
                    if (isStackedYear) {
                        annual.yearsAsc.forEach((_, yearIdx) => {
                            let sum = 0;
                            annual.countries.forEach((country) => {
                                sum += Number((annual.valuesByCountry[country] && annual.valuesByCountry[country][yearIdx]) || 0);
                            });
                            if (Math.abs(sum) > maxVal) maxVal = Math.abs(sum);
                        });
                        annual.countries.forEach((country, countryIdx) => {
                            d.datasets.push({
                                label: country,
                                data: annual.valuesByCountry[country] || [],
                                backgroundColor: getCountryColor(country, countryIdx),
                                borderRadius: getStackSegmentRadius(countryIdx, annual.valuesByCountry, annual.countries, stackedSegmentOrientation),
                                borderSkipped: false,
                            });
                        });
                    } else if (curCty === i18n.allCountries) {
                        annual.countries.forEach((country, countryIdx) => {
                            const vals = annual.valuesByCountry[country] || annual.yearsAsc.map(() => 0);
                            vals.forEach((v) => { if (Math.abs(v) > maxVal) maxVal = Math.abs(v); });
                            d.datasets.push({
                                label: country,
                                data: vals,
                                backgroundColor: getCountryColor(country, countryIdx),
                                borderRadius: getFullBarRadius(),
                                borderSkipped: false,
                                categoryPercentage: GROUPED_CATEGORY_PERCENTAGE,
                                barPercentage: GROUPED_BAR_PERCENTAGE,
                            });
                        });
                    } else {
                        const vals = annual.valuesByCountry[curCty] || annual.yearsAsc.map(() => 0);
                        vals.forEach((v) => { if (Math.abs(v) > maxVal) maxVal = Math.abs(v); });
                        d.datasets.push({
                            label: curCty,
                            data: vals,
                            backgroundColor: getCountryColor(curCty, 0),
                            borderRadius: getFullBarRadius(),
                            borderSkipped: false,
                        });
                    }
                }
            } else if (rawData && rawData.indicators) {
                const inds = Object.keys(rawData.indicators);
                d.labels = inds;

                if (isStackedBar) {
                    inds.forEach((ind) => {
                        let sum = 0;
                        rawData.countries.forEach((c) => { sum += (rawData.indicators[ind][c] || 0); });
                        if (Math.abs(sum) > maxVal) maxVal = Math.abs(sum);
                    });
                    const stackedValuesByCountry = {};
                    rawData.countries.forEach((c) => {
                        stackedValuesByCountry[c] = inds.map((ind) => rawData.indicators[ind][c] === null ? null : Number(rawData.indicators[ind][c] || 0));
                    });
                    rawData.countries.forEach((c, i) => {
                        d.datasets.push({
                            label: c,
                            data: stackedValuesByCountry[c],
                            backgroundColor: getCountryColor(c, i),
                            borderRadius: getStackSegmentRadius(i, stackedValuesByCountry, rawData.countries, stackedSegmentOrientation),
                            borderSkipped: false,
                        });
                    });
                } else if (viewMode === 'bar' && curCty === i18n.allCountries) {
                    rawData.countries.forEach((country, countryIdx) => {
                        const vals = inds.map((ind) => rawData.indicators[ind][country] === null ? null : Number(rawData.indicators[ind][country] || 0));
                        vals.forEach((v) => { if (Math.abs(v) > maxVal) maxVal = Math.abs(v); });
                        d.datasets.push({
                            label: country,
                            data: vals,
                            backgroundColor: getCountryColor(country, countryIdx),
                            borderRadius: getFullBarRadius(),
                            borderSkipped: false,
                            categoryPercentage: GROUPED_CATEGORY_PERCENTAGE,
                            barPercentage: GROUPED_BAR_PERCENTAGE,
                        });
                    });
                } else if (viewMode === 'donut' && inds.length === 1 && curCty === i18n.allCountries && Array.isArray(rawData.countries) && rawData.countries.length > 0) {
                    const singleInd = inds[0];
                    d.labels = rawData.countries.slice();
                    const vals = rawData.countries.map((country) => {
                        const rawVal = rawData.indicators[singleInd][country];
                        if (rawVal === null || rawVal === undefined) return null;
                        const num = Number(rawVal);
                        if (Number.isFinite(num) && Math.abs(num) > maxVal) maxVal = Math.abs(num);
                        return Number.isFinite(num) ? num : 0;
                    });
                    const colors = rawData.countries.map((country, idx) => getCountryColor(country, idx));
                    d.datasets.push({ label: singleInd, data: vals, backgroundColor: colors });
                } else {
                    const vals = inds.map((ind) => {
                        const v = curCty === i18n.allCountries
                            ? Object.values(rawData.indicators[ind]).reduce((a, b) => a + b, 0)
                            : (rawData.indicators[ind][curCty] === null ? null : (rawData.indicators[ind][curCty] || 0));
                        if (Math.abs(v) > maxVal) maxVal = Math.abs(v);
                        return v;
                    });
                    const bgColor = (viewMode === 'bar' && curCty !== i18n.allCountries) ? getCountryColor(curCty, 0) : config.colors;
                    const barDataset = { label: curCty, data: vals, backgroundColor: bgColor };
                    if (viewMode === 'bar') {
                        barDataset.borderRadius = getFullBarRadius();
                        barDataset.borderSkipped = false;
                    }
                    d.datasets.push(barDataset);
                }
            }

            const chartHasNegativeValues = hasNegativeValues(d);
            const effectiveViewMode = (viewMode === 'donut' && chartHasNegativeValues) ? 'bar' : viewMode;
            const effectiveScaleMode = (scaleMode === 'logarithmic' && chartHasNegativeValues) ? 'linear' : scaleMode;
            const effectiveBarIndexAxis = effectiveViewMode === 'bar' ? barIndexAxis : 'x';
            const effectiveIsBarVertical = effectiveViewMode === 'bar' && effectiveBarIndexAxis === 'x';
            const qualityWarningDetails = [];
            if (viewMode === 'donut' && chartHasNegativeValues) qualityWarningDetails.push(i18n.donutNegativeFallback);
            if (scaleMode === 'logarithmic' && chartHasNegativeValues) qualityWarningDetails.push(i18n.logNegativeFallback);
            updateDataQualityWarning(chartHasNegativeValues, qualityWarningDetails);

            d.datasets = d.datasets.map((dataset, datasetIndex) => {
                const labelPart = (typeof dataset.label === 'string' && dataset.label !== '') ? dataset.label : String(datasetIndex);
                const legendKey = `${viewMode}|${curCty}|${labelPart}`;
                return {
                    ...applyNegativeDatasetWarnings(dataset, effectiveViewMode),
                    _dashdLegendKey: legendKey,
                    hidden: hiddenLegendKeys.has(legendKey),
                };
            });

            const useFlagLegend = shouldUseFlagLegend(d, effectiveViewMode);
            const locUnits = AXIS_DICT[config.lang] || AXIS_DICT.en;
            const resolveUnits = (v) => v >= 1e9 ? [locUnits.b, 1e9] : (v >= 1e6 ? [locUnits.m, 1e6] : (v >= 1e3 ? [locUnits.k, 1e3] : ['', 1]));
            const [unitText, div] = resolveUnits(maxVal);

            const textColor = chartThemeDark ? '#94a3b8' : '#666';
            const gridColor = chartThemeDark ? '#334155' : '#e5e5e5';

            const logMinPositive = effectiveScaleMode === 'logarithmic' ? findMinPositiveValue(d) : 0;
            const valueAxisConfig = {
                type: effectiveScaleMode,
                stacked: isStackedBar,
                grid: { color: gridColor },
                title: { display: unitText !== '', text: unitText, font: { weight: 'bold', size: 13 }, color: textColor },
                ticks: { color: textColor, callback: (value) => formatNum(value / div) },
            };
            if (effectiveScaleMode === 'logarithmic' && logMinPositive > 0) {
                valueAxisConfig.min = Math.pow(10, Math.floor(Math.log10(logMinPositive)));
            }

            let y1Config = null;
            if (useSecondaryAxis) {
                const [unitText1, div1] = resolveUnits(y1Max);
                y1Config = {
                    type: effectiveScaleMode,
                    position: 'right',
                    grid: { drawOnChartArea: false, color: gridColor },
                    title: { display: unitText1 !== '', text: unitText1, font: { weight: 'bold', size: 12 }, color: textColor },
                    ticks: { color: textColor, callback: (value) => formatNum(value / div1) },
                };
            }

            const categoryAxisConfig = {
                stacked: isStackedBar,
                reverse: reverseCategoryAxis,
                grid: { color: gridColor },
                ticks: {
                    color: textColor,
                    autoSkip: true,
                    callback: function (value) {
                        const label = (this && typeof this.getLabelForValue === 'function') ? this.getLabelForValue(value) : value;
                        return wrapAxisLabel(label);
                    },
                },
            };

            chart = new Chart(ctx, {
                type: effectiveViewMode === 'line' ? 'line' : (effectiveViewMode === 'donut' ? 'doughnut' : 'bar'),
                data: d,
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    indexAxis: effectiveViewMode === 'bar' ? effectiveBarIndexAxis : 'x',
                    animation: { onComplete: hideLoader },
                    color: textColor,
                    borderColor: gridColor,
                    plugins: {
                        legend: {
                            display: !useFlagLegend,
                            position: 'bottom',
                            labels: {
                                color: textColor,
                                usePointStyle: true,
                                pointStyle: 'circle',
                                boxWidth: 10,
                                boxHeight: 10,
                                generateLabels: (chartInstance) => {
                                    const baseGen = Chart.defaults.plugins.legend.labels.generateLabels;
                                    const items = typeof baseGen === 'function' ? baseGen(chartInstance) : [];
                                    return items.map((item) => {
                                        const ds = chartInstance && chartInstance.data && chartInstance.data.datasets ? chartInstance.data.datasets[item.datasetIndex] : null;
                                        if (viewMode === 'line' && ds && ds.yAxisID === 'y1') {
                                            item.text = `${item.text} [Right]`;
                                        }
                                        return item;
                                    });
                                },
                            },
                            onClick: (event, legendItem, legend) => {
                                const chartInstance = legend.chart;
                                const datasetIndex = legendItem.datasetIndex;
                                if (typeof datasetIndex !== 'number') return;
                                const dataset = chartInstance.data.datasets[datasetIndex];
                                if (!dataset) return;
                                const legendKey = dataset._dashdLegendKey || `${viewMode}|${curCty}|${dataset.label || datasetIndex}`;
                                const shouldShow = !chartInstance.isDatasetVisible(datasetIndex);
                                chartInstance.setDatasetVisibility(datasetIndex, shouldShow);
                                if (shouldShow) hiddenLegendKeys.delete(legendKey);
                                else hiddenLegendKeys.add(legendKey);
                                chartInstance.update();
                            },
                        },
                        tooltip: {
                            callbacks: {
                                label: (context) => {
                                    if (effectiveViewMode === 'donut') {
                                        const sliceLabel = context.label || context.dataset.label || '';
                                        const rawVal = Number(context.raw) || 0;
                                        const vals = Array.isArray(context.dataset?.data) ? context.dataset.data : [];
                                        const visibleTotal = vals.reduce((acc, v, idx) => {
                                            if (context.chart && typeof context.chart.getDataVisibility === 'function' && !context.chart.getDataVisibility(idx)) {
                                                return acc;
                                            }
                                            const n = Number(v);
                                            return acc + (Number.isFinite(n) && n > 0 ? n : 0);
                                        }, 0);
                                        const pct = visibleTotal > 0 ? ` (${((rawVal / visibleTotal) * 100).toFixed(1)}%)` : '';
                                        return `${sliceLabel ? sliceLabel + ': ' : ''}${formatNum(context.raw)}${pct}`;
                                    }
                                    return `${context.dataset.label ? context.dataset.label + ': ' : ''}${formatNum(context.raw)}`;
                                },
                                afterLabel: (context) => dataWarningsEnabled && isNegativeContextValue(context) ? i18n.negativeValueTooltip : '',
                            },
                        },
                    },
                    scales: effectiveViewMode !== 'donut'
                        ? (effectiveViewMode === 'bar'
                            ? (effectiveIsBarVertical ? { x: categoryAxisConfig, y: valueAxisConfig } : { x: valueAxisConfig, y: categoryAxisConfig })
                            : { x: categoryAxisConfig, y: valueAxisConfig, ...(useSecondaryAxis ? { y1: y1Config } : {}) })
                        : {},
                },
            });

            renderFlagLegend(d, effectiveViewMode);
            widgetTimeout(hideLoader, 350);
        };

        const renderTable = () => {
            cancelWidgetTimeout(sparklineTimer);
            sparklineTimer = null;
            const thead = root.querySelector('.dashd-thead');
            const tbody = root.querySelector('.dashd-tbody');
            if (!thead || !tbody) return;

            sparklines.forEach((c) => c.destroy());
            sparklines = [];

            if (viewMode === 'line' && trendData && trendData.periods) {
                const lineIndNames = Object.keys(trendData.indicators || {});
                const lineCountries = Array.isArray(trendData.countries) ? trendData.countries : [];
                const isPerCountryLine = lineIndNames.length === 1 && lineCountries.length > 0;
                const rowDefs = isPerCountryLine
                    ? ((curCty !== i18n.allCountries && lineCountries.includes(curCty)) ? [curCty] : lineCountries).map((country, idx) => ({
                        key: country,
                        label: country,
                        color: getCountryColor(country, idx),
                        historyData: trendData.periods.map((_, pIdx) => {
                            const raw = trendData.indicators[lineIndNames[0]]?.[country]?.[pIdx];
                            if (raw === null || raw === undefined) return null;
                            const num = Number(raw);
                            return Number.isFinite(num) ? num : 0;
                        }),
                    }))
                    : lineIndNames.map((ind, idx) => ({
                        key: ind,
                        label: ind,
                        color: config.colors[idx % config.colors.length].trim(),
                        historyData: getLineDataForCountry(ind),
                    }));

                thead.innerHTML = `<th>${escapeHtml(i18n.indicator)}</th>` + trendData.periods.map((p) => `<th>${escapeHtml(p)}</th>`).join('') + `<th data-dashd-csv-skip="1" style="width:120px;">${escapeHtml(i18n.trend)}</th>`;
                tbody.innerHTML = rowDefs.map((rowDef, rowIdx) => {
                    const historyData = rowDef.historyData;
                    const cells = historyData.map((v, idx) => {
                        let qoqHtml = '';
                        if (idx > 0) {
                            const prev = historyData[idx - 1];
                            if (v !== null && prev !== null && prev !== 0) {
                                const pct = ((v - prev) / Math.abs(prev)) * 100;
                                if (pct !== 0) {
                                    const color = pct >= 0 ? '#10b981' : '#ef4444';
                                    const arrow = pct >= 0 ? '&#9650;' : '&#9660;';
                                    const bg = pct >= 0 ? 'rgba(16, 185, 129, 0.1)' : 'rgba(239, 68, 68, 0.1)';
                                    qoqHtml = `<div style="font-size:10px; color:${color}; background:${bg}; padding: 2px 5px; border-radius: 4px; display:inline-block; margin-top:4px; font-weight:600;">${arrow} ${Math.abs(pct).toFixed(1)}%</div>`;
                                }
                            }
                        }
                        return `<td>${renderValueWithWarning(v)}${qoqHtml}</td>`;
                    }).join('');
                    return `<tr><td><strong>${escapeHtml(rowDef.label)}</strong></td>${cells}<td data-dashd-csv-skip="1"><div style="height:35px; width:120px; position:relative; margin: 0 auto;"><canvas class="dashd-sparkline" data-row-idx="${rowIdx}" data-color="${escapeHtml(rowDef.color)}" width="120" height="35" style="width:120px; height:35px; display:block;"></canvas></div></td></tr>`;
                }).join('');

                sparklineTimer = widgetTimeout(() => {
                    sparklineTimer = null;
                    root.querySelectorAll('.dashd-sparkline').forEach((canvas) => {
                        if (!canvas.isConnected || !trendData) return;
                        const rowDef = rowDefs[Number(canvas.dataset.rowIdx)];
                        if (!rowDef) return;
                        const hData = rowDef.historyData;
                        const color = canvas.dataset.color;
                        const numericValues = hData.filter((v) => v !== null && Number.isFinite(Number(v))).map(Number);
                        let sparklineScale = { display: false };
                        if (numericValues.length) {
                            const minVal = Math.min(...numericValues);
                            const maxVal = Math.max(...numericValues);
                            const span = maxVal - minVal;
                            const pad = span > 0 ? span * 0.1 : Math.max(Math.abs(maxVal) * 0.1, 1);
                            sparklineScale = { display: false, min: minVal - pad, max: maxVal + pad };
                        }
                        sparklines.push(new Chart(canvas.getContext('2d'), {
                            type: 'line',
                            data: { labels: trendData.periods, datasets: [{ data: hData, borderColor: color, borderWidth: 2, tension: 0.3, pointRadius: 0, fill: true, backgroundColor: color.length === 7 ? color + '33' : color }] },
                            options: { responsive: false, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { enabled: false } }, scales: { x: { display: false }, y: sparklineScale }, animation: false },
                        }));
                    });
                }, 50);
            } else if (isSingleIndicatorYearMode() && trendData && trendData.indicators) {
                const annual = buildSingleIndicatorYearData();
                if (!annual) { thead.innerHTML = ''; tbody.innerHTML = ''; return; }
                const visibleCountries = (curCty !== i18n.allCountries && annual.countries.includes(curCty)) ? [curCty] : annual.countries;
                thead.innerHTML = `<th>${escapeHtml(i18n.indicator)}</th>` + visibleCountries.map((c) => `<th>${escapeHtml(c)}</th>`).join('') + `<th class="dashd-total-col">${escapeHtml(i18n.total)}</th>`;
                tbody.innerHTML = annual.yearsAsc.map((year, rowIdx) => {
                    let rowSum = 0;
                    const cells = visibleCountries.map((country) => {
                        const raw = annual.valuesByCountry[country] ? annual.valuesByCountry[country][rowIdx] : null;
                        const val = raw === null ? null : Number(raw || 0);
                        if (val !== null) rowSum += val;
                        return `<td>${renderValueWithWarning(val)}</td>`;
                    }).join('');
                    const periodLabel = (annual.yearLabels && annual.yearLabels[rowIdx]) ? annual.yearLabels[rowIdx] : String(year);
                    return `<tr><td><strong>${escapeHtml(periodLabel)}</strong></td>${cells}<td class="dashd-total-col">${formatNum(rowSum)}</td></tr>`;
                }).join('');
            } else if (rawData && rawData.indicators) {
                const visibleCountries = (curCty !== i18n.allCountries && rawData.countries.includes(curCty)) ? [curCty] : rawData.countries;
                thead.innerHTML = `<th>${escapeHtml(i18n.indicator)}</th>` + visibleCountries.map((c) => `<th>${escapeHtml(c)}</th>`).join('') + `<th class="dashd-total-col">${escapeHtml(i18n.total)}</th>`;
                tbody.innerHTML = Object.keys(rawData.indicators).map((ind) => {
                    let rowSum = 0;
                    const cells = visibleCountries.map((c) => {
                        const raw = rawData.indicators[ind][c];
                        const cur = raw === null ? null : (raw || 0);
                        if (cur !== null) rowSum += cur;

                        let yoyHtml = '';
                        if (rawData.previous && rawData.previous[ind] && rawData.previous[ind][c] !== undefined) {
                            const prev = rawData.previous[ind][c];
                            if (cur !== null && prev !== null && prev !== 0) {
                                const diff = ((cur - prev) / Math.abs(prev)) * 100;
                                const color = diff >= 0 ? '#10b981' : '#ef4444';
                                const arrow = diff >= 0 ? '▲' : '▼';
                                yoyHtml = `<div style="font-size:10px; color:${color}; font-weight:700; margin-top:4px;">${arrow} ${Math.abs(diff).toFixed(1)}% vs LY</div>`;
                            }
                        }
                        return `<td>${renderValueWithWarning(cur)}${yoyHtml}</td>`;
                    }).join('');
                    return `<tr><td><strong>${escapeHtml(ind)}</strong></td>${cells}<td class="dashd-total-col">${formatNum(rowSum)}</td></tr>`;
                }).join('');
            }
        };

        const render = () => {
            syncDesktopSelectors();
            syncPeriodControlVisibility();
            syncMobileSelectors();
            syncWidgetTitle();
            syncUpdateDate();

            const cBox = root.querySelector('.dashd-country-btns');
            let cList = [];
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
                [i18n.allCountries].concat(cList).forEach((countryLabel) => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'dashd-ui-btn dashd-country-btn' + (curCty === countryLabel ? ' active-btn' : '');
                    btn.dataset.country = countryLabel;
                    btn.textContent = countryLabel;
                    btn.onclick = () => {
                        curCty = btn.dataset.country || i18n.allCountries;
                        cBox.querySelectorAll('button').forEach((x) => x.classList.remove('active-btn'));
                        btn.classList.add('active-btn');
                        syncUpdateDate();
                        renderChart();
                        renderTable();
                    };
                    frag.appendChild(btn);
                });
                cBox.innerHTML = '';
                cBox.appendChild(frag);
            } else if (cBox) {
                cBox.style.display = 'none';
            }

            renderChart();
            renderTable();
        };

        const loadData = async () => {
            if (destroyed || !root.isConnected) return;
            const requestId = ++loadSequence;
            showLoader();
            hideError();
            syncPeriodControlVisibility();

            let url = `${config.ajax}?action=get_dashd_modern_data&key=${encodeURIComponent(config.key)}&lang=${encodeURIComponent(config.lang)}`;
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
            } else if (curY && curQ) {
                url += `&year=${encodeURIComponent(curY)}&q=${encodeURIComponent(curQ)}`;
            }

            try {
                const json = await requestJson(url);
                if (requestId !== loadSequence || !root.isConnected) return;
                if (json && json.success) {
                    if (json.data && Array.isArray(json.data.countries)) {
                        json.data.countries = sortCountriesByPreference(json.data.countries);
                    }
                    const displayData = filterNegativeValues(json.data);
                    if (viewMode === 'line' || isSingleIndicatorYearMode()) trendData = displayData;
                    else rawData = displayData;
                    if (json.data.year) curY = json.data.year;
                    if (json.data.quarter) curQ = json.data.quarter;
                    syncPeriodButtons();
                    syncMobileSelectors();
                    render();
                } else {
                    showError(makeUserError((json && json.data && json.data.msg) || i18n.errorServer), loadData);
                }
            } catch (error) {
                if (destroyed || !root.isConnected) return;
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

        // --- CSV Export ---

        const execCsv = () => {
            const rows = root.querySelectorAll('.dashd-table tr');
            if (!rows.length) return;
            const headers = rows[0].querySelectorAll('th');
            if (!headers.length) return;

            const csv = [];
            const headerRow = [];
            for (let j = 0; j < headers.length; j++) {
                if (headers[j].dataset.dashdCsvSkip === '1') continue;
                headerRow.push('"' + sanitizeCsvCell(headers[j].innerText.trim()).replace(/"/g, '""') + '"');
            }
            csv.push(headerRow.join(','));

            for (let i = 1; i < rows.length; i++) {
                const row = [];
                const cols = rows[i].querySelectorAll('td');
                for (let j = 0; j < cols.length; j++) {
                    if (cols[j].dataset.dashdCsvSkip === '1') continue;
                    const textDiv = cols[j].querySelector('div');
                    let cellVal = textDiv ? textDiv.innerText : cols[j].innerText;
                    if (j > 0) cellVal = cellVal.replace(/\s/g, '');
                    row.push('"' + sanitizeCsvCell(cellVal).replace(/"/g, '""') + '"');
                }
                csv.push(row.join(','));
            }

            const blob = new Blob(['\uFEFF' + csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
            const objectUrl = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = objectUrl;
            link.download = `analytics_export_${new Date().toISOString().slice(0, 10)}.csv`;
            link.click();
            setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
        };

        // --- PDF Export (lazy-loads jsPDF + DashDPdfReport on first click) ---

        const getPdfLegendEntries = () => {
            if (!chart || !chart.data) return [];
            const datasets = Array.isArray(chart.data.datasets) ? chart.data.datasets : [];
            const isDonut = chart.config && chart.config.type === 'doughnut';

            if (isDonut && datasets.length) {
                const labels = Array.isArray(chart.data.labels) ? chart.data.labels : [];
                const bg = datasets[0] && datasets[0].backgroundColor;
                const colors = Array.isArray(bg) ? bg : (Array.isArray(config.colors) ? config.colors : []);
                return labels.map((lbl, idx) => {
                    if (typeof chart.getDataVisibility === 'function' && !chart.getDataVisibility(idx)) return null;
                    const label = String(lbl ?? '').trim();
                    if (!label) return null;
                    return { label, color: normalizeLegendColor(colors[idx % Math.max(1, colors.length)] || '#94a3b8') };
                }).filter(Boolean);
            }

            const entries = [];
            datasets.forEach((dataset, idx) => {
                if (!chart.isDatasetVisible(idx)) return;
                const label = String(dataset && dataset.label !== undefined ? dataset.label : '').trim();
                if (!label) return;
                entries.push({ label, color: normalizeLegendColor(getLegendItemColor(dataset)) });
            });
            return entries;
        };

        const loadImageAsPngDataUrl = (url, maxDim = 600) => new Promise((resolve) => {
            const src = String(url || '').trim();
            if (!src) { resolve(null); return; }
            let settled = false;
            const done = (result) => { if (!settled) { settled = true; resolve(result); } };
            const timer = setTimeout(() => done(null), 3000);
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.decoding = 'sync';
            img.onload = () => {
                clearTimeout(timer);
                try {
                    let width = img.naturalWidth || 400;
                    let height = img.naturalHeight || 120;
                    if (width > maxDim || height > maxDim) {
                        const scale = maxDim / Math.max(width, height);
                        width = Math.max(1, Math.round(width * scale));
                        height = Math.max(1, Math.round(height * scale));
                    }
                    const canvas = document.createElement('canvas');
                    canvas.width = width;
                    canvas.height = height;
                    const ctx2d = canvas.getContext('2d');
                    if (!ctx2d) { done(null); return; }
                    ctx2d.fillStyle = '#ffffff';
                    ctx2d.fillRect(0, 0, width, height);
                    ctx2d.drawImage(img, 0, 0, width, height);
                    const dataUrl = canvas.toDataURL('image/png');
                    done(dataUrl && dataUrl !== 'data:,' ? { dataUrl, aspectRatio: width / Math.max(1, height) } : null);
                } catch (e) { done(null); }
            };
            img.onerror = () => { clearTimeout(timer); done(null); };
            img.src = src;
        });

        const buildPrintAxisOptions = (axis) => {
            if (!axis || typeof axis !== 'object') return axis;
            const next = { ...axis };
            if (axis.grid && typeof axis.grid === 'object') next.grid = { ...axis.grid, color: '#e2e8f0' };
            if (axis.title && typeof axis.title === 'object') next.title = { ...axis.title, color: '#334155' };
            if (axis.ticks && typeof axis.ticks === 'object') next.ticks = { ...axis.ticks, color: '#334155' };
            return next;
        };

        const capturePrintChartImage = () => {
            if (!chart || typeof Chart === 'undefined') return null;
            const isDonut = chart.config && chart.config.type === 'doughnut';
            const printWidth = isDonut ? 760 : 1120;
            const printHeight = isDonut ? 480 : 480;
            let offscreenChart = null;
            try {
                const printCanvas = document.createElement('canvas');
                printCanvas.width = printWidth;
                printCanvas.height = printHeight;
                const ctx2d = printCanvas.getContext('2d');
                if (!ctx2d) return null;

                const liveConfig = chart.config || {};
                const liveData = chart.data || { labels: [], datasets: [] };
                const clonedDatasets = (Array.isArray(liveData.datasets) ? liveData.datasets : []).map((ds, idx) => ({
                    ...ds,
                    data: Array.isArray(ds.data) ? ds.data.slice() : ds.data,
                    backgroundColor: Array.isArray(ds.backgroundColor) ? ds.backgroundColor.slice() : ds.backgroundColor,
                    borderColor: Array.isArray(ds.borderColor) ? ds.borderColor.slice() : ds.borderColor,
                    hidden: !chart.isDatasetVisible(idx),
                }));
                const liveOptions = liveConfig.options || {};
                const printScales = {};
                Object.keys(liveOptions.scales || {}).forEach((k) => {
                    printScales[k] = buildPrintAxisOptions(liveOptions.scales[k]);
                });

                offscreenChart = new Chart(ctx2d, {
                    type: liveConfig.type || 'bar',
                    data: { labels: Array.isArray(liveData.labels) ? liveData.labels.slice() : [], datasets: clonedDatasets },
                    options: {
                        ...liveOptions,
                        responsive: false,
                        maintainAspectRatio: false,
                        devicePixelRatio: 1,
                        animation: false,
                        color: '#334155',
                        borderColor: '#e2e8f0',
                        plugins: { ...(liveOptions.plugins || {}), legend: { display: false }, tooltip: { enabled: false } },
                        scales: printScales,
                    },
                    plugins: [{
                        id: 'dashdPrintWhiteBg',
                        beforeDraw: (inst) => {
                            const c = inst.ctx;
                            c.save();
                            c.fillStyle = '#ffffff';
                            c.fillRect(0, 0, inst.width, inst.height);
                            c.restore();
                        },
                    }],
                });
                offscreenChart.update('none');
                const dataUrl = printCanvas.toDataURL('image/png');
                if (dataUrl && dataUrl !== 'data:,') return { dataUrl, aspectRatio: printWidth / printHeight };
            } catch (e) {
                // Fall back to live canvas below.
            } finally {
                if (offscreenChart) { try { offscreenChart.destroy(); } catch (err) {} }
            }

            const liveCanvas = root.querySelector('.dashd-canvas');
            if (!liveCanvas || !liveCanvas.width || !liveCanvas.height) return null;
            try {
                const fb = document.createElement('canvas');
                fb.width = liveCanvas.width;
                fb.height = liveCanvas.height;
                const fbCtx = fb.getContext('2d');
                if (!fbCtx) return null;
                fbCtx.fillStyle = '#ffffff';
                fbCtx.fillRect(0, 0, fb.width, fb.height);
                fbCtx.drawImage(liveCanvas, 0, 0);
                const dataUrl = fb.toDataURL('image/png');
                return dataUrl && dataUrl !== 'data:,' ? { dataUrl, aspectRatio: fb.width / Math.max(1, fb.height) } : null;
            } catch (e) { return null; }
        };

        const execPdf = async (btn) => {
            if (!btn || pdfExportInProgress) return;
            const originalHTML = btn.innerHTML;
            const originalDisabled = btn.disabled;
            pdfExportInProgress = true;
            try {
                btn.disabled = true;
                btn.innerHTML = `${SPINNER_SVG} ${escapeHtml(i18n.wait)}`;

                const ready = await ensurePdfLibraries(config.pdfScripts);
                if (!ready) {
                    alert(i18n.pdfLibsLoading);
                    return;
                }

                const branding = (config.pdfBranding && typeof config.pdfBranding === 'object') ? config.pdfBranding : {};
                const titleEl = root.querySelector('.dashd-widget-title');
                const widgetTitle = (titleEl && titleEl.textContent) ? titleEl.textContent.trim() : (i18n.analyticsOverview || 'Analytics Overview');
                const effectiveMode = (chart && chart.config && chart.config.type === 'doughnut')
                    ? 'donut'
                    : ((chart && chart.config && chart.config.type === 'line') ? 'line' : (chart && chart.config && chart.config.type === 'bar' ? 'bar' : viewMode));
                const liveScales = (chart && chart.options && chart.options.scales) ? chart.options.scales : {};
                const hasLogAxis = Object.keys(liveScales).some((k) => liveScales[k] && liveScales[k].type === 'logarithmic');
                const effectiveScale = effectiveMode === 'donut' ? 'linear' : (hasLogAxis ? 'logarithmic' : 'linear');

                const dataForDate = (viewMode === 'line' || isSingleIndicatorYearMode()) ? trendData : rawData;
                const activeLastUpdated = !dataForDate
                    ? '--'
                    : (((curCty === i18n.allCountries || !dataForDate.last_updated_by_country) ? dataForDate.last_sync : dataForDate.last_updated_by_country[curCty]) || '--');

                const chartAsset = capturePrintChartImage();
                const model = window.DashDPdfReport.buildReportModel({
                    lang: config.lang,
                    widgetTitle,
                    viewMode: effectiveMode,
                    scaleMode: effectiveScale,
                    isSingleIndicatorYearMode: isSingleIndicatorYearMode(),
                    curCty,
                    allCountriesLabel: i18n.allCountries,
                    curY,
                    curQ,
                    trendData,
                    rawData,
                    lastUpdated: activeLastUpdated,
                    branding,
                    legendEntries: getPdfLegendEntries(),
                    chartAspectRatio: chartAsset ? chartAsset.aspectRatio : (1120 / 480),
                    i18n: { indicator: i18n.indicator, total: i18n.total, lastUpdated: i18n.lastUpdated },
                });

                const [logoAsset, registerFonts] = await Promise.all([
                    loadImageAsPngDataUrl(branding.logoUrl || ''),
                    typeof window.DashDPdfReport.loadFontsForModel === 'function'
                        ? window.DashDPdfReport.loadFontsForModel(model, branding.fontBaseUrl || '')
                        : Promise.resolve(null),
                ]);

                const { jsPDF } = window.jspdf;
                const pdf = window.DashDPdfReport.renderPdfDocument(jsPDF, model, {
                    chartImageDataUrl: chartAsset ? chartAsset.dataUrl : null,
                    chartAspectRatio: chartAsset ? chartAsset.aspectRatio : (1120 / 480),
                    logoImageDataUrl: logoAsset ? logoAsset.dataUrl : null,
                    logoAspectRatio: logoAsset ? logoAsset.aspectRatio : 3,
                    registerFonts,
                });
                pdf.save(model.filename);
            } catch (e) {
                console.error(e);
                alert(i18n.errorPdf);
            } finally {
                btn.innerHTML = originalHTML;
                btn.disabled = originalDisabled;
                pdfExportInProgress = false;
            }
        };

        // --- Event bindings ---

        const bindEvents = () => {
            root.querySelectorAll('.dashd-toggle-view .dashd-selector-label').forEach((el) => {
                el.onclick = function () {
                    const nextMode = String(this.dataset.type || '');
                    if (!nextMode || nextMode === viewMode) return;
                    viewMode = nextMode;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    syncPeriodControlVisibility();
                    showAvailableView();
                };
            });
            root.querySelectorAll('.dashd-toggle-scale .dashd-selector-label').forEach((el) => {
                el.onclick = function () {
                    const nextScale = String(this.dataset.scale || '');
                    if (!nextScale || nextScale === scaleMode) return;
                    scaleMode = nextScale;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            });
            root.querySelectorAll('.dashd-toggle-orientation .dashd-selector-label').forEach((el) => {
                el.onclick = function () {
                    const nextOrientation = String(this.dataset.orientation || '');
                    if (!nextOrientation || nextOrientation === barOrientation) return;
                    barOrientation = nextOrientation;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            });
            root.querySelectorAll('.dashd-toggle-stacked .dashd-selector-label').forEach((el) => {
                el.onclick = function () {
                    const nextStacked = String(this.dataset.stacked) === 'true';
                    if (nextStacked === barStacked) return;
                    barStacked = nextStacked;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            });

            if (controls.mobileViewSelect) {
                controls.mobileViewSelect.onchange = function () {
                    const nextMode = String(this.value || '');
                    if (!nextMode || nextMode === viewMode) return;
                    viewMode = nextMode;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    syncPeriodControlVisibility();
                    showAvailableView();
                };
            }
            if (controls.mobileScaleSelect) {
                controls.mobileScaleSelect.onchange = function () {
                    const nextScale = String(this.value || '');
                    if (!nextScale || nextScale === scaleMode) return;
                    scaleMode = nextScale;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            }
            if (controls.mobileOrientationSelect) {
                controls.mobileOrientationSelect.onchange = function () {
                    const nextOrientation = String(this.value || '');
                    if (!nextOrientation || nextOrientation === barOrientation) return;
                    barOrientation = nextOrientation;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            }
            if (controls.mobileStackedSelect) {
                controls.mobileStackedSelect.onchange = function () {
                    const nextStacked = String(this.value) === 'true';
                    if (nextStacked === barStacked) return;
                    barStacked = nextStacked;
                    syncDesktopSelectors();
                    syncMobileSelectors();
                    renderChart();
                };
            }
            if (controls.mobileYearSelect) {
                controls.mobileYearSelect.onchange = function () {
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
                controls.mobileQuarterSelect.onchange = function () {
                    const nextQuarter = String(this.value || '');
                    if (!nextQuarter || nextQuarter === String(curQ) || !getAvailableQuartersForYear(curY).includes(nextQuarter)) return;
                    curQ = nextQuarter;
                    syncPeriodButtons();
                    syncMobileSelectors();
                    scheduleLoadData();
                };
            }

            const toggleBtn = root.querySelector('.dashd-table-toggle');
            const tableWrap = root.querySelector('.dashd-table-wrapper');
            if (toggleBtn && tableWrap) {
                toggleBtn.onclick = function () {
                    const ham = this.querySelector('.dashd-hamburger');
                    const isHidden = tableWrap.style.display === 'none';
                    tableWrap.style.display = isHidden ? 'block' : 'none';
                    if (ham) ham.classList.toggle('open', isHidden);
                    this.setAttribute('aria-expanded', isHidden ? 'true' : 'false');
                };
            }

            const isGated = Boolean(config.isGated);
            let pendingAction = null;
            const modal = root.querySelector('.dashd-modal-overlay');
            const form = modal ? modal.querySelector('.dashd-gated-form') : null;
            const errorDiv = modal ? modal.querySelector('.dashd-gated-error') : null;
            const emailInput = modal ? modal.querySelector('.dashd-gated-email') : null;
            const hpInput = modal ? modal.querySelector('.dashd-gated-hp') : null;
            const submitBtn = modal ? modal.querySelector('.dashd-gated-submit') : null;

            const closeModal = () => { if (modal) modal.classList.remove('active'); };

            const handleExport = (action, btn) => {
                if (!isGated || safeStorageGet('dashd_unlocked')) {
                    action === 'csv' ? execCsv() : execPdf(btn);
                } else if (modal) {
                    pendingAction = action;
                    modal.classList.add('active');
                    if (errorDiv) errorDiv.style.display = 'none';
                    if (emailInput) emailInput.focus();
                }
            };

            if (isGated && modal && form && submitBtn && emailInput) {
                const closeBtn = modal.querySelector('.dashd-modal-close');
                if (closeBtn) closeBtn.onclick = closeModal;
                modal.addEventListener('click', (e) => { if (e.target === modal) closeModal(); });
                modal.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeModal(); });

                form.onsubmit = async (e) => {
                    e.preventDefault();
                    const em = emailInput.value.trim();
                    const hp = hpInput ? hpInput.value.trim() : '';
                    if (!em || !em.includes('@')) {
                        if (errorDiv) { errorDiv.textContent = i18n.invalidEmail; errorDiv.style.display = 'block'; }
                        return;
                    }
                    submitBtn.innerHTML = `${SPINNER_SVG} ${escapeHtml(i18n.verifying)}`;
                    submitBtn.disabled = true;
                    if (errorDiv) errorDiv.style.display = 'none';

                    const fd = new FormData();
                    fd.append('action', 'dashd_capture_lead');
                    fd.append('email', em);
                    fd.append('hp', hp);
                    fd.append('type', pendingAction || 'pdf');
                    fd.append('source', config.key);
                    fd.append('nonce', config.leadNonce || '');

                    try {
                        const res = await fetch(config.ajax, { method: 'POST', body: fd });
                        const data = await res.json();
                        if (data && data.success) {
                            safeStorageSet('dashd_unlocked', '1');
                            closeModal();
                            pendingAction === 'csv' ? execCsv() : execPdf(root.querySelector('.dashd-export-pdf'));
                        } else if (errorDiv) {
                            errorDiv.textContent = (data && data.data && data.data.msg) ? data.data.msg : i18n.errorGeneral;
                            errorDiv.style.display = 'block';
                        }
                    } catch (err) {
                        if (errorDiv) { errorDiv.textContent = i18n.errorServer; errorDiv.style.display = 'block'; }
                    } finally {
                        submitBtn.textContent = i18n.unlockAndDownload;
                        submitBtn.disabled = false;
                    }
                };
            }

            const csvBtn = root.querySelector('.dashd-export-csv');
            if (csvBtn) csvBtn.onclick = () => handleExport('csv', csvBtn);
            const pdfBtn = root.querySelector('.dashd-export-pdf');
            if (pdfBtn) pdfBtn.onclick = () => handleExport('pdf', pdfBtn);
        };

        const onThemeChange = (dark) => {
            if (destroyed || !root.isConnected || dark === chartThemeDark) return;
            chartThemeDark = dark;
            if (chart) renderChart();
        };

        const init = async () => {
            showLoader();
            chartThemeDark = isDarkChartTheme();
            themeListeners.add(onThemeChange);

            let attempts = 0;
            while (typeof Chart === 'undefined' && attempts < 30) {
                await new Promise((r) => setTimeout(r, 100));
                attempts++;
            }
            if (destroyed || !root.isConnected) return;
            if (typeof Chart === 'undefined') {
                showError(makeUserError(i18n.errorServer), runInit);
                return;
            }

            if (!eventsBound) {
                bindEvents();
                eventsBound = true;
            }

            try {
                let periodsUrl = `${config.ajax}?action=get_dashd_periods_split&key=${encodeURIComponent(config.key)}`;
                if (config.sourcePreviewNonce) periodsUrl += `&source_preview_nonce=${encodeURIComponent(config.sourcePreviewNonce)}`;
                if (Array.isArray(config.indicatorSpecs) && config.indicatorSpecs.length) {
                    periodsUrl += `&indicators=${encodeURIComponent(config.indicatorSpecs.join(','))}`;
                } else if (Array.isArray(config.indicatorIds) && config.indicatorIds.length) {
                    periodsUrl += `&indicators=${encodeURIComponent(config.indicatorIds.join(','))}`;
                }
                periodsUrl = appendPeriodRangeParams(periodsUrl);
                const pJson = await requestJson(periodsUrl);
                if (destroyed || !root.isConnected) return;

                if (pJson && pJson.success && Array.isArray(pJson.data && pJson.data.years) && pJson.data.years.length) {
                    periodYears = pJson.data.years.slice().sort((a, b) => Number(b) - Number(a)).map(String);
                    const rawQuarters = Array.isArray(pJson.data.quarters) ? pJson.data.quarters : [];
                    periodQuarters = rawQuarters
                        .map((v) => String(v || '').toUpperCase())
                        .filter((v) => ['Q1', 'Q2', 'Q3', 'Q4'].includes(v))
                        .sort((a, b) => b.localeCompare(a));
                    if (!periodQuarters.length) periodQuarters = ['Q4', 'Q3', 'Q2', 'Q1'];

                    const mapFromApi = (pJson.data.year_quarters && typeof pJson.data.year_quarters === 'object') ? pJson.data.year_quarters : {};
                    periodYearQuarterMap = {};
                    periodYears.forEach((year) => {
                        const fromMap = Array.isArray(mapFromApi[year]) ? mapFromApi[year].map((v) => String(v || '').toUpperCase()) : [];
                        const normalized = periodQuarters.filter((q) => fromMap.includes(q));
                        periodYearQuarterMap[year] = normalized.length ? normalized : periodQuarters.slice();
                    });

                    const latest = (pJson.data.latest && typeof pJson.data.latest === 'object') ? pJson.data.latest : {};
                    const latestYear = String(latest.year || '');
                    const latestQuarter = String(latest.quarter || '').toUpperCase();
                    curY = periodYears.includes(latestYear) ? latestYear : (periodYears[0] || null);
                    const availableForCurrent = getAvailableQuartersForYear(curY);
                    curQ = availableForCurrent.includes(latestQuarter) ? latestQuarter : (availableForCurrent[0] || periodQuarters[0] || null);
                    ensureValidQuarterForYear();

                    if (controls.yearButtonsBox && controls.quarterButtonsBox) {
                        controls.yearButtonsBox.innerHTML = periodYears.map((y) => `<button type="button" class="dashd-ui-btn ${String(y) === String(curY) ? 'active-btn' : ''}" data-v="${escapeHtml(y)}">${escapeHtml(y)}</button>`).join('');
                        renderQuarterControlsForCurrentYear();
                        controls.yearButtonsBox.querySelectorAll('button').forEach((b) => {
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
                    showError(makeUserError(i18n.noPeriods), runInit);
                }
            } catch (error) {
                if (destroyed || !root.isConnected) return;
                showError(error, runInit);
            }
        };

        const runInit = () => {
            if (destroyed || !root.isConnected) return;
            if (initPromise) return initPromise;
            initPromise = init().catch((error) => {
                if (destroyed || !root.isConnected) return;
                showError(error, runInit);
            }).finally(() => { initPromise = null; });
            return initPromise;
        };

        const dispose = () => {
            if (destroyed) return;
            destroyed = true;
            ++loadSequence;
            themeListeners.delete(onThemeChange);
            widgetTimers.forEach((timer) => clearTimeout(timer));
            widgetTimers.clear();
            root.removeEventListener('dashd-reinit', runInit);
            if (chart) { chart.destroy(); chart = null; }
            sparklines.forEach((item) => item.destroy());
            sparklines = [];
            lifecycle.unregister(root);
            delete root.dataset.dashdInited;
        };

        lifecycle.register(root, dispose);
        root.addEventListener('dashd-reinit', runInit);
        runInit();
        return true;
    };

    const mountAll = (scope) => {
        const container = scope || document;
        container.querySelectorAll('.dashd-widget-container[data-dashd-config]').forEach((el) => mountWidget(el));
    };

    window.DashDWidgetRuntime = {
        mount: mountWidget,
        mountAll,
        loadScriptOnce,
        sanitizeCsvCell,
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => mountAll(document), { once: true });
    } else {
        mountAll(document);
    }
})();
