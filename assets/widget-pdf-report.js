(function (global) {
    'use strict';

    if (global.DashDPdfReport) return;

    const DEFAULT_BRAND_TITLE = 'EU4Business EBRD Credit Line — Analytics Report';
    const PAGE = Object.freeze({
        format: 'a4',
        orientation: 'p',
        widthMm: 210,
        heightMm: 297,
        marginMm: 15,
        contentWidthMm: 180,
        headerHeightMm: 22,
        runningHeaderHeightMm: 11,
        metaHeightMm: 15,
        footerHeightMm: 11,
        chartCardPaddingMm: 3.5,
        chartMaxHeightMm: 78,
        tableHeaderHeightMm: 9.5,
        tableRowHeightBaseMm: 8,
        tableRowHeightDeltaMm: 11,
        deltaLegendHeightMm: 5.5,
    });

    const FONT_MANIFEST = Object.freeze({
        NotoSans: Object.freeze({
            normal: 'NotoSans-Regular.ttf',
            bold: 'NotoSans-Bold.ttf',
        }),
        NotoSansArmenian: Object.freeze({
            normal: 'NotoSansArmenian-Regular.ttf',
            bold: 'NotoSansArmenian-Bold.ttf',
        }),
        NotoSansGeorgian: Object.freeze({
            normal: 'NotoSansGeorgian-Regular.ttf',
            bold: 'NotoSansGeorgian-Bold.ttf',
        }),
    });

    const ARMENIAN_RE = /[\u0530-\u058F\uFB13-\uFB17]/;
    const GEORGIAN_RE = /[\u10A0-\u10FF\u1C90-\u1CBF\u2D00-\u2D2F]/;
    const fontBase64Cache = new Map();

    const LOCALES = {
        en: {
            period: 'Displayed Period',
            view: 'Chart View',
            lastUpdated: 'Last updated',
            generatedOn: 'Generated on:',
            indicator: 'Indicator',
            periodCol: 'Period',
            total: 'Total',
            yoy: 'YoY',
            qoq: 'QoQ',
            deltaLegend: 'YoY — year-over-year change · QoQ — quarter-over-quarter change',
            emptyData: 'No data available for the selected filters.',
            pageOf: 'Page {page} / {total}',
            modes: { bar: 'Bar', line: 'Line', donut: 'Donut' },
            scales: { linear: 'Linear', logarithmic: 'Logarithmic', share: 'Share' },
        },
        uk: {
            period: 'Період графіка',
            view: 'Тип графіка',
            lastUpdated: 'Останнє оновлення',
            generatedOn: 'Сформовано:',
            indicator: 'Показник',
            periodCol: 'Період',
            total: 'Разом',
            yoy: 'рік до року',
            qoq: 'кв. до кв.',
            deltaLegend: 'рік до року — зміна до попереднього року · кв. до кв. — до попереднього кварталу',
            emptyData: 'Немає даних для вибраних фільтрів.',
            pageOf: 'Сторінка {page} / {total}',
            modes: { bar: 'Стовпчастий', line: 'Лінійний', donut: 'Кільцевий' },
            scales: { linear: 'Лінійна', logarithmic: 'Логарифмічна', share: 'Частка' },
        },
        hy: {
            period: 'Գրաֆիկի ժամանակահատված',
            view: 'Գրաֆիկի տեսակ',
            lastUpdated: 'Վերջին թարմացումը',
            generatedOn: 'Ստեղծվել է՝',
            indicator: 'Ցուցանիշ',
            periodCol: 'Ժամանակահատված',
            total: 'Ընդամենը',
            yoy: 'տ/տ',
            qoq: 'եռ/եռ',
            deltaLegend: 'տ/տ — տարեկան փոփոխություն · եռ/եռ — եռամսյակային փոփոխություն',
            emptyData: 'Ընտրված զտիչների համար տվյալներ չկան։',
            pageOf: 'Էջ {page} / {total}',
            modes: { bar: 'Սյունակային', line: 'Գծային', donut: 'Օղակաձև' },
            scales: { linear: 'Գծային', logarithmic: 'Լոգարիթմական', share: 'Բաժին' },
        },
        ka: {
            period: 'დიაგრამის პერიოდი',
            view: 'დიაგრამის ტიპი',
            lastUpdated: 'ბოლო განახლება',
            generatedOn: 'შექმნილია:',
            indicator: 'ინდიკატორი',
            periodCol: 'პერიოდი',
            total: 'სულ',
            yoy: 'წ/წ',
            qoq: 'კვ/კვ',
            deltaLegend: 'წ/წ — წლიური ცვლილება · კვ/კვ — კვარტალური ცვლილება',
            emptyData: 'არჩეული ფილტრებისთვის მონაცემები არ არის.',
            pageOf: 'გვერდი {page} / {total}',
            modes: { bar: 'სვეტოვანი', line: 'ხაზოვანი', donut: 'წრიული' },
            scales: { linear: 'წრფივი', logarithmic: 'ლოგარითმული', share: 'წილი' },
        },
        ro: {
            period: 'Perioada afișată',
            view: 'Tip grafic',
            lastUpdated: 'Ultima actualizare',
            generatedOn: 'Generat la:',
            indicator: 'Indicator',
            periodCol: 'Perioadă',
            total: 'Total',
            yoy: 'an/an',
            qoq: 'trim/trim',
            deltaLegend: 'an/an — variație anuală · trim/trim — variație trimestrială',
            emptyData: 'Nu există date pentru filtrele selectate.',
            pageOf: 'Pagina {page} / {total}',
            modes: { bar: 'Bare', line: 'Linie', donut: 'Inel' },
            scales: { linear: 'Liniar', logarithmic: 'Logaritmic', share: 'Pondere' },
        },
    };

    const normalizeLang = (lang) => {
        const key = String(lang || 'en').toLowerCase().trim();
        return LOCALES[key] ? key : 'en';
    };

    const getLocaleStrings = (lang, overrides) => {
        const base = LOCALES[normalizeLang(lang)];
        const extra = overrides && typeof overrides === 'object' ? overrides : {};
        return {
            ...base,
            indicator: extra.indicator ? String(extra.indicator) : base.indicator,
            total: extra.total ? String(extra.total) : base.total,
            lastUpdated: extra.lastUpdated ? String(extra.lastUpdated).replace(/:\s*$/, '') : base.lastUpdated,
        };
    };

    const formatNumber = (value) => {
        if (value === null || value === undefined || value === '') return '';
        const num = Number(value);
        if (!Number.isFinite(num)) return '';
        return new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 }).format(num);
    };

    const parsePeriodEntry = (label, meta) => {
        if (meta && typeof meta === 'object') {
            const type = String(meta.type || '').toLowerCase();
            if (type === 'annual' && meta.year) {
                return { label: String(meta.year), kind: 'year' };
            }
            if (meta.year && meta.quarter) {
                const q = String(meta.quarter).toUpperCase();
                return { label: `${q} ${String(meta.year)}`, kind: 'quarter' };
            }
        }
        const text = String(label || '').trim();
        const qMatch = text.match(/^(Q[1-4])\s+(\d{4})$/i);
        if (qMatch) {
            return { label: `${qMatch[1].toUpperCase()} ${qMatch[2]}`, kind: 'quarter' };
        }
        const yMatch = text.match(/^(\d{4})$/);
        if (yMatch) {
            return { label: yMatch[1], kind: 'year' };
        }
        return { label: text || '--', kind: 'other' };
    };

    const computeDelta = (currentVal, previousVal, kind, showGrowth, strings) => {
        if (!showGrowth) return null;
        if (kind !== 'year' && kind !== 'quarter') return null;
        if (currentVal === null || currentVal === undefined || previousVal === null || previousVal === undefined) {
            return null;
        }
        const curr = Number(currentVal);
        const prev = Number(previousVal);
        if (!Number.isFinite(curr) || !Number.isFinite(prev) || prev === 0) {
            return null;
        }
        const pct = ((curr - prev) / Math.abs(prev)) * 100;
        if (!Number.isFinite(pct)) return null;
        const absPct = Math.abs(pct);
        const rounded = absPct >= 100 ? pct.toFixed(0) : pct.toFixed(1);
        const sign = pct > 0 ? '+' : '';
        const direction = pct > 0.05 ? 'up' : (pct < -0.05 ? 'down' : 'flat');
        const tag = kind === 'quarter' ? strings.qoq : strings.yoy;
        return {
            pct,
            direction,
            kind,
            text: `${sign}${rounded}% ${tag}`,
        };
    };

    const buildPeriodRangeLabel = (periodEntries) => {
        if (!Array.isArray(periodEntries) || !periodEntries.length) return '--';
        const first = periodEntries[0].label;
        const last = periodEntries[periodEntries.length - 1].label;
        if (!first && !last) return '--';
        return first === last ? first : `${first} – ${last}`;
    };

    const buildSinglePeriodLabel = (year, quarter) => {
        const y = year !== null && year !== undefined && String(year).trim() !== '' ? String(year).trim() : '';
        const q = quarter !== null && quarter !== undefined && String(quarter).trim() !== '' ? String(quarter).trim().toUpperCase() : '';
        if (q && y) return `${q} ${y}`;
        if (y) return y;
        return '--';
    };

    const resolveActiveCountries = (countries, curCty, allCountriesLabel) => {
        const list = Array.isArray(countries) ? countries.map((c) => String(c || '').trim()).filter(Boolean) : [];
        if (!list.length) return [];
        const selected = String(curCty || '').trim();
        if (selected && selected !== String(allCountriesLabel || '').trim() && list.includes(selected)) {
            return [selected];
        }
        return list;
    };

    const buildTableData = (input, strings, showGrowth) => {
        const viewMode = String(input.viewMode || 'bar');
        const isSingleYear = Boolean(input.isSingleIndicatorYearMode);
        const trendData = input.trendData && typeof input.trendData === 'object' ? input.trendData : null;
        const rawData = input.rawData && typeof input.rawData === 'object' ? input.rawData : null;
        const allCountriesLabel = String(input.allCountriesLabel || 'All Countries');
        const curCty = String(input.curCty || allCountriesLabel);

        const trendIndicators = trendData && trendData.indicators && typeof trendData.indicators === 'object'
            ? Object.keys(trendData.indicators)
            : [];
        const isTrendMatrixByCountry = trendData && Array.isArray(trendData.periods) && trendData.periods.length > 0 &&
            (isSingleYear || (viewMode === 'line' && trendIndicators.length === 1));

        // Shape 1: Single-indicator matrix across periods (rows) x countries (cols) + TOTAL.
        if (isTrendMatrixByCountry && trendIndicators.length > 0) {
            const indicatorName = trendIndicators[0];
            const activeCountries = resolveActiveCountries(trendData.countries, curCty, allCountriesLabel);
            const hasTotalColumn = activeCountries.length > 1;
            const periodsMeta = Array.isArray(trendData.periods_meta) ? trendData.periods_meta : [];
            const periodEntries = trendData.periods.map((p, idx) => parsePeriodEntry(p, periodsMeta[idx]));

            const rawRows = periodEntries.map((entry, rowIdx) => {
                let rowSum = 0;
                let hasAnyVal = false;
                const countryVals = activeCountries.map((country) => {
                    const series = trendData.indicators[indicatorName] && Array.isArray(trendData.indicators[indicatorName][country])
                        ? trendData.indicators[indicatorName][country]
                        : [];
                    const rawVal = series[rowIdx];
                    if (rawVal === null || rawVal === undefined) return null;
                    const num = Number(rawVal);
                    if (!Number.isFinite(num)) return null;
                    rowSum += num;
                    hasAnyVal = true;
                    return num;
                });
                const values = hasTotalColumn ? [...countryVals, hasAnyVal ? rowSum : null] : countryVals;
                return { label: entry.label, kind: entry.kind, values };
            });

            let hasAnyDelta = false;
            const rows = rawRows.map((row, rowIdx) => {
                const prevRow = rowIdx > 0 && rawRows[rowIdx - 1].kind === row.kind ? rawRows[rowIdx - 1] : null;
                const cells = row.values.map((val, colIdx) => {
                    const prevVal = prevRow ? prevRow.values[colIdx] : null;
                    const delta = computeDelta(val, prevVal, row.kind, showGrowth, strings);
                    if (delta) hasAnyDelta = true;
                    return {
                        value: val,
                        formatted: formatNumber(val),
                        delta,
                    };
                });
                return { label: row.label, kind: row.kind, cells };
            });

            const columns = [
                strings.indicator,
                ...activeCountries,
                ...(hasTotalColumn ? [strings.total] : []),
            ];

            return {
                columns,
                rows,
                hasTotalColumn,
                hasAnyDelta,
                periodLabel: buildPeriodRangeLabel(periodEntries),
            };
        }

        // Shape 2: Multi-indicator line chart (rows = periods, cols = indicators).
        if (viewMode === 'line' && trendData && Array.isArray(trendData.periods) && trendData.periods.length > 0 && trendIndicators.length > 1) {
            const periodsMeta = Array.isArray(trendData.periods_meta) ? trendData.periods_meta : [];
            const periodEntries = trendData.periods.map((p, idx) => parsePeriodEntry(p, periodsMeta[idx]));
            const activeCountries = resolveActiveCountries(trendData.countries, curCty, allCountriesLabel);

            const rawRows = periodEntries.map((entry, rowIdx) => {
                const values = trendIndicators.map((indName) => {
                    let sum = 0;
                    let hasAny = false;
                    activeCountries.forEach((country) => {
                        const series = trendData.indicators[indName] && Array.isArray(trendData.indicators[indName][country])
                            ? trendData.indicators[indName][country]
                            : [];
                        const rawVal = series[rowIdx];
                        if (rawVal === null || rawVal === undefined) return;
                        const num = Number(rawVal);
                        if (!Number.isFinite(num)) return;
                        sum += num;
                        hasAny = true;
                    });
                    return hasAny ? sum : null;
                });
                return { label: entry.label, kind: entry.kind, values };
            });

            let hasAnyDelta = false;
            const rows = rawRows.map((row, rowIdx) => {
                const prevRow = rowIdx > 0 && rawRows[rowIdx - 1].kind === row.kind ? rawRows[rowIdx - 1] : null;
                const cells = row.values.map((val, colIdx) => {
                    const prevVal = prevRow ? prevRow.values[colIdx] : null;
                    const delta = computeDelta(val, prevVal, row.kind, showGrowth, strings);
                    if (delta) hasAnyDelta = true;
                    return {
                        value: val,
                        formatted: formatNumber(val),
                        delta,
                    };
                });
                return { label: row.label, kind: row.kind, cells };
            });

            return {
                columns: [strings.periodCol, ...trendIndicators],
                rows,
                hasTotalColumn: false,
                hasAnyDelta,
                periodLabel: buildPeriodRangeLabel(periodEntries),
            };
        }

        // Shape 3: Single-period Bar / Donut (rows = indicators, cols = countries + TOTAL).
        if (rawData && rawData.indicators && typeof rawData.indicators === 'object') {
            const indicatorNames = Object.keys(rawData.indicators);
            const activeCountries = resolveActiveCountries(rawData.countries, curCty, allCountriesLabel);
            const hasTotalColumn = activeCountries.length > 1;
            const prevMap = rawData.previous && typeof rawData.previous === 'object' ? rawData.previous : null;

            let hasAnyDelta = false;
            const rows = indicatorNames.map((indName) => {
                let rowSum = 0;
                let hasAnyVal = false;
                let prevRowSum = 0;
                let hasAnyPrev = false;

                const countryCells = activeCountries.map((country) => {
                    const rawVal = rawData.indicators[indName] ? rawData.indicators[indName][country] : null;
                    const num = (rawVal === null || rawVal === undefined) ? null : Number(rawVal);
                    const val = (num !== null && Number.isFinite(num)) ? num : null;
                    if (val !== null) {
                        rowSum += val;
                        hasAnyVal = true;
                    }

                    const rawPrev = prevMap && prevMap[indName] ? prevMap[indName][country] : null;
                    const prevNum = (rawPrev === null || rawPrev === undefined) ? null : Number(rawPrev);
                    const prevVal = (prevNum !== null && Number.isFinite(prevNum)) ? prevNum : null;
                    if (prevVal !== null) {
                        prevRowSum += prevVal;
                        hasAnyPrev = true;
                    }

                    const delta = computeDelta(val, prevVal, 'year', showGrowth, strings);
                    if (delta) hasAnyDelta = true;
                    return {
                        value: val,
                        formatted: formatNumber(val),
                        delta,
                    };
                });

                const cells = hasTotalColumn
                    ? [
                        ...countryCells,
                        (() => {
                            const totalVal = hasAnyVal ? rowSum : null;
                            const totalPrev = hasAnyPrev ? prevRowSum : null;
                            const delta = computeDelta(totalVal, totalPrev, 'year', showGrowth, strings);
                            if (delta) hasAnyDelta = true;
                            return {
                                value: totalVal,
                                formatted: formatNumber(totalVal),
                                delta,
                            };
                        })(),
                    ]
                    : countryCells;

                return { label: indName, kind: 'year', cells };
            });

            return {
                columns: [strings.indicator, ...activeCountries, ...(hasTotalColumn ? [strings.total] : [])],
                rows,
                hasTotalColumn,
                hasAnyDelta,
                periodLabel: buildSinglePeriodLabel(input.curY ?? rawData.year, input.curQ ?? rawData.quarter),
            };
        }

        return {
            columns: [strings.indicator],
            rows: [],
            hasTotalColumn: false,
            hasAnyDelta: false,
            periodLabel: buildSinglePeriodLabel(input.curY, input.curQ),
        };
    };

    const formatGeneratedDate = (generatedAt) => {
        const date = generatedAt instanceof Date
            ? generatedAt
            : (generatedAt ? new Date(generatedAt) : new Date());
        if (Number.isNaN(date.getTime())) return '';
        const pad = (n) => String(n).padStart(2, '0');
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
    };

    const formatFilenameDate = (generatedAt) => {
        const date = generatedAt instanceof Date
            ? generatedAt
            : (generatedAt ? new Date(generatedAt) : new Date());
        if (Number.isNaN(date.getTime())) return 'report';
        const pad = (n) => String(n).padStart(2, '0');
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
    };

    const estimateLegendHeightMm = (legendEntries) => {
        if (!Array.isArray(legendEntries) || !legendEntries.length) return 0;
        const maxRowMm = PAGE.contentWidth - 8;
        let rows = 1;
        let curMm = 0;
        legendEntries.forEach((entry) => {
            const label = String((entry && entry.label) || '');
            // Conservative glyph width (~1.65mm per char at 8pt) + swatch + gap.
            const itemMm = Math.min(maxRowMm, 6.5 + Math.max(10, label.length * 1.65) + 4);
            if (curMm > 0 && curMm + itemMm > maxRowMm) {
                rows++;
                curMm = itemMm;
            } else {
                curMm += itemMm;
            }
        });
        return 4 + rows * 5.2;
    };

    const planPagination = (tableData, legendEntries, chartHeightMm) => {
        const usableBottomY = PAGE.heightMm - PAGE.marginMm - PAGE.footerHeightMm;
        const chartBlockHeight = chartHeightMm + (PAGE.chartCardPaddingMm * 2) + estimateLegendHeightMm(legendEntries);
        const page1ContentStartY = PAGE.marginMm + PAGE.headerHeightMm + 3.5 + PAGE.metaHeightMm + 3.5;
        const page1AfterChartY = page1ContentStartY + chartBlockHeight + 4;
        const page1AvailableForTableMm = Math.max(0, usableBottomY - page1AfterChartY);

        const rowHeightMm = tableData.hasAnyDelta ? PAGE.tableRowHeightDeltaMm : PAGE.tableRowHeightBaseMm;
        const deltaNoteMm = tableData.hasAnyDelta ? PAGE.deltaLegendHeightMm : 0;

        if (!tableData.rows.length) {
            return {
                chartHeightMm,
                rowHeightMm,
                tablePlacement: 'page1',
                tablePages: [[]],
                repeatHeader: false,
                totalPages: 1,
                page1AvailableForTableMm,
                tableTotalHeightMm: 10,
            };
        }

        const tableTotalHeightMm = PAGE.tableHeaderHeightMm + (tableData.rows.length * rowHeightMm) + deltaNoteMm;

        // PDF-01 rule: place whole table below chart on page 1 if it fits completely;
        // otherwise move table start cleanly to page 2 as a single block.
        if (tableTotalHeightMm <= page1AvailableForTableMm) {
            return {
                chartHeightMm,
                rowHeightMm,
                tablePlacement: 'page1',
                tablePages: [tableData.rows],
                repeatHeader: false,
                totalPages: 1,
                page1AvailableForTableMm,
                tableTotalHeightMm,
            };
        }

        const page2StartY = PAGE.marginMm + PAGE.runningHeaderHeightMm + 4;
        const fullPageTableBudgetMm = usableBottomY - page2StartY - PAGE.tableHeaderHeightMm - deltaNoteMm;
        const maxRowsPerPage = Math.max(1, Math.floor(fullPageTableBudgetMm / rowHeightMm));
        const tablePages = [];
        for (let i = 0; i < tableData.rows.length; i += maxRowsPerPage) {
            tablePages.push(tableData.rows.slice(i, i + maxRowsPerPage));
        }

        return {
            chartHeightMm,
            rowHeightMm,
            tablePlacement: 'page2',
            tablePages,
            repeatHeader: tablePages.length > 1,
            totalPages: 1 + tablePages.length,
            page1AvailableForTableMm,
            tableTotalHeightMm,
        };
    };

    function buildReportModel(input) {
        const cfg = input && typeof input === 'object' ? input : {};
        const lang = normalizeLang(cfg.lang);
        const strings = getLocaleStrings(lang, cfg.i18n);
        const brandingIn = cfg.branding && typeof cfg.branding === 'object' ? cfg.branding : {};

        const brandTitle = brandingIn.brandTitle !== undefined && brandingIn.brandTitle !== null
            ? String(brandingIn.brandTitle).trim()
            : DEFAULT_BRAND_TITLE;
        const widgetTitle = String(cfg.widgetTitle || 'Analytics Overview').trim() || 'Analytics Overview';
        const showGrowth = brandingIn.showGrowth !== false;

        const viewMode = String(cfg.viewMode || 'bar').toLowerCase();
        const scaleMode = String(cfg.scaleMode || 'linear').toLowerCase();
        const modeLabel = strings.modes[viewMode] || strings.modes.bar;
        const scaleLabel = viewMode === 'donut'
            ? strings.scales.share
            : (strings.scales[scaleMode] || strings.scales.linear);

        const legend = Array.isArray(cfg.legendEntries)
            ? cfg.legendEntries
                .filter((entry) => entry && String(entry.label || '').trim() !== '')
                .map((entry) => ({
                    label: String(entry.label).trim(),
                    color: String(entry.color || '#1e87f0').trim(),
                }))
            : [];

        const tableData = buildTableData(cfg, strings, showGrowth);
        const lastUpdated = String(cfg.lastUpdated || '').trim() || '--';

        const chartAspectRatio = Number(cfg.chartAspectRatio) > 0 ? Number(cfg.chartAspectRatio) : (1120 / 480);
        const innerChartWidthMm = PAGE.contentWidthMm - (PAGE.chartCardPaddingMm * 2);
        const naturalChartHeightMm = innerChartWidthMm / chartAspectRatio;
        const chartHeightMm = Math.min(PAGE.chartMaxHeightMm, Math.max(46, naturalChartHeightMm));

        const layout = planPagination(tableData, legend, chartHeightMm);

        const logoWidthPxRaw = Number(brandingIn.logoWidth);
        const logoWidthPx = Number.isFinite(logoWidthPxRaw)
            ? Math.max(20, Math.min(1000, logoWidthPxRaw))
            : 150;

        return {
            lang,
            page: { ...PAGE },
            strings,
            header: {
                brandTitle,
                widgetTitle,
                generatedLabel: `${strings.generatedOn} ${formatGeneratedDate(cfg.generatedAt)}`.trim(),
                logoUrl: String(brandingIn.logoUrl || '').trim(),
                logoWidthPx,
            },
            meta: [
                { key: 'period', label: strings.period, value: tableData.periodLabel || '--' },
                { key: 'view', label: strings.view, value: `${modeLabel} · ${scaleLabel}` },
                { key: 'lastUpdated', label: strings.lastUpdated, value: lastUpdated },
            ],
            legend,
            table: {
                columns: tableData.columns,
                rows: tableData.rows,
                hasTotalColumn: tableData.hasTotalColumn,
                hasAnyDelta: tableData.hasAnyDelta,
                deltaLegend: tableData.hasAnyDelta ? strings.deltaLegend : '',
                emptyMessage: strings.emptyData,
            },
            layout,
            branding: {
                signature: String(brandingIn.signature || '').trim(),
                watermark: String(brandingIn.watermark || '').trim(),
                showGrowth,
            },
            filename: `dashboard_report_${formatFilenameDate(cfg.generatedAt)}.pdf`,
        };
    }

    const collectModelStrings = (model) => {
        if (!model || typeof model !== 'object') return '';
        const parts = [];
        if (model.header) {
            parts.push(model.header.brandTitle, model.header.widgetTitle, model.header.generatedLabel);
        }
        if (Array.isArray(model.meta)) {
            model.meta.forEach((m) => parts.push(m.label, m.value));
        }
        if (Array.isArray(model.legend)) {
            model.legend.forEach((l) => parts.push(l.label));
        }
        if (model.table) {
            if (Array.isArray(model.table.columns)) parts.push(...model.table.columns);
            if (Array.isArray(model.table.rows)) {
                model.table.rows.forEach((r) => {
                    parts.push(r.label);
                    if (Array.isArray(r.cells)) {
                        r.cells.forEach((c) => {
                            parts.push(c.formatted);
                            if (c.delta) parts.push(c.delta.text);
                        });
                    }
                });
            }
            parts.push(model.table.deltaLegend, model.table.emptyMessage);
        }
        if (model.branding) {
            parts.push(model.branding.signature, model.branding.watermark);
        }
        if (model.strings) {
            parts.push(model.strings.pageOf);
        }
        return parts.filter(Boolean).join(' ');
    };

    function detectRequiredFontFamilies(model) {
        const families = ['NotoSans'];
        const allText = collectModelStrings(model);
        const lang = model && model.lang ? String(model.lang).toLowerCase() : 'en';
        if (lang === 'hy' || ARMENIAN_RE.test(allText)) {
            families.push('NotoSansArmenian');
        }
        if (lang === 'ka' || GEORGIAN_RE.test(allText)) {
            families.push('NotoSansGeorgian');
        }
        return families;
    }

    const arrayBufferToBase64 = (buffer) => {
        if (typeof Buffer !== 'undefined' && typeof Buffer.from === 'function') {
            return Buffer.from(buffer).toString('base64');
        }
        const bytes = new Uint8Array(buffer);
        const chunkSize = 0x8000;
        let binary = '';
        for (let i = 0; i < bytes.length; i += chunkSize) {
            binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunkSize));
        }
        return btoa(binary);
    };

    async function loadFontsForModel(model, fontBaseUrl, fetchImpl) {
        const baseUrl = String(fontBaseUrl || '').trim();
        const fetcher = typeof fetchImpl === 'function'
            ? fetchImpl
            : (typeof global.fetch === 'function' ? global.fetch.bind(global) : null);

        if (!baseUrl || !fetcher) {
            return null;
        }

        const normalizedBase = baseUrl.endsWith('/') ? baseUrl : `${baseUrl}/`;
        const requiredFamilies = detectRequiredFontFamilies(model);
        const loadedEntries = [];

        await Promise.all(requiredFamilies.map(async (family) => {
            const def = FONT_MANIFEST[family];
            if (!def) return;

            for (const style of ['normal', 'bold']) {
                const fileName = def[style];
                const url = `${normalizedBase}${fileName}`;
                try {
                    let b64 = fontBase64Cache.get(url);
                    if (!b64) {
                        const response = await fetcher(url, { credentials: 'same-origin' });
                        if (!response || !response.ok) continue;
                        const buffer = await response.arrayBuffer();
                        if (!buffer || !buffer.byteLength) continue;
                        b64 = arrayBufferToBase64(buffer);
                        fontBase64Cache.set(url, b64);
                    }
                    loadedEntries.push({ family, style, fileName, base64: b64 });
                } catch (e) {
                    // Gracefully skip unavailable font file.
                }
            }
        }));

        if (!loadedEntries.length) {
            return null;
        }

        return (doc) => {
            const registered = {
                base: 'helvetica',
                armenian: null,
                georgian: null,
            };

            const byFamily = new Map();
            loadedEntries.forEach((entry) => {
                if (!byFamily.has(entry.family)) byFamily.set(entry.family, new Set());
                doc.addFileToVFS(entry.fileName, entry.base64);
                doc.addFont(entry.fileName, entry.family, entry.style);
                byFamily.get(entry.family).add(entry.style);
            });

            // If only regular loaded for a family, alias bold to regular so setFont(family, 'bold') never fails.
            byFamily.forEach((styles, family) => {
                if (styles.has('normal') && !styles.has('bold')) {
                    const def = FONT_MANIFEST[family];
                    doc.addFont(def.normal, family, 'bold');
                }
            });

            if (byFamily.has('NotoSans')) registered.base = 'NotoSans';
            if (byFamily.has('NotoSansArmenian')) registered.armenian = 'NotoSansArmenian';
            if (byFamily.has('NotoSansGeorgian')) registered.georgian = 'NotoSansGeorgian';

            return registered;
        };
    }

    const resolveFontsConfig = (registered) => {
        if (typeof registered === 'string' && registered.trim()) {
            return { base: registered.trim(), armenian: null, georgian: null };
        }
        if (registered && typeof registered === 'object') {
            return {
                base: String(registered.base || 'helvetica').trim() || 'helvetica',
                armenian: registered.armenian ? String(registered.armenian).trim() : null,
                georgian: registered.georgian ? String(registered.georgian).trim() : null,
            };
        }
        return { base: 'helvetica', armenian: null, georgian: null };
    };

    const classifyCharFamily = (ch, fonts) => {
        if (fonts.armenian && ARMENIAN_RE.test(ch)) return fonts.armenian;
        if (fonts.georgian && GEORGIAN_RE.test(ch)) return fonts.georgian;
        return fonts.base;
    };

    // Split mixed-script strings into contiguous font runs (keeps spaces in current run to minimize switches).
    function splitTextRuns(text, fonts) {
        const str = String(text ?? '');
        if (!str) return [];
        if (!fonts.armenian && !fonts.georgian) {
            return [{ text: str, family: fonts.base }];
        }

        const runs = [];
        let currentFamily = null;
        let buffer = '';

        for (let i = 0; i < str.length; i++) {
            const ch = str[i];
            const isSpace = ch === ' ';
            const family = isSpace && currentFamily ? currentFamily : classifyCharFamily(ch, fonts);
            if (family !== currentFamily && buffer !== '') {
                runs.push({ text: buffer, family: currentFamily });
                buffer = '';
            }
            currentFamily = family;
            buffer += ch;
        }
        if (buffer !== '') {
            runs.push({ text: buffer, family: currentFamily || fonts.base });
        }
        return runs;
    }

    const measureRunsWidth = (doc, text, style, fontSize, fonts) => {
        const runs = splitTextRuns(text, fonts);
        if (!runs.length) return 0;
        doc.setFontSize(fontSize);
        let total = 0;
        for (let i = 0; i < runs.length; i++) {
            doc.setFont(runs[i].family, style);
            total += doc.getTextWidth(runs[i].text);
        }
        return total;
    };

    const wrapRichText = (doc, text, maxWidthMm, style, fontSize, fonts) => {
        const clean = String(text ?? '').replace(/\s+/g, ' ').trim();
        if (!clean) return [];
        if (measureRunsWidth(doc, clean, style, fontSize, fonts) <= maxWidthMm) {
            return [clean];
        }

        const words = clean.split(' ');
        const lines = [];
        let current = '';

        for (let i = 0; i < words.length; i++) {
            const word = words[i];
            const candidate = current ? `${current} ${word}` : word;
            if (measureRunsWidth(doc, candidate, style, fontSize, fonts) <= maxWidthMm) {
                current = candidate;
                continue;
            }
            if (current) {
                lines.push(current);
                current = '';
            }
            if (measureRunsWidth(doc, word, style, fontSize, fonts) <= maxWidthMm) {
                current = word;
            } else {
                // Character-level fallback for oversized unbroken words.
                let chunk = '';
                for (let c = 0; c < word.length; c++) {
                    const nextChunk = chunk + word[c];
                    if (chunk && measureRunsWidth(doc, nextChunk, style, fontSize, fonts) > maxWidthMm) {
                        lines.push(chunk);
                        chunk = word[c];
                    } else {
                        chunk = nextChunk;
                    }
                }
                current = chunk;
            }
        }
        if (current) lines.push(current);
        return lines;
    };

    const drawRichLine = (doc, text, x, y, opts) => {
        const style = opts.style || 'normal';
        const fontSize = opts.fontSize || 9;
        const align = opts.align || 'left';
        const fonts = opts.fonts;
        const runs = splitTextRuns(text, fonts);
        if (!runs.length) return;

        doc.setFontSize(fontSize);

        if (opts.angle) {
            doc.setFont(runs[0].family, style);
            doc.text(String(text), x, y, { align, angle: opts.angle });
            return;
        }

        if (runs.length === 1) {
            doc.setFont(runs[0].family, style);
            doc.text(runs[0].text, x, y, { align });
            return;
        }

        const totalWidth = measureRunsWidth(doc, text, style, fontSize, fonts);
        let cursorX = x;
        if (align === 'center') cursorX = x - totalWidth / 2;
        else if (align === 'right') cursorX = x - totalWidth;

        for (let i = 0; i < runs.length; i++) {
            doc.setFont(runs[i].family, style);
            doc.text(runs[i].text, cursorX, y);
            cursorX += doc.getTextWidth(runs[i].text);
        }
    };

    const hexToRgb = (hex) => {
        const clean = String(hex || '').replace('#', '').trim();
        if (/^[0-9a-f]{3}$/i.test(clean)) {
            return [
                parseInt(clean[0] + clean[0], 16),
                parseInt(clean[1] + clean[1], 16),
                parseInt(clean[2] + clean[2], 16),
            ];
        }
        if (/^[0-9a-f]{6}$/i.test(clean) || /^[0-9a-f]{8}$/i.test(clean)) {
            return [
                parseInt(clean.slice(0, 2), 16),
                parseInt(clean.slice(2, 4), 16),
                parseInt(clean.slice(4, 6), 16),
            ];
        }
        return [30, 135, 240];
    };

    const drawWatermark = (doc, watermarkText, fonts) => {
        if (!watermarkText) return;
        doc.saveGraphicsState();
        if (typeof doc.GState === 'function') {
            doc.setGState(new doc.GState({ opacity: 0.06 }));
            doc.setTextColor(15, 23, 42);
        } else {
            doc.setTextColor(238, 242, 247);
        }
        drawRichLine(doc, watermarkText, PAGE.widthMm / 2, PAGE.heightMm / 2, {
            style: 'bold',
            fontSize: 44,
            align: 'center',
            angle: 38,
            fonts,
        });
        doc.restoreGraphicsState();
    };

    const drawFooter = (doc, model, pageNum, totalPages, fonts) => {
        const m = model.page.marginMm;
        const yLine = model.page.heightMm - m - model.page.footerHeightMm + 2;
        const yText = yLine + 5.2;

        doc.setDrawColor(203, 213, 225);
        doc.setLineWidth(0.3);
        doc.line(m, yLine, model.page.widthMm - m, yLine);

        doc.setTextColor(100, 116, 139);
        const pageText = model.strings.pageOf
            .replace('{page}', String(pageNum))
            .replace('{total}', String(totalPages));
        drawRichLine(doc, pageText, model.page.widthMm - m, yText, {
            style: 'normal',
            fontSize: 8,
            align: 'right',
            fonts,
        });

        if (model.branding.signature) {
            const sigMaxWidth = model.page.contentWidthMm - 38;
            const split = wrapRichText(doc, model.branding.signature, sigMaxWidth, 'normal', 8, fonts);
            if (split[0]) {
                drawRichLine(doc, split[0], m, yText, {
                    style: 'normal',
                    fontSize: 8,
                    align: 'left',
                    fonts,
                });
            }
        }
    };

    const truncateWithEllipsis = (doc, text, maxWidthMm, style, fontSize, fonts) => {
        const clean = String(text ?? '').replace(/\s+/g, ' ').trim();
        if (!clean) return '';
        if (measureRunsWidth(doc, clean, style, fontSize, fonts) <= maxWidthMm) return clean;
        let out = clean;
        while (out.length > 1 && measureRunsWidth(doc, `${out}…`, style, fontSize, fonts) > maxWidthMm) {
            out = out.slice(0, -1).trimEnd();
        }
        return `${out}…`;
    };

    const drawRunningHeader = (doc, model, fonts) => {
        const m = model.page.marginMm;
        const yText = m + 4;
        const yLine = m + model.page.runningHeaderHeightMm - 2;

        doc.setTextColor(3, 4, 94);
        const leftText = model.header.brandTitle || model.header.widgetTitle;
        const leftStr = truncateWithEllipsis(doc, leftText, model.page.contentWidthMm * 0.54, 'bold', 8.5, fonts);
        if (leftStr) {
            drawRichLine(doc, leftStr, m, yText, {
                style: 'bold',
                fontSize: 8.5,
                align: 'left',
                fonts,
            });
        }

        doc.setTextColor(100, 116, 139);
        const periodMeta = model.meta.find((item) => item.key === 'period');
        const rightText = periodMeta && periodMeta.value && periodMeta.value !== '--'
            ? `${model.header.widgetTitle} · ${periodMeta.value}`
            : model.header.widgetTitle;
        const rightStr = truncateWithEllipsis(doc, rightText, model.page.contentWidthMm * 0.42, 'normal', 8, fonts);
        if (rightStr) {
            drawRichLine(doc, rightStr, model.page.widthMm - m, yText, {
                style: 'normal',
                fontSize: 8,
                align: 'right',
                fonts,
            });
        }

        doc.setDrawColor(203, 213, 225);
        doc.setLineWidth(0.3);
        doc.line(m, yLine, model.page.widthMm - m, yLine);
    };

    const computeColumnWidths = (columns, contentWidthMm, hasTotalColumn, hasLongFirstCol) => {
        const colCount = Math.max(1, columns.length);
        if (colCount === 1) return [contentWidthMm];

        const firstRatio = colCount <= 4 ? 0.28 : (hasLongFirstCol ? 0.24 : 0.16);
        const totalRatio = hasTotalColumn ? (hasLongFirstCol ? 0.16 : 0.18) : 0;
        const middleCount = colCount - 1 - (hasTotalColumn ? 1 : 0);
        const remainingRatio = Math.max(0.2, 1 - firstRatio - totalRatio);
        const middleRatio = middleCount > 0 ? remainingRatio / middleCount : 0;

        return columns.map((_, idx) => {
            if (idx === 0) return contentWidthMm * firstRatio;
            if (hasTotalColumn && idx === colCount - 1) return contentWidthMm * totalRatio;
            return contentWidthMm * middleRatio;
        });
    };

    const drawTableSlice = (doc, model, rows, startY, isLastSlice, fonts) => {
        const m = model.page.marginMm;
        const w = model.page.contentWidthMm;
        const columns = model.table.columns;
        const hasTotal = model.table.hasTotalColumn;

        if (!rows.length) {
            doc.setFillColor(248, 250, 252);
            doc.setDrawColor(226, 232, 240);
            doc.setLineWidth(0.3);
            doc.roundedRect(m, startY, w, 10, 1.5, 1.5, 'FD');
            doc.setTextColor(100, 116, 139);
            drawRichLine(doc, model.table.emptyMessage, m + w / 2, startY + 6.2, {
                style: 'normal',
                fontSize: 9,
                align: 'center',
                fonts,
            });
            return startY + 12;
        }

        const hasLongFirstCol = rows.some((r) => String(r.label || '').length > 14);
        const colWidths = computeColumnWidths(columns, w, hasTotal, hasLongFirstCol);
        const headerH = model.page.tableHeaderHeightMm;
        const rowH = model.layout.rowHeightMm;
        const totalH = headerH + rows.length * rowH;

        // Outer table background & header tint
        doc.setFillColor(255, 255, 255);
        doc.rect(m, startY, w, totalH, 'F');

        doc.setFillColor(248, 250, 252);
        doc.rect(m, startY, w, headerH, 'F');

        if (hasTotal) {
            const totalColW = colWidths[colWidths.length - 1];
            const totalColX = m + w - totalColW;
            doc.setFillColor(241, 245, 249);
            doc.rect(totalColX, startY, totalColW, totalH, 'F');
        }

        // Zebra rows (excluding TOTAL column which keeps #f1f5f9)
        const nonTotalW = hasTotal ? (w - colWidths[colWidths.length - 1]) : w;
        rows.forEach((_, idx) => {
            if (idx % 2 === 1) {
                doc.setFillColor(250, 252, 255);
                doc.rect(m, startY + headerH + idx * rowH, nonTotalW, rowH, 'F');
            }
        });

        // Header text (supports 1-2 wrapped lines for long indicator/country labels)
        let colX = m;
        doc.setTextColor(30, 41, 59);
        columns.forEach((colLabel, colIdx) => {
            const colW = colWidths[colIdx];
            const rawText = String(colLabel || '');
            const text = GEORGIAN_RE.test(rawText) ? rawText : rawText.toUpperCase();
            const lines = wrapRichText(doc, text, colW - 3.5, 'bold', 7.3, fonts).slice(0, 2);
            const align = colIdx === 0 ? 'left' : 'center';
            const textX = colIdx === 0 ? (colX + 2.5) : (colX + colW / 2);
            if (lines.length === 2) {
                drawRichLine(doc, lines[0], textX, startY + 3.8, { style: 'bold', fontSize: 7.3, align, fonts });
                drawRichLine(doc, lines[1], textX, startY + 7.2, { style: 'bold', fontSize: 7.3, align, fonts });
            } else if (lines[0]) {
                drawRichLine(doc, lines[0], textX, startY + headerH / 2 + 1.1, { style: 'bold', fontSize: 7.3, align, fonts });
            }
            colX += colW;
        });

        // Vertical column dividers
        colX = m;
        for (let colIdx = 0; colIdx < columns.length - 1; colIdx++) {
            colX += colWidths[colIdx];
            const isTotalDivider = hasTotal && colIdx === columns.length - 2;
            if (isTotalDivider) {
                doc.setDrawColor(148, 163, 184);
                doc.setLineWidth(0.45);
            } else {
                doc.setDrawColor(238, 242, 246);
                doc.setLineWidth(0.2);
            }
            doc.line(colX, startY, colX, startY + totalH);
        }

        // Header bottom rule
        doc.setDrawColor(203, 213, 225);
        doc.setLineWidth(0.4);
        doc.line(m, startY + headerH, m + w, startY + headerH);

        // Data rows
        rows.forEach((row, rowIdx) => {
            const rowTop = startY + headerH + rowIdx * rowH;

            if (rowIdx > 0) {
                doc.setDrawColor(226, 232, 240);
                doc.setLineWidth(0.2);
                doc.line(m, rowTop, m + w, rowTop);
            }

            // First column: Period / Indicator label (up to 2 lines with clean ellipsis if truncated)
            doc.setTextColor(30, 41, 59);
            const wrappedFirst = wrapRichText(doc, String(row.label || ''), colWidths[0] - 4, 'bold', 8, fonts);
            const firstLines = wrappedFirst.length > 2
                ? [wrappedFirst[0], truncateWithEllipsis(doc, wrappedFirst.slice(1).join(' '), colWidths[0] - 4, 'bold', 8, fonts)]
                : wrappedFirst;
            if (firstLines.length === 2) {
                drawRichLine(doc, firstLines[0], m + 2.5, rowTop + 3.4, { style: 'bold', fontSize: 8, align: 'left', fonts });
                drawRichLine(doc, firstLines[1], m + 2.5, rowTop + 6.7, { style: 'bold', fontSize: 8, align: 'left', fonts });
            } else if (firstLines[0]) {
                drawRichLine(doc, firstLines[0], m + 2.5, rowTop + rowH / 2 + 1.1, { style: 'bold', fontSize: 8, align: 'left', fonts });
            }

            // Numeric & TOTAL columns
            let cellX = m + colWidths[0];
            row.cells.forEach((cell, cIdx) => {
                const colW = colWidths[cIdx + 1] || 20;
                const isTotalCell = hasTotal && cIdx === row.cells.length - 1;
                const centerX = cellX + colW / 2;

                if (cell.formatted !== '') {
                    doc.setTextColor(isTotalCell ? 15 : 51, isTotalCell ? 23 : 65, isTotalCell ? 42 : 85);
                    const valY = cell.delta ? rowTop + 4.3 : rowTop + rowH / 2 + 1.1;
                    drawRichLine(doc, cell.formatted, centerX, valY, {
                        style: isTotalCell ? 'bold' : 'normal',
                        fontSize: 8.1,
                        align: 'center',
                        fonts,
                    });

                    if (cell.delta && cell.delta.text) {
                        if (cell.delta.direction === 'up') {
                            doc.setTextColor(77, 124, 91);
                        } else if (cell.delta.direction === 'down') {
                            doc.setTextColor(163, 87, 87);
                        } else {
                            doc.setTextColor(100, 116, 139);
                        }
                        drawRichLine(doc, cell.delta.text, centerX, rowTop + 8.4, {
                            style: 'normal',
                            fontSize: 6.3,
                            align: 'center',
                            fonts,
                        });
                    }
                }
                cellX += colW;
            });
        });

        // Outer rounded border
        doc.setDrawColor(226, 232, 240);
        doc.setLineWidth(0.35);
        doc.roundedRect(m, startY, w, totalH, 1.5, 1.5, 'S');

        let nextY = startY + totalH;
        if (isLastSlice && model.table.deltaLegend) {
            doc.setTextColor(100, 116, 139);
            drawRichLine(doc, model.table.deltaLegend, m + w, nextY + 4, {
                style: 'normal',
                fontSize: 7,
                align: 'right',
                fonts,
            });
            nextY += model.page.deltaLegendHeightMm;
        }
        return nextY;
    };

    function renderPdfDocument(jsPDFCtor, model, assets) {
        if (typeof jsPDFCtor !== 'function') {
            throw new Error('jsPDF constructor is required.');
        }

        const assetBag = assets && typeof assets === 'object' ? assets : {};
        const doc = new jsPDFCtor({
            orientation: model.page.orientation,
            unit: 'mm',
            format: model.page.format,
            compress: true,
        });

        let fonts = resolveFontsConfig(assetBag.fontFamily);
        if (typeof assetBag.registerFonts === 'function') {
            fonts = resolveFontsConfig(assetBag.registerFonts(doc, model.lang));
        }

        const m = model.page.marginMm;
        const w = model.page.contentWidthMm;
        const totalPages = model.layout.totalPages;

        // ---- PAGE 1 ----
        // Header
        let cursorY = m;
        const hasLogo = Boolean(assetBag.logoImageDataUrl);
        let logoDrawW = 0;
        let logoDrawH = 0;
        if (hasLogo) {
            const maxLogoW = Math.min(48, Math.max(12, model.header.logoWidthPx * 0.264583));
            const maxLogoH = 15;
            const ratio = Number(assetBag.logoAspectRatio) > 0 ? Number(assetBag.logoAspectRatio) : 3;
            logoDrawW = maxLogoW;
            logoDrawH = logoDrawW / ratio;
            if (logoDrawH > maxLogoH) {
                logoDrawH = maxLogoH;
                logoDrawW = logoDrawH * ratio;
            }
            const imgFormat = /^data:image\/jpe?g/i.test(assetBag.logoImageDataUrl) ? 'JPEG' : 'PNG';
            doc.addImage(assetBag.logoImageDataUrl, imgFormat, m + w - logoDrawW, cursorY, logoDrawW, logoDrawH, undefined, 'FAST');
        }

        const titleMaxW = hasLogo ? (w - logoDrawW - 6) : w;
        let textY = cursorY + 3.5;

        if (model.header.brandTitle) {
            doc.setTextColor(30, 135, 240);
            const brandRaw = model.header.brandTitle;
            const brandStr = GEORGIAN_RE.test(brandRaw) ? brandRaw : brandRaw.toUpperCase();
            const brandLines = wrapRichText(doc, brandStr, titleMaxW, 'bold', 7.8, fonts);
            if (brandLines[0]) {
                drawRichLine(doc, brandLines[0], m, textY, { style: 'bold', fontSize: 7.8, align: 'left', fonts });
                textY += 5.2;
            }
        }

        doc.setTextColor(3, 4, 94);
        const titleLines = wrapRichText(doc, model.header.widgetTitle, titleMaxW, 'bold', 13, fonts).slice(0, 2);
        titleLines.forEach((line) => {
            drawRichLine(doc, line, m, textY, { style: 'bold', fontSize: 13, align: 'left', fonts });
            textY += 5.2;
        });

        doc.setTextColor(100, 116, 139);
        drawRichLine(doc, model.header.generatedLabel, m, textY + 0.5, {
            style: 'normal',
            fontSize: 7.8,
            align: 'left',
            fonts,
        });

        const headerBottomY = Math.max(m + model.page.headerHeightMm, textY + 3, cursorY + logoDrawH + 3);
        doc.setDrawColor(3, 4, 94);
        doc.setLineWidth(0.6);
        doc.line(m, headerBottomY, m + w, headerBottomY);

        // 3-column Metadata Strip (Period | View | Last updated)
        const metaY = headerBottomY + 3.5;
        const metaH = model.page.metaHeightMm;
        doc.setFillColor(248, 250, 252);
        doc.setDrawColor(226, 232, 240);
        doc.setLineWidth(0.3);
        doc.roundedRect(m, metaY, w, metaH, 1.5, 1.5, 'FD');

        const metaColW = w / 3;
        model.meta.forEach((item, idx) => {
            const x = m + idx * metaColW;
            const align = idx === 2 ? 'right' : 'left';
            const textX = idx === 2 ? (m + w - 3.5) : (x + 3.5);

            doc.setTextColor(100, 116, 139);
            const rawLbl = String(item.label || '');
            const lbl = GEORGIAN_RE.test(rawLbl) ? rawLbl : rawLbl.toUpperCase();
            drawRichLine(doc, lbl, textX, metaY + 5.2, { style: 'bold', fontSize: 6.8, align, fonts });

            if (item.key === 'lastUpdated') {
                doc.setTextColor(3, 4, 94);
            } else {
                doc.setTextColor(15, 23, 42);
            }
            const valLines = wrapRichText(doc, String(item.value || '--'), metaColW - 7, 'bold', 8.8, fonts);
            drawRichLine(doc, valLines[0] || '--', textX, metaY + 11, { style: 'bold', fontSize: 8.8, align, fonts });
        });

        // Chart Card + Legend
        const chartCardY = metaY + metaH + 3.5;
        const legendH = estimateLegendHeightMm(model.legend);
        const chartCardH = model.layout.chartHeightMm + (model.page.chartCardPaddingMm * 2) + legendH;

        doc.setFillColor(255, 255, 255);
        doc.setDrawColor(226, 232, 240);
        doc.setLineWidth(0.3);
        doc.roundedRect(m, chartCardY, w, chartCardH, 1.5, 1.5, 'FD');

        if (assetBag.chartImageDataUrl) {
            const innerW = w - (model.page.chartCardPaddingMm * 2);
            const innerH = model.layout.chartHeightMm;
            const aspect = Number(assetBag.chartAspectRatio) > 0 ? Number(assetBag.chartAspectRatio) : (innerW / innerH);
            let drawW = innerW;
            let drawH = drawW / aspect;
            if (drawH > innerH) {
                drawH = innerH;
                drawW = drawH * aspect;
            }
            const drawX = m + (w - drawW) / 2;
            const drawY = chartCardY + model.page.chartCardPaddingMm + (innerH - drawH) / 2;
            const imgFormat = /^data:image\/jpe?g/i.test(assetBag.chartImageDataUrl) ? 'JPEG' : 'PNG';
            doc.addImage(assetBag.chartImageDataUrl, imgFormat, drawX, drawY, drawW, drawH, undefined, 'FAST');
        }

        // Structured Text Legend below chart
        if (model.legend.length) {
            const legendTopY = chartCardY + model.page.chartCardPaddingMm + model.layout.chartHeightMm + 2;
            doc.setDrawColor(241, 245, 249);
            doc.setLineWidth(0.25);
            doc.line(m + 3, legendTopY, m + w - 3, legendTopY);

            const swatchSize = 2.6;
            const itemGap = 6;
            const maxRowW = w - 8;

            const rows = [[]];
            let currentRowW = 0;
            model.legend.forEach((entry) => {
                const textW = measureRunsWidth(doc, entry.label, 'bold', 8, fonts);
                const itemW = swatchSize + 1.8 + textW;
                const nextW = currentRowW === 0 ? itemW : currentRowW + itemGap + itemW;
                if (nextW > maxRowW && rows[rows.length - 1].length) {
                    rows.push([]);
                    currentRowW = 0;
                }
                rows[rows.length - 1].push({ ...entry, itemW });
                currentRowW = currentRowW === 0 ? itemW : currentRowW + itemGap + itemW;
            });

            rows.forEach((row, rowIdx) => {
                const totalRowW = row.reduce((sum, item) => sum + item.itemW, 0) + Math.max(0, row.length - 1) * itemGap;
                let x = m + (w - totalRowW) / 2;
                const baselineY = legendTopY + 4.8 + rowIdx * 5;
                row.forEach((entry) => {
                    const [r, g, b] = hexToRgb(entry.color);
                    doc.setFillColor(r, g, b);
                    doc.roundedRect(x, baselineY - 2.3, swatchSize, swatchSize, 0.5, 0.5, 'F');
                    doc.setTextColor(30, 41, 59);
                    drawRichLine(doc, entry.label, x + swatchSize + 1.8, baselineY, {
                        style: 'bold',
                        fontSize: 8,
                        align: 'left',
                        fonts,
                    });
                    x += entry.itemW + itemGap;
                });
            });
        }

        // Table on Page 1 OR Page 2+
        if (model.layout.tablePlacement === 'page1') {
            drawTableSlice(doc, model, model.layout.tablePages[0] || [], chartCardY + chartCardH + 4, true, fonts);
            drawFooter(doc, model, 1, totalPages, fonts);
            drawWatermark(doc, model.branding.watermark, fonts);
        } else {
            drawFooter(doc, model, 1, totalPages, fonts);
            drawWatermark(doc, model.branding.watermark, fonts);

            model.layout.tablePages.forEach((sliceRows, sliceIdx) => {
                doc.addPage();
                const pageNum = sliceIdx + 2;
                drawRunningHeader(doc, model, fonts);
                const startY = m + model.page.runningHeaderHeightMm + 4;
                const isLast = sliceIdx === model.layout.tablePages.length - 1;
                drawTableSlice(doc, model, sliceRows, startY, isLast, fonts);
                drawFooter(doc, model, pageNum, totalPages, fonts);
                drawWatermark(doc, model.branding.watermark, fonts);
            });
        }

        return doc;
    }

    global.DashDPdfReport = {
        DEFAULT_BRAND_TITLE,
        PAGE,
        FONT_MANIFEST,
        buildReportModel,
        detectRequiredFontFamilies,
        loadFontsForModel,
        splitTextRuns,
        renderPdfDocument,
    };
})(typeof window !== 'undefined' ? window : globalThis);
