<?php if (!defined('ABSPATH')) exit; ?>        const getLineDataForCountry = (indName) => {
            let historyData = new Array(trendData.periods.length).fill(null);
            if (curCty === i18n.allCountries) {
                trendData.countries.forEach(c => {
                    if (trendData.indicators[indName][c]) {
                        trendData.indicators[indName][c].forEach((val, idx) => {
                            if (val !== null && val !== undefined) historyData[idx] = (historyData[idx] ?? 0) + Number(val);
                        });
                    }
                });
            } else {
                if (trendData.indicators[indName][curCty]) { historyData = trendData.indicators[indName][curCty]; }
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
                if (meta && String(meta.type || '') === 'annual' && meta.year) {
                    return String(meta.year);
                }
                if (meta && meta.year && meta.quarter) {
                    return `${String(meta.quarter).toUpperCase()} ${String(meta.year)}`;
                }

                const fallback = String(periodLabel || '').trim();
                const match = fallback.match(/^(Q[1-4])\s+(\d{4})$/i);
                if (match && String(match[1]).toUpperCase() === 'Q4') {
                    return String(match[2]);
                }
                return fallback;
            });

            const valuesByCountry = {};
            countries.forEach((country) => {
                const series = (trendData.indicators[indicatorName] && trendData.indicators[indicatorName][country])
                    ? trendData.indicators[indicatorName][country]
                    : [];
                valuesByCountry[country] = periodKeys.map((periodIdx) => {
                    if (series[periodIdx] === null) return null;
                    const raw = Number(series[periodIdx] ?? 0);
                    return Number.isFinite(raw) ? raw : 0;
                });
            });

            return { indicatorName, yearsAsc: periodKeys, yearLabels: periodLabels, countries, valuesByCountry };
        };

        const renderChart = () => {
            if (typeof Chart === 'undefined') {
                hideLoader();
                return;
            }
            if (chart) { chart.destroy(); chart = null; }
            const htmlLegend = root.querySelector('.dashd-html-legend');
            if (htmlLegend) {
                htmlLegend.innerHTML = '';
                htmlLegend.style.display = 'none';
            }
            const canvas = root.querySelector('.dashd-canvas');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            let d = { labels: [], datasets: [] };

            let maxVal = 0; let y1Max = 0; let useSecondaryAxis = false;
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
                const lineMetas = Object.keys(trendData.indicators).map((ind, idx) => {
                    const hData = getLineDataForCountry(ind);
                    const dsMax = Math.max(...hData.map(v => Math.abs(Number(v) || 0)));
                    return { ind, idx, hData, dsMax };
                });

                const secondarySet = new Set();
                const positiveMetas = lineMetas.filter(m => m.dsMax > 0);

                // Stable axis assignment for many line series:
                // split by the largest gap in order-of-magnitude, so similar datasets share one scale.
                if (lineMetas.length > 3 && positiveMetas.length >= 2) {
                    const sorted = [...positiveMetas].sort((a, b) => {
                        if (a.dsMax === b.dsMax) {
                            return String(a.ind).localeCompare(String(b.ind));
                        }
                        return a.dsMax - b.dsMax;
                    });

                    const minMax = sorted[0].dsMax;
                    const maxMax = sorted[sorted.length - 1].dsMax;
                    const spreadRatio = minMax > 0 ? (maxMax / minMax) : 1;

                    let bestGap = 0;
                    let bestSplitIdx = -1;
                    for (let i = 0; i < sorted.length - 1; i++) {
                        const cur = Math.log10(Math.max(sorted[i].dsMax, 1e-12));
                        const next = Math.log10(Math.max(sorted[i + 1].dsMax, 1e-12));
                        const gap = next - cur;
                        if (gap > bestGap) {
                            bestGap = gap;
                            bestSplitIdx = i;
                        }
                    }

                    const shouldSplit = spreadRatio >= 20 && bestGap >= 0.6 && bestSplitIdx >= 0;
                    if (shouldSplit) {
                        const lowCluster = sorted.slice(0, bestSplitIdx + 1);
                        const highCluster = sorted.slice(bestSplitIdx + 1);
                        if (lowCluster.length > 0 && highCluster.length > 0) {
                            lowCluster.forEach(m => secondarySet.add(m.ind));
                        }
                    }
                }

                useSecondaryAxis = secondarySet.size > 0;

                lineMetas.forEach((meta) => {
                    const onSecondary = secondarySet.has(meta.ind);
                    if (onSecondary) {
                        if (meta.dsMax > y1Max) y1Max = meta.dsMax;
                    } else {
                        if (meta.dsMax > maxVal) maxVal = meta.dsMax;
                    }

                    const colorHex = config.colors[meta.idx % config.colors.length].trim();
                    const bgColor = (colorHex.length === 7) ? colorHex + '66' : colorHex;

                    d.datasets.push({
                        label: meta.ind,
                        data: meta.hData,
                        borderColor: colorHex,
                        backgroundColor: bgColor,
                        borderWidth: config.weight,
                        fill: true,
                        tension: 0.3,
                        yAxisID: onSecondary ? 'y1' : 'y'
                    });
                });
            } else if (isSingleIndicatorYearMode() && trendData && trendData.indicators) {
                const annual = buildSingleIndicatorYearData();
                if (annual) {
                    d.labels = annual.yearLabels && annual.yearLabels.length
                        ? annual.yearLabels
                        : annual.yearsAsc.map((y) => String(y));
                    const isStackedYear = (curCty === i18n.allCountries && barStacked);

                    if (isStackedYear) {
                        annual.yearsAsc.forEach((_, yearIdx) => {
                            let sum = 0;
                            annual.countries.forEach((country) => {
                                sum += Number(annual.valuesByCountry[country]?.[yearIdx] || 0);
                            });
                            if (Math.abs(sum) > maxVal) maxVal = Math.abs(sum);
                        });

                        annual.countries.forEach((country, countryIdx) => {
                            d.datasets.push({
                                label: country,
                                data: annual.valuesByCountry[country] || [],
                                backgroundColor: getCountryColor(country, countryIdx),
                                borderRadius: getStackSegmentRadius(countryIdx, annual.valuesByCountry, annual.countries, stackedSegmentOrientation),
                                borderSkipped: false
                            });
                        });
                    } else if (curCty === i18n.allCountries) {
                        annual.countries.forEach((country, countryIdx) => {
                            const vals = annual.valuesByCountry[country] || annual.yearsAsc.map(() => 0);
                            vals.forEach((v) => {
                                if (Math.abs(v) > maxVal) maxVal = Math.abs(v);
                            });
                            d.datasets.push({
                                label: country,
                                data: vals,
                                backgroundColor: getCountryColor(country, countryIdx),
                                borderRadius: getFullBarRadius(),
                                borderSkipped: false,
                                categoryPercentage: GROUPED_CATEGORY_PERCENTAGE,
                                barPercentage: GROUPED_BAR_PERCENTAGE
                            });
                        });
                    } else {
                        const vals = annual.valuesByCountry[curCty] || annual.yearsAsc.map(() => 0);
                        vals.forEach((v) => {
                            if (Math.abs(v) > maxVal) maxVal = Math.abs(v);
                        });
                        d.datasets.push({
                            label: curCty,
                            data: vals,
                            backgroundColor: getCountryColor(curCty, 0),
                            borderRadius: getFullBarRadius(),
                            borderSkipped: false
                        });
                    }
                }
            } else if (rawData && rawData.indicators) {
                const inds = Object.keys(rawData.indicators);
                d.labels = inds;

                if (isStackedBar) {
                    inds.forEach(ind => {
                        let sum = 0;
                        rawData.countries.forEach(c => sum += (rawData.indicators[ind][c] || 0));
                        if (Math.abs(sum) > maxVal) maxVal = Math.abs(sum);
                    });

                    const stackedValuesByCountry = {};
                    rawData.countries.forEach((countryName) => {
                        stackedValuesByCountry[countryName] = inds.map((ind) => rawData.indicators[ind]?.[countryName] === null ? null : Number(rawData.indicators[ind]?.[countryName] || 0));
                    });

                    rawData.countries.forEach((c, i) => {
                        const vals = inds.map(ind => rawData.indicators[ind][c] === null ? null : (rawData.indicators[ind][c] || 0));
                        d.datasets.push({
                            label: c,
                            data: vals,
                            backgroundColor: getCountryColor(c, i),
                            borderRadius: getStackSegmentRadius(i, stackedValuesByCountry, rawData.countries, stackedSegmentOrientation),
                            borderSkipped: false
                        });
                    });
                } else {
                    const isGroupedCountryBars = (viewMode === 'bar' && curCty === i18n.allCountries);
                    if (isGroupedCountryBars) {
                        rawData.countries.forEach((country, countryIdx) => {
                            const vals = inds.map((ind) => rawData.indicators[ind]?.[country] === null ? null : Number(rawData.indicators[ind]?.[country] || 0));
                            vals.forEach((v) => {
                                if (Math.abs(v) > maxVal) maxVal = Math.abs(v);
                            });
                            d.datasets.push({
                                label: country,
                                data: vals,
                                backgroundColor: getCountryColor(country, countryIdx),
                                borderRadius: getFullBarRadius(),
                                borderSkipped: false,
                                categoryPercentage: GROUPED_CATEGORY_PERCENTAGE,
                                barPercentage: GROUPED_BAR_PERCENTAGE
                            });
                        });
                    } else {
                        const vals = inds.map((i) => {
                            const v = curCty === i18n.allCountries
                                ? Object.values(rawData.indicators[i]).reduce((a, b) => a + b, 0)
                                : (rawData.indicators[i][curCty] === null ? null : (rawData.indicators[i][curCty] || 0));
                            if (Math.abs(v) > maxVal) maxVal = Math.abs(v);
                            return v;
                        });
                        const bgColor = (viewMode === 'bar' && curCty !== i18n.allCountries)
                            ? getCountryColor(curCty, 0)
                            : config.colors;
                        const barDataset = { label: curCty, data: vals, backgroundColor: bgColor };
                        if (viewMode === 'bar') {
                            barDataset.borderRadius = getFullBarRadius();
                            barDataset.borderSkipped = false;
                        }
                        d.datasets.push(barDataset);
                    }
                }
            }

            const chartHasNegativeValues = hasNegativeValues(d);
            const effectiveViewMode = (viewMode === 'donut' && chartHasNegativeValues) ? 'bar' : viewMode;
            const effectiveScaleMode = (scaleMode === 'logarithmic' && chartHasNegativeValues) ? 'linear' : scaleMode;
            const effectiveBarIndexAxis = effectiveViewMode === 'bar' ? barIndexAxis : 'x';
            const effectiveIsBarVertical = effectiveViewMode === 'bar' && effectiveBarIndexAxis === 'x';
            const qualityWarningDetails = [];
            if (viewMode === 'donut' && chartHasNegativeValues) {
                qualityWarningDetails.push(i18n.donutNegativeFallback);
            }
            if (scaleMode === 'logarithmic' && chartHasNegativeValues) {
                qualityWarningDetails.push(i18n.logNegativeFallback);
            }
            updateDataQualityWarning(chartHasNegativeValues, qualityWarningDetails);

            d.datasets = d.datasets.map((dataset, datasetIndex) => {
                const labelPart = (typeof dataset.label === 'string' && dataset.label !== '') ? dataset.label : String(datasetIndex);
                const legendKey = `${viewMode}|${curCty}|${labelPart}`;
                const warnedDataset = applyNegativeDatasetWarnings(dataset, effectiveViewMode);
                return {
                    ...warnedDataset,
                    _dashdLegendKey: legendKey,
                    hidden: hiddenLegendKeys.has(legendKey)
                };
            });
            const useFlagLegend = shouldUseFlagLegend(d);

            const locUnits = axisDict[config.lang] || axisDict['en'];
            let unitText = '', div = 1;
            if (maxVal >= 1e9) { unitText = locUnits.b; div = 1e9; }
            else if (maxVal >= 1e6) { unitText = locUnits.m; div = 1e6; }
            else if (maxVal >= 1e3) { unitText = locUnits.k; div = 1e3; }

            const textColor = chartThemeDark ? '#94a3b8' : '#666';
            const gridColor = chartThemeDark ? '#334155' : '#e5e5e5';
            const valueAxisConfig = {
                type: effectiveScaleMode, stacked: isStackedBar,
                title: { display: unitText !== '', text: unitText, font: { weight: 'bold', size: 13 }, color: textColor },
                ticks: { callback: function(value) { return formatNum(value / div); } }
            };

            let y1Config = null;
            if (useSecondaryAxis) {
                let unitText1 = '', div1 = 1;
                if (y1Max >= 1e9) { unitText1 = locUnits.b; div1 = 1e9; }
                else if (y1Max >= 1e6) { unitText1 = locUnits.m; div1 = 1e6; }
                else if (y1Max >= 1e3) { unitText1 = locUnits.k; div1 = 1e3; }

                y1Config = {
                    type: effectiveScaleMode, position: 'right', grid: { drawOnChartArea: false },
                    title: { display: unitText1 !== '', text: unitText1, font: { weight: 'bold', size: 12 }, color: textColor },
                    ticks: { color: textColor, callback: function(value) { return formatNum(value / div1); } }
                };
            }

            // Keep theme colors local to this chart, not Chart.defaults.
            valueAxisConfig.grid = { color: gridColor };
            valueAxisConfig.title.color = textColor;
            valueAxisConfig.ticks.color = textColor;

            if (y1Config) {
                y1Config.grid.color = gridColor;
                y1Config.title.color = textColor;
                y1Config.ticks.color = textColor;
            }

            const categoryAxisConfig = {
                stacked: isStackedBar,
                reverse: reverseCategoryAxis,
                grid: { color: gridColor },
                ticks: {
                    color: textColor,
                    autoSkip: true,
                    callback: function(value) {
                        const label = (this && typeof this.getLabelForValue === 'function')
                            ? this.getLabelForValue(value)
                            : value;
                        return wrapAxisLabel(label);
                    }
                }
            };

            // 2. ИНИЦИАЛИЗИРУЕМ ГРАФИК С УЧЕТОМ ВСЕХ НАСТРОЕК (LIN/LOG, ТЫСЯЧИ/МИЛЛИОНЫ И ТЕМА)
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
                                generateLabels: function(chartInstance) {
                                    const baseGenerator = Chart.defaults.plugins.legend.labels.generateLabels;
                                    const items = typeof baseGenerator === 'function' ? baseGenerator(chartInstance) : [];
                                    return items.map((item) => {
                                        const ds = chartInstance && chartInstance.data && chartInstance.data.datasets
                                            ? chartInstance.data.datasets[item.datasetIndex]
                                            : null;
                                        if (viewMode === 'line' && ds && ds.yAxisID === 'y1') {
                                            item.text = `${item.text} [Right]`;
                                        }
                                        return item;
                                    });
                                }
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
                            }
                        },
                        tooltip: {
                            callbacks: {
	                                label: function(context) {
	                                    let label = context.dataset.label || '';
	                                    if (label) label += ': ';
	                                    label += formatNum(context.raw);
	                                    return label;
	                                },
                                afterLabel: function(context) {
                                    return dataWarningsEnabled && isNegativeContextValue(context) ? i18n.negativeValueTooltip : '';
                                }
	                            }
	                        }
	                    },
	                    scales: effectiveViewMode !== 'donut' ? (effectiveViewMode === 'bar'
	                        ? (effectiveIsBarVertical
	                            ? { x: categoryAxisConfig, y: valueAxisConfig }
	                            : { x: valueAxisConfig, y: categoryAxisConfig })
                        : {
                            x: categoryAxisConfig,
                            y: valueAxisConfig,
                            ...(useSecondaryAxis ? { y1: y1Config } : {})
                        }) : {}
                }
            });
            renderFlagLegend(d);

            // Fallback: never leave transparent loader over canvas interactions.
            widgetTimeout(hideLoader, 350);
        };

        const renderTable = () => {
            cancelWidgetTimeout(sparklineTimer);
            sparklineTimer = null;
            const thead = root.querySelector('.dashd-thead');
            const tbody = root.querySelector('.dashd-tbody');
            if (!thead || !tbody) return;

            sparklines.forEach(c => c.destroy()); sparklines = [];

            if (viewMode === 'line' && trendData && trendData.periods) {
                thead.innerHTML = `<th>${escapeHtml(i18n.indicator)}</th>` + trendData.periods.map(p => `<th>${escapeHtml(p)}</th>`).join('') + `<th style="width:120px;">${escapeHtml(i18n.trend)}</th>`;

                tbody.innerHTML = Object.keys(trendData.indicators).map((ind, i) => {
                    const historyData = getLineDataForCountry(ind);
                    const cells = historyData.map((v, idx) => {
                        let qoqHtml = '';
                        if (idx > 0) {
                            let prev = historyData[idx-1];
                            if (v !== null && prev !== null && prev !== 0) {
                                let pct = ((v - prev) / Math.abs(prev)) * 100;
                                let color = pct >= 0 ? '#10b981' : '#ef4444';
                                let arrow = pct >= 0 ? '&#9650;' : '&#9660;';
                                let bg = pct >= 0 ? 'rgba(16, 185, 129, 0.1)' : 'rgba(239, 68, 68, 0.1)';
                                if (pct !== 0) {
                                    qoqHtml = `<div style="font-size:10px; color:${color}; background:${bg}; padding: 2px 5px; border-radius: 4px; display:inline-block; margin-top:4px; font-weight:600;">${arrow} ${Math.abs(pct).toFixed(1)}%</div>`;
                                }
                            }
                        }
	                        return `<td>${renderValueWithWarning(v)}${qoqHtml}</td>`;
                    }).join('');

                    const color = config.colors[i % config.colors.length].trim();
                    const indEsc = escapeHtml(ind);
                    const colorEsc = escapeHtml(color);
                    return `<tr><td><strong>${indEsc}</strong></td>${cells}<td><div style="height:35px; width:120px; position:relative; margin: 0 auto;"><canvas class="dashd-sparkline" data-ind="${indEsc}" data-color="${colorEsc}" width="120" height="35" style="width:120px; height:35px; display:block;"></canvas></div></td></tr>`;
                }).join('');

                sparklineTimer = widgetTimeout(() => {
                    sparklineTimer = null;
                    root.querySelectorAll('.dashd-sparkline').forEach(canvas => {
                        if (!canvas.isConnected || !trendData) return;
                        const ind = canvas.dataset.ind; const color = canvas.dataset.color; const hData = getLineDataForCountry(ind);
                        const numericValues = hData.filter((value) => value !== null && Number.isFinite(Number(value))).map(Number);
                        let sparklineScale = { display: false };
                        if (numericValues.length) {
                            const minVal = Math.min(...numericValues);
                            const maxVal = Math.max(...numericValues);
                            const span = maxVal - minVal;
                            const pad = span > 0 ? span * 0.1 : Math.max(Math.abs(maxVal) * 0.1, 1);
                            sparklineScale = { display: false, min: minVal - pad, max: maxVal + pad };
                        }
                        const spChart = new Chart(canvas.getContext('2d'), {
                            type: 'line',
                            data: { labels: trendData.periods, datasets: [{ data: hData, borderColor: color, borderWidth: 2, tension: 0.3, pointRadius: 0, fill: true, backgroundColor: (color.length === 7) ? color + '33' : color }] },
                            options: { responsive: false, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { enabled: false } }, scales: { x: { display: false }, y: sparklineScale }, animation: false }
                        });
                        sparklines.push(spChart);
                    });
                }, 50);

            } else if (isSingleIndicatorYearMode() && trendData && trendData.indicators) {
                const annual = buildSingleIndicatorYearData();
                if (!annual) {
                    thead.innerHTML = '';
                    tbody.innerHTML = '';
                    return;
                }

                const visibleCountries = (curCty !== i18n.allCountries && annual.countries.includes(curCty))
                    ? [curCty]
                    : annual.countries;
                thead.innerHTML = `<th>${escapeHtml(i18n.indicator)}</th>` + visibleCountries.map(c => `<th>${escapeHtml(c)}</th>`).join('') + `<th class="dashd-total-col">${escapeHtml(i18n.total)}</th>`;
                tbody.innerHTML = annual.yearsAsc.map((year, rowIdx) => {
                    let rowSum = 0;
                    const cells = visibleCountries.map((country) => {
                        const raw = annual.valuesByCountry[country]?.[rowIdx];
                        const val = raw === null ? null : Number(raw || 0);
                        if (val !== null) rowSum += val;
	                        return `<td>${renderValueWithWarning(val)}</td>`;
                    }).join('');
                    const periodLabel = (annual.yearLabels && annual.yearLabels[rowIdx]) ? annual.yearLabels[rowIdx] : String(year);
                    return `<tr><td><strong>${escapeHtml(periodLabel)}</strong></td>${cells}<td class="dashd-total-col">${formatNum(rowSum)}</td></tr>`;
                }).join('');
            } else if (rawData && rawData.indicators) {
                const visibleCountries = (curCty !== i18n.allCountries && rawData.countries.includes(curCty))
                    ? [curCty]
                    : rawData.countries;
                thead.innerHTML = `<th>${escapeHtml(i18n.indicator)}</th>` + visibleCountries.map(c => `<th>${escapeHtml(c)}</th>`).join('') + `<th class="dashd-total-col">${escapeHtml(i18n.total)}</th>`;
                tbody.innerHTML = Object.keys(rawData.indicators).map(ind => {
                    let rowSum = 0;
                    const cells = visibleCountries.map(c => {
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

