<?php if (!defined('ABSPATH')) exit; ?>            let pdfExportInProgress = false;
            const execPdf = async (btn) => {
                if (!btn || pdfExportInProgress) return;
                if (!window.jspdf || typeof window.jspdf.jsPDF !== 'function' || !window.DashDPdfReport) {
                    alert(i18n.pdfLibsLoading);
                    return;
                }

                const originalHTML = btn.innerHTML;
                const originalDisabled = btn.disabled;

                const getPdfLegendEntries = () => {
                    if (!chart || !chart.data) return [];
                    const datasets = Array.isArray(chart.data.datasets) ? chart.data.datasets : [];
                    const entries = [];

                    datasets.forEach((dataset, datasetIndex) => {
                        if (!chart.isDatasetVisible(datasetIndex)) return;
                        const label = String(dataset && dataset.label !== undefined ? dataset.label : '').trim();
                        if (!label) return;
                        const color = normalizeLegendColor(getLegendItemColor(dataset));
                        entries.push({ label, color });
                    });

                    return entries;
                };

                const loadImageAsPngDataUrl = (url, maxDim = 600) => new Promise((resolve) => {
                    const src = String(url || '').trim();
                    if (!src) {
                        resolve(null);
                        return;
                    }

                    let settled = false;
                    const done = (result) => {
                        if (settled) return;
                        settled = true;
                        resolve(result);
                    };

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
                            if (!ctx2d) {
                                done(null);
                                return;
                            }
                            ctx2d.fillStyle = '#ffffff';
                            ctx2d.fillRect(0, 0, width, height);
                            ctx2d.drawImage(img, 0, 0, width, height);
                            const dataUrl = canvas.toDataURL('image/png');
                            if (!dataUrl || dataUrl === 'data:,') {
                                done(null);
                                return;
                            }
                            done({ dataUrl, aspectRatio: width / Math.max(1, height) });
                        } catch (e) {
                            done(null);
                        }
                    };

                    img.onerror = () => {
                        clearTimeout(timer);
                        done(null);
                    };

                    img.src = src;
                });

                const buildPrintAxisOptions = (axis) => {
                    if (!axis || typeof axis !== 'object') return axis;
                    const printTextColor = '#334155';
                    const printGridColor = '#e2e8f0';
                    const next = { ...axis };
                    if (axis.grid && typeof axis.grid === 'object') {
                        next.grid = { ...axis.grid, color: printGridColor };
                    }
                    if (axis.title && typeof axis.title === 'object') {
                        next.title = { ...axis.title, color: printTextColor };
                    }
                    if (axis.ticks && typeof axis.ticks === 'object') {
                        next.ticks = { ...axis.ticks, color: printTextColor };
                    }
                    return next;
                };

                const capturePrintChartImage = () => {
                    if (!chart || typeof Chart === 'undefined') return null;

                    const printWidth = 1120;
                    const printHeight = 480;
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
                        const liveScales = liveOptions.scales || {};
                        const printScales = {};
                        Object.keys(liveScales).forEach((axisKey) => {
                            printScales[axisKey] = buildPrintAxisOptions(liveScales[axisKey]);
                        });

                        const whiteBgPlugin = {
                            id: 'dashdPrintWhiteBg',
                            beforeDraw: (chartInstance) => {
                                const c = chartInstance.ctx;
                                c.save();
                                c.fillStyle = '#ffffff';
                                c.fillRect(0, 0, chartInstance.width, chartInstance.height);
                                c.restore();
                            },
                        };

                        offscreenChart = new Chart(ctx2d, {
                            type: liveConfig.type || 'bar',
                            data: {
                                labels: Array.isArray(liveData.labels) ? liveData.labels.slice() : [],
                                datasets: clonedDatasets,
                            },
                            options: {
                                ...liveOptions,
                                responsive: false,
                                maintainAspectRatio: false,
                                devicePixelRatio: 1,
                                animation: false,
                                color: '#334155',
                                borderColor: '#e2e8f0',
                                plugins: {
                                    ...(liveOptions.plugins || {}),
                                    legend: { display: false },
                                    tooltip: { enabled: false },
                                },
                                scales: printScales,
                            },
                            plugins: [whiteBgPlugin],
                        });

                        offscreenChart.update('none');
                        const dataUrl = printCanvas.toDataURL('image/png');
                        if (dataUrl && dataUrl !== 'data:,') {
                            return { dataUrl, aspectRatio: printWidth / printHeight };
                        }
                    } catch (e) {
                        // Fall back to live canvas snapshot below.
                    } finally {
                        if (offscreenChart) {
                            try { offscreenChart.destroy(); } catch (destroyErr) {}
                        }
                    }

                    const liveCanvas = root.querySelector('.dashd-canvas');
                    if (!liveCanvas || !liveCanvas.width || !liveCanvas.height) return null;
                    try {
                        const fallbackCanvas = document.createElement('canvas');
                        fallbackCanvas.width = liveCanvas.width;
                        fallbackCanvas.height = liveCanvas.height;
                        const fbCtx = fallbackCanvas.getContext('2d');
                        if (!fbCtx) return null;
                        fbCtx.fillStyle = '#ffffff';
                        fbCtx.fillRect(0, 0, fallbackCanvas.width, fallbackCanvas.height);
                        fbCtx.drawImage(liveCanvas, 0, 0);
                        const dataUrl = fallbackCanvas.toDataURL('image/png');
                        if (dataUrl && dataUrl !== 'data:,') {
                            return { dataUrl, aspectRatio: fallbackCanvas.width / Math.max(1, fallbackCanvas.height) };
                        }
                    } catch (e) {
                        return null;
                    }
                    return null;
                };

                const getActiveLastUpdated = () => {
                    const data = (viewMode === 'line' || isSingleIndicatorYearMode()) ? trendData : rawData;
                    if (!data) return '--';
                    const date = (curCty === i18n.allCountries || !data.last_updated_by_country)
                        ? data.last_sync
                        : data.last_updated_by_country[curCty];
                    return date || '--';
                };

                pdfExportInProgress = true;
                try {
                    btn.disabled = true;
                    btn.innerHTML = `<span class="dashicons dashicons-update" style="animation: spin 2s linear infinite;"></span> ${escapeHtml(i18n.wait)}`;

                    const branding = (config && config.pdfBranding && typeof config.pdfBranding === 'object')
                        ? config.pdfBranding
                        : {};
                    const titleEl = root.querySelector('.dashd-widget-title');
                    const widgetTitle = titleEl && titleEl.textContent
                        ? titleEl.textContent.trim()
                        : (i18n.analyticsOverview || 'Analytics Overview');

                    const effectiveMode = (chart && chart.config && chart.config.type === 'doughnut')
                        ? 'donut'
                        : ((chart && chart.config && chart.config.type === 'line') ? 'line' : (chart && chart.config && chart.config.type === 'bar' ? 'bar' : viewMode));
                    const liveScales = chart && chart.options && chart.options.scales ? chart.options.scales : {};
                    const hasLogAxis = Object.keys(liveScales).some((k) => liveScales[k] && liveScales[k].type === 'logarithmic');
                    const effectiveScale = effectiveMode === 'donut' ? 'linear' : (hasLogAxis ? 'logarithmic' : 'linear');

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
                        lastUpdated: getActiveLastUpdated(),
                        branding,
                        legendEntries: getPdfLegendEntries(),
                        chartAspectRatio: chartAsset ? chartAsset.aspectRatio : (1120 / 480),
                        i18n: {
                            indicator: i18n.indicator,
                            total: i18n.total,
                            lastUpdated: i18n.lastUpdated,
                        },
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
