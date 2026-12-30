const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const zlib = require('node:zlib');

const extractPdfTextStreams = (pdfBuffer) => {
    const raw = Buffer.isBuffer(pdfBuffer) ? pdfBuffer : Buffer.from(pdfBuffer, 'latin1');
    const chunks = [raw.toString('latin1')];
    let pos = 0;
    while (pos < raw.length) {
        const startIdx = raw.indexOf('stream', pos);
        if (startIdx === -1) break;
        let dataStart = startIdx + 6;
        if (raw[dataStart] === 0x0d && raw[dataStart + 1] === 0x0a) dataStart += 2;
        else if (raw[dataStart] === 0x0a) dataStart += 1;
        const endIdx = raw.indexOf('endstream', dataStart);
        if (endIdx === -1) break;
        const slice = raw.subarray(dataStart, endIdx);
        try {
            chunks.push(zlib.inflateSync(slice).toString('latin1'));
        } catch (e) {
            // Non-flate or image stream; ignore.
        }
        pos = endIdx + 9;
    }
    return chunks.join('\n');
};

const { jsPDF } = require('../assets/vendors/jspdf.umd.min.js');
const reportCode = fs.readFileSync(path.join(__dirname, '../assets/widget-pdf-report.js'), 'utf8');

const sandbox = {
    window: {},
    Intl,
    Date,
    Math,
    Number,
    String,
    Array,
    Object,
    RegExp,
    Error,
    Map,
    Set,
    Promise,
    Buffer,
    Uint8Array,
    parseInt,
};
vm.runInNewContext(reportCode, sandbox);
const {
    buildReportModel,
    detectRequiredFontFamilies,
    loadFontsForModel,
    splitTextRuns,
    renderPdfDocument,
    DEFAULT_BRAND_TITLE,
} = sandbox.window.DashDPdfReport;
assert.equal(typeof buildReportModel, 'function');
assert.equal(typeof renderPdfDocument, 'function');

let checks = 0;
const ok = (cond, msg) => {
    assert.ok(cond, msg);
    checks++;
};

// 1. Single-indicator year/quarter matrix (matching screenshot + Period Model YoY/QoQ rules)
const trendDataScreenshot = {
    countries: ['Ukraine', 'Armenia', 'Georgia', 'Moldova'],
    periods: ['2020', '2021', '2022', '2023', '2024', '2025', 'Q1 2026', 'Q2 2026'],
    periods_meta: [
        { type: 'annual', year: 2020 },
        { type: 'annual', year: 2021 },
        { type: 'annual', year: 2022 },
        { type: 'annual', year: 2023 },
        { type: 'annual', year: 2024 },
        { type: 'annual', year: 2025 },
        { type: 'quarter', year: 2026, quarter: 'Q1' },
        { type: 'quarter', year: 2026, quarter: 'Q2' },
    ],
    indicators: {
        'SME Credit Disbursed': {
            Ukraine: [87928175, 75000000, 0, 129750000, 188750000, 315000000, 92211825, 174288175],
            Armenia: [0, 21048048, 17343869.18, 8483695.09, 7217987.73, 14769235, 12000000, 11212918.92],
            Georgia: [136026923, 60000000, 45783537.32, 0, 6558291.72, 0, null, 2],
            Moldova: [97500000, 25000000, 35000000, 12500000, 7500000, 22500000, 2500000, 0],
        },
    },
    last_sync: '18 December 2026',
};

const modelCompact = buildReportModel({
    lang: 'en',
    widgetTitle: 'SME Credit Disbursed',
    viewMode: 'bar',
    scaleMode: 'linear',
    isSingleIndicatorYearMode: true,
    curCty: 'All Countries',
    allCountriesLabel: 'All Countries',
    trendData: trendDataScreenshot,
    lastUpdated: '18 December 2026',
    branding: {
        brandTitle: 'EU4Business Ukraine — Analytics',
        signature: 'Official Analytics Report',
        watermark: 'CONFIDENTIAL',
        showGrowth: true,
    },
    legendEntries: [
        { label: 'Ukraine', color: '#7FD3F7' },
        { label: 'Armenia', color: '#BEE00F' },
        { label: 'Georgia', color: '#336DFF' },
        { label: 'Moldova', color: '#AF9BE2' },
    ],
    generatedAt: new Date('2026-12-30T16:00:00Z'),
});

// Metadata: exactly 3 columns, NO Countries column, exact period & lastUpdated
assert.equal(modelCompact.meta.length, 3);
assert.deepEqual(Array.from(modelCompact.meta.map((m) => m.key)), ['period', 'view', 'lastUpdated']);
assert.equal(modelCompact.meta[0].value, '2020 – Q2 2026');
assert.equal(modelCompact.meta[2].value, '18 December 2026');
ok(modelCompact.header.brandTitle === 'EU4Business Ukraine — Analytics', 'custom brand title applied');

// Table columns: Indicator + 4 countries + Total
assert.deepEqual(Array.from(modelCompact.table.columns), ['Indicator', 'Ukraine', 'Armenia', 'Georgia', 'Moldova', 'Total']);
assert.equal(modelCompact.table.hasTotalColumn, true);
assert.equal(modelCompact.table.rows.length, 8);

// Null vs 0 distinction
const q1Row = modelCompact.table.rows[6];
const q2Row = modelCompact.table.rows[7];
assert.equal(q1Row.label, 'Q1 2026');
assert.equal(q1Row.cells[2].value, null, 'missing Georgia Q1 2026 must remain null');
assert.equal(q1Row.cells[2].formatted, '', 'missing value renders empty string');
assert.equal(q2Row.cells[3].value, 0, 'zero Moldova Q2 2026 must remain 0');
assert.equal(q2Row.cells[3].formatted, '0', 'zero value renders "0"');

// YoY / QoQ strict Period Model rules
const row2020 = modelCompact.table.rows[0];
const row2021 = modelCompact.table.rows[1];
assert.equal(row2020.cells[0].delta, null, 'first year has no prior year delta');
assert.equal(row2021.cells[0].delta.kind, 'year', '2021 vs 2020 is YoY');
assert.equal(row2021.cells[0].delta.text, '-14.7% YoY');
assert.equal(row2021.cells[1].delta, null, 'previous value 0 must not divide by zero');
assert.equal(q1Row.cells[0].delta, null, 'Q1 2026 after annual 2025 must not compare quarter to annual sum');
assert.equal(q2Row.cells[0].delta.kind, 'quarter', 'Q2 2026 vs Q1 2026 is QoQ');
assert.equal(q2Row.cells[0].delta.text, '+89.0% QoQ');
assert.equal(q2Row.cells[2].delta, null, 'null previous value produces no delta');
assert.equal(q2Row.cells[4].delta.text, '+73.8% QoQ', 'TOTAL column computes QoQ');
checks += 12;

// 2. Whole-block table placement rule (fits page 1 vs moved to page 2 vs multi-page with repeated header)
const compact4Rows = buildReportModel({
    lang: 'en',
    widgetTitle: 'Compact Report',
    viewMode: 'bar',
    scaleMode: 'linear',
    isSingleIndicatorYearMode: false,
    curCty: 'All Countries',
    allCountriesLabel: 'All Countries',
    curY: 2026,
    curQ: 'Q2',
    rawData: {
        countries: ['Ukraine', 'Armenia', 'Georgia', 'Moldova'],
        indicators: {
            'Indicator A': { Ukraine: 100, Armenia: 50, Georgia: 25, Moldova: 10 },
            'Indicator B': { Ukraine: 200, Armenia: 80, Georgia: 40, Moldova: 20 },
            'Indicator C': { Ukraine: 300, Armenia: 90, Georgia: 60, Moldova: 30 },
        },
        previous: {
            'Indicator A': { Ukraine: 80, Armenia: 50, Georgia: 20, Moldova: 0 },
        },
    },
    lastUpdated: '18 December 2026',
    branding: { showGrowth: true },
    generatedAt: new Date('2026-12-30T16:00:00Z'),
});
assert.equal(compact4Rows.header.brandTitle, DEFAULT_BRAND_TITLE, 'default brand title fallback');
assert.equal(compact4Rows.meta[0].value, 'Q2 2026', 'single-period bar shows active curQ curY');
assert.equal(compact4Rows.layout.tablePlacement, 'page1', 'compact 3-row table fits as whole block on page 1');
assert.equal(compact4Rows.layout.totalPages, 1);
assert.equal(compact4Rows.table.rows[0].cells[0].delta.text, '+25.0% YoY');
checks += 5;

// 12 rows should NOT split on page 1 — moves cleanly as one block to page 2
const medium12Periods = Array.from({ length: 12 }, (_, i) => String(2015 + i));
const mediumModel = buildReportModel({
    lang: 'en',
    widgetTitle: 'Medium 12-Year Table',
    viewMode: 'bar',
    scaleMode: 'linear',
    isSingleIndicatorYearMode: true,
    curCty: 'All Countries',
    allCountriesLabel: 'All Countries',
    trendData: {
        countries: ['Ukraine', 'Armenia'],
        periods: medium12Periods,
        periods_meta: medium12Periods.map((y) => ({ type: 'annual', year: Number(y) })),
        indicators: {
            'Loans': {
                Ukraine: medium12Periods.map((_, i) => 100 + i * 10),
                Armenia: medium12Periods.map((_, i) => 50 + i * 5),
            },
        },
    },
    lastUpdated: '18 December 2026',
    branding: { showGrowth: true },
    generatedAt: new Date('2026-12-30T16:00:00Z'),
});
assert.equal(mediumModel.layout.tablePlacement, 'page2', '12-row table moves whole block to page 2');
assert.equal(mediumModel.layout.totalPages, 2, '12-row table fits on page 2 -> 2 pages total');
assert.equal(mediumModel.layout.repeatHeader, false);
checks += 3;

// 30 rows should move to page 2 and spill onto page 3 with repeatHeader = true
const huge30Periods = Array.from({ length: 30 }, (_, i) => String(1997 + i));
const hugeModel = buildReportModel({
    lang: 'en',
    widgetTitle: 'Huge 30-Year Table',
    viewMode: 'bar',
    scaleMode: 'linear',
    isSingleIndicatorYearMode: true,
    curCty: 'All Countries',
    allCountriesLabel: 'All Countries',
    trendData: {
        countries: ['Ukraine', 'Armenia'],
        periods: huge30Periods,
        periods_meta: huge30Periods.map((y) => ({ type: 'annual', year: Number(y) })),
        indicators: {
            'Loans': {
                Ukraine: huge30Periods.map((_, i) => 100 + i * 10),
                Armenia: huge30Periods.map((_, i) => 50 + i * 5),
            },
        },
    },
    lastUpdated: '18 December 2026',
    branding: { showGrowth: true },
    generatedAt: new Date('2026-12-30T16:00:00Z'),
});
assert.equal(hugeModel.layout.tablePlacement, 'page2');
assert.equal(hugeModel.layout.repeatHeader, true);
assert.ok(hugeModel.layout.totalPages >= 3, '30-row table spans at least 3 pages');
const totalChunkedRows = hugeModel.layout.tablePages.reduce((sum, slice) => sum + slice.length, 0);
assert.equal(totalChunkedRows, 30, 'all rows preserved across paginated slices');
checks += 4;

// 3. Growth toggle off
const noGrowthModel = buildReportModel({
    lang: 'en',
    widgetTitle: 'No Growth',
    viewMode: 'bar',
    scaleMode: 'linear',
    isSingleIndicatorYearMode: true,
    curCty: 'All Countries',
    allCountriesLabel: 'All Countries',
    trendData: trendDataScreenshot,
    branding: { showGrowth: false },
    generatedAt: new Date('2026-12-30T16:00:00Z'),
});
assert.equal(noGrowthModel.table.hasAnyDelta, false);
assert.equal(noGrowthModel.table.deltaLegend, '');
checks += 2;

// 4. All 5 plugin languages localize cleanly
for (const lang of ['en', 'uk', 'hy', 'ka', 'ro']) {
    const locModel = buildReportModel({
        lang,
        widgetTitle: `Report ${lang}`,
        viewMode: 'line',
        scaleMode: 'linear',
        trendData: trendDataScreenshot,
        branding: { showGrowth: true },
        generatedAt: new Date('2026-12-30T16:00:00Z'),
    });
    assert.equal(locModel.lang, lang);
    assert.ok(locModel.meta[0].label.length > 0);
    assert.ok(locModel.table.deltaLegend.length > 0);
    checks++;
}

// 5. Empty dataset does not crash
const emptyModel = buildReportModel({
    lang: 'en',
    widgetTitle: 'Empty Widget',
    viewMode: 'bar',
    scaleMode: 'linear',
    rawData: null,
    trendData: null,
    generatedAt: new Date('2026-12-30T16:00:00Z'),
});
assert.equal(emptyModel.table.rows.length, 0);
assert.equal(emptyModel.meta[2].value, '--');
assert.equal(emptyModel.layout.totalPages, 1);
checks += 3;

// 6. Real jsPDF 2.5.1 rendering verification (1-page, 2-page, 3-page, empty, font hook, desktop==mobile parity)
let fontHookCalled = false;
const pdf1 = renderPdfDocument(jsPDF, compact4Rows, {
    registerFonts: (doc) => {
        fontHookCalled = typeof doc.addFont === 'function';
        return 'helvetica';
    },
});
assert.equal(fontHookCalled, true, 'registerFonts hook called for PDF-03 font extension');
assert.equal(pdf1.getNumberOfPages(), 1);
assert.ok(Math.abs(pdf1.internal.pageSize.getWidth() - 210) < 0.5, 'A4 width ~210mm');
assert.ok(Math.abs(pdf1.internal.pageSize.getHeight() - 297) < 0.5, 'A4 height ~297mm');
const rawPdf1 = pdf1.output();
const textPdf1 = extractPdfTextStreams(Buffer.from(pdf1.output('arraybuffer')));
assert.ok(rawPdf1.startsWith('%PDF-'), 'valid PDF header');
assert.ok(rawPdf1.includes('%%EOF'), 'valid PDF EOF');
assert.ok(textPdf1.includes('Compact Report'), 'selectable widget title present in PDF stream');
assert.ok(textPdf1.includes('Q2 2026'), 'active period present in PDF stream');
assert.ok(textPdf1.includes('18 December 2026'), 'Last updated present in PDF stream');
assert.ok(textPdf1.includes('Page 1 / 1'), 'page numbering present in PDF stream');
checks += 10;

// Desktop vs Mobile parity: buildReportModel ignores screen width -> identical models and outputs
const pdf1Repeat = renderPdfDocument(jsPDF, compact4Rows, {});
assert.equal(pdf1.getNumberOfPages(), pdf1Repeat.getNumberOfPages());
assert.equal(pdf1.output().length, pdf1Repeat.output().length, 'deterministic PDF output independent of viewport');
checks += 2;

const pdf2 = renderPdfDocument(jsPDF, mediumModel, {});
assert.equal(pdf2.getNumberOfPages(), 2, '2-page PDF produced when table moves to page 2');
const textPdf2 = extractPdfTextStreams(Buffer.from(pdf2.output('arraybuffer')));
assert.ok(textPdf2.includes('Page 1 / 2') && textPdf2.includes('Page 2 / 2'), 'running page numbers on both pages');
checks += 2;

const pdf3 = renderPdfDocument(jsPDF, hugeModel, {});
assert.equal(pdf3.getNumberOfPages(), hugeModel.layout.totalPages, 'multi-page PDF matches planned page count');
const textPdf3 = extractPdfTextStreams(Buffer.from(pdf3.output('arraybuffer')));
assert.ok(textPdf3.includes(`Page ${hugeModel.layout.totalPages} / ${hugeModel.layout.totalPages}`));
checks += 2;

const pdfEmpty = renderPdfDocument(jsPDF, emptyModel, {});
assert.equal(pdfEmpty.getNumberOfPages(), 1);
assert.ok(extractPdfTextStreams(Buffer.from(pdfEmpty.output('arraybuffer'))).includes('No data available for the selected filters.'));
checks += 2;

// 7. Noto Sans script detection, mixed-script run splitting, lazy loading + real 5-locale Unicode PDFs
assert.deepEqual(Array.from(detectRequiredFontFamilies(compact4Rows)), ['NotoSans']);
const hyDetectModel = buildReportModel({ lang: 'hy', widgetTitle: 'EU4Business ՎԶԵԲ', trendData: trendDataScreenshot });
assert.deepEqual(Array.from(detectRequiredFontFamilies(hyDetectModel)), ['NotoSans', 'NotoSansArmenian']);
const kaDetectModel = buildReportModel({ lang: 'ka', widgetTitle: 'EU4Business საქართველო', trendData: trendDataScreenshot });
assert.deepEqual(Array.from(detectRequiredFontFamilies(kaDetectModel)), ['NotoSans', 'NotoSansGeorgian']);
const mixedDetectModel = buildReportModel({ lang: 'en', widgetTitle: 'ՎԶԵԲ + საქართველო' });
assert.deepEqual(Array.from(detectRequiredFontFamilies(mixedDetectModel)), ['NotoSans', 'NotoSansArmenian', 'NotoSansGeorgian']);
checks += 4;

const hyRuns = splitTextRuns('EU4Business ՎԶԵԲ — +89.0% եռ/եռ', {
    base: 'NotoSans',
    armenian: 'NotoSansArmenian',
    georgian: null,
});
assert.equal(hyRuns.length, 6);
assert.equal(hyRuns[0].family, 'NotoSans');          // "EU4Business "
assert.equal(hyRuns[1].family, 'NotoSansArmenian');  // "ՎԶԵԲ "
assert.equal(hyRuns[2].family, 'NotoSans');          // "— +89.0% "
assert.equal(hyRuns[3].family, 'NotoSansArmenian');  // "եռ"
assert.equal(hyRuns[4].family, 'NotoSans');          // "/" (ASCII slash stays in NotoSans!)
assert.equal(hyRuns[5].family, 'NotoSansArmenian');  // "եռ"
checks += 7;

(async () => {
    const fontsDir = path.join(__dirname, '../assets/vendors/fonts');
    let fetchCount = 0;
    const localFetch = async (url) => {
        fetchCount++;
        const fileName = path.basename(url);
        const fullPath = path.join(fontsDir, fileName);
        const buf = fs.readFileSync(fullPath);
        return {
            ok: true,
            arrayBuffer: async () => buf.buffer.slice(buf.byteOffset, buf.byteOffset + buf.byteLength),
        };
    };

    const localeFixtures = [
        {
            lang: 'en',
            brand: 'EU4Business EBRD Credit Line — Analytics Report',
            title: 'Cumulative SME Financing Volume by Country',
            countries: ['Ukraine', 'Armenia', 'Georgia', 'Moldova'],
            signature: 'EU4Business EBRD Credit Line · Official Analytics Export',
            expectFont: 'NotoSans',
        },
        {
            lang: 'uk',
            brand: 'Кредитна лінія EU4Business-ЄБРР — Аналітичний звіт',
            title: 'Сукупний обсяг фінансування МСП за країнами',
            countries: ['Україна', 'Вірменія', 'Грузія', 'Молдова'],
            signature: 'Кредитна лінія EU4Business-ЄБРР · Офіційний звіт',
            expectFont: 'NotoSans',
        },
        {
            lang: 'ro',
            brand: 'Linia de credit EU4Business BERD — Raport analitic',
            title: 'Volumul finanțării IMM-urilor pe țări (ăâîșț)',
            countries: ['Ucraina', 'Armenia', 'Georgia', 'Moldova'],
            signature: 'Linia de credit EU4Business BERD · Export oficial',
            expectFont: 'NotoSans',
        },
        {
            lang: 'hy',
            brand: 'EU4Business ՎԶԵԲ վարկային գիծ — Վերլուծական հաշվետվություն',
            title: 'ՓՄՁ ֆինանսավորման ծավալը ըստ երկրների',
            countries: ['Ուկրաինա', 'Հայաստան', 'Վրաստան', 'Մոլդովա'],
            signature: 'EU4Business ՎԶԵԲ վարկային գիծ · Պաշտոնական արտահանում',
            expectFont: 'NotoSansArmenian',
        },
        {
            lang: 'ka',
            brand: 'EU4Business EBRD საკრედიტო ხაზი — ანალიტიკური ანგარიში',
            title: 'მცირე და საშუალო ბიზნესის დაფინანსება ქვეყნების მიხედვით',
            countries: ['უკრაინა', 'სომხეთი', 'საქართველო', 'მოლდოვა'],
            signature: 'EU4Business EBRD საკრედიტო ხაზი · ოფიციალური ანგარიში',
            expectFont: 'NotoSansGeorgian',
        },
    ];

    for (const fx of localeFixtures) {
        const localizedTrend = {
            countries: fx.countries,
            periods: trendDataScreenshot.periods,
            periods_meta: trendDataScreenshot.periods_meta,
            indicators: {
                [fx.title]: {
                    [fx.countries[0]]: trendDataScreenshot.indicators['SME Credit Disbursed'].Ukraine,
                    [fx.countries[1]]: trendDataScreenshot.indicators['SME Credit Disbursed'].Armenia,
                    [fx.countries[2]]: trendDataScreenshot.indicators['SME Credit Disbursed'].Georgia,
                    [fx.countries[3]]: trendDataScreenshot.indicators['SME Credit Disbursed'].Moldova,
                },
            },
        };
        const m = buildReportModel({
            lang: fx.lang,
            widgetTitle: fx.title,
            viewMode: 'bar',
            scaleMode: 'linear',
            isSingleIndicatorYearMode: true,
            curCty: 'All Countries',
            allCountriesLabel: 'All Countries',
            trendData: localizedTrend,
            lastUpdated: '18 Dec 2026',
            branding: {
                brandTitle: fx.brand,
                signature: fx.signature,
                watermark: 'CONFIDENTIAL',
                showGrowth: true,
            },
            legendEntries: fx.countries.map((c, idx) => ({
                label: c,
                color: ['#7FD3F7', '#BEE00F', '#336DFF', '#AF9BE2'][idx],
            })),
            generatedAt: new Date('2026-12-30T16:00:00Z'),
        });

        const registerFonts = await loadFontsForModel(m, 'https://example.test/assets/vendors/fonts/', localFetch);
        assert.equal(typeof registerFonts, 'function', `${fx.lang}: font loader returned registerFonts`);
        const doc = renderPdfDocument(jsPDF, m, { registerFonts });
        const bytes = Buffer.from(doc.output('arraybuffer'));
        assert.equal(bytes.subarray(0, 5).toString('ascii'), '%PDF-', `${fx.lang}: valid PDF header`);
        assert.ok(bytes.includes('ToUnicode'), `${fx.lang}: embedded ToUnicode CMap for selectable text`);
        assert.ok(bytes.includes('NotoSans'), `${fx.lang}: embeds NotoSans base font`);
        assert.ok(bytes.includes(fx.expectFont), `${fx.lang}: embeds ${fx.expectFont}`);
        assert.equal(doc.getNumberOfPages(), m.layout.totalPages, `${fx.lang}: exact page count`);
        assert.ok(bytes.length < 300000, `${fx.lang}: compressed Unicode PDF stays compact (${bytes.length} bytes)`);
        checks += 6;
    }

    // Verify font cache avoids duplicate network fetches on repeat export
    const fetchesBeforeRepeat = fetchCount;
    await loadFontsForModel(hyDetectModel, 'https://example.test/assets/vendors/fonts/', localFetch);
    assert.equal(fetchCount, fetchesBeforeRepeat, 'font cache serves repeated exports with 0 network fetches');
    checks++;

    // 8. Edge-case coverage (PDF-04): donut, multi-indicator line, negative values, single country, long names, offline font fallback
    const donutModel = buildReportModel({
        lang: 'ro',
        widgetTitle: 'Distribuția finanțării IMM-urilor pe țări partenere în cadrul programului EU4Business-BERD 2026',
        viewMode: 'donut',
        scaleMode: 'linear',
        curCty: 'All Countries',
        allCountriesLabel: 'All Countries',
        curY: 2026,
        curQ: 'Q2',
        rawData: {
            countries: ['Ucraina', 'Armenia', 'Georgia', 'Moldova'],
            indicators: {
                'Credite IMM acordate cu garanție și grant de cofinanțare pe termen lung': {
                    Ucraina: 174288175,
                    Armenia: 11212918.92,
                    Georgia: -5400000,
                    Moldova: 0,
                },
            },
            previous: {
                'Credite IMM acordate cu garanție și grant de cofinanțare pe termen lung': {
                    Ucraina: 150000000,
                    Armenia: 12000000,
                    Georgia: -2700000,
                    Moldova: 1000000,
                },
            },
        },
        lastUpdated: '18 decembrie 2026',
        branding: {
            brandTitle: 'Linia de credit EU4Business BERD — Raport analitic',
            signature: 'Linia de credit EU4Business BERD · Export oficial',
            watermark: 'CONFIDENTIAL',
            showGrowth: true,
        },
        legendEntries: [
            { label: 'Ucraina', color: '#7FD3F7' },
            { label: 'Armenia', color: '#BEE00F' },
            { label: 'Georgia', color: '#336DFF' },
            { label: 'Moldova', color: '#AF9BE2' },
        ],
        generatedAt: new Date('2026-12-30T16:00:00Z'),
    });
    assert.ok(donutModel.meta[1].value.includes('Inel') && donutModel.meta[1].value.includes('Pondere'), 'donut uses localized Share scale');
    assert.equal(donutModel.table.rows[0].cells[2].value, -5400000, 'negative value preserved');
    assert.equal(donutModel.table.rows[0].cells[2].delta.text, '-100% an/an', 'negative-to-more-negative YoY computed via |prev|');
    const donutFonts = await loadFontsForModel(donutModel, 'https://example.test/assets/vendors/fonts/', localFetch);
    const donutPdf = renderPdfDocument(jsPDF, donutModel, { registerFonts: donutFonts });
    assert.equal(donutPdf.getNumberOfPages(), 1);
    assert.equal(Buffer.from(donutPdf.output('arraybuffer')).subarray(0, 5).toString('ascii'), '%PDF-');
    checks += 5;

    // Single-country filter omits redundant TOTAL column
    const singleCountryModel = buildReportModel({
        lang: 'uk',
        widgetTitle: 'Фінансування — Україна',
        viewMode: 'bar',
        scaleMode: 'linear',
        isSingleIndicatorYearMode: true,
        curCty: 'Україна',
        allCountriesLabel: 'Усі країни',
        trendData: {
            countries: ['Україна', 'Вірменія'],
            periods: ['2024', '2025'],
            periods_meta: [{ type: 'annual', year: 2024 }, { type: 'annual', year: 2025 }],
            indicators: {
                'Кредити': {
                    'Україна': [100, 150],
                    'Вірменія': [40, 60],
                },
            },
        },
        lastUpdated: '18 грудня 2026',
        generatedAt: new Date('2026-12-30T16:00:00Z'),
    });
    assert.equal(singleCountryModel.table.hasTotalColumn, false, 'single country omits redundant TOTAL column');
    assert.deepEqual(Array.from(singleCountryModel.table.columns), ['Показник', 'Україна']);
    assert.equal(singleCountryModel.table.rows[1].cells[0].delta.text, '+50.0% рік до року');
    checks += 3;

    // Multi-indicator line chart (no cross-indicator TOTAL column)
    const multiLineModel = buildReportModel({
        lang: 'en',
        widgetTitle: 'Multi-Indicator Trend',
        viewMode: 'line',
        scaleMode: 'logarithmic',
        curCty: 'All Countries',
        allCountriesLabel: 'All Countries',
        trendData: {
            countries: ['Ukraine', 'Armenia'],
            periods: ['2024', '2025'],
            periods_meta: [{ type: 'annual', year: 2024 }, { type: 'annual', year: 2025 }],
            indicators: {
                'Loans (EUR)': { Ukraine: [100, 120], Armenia: [50, 60] },
                'Sub-loans (count)': { Ukraine: [10, 15], Armenia: [5, 10] },
            },
        },
        lastUpdated: '18 Dec 2026',
        generatedAt: new Date('2026-12-30T16:00:00Z'),
    });
    assert.equal(multiLineModel.table.hasTotalColumn, false, 'multi-indicator line omits cross-unit TOTAL');
    assert.deepEqual(Array.from(multiLineModel.table.columns), ['Period', 'Loans (EUR)', 'Sub-loans (count)']);
    assert.equal(multiLineModel.table.rows[1].cells[0].value, 180);
    assert.equal(multiLineModel.table.rows[1].cells[1].value, 25);
    assert.equal(multiLineModel.meta[1].value, 'Line · Logarithmic');
    checks += 5;

    // Multi-page 30-row Unicode table with Noto Sans (repeated header across pages)
    const hugeUkPeriods = Array.from({ length: 30 }, (_, i) => String(1997 + i));
    const hugeUkModel = buildReportModel({
        lang: 'uk',
        widgetTitle: 'Довгострокова динаміка фінансування МСП (1997–2026)',
        viewMode: 'bar',
        scaleMode: 'linear',
        isSingleIndicatorYearMode: true,
        curCty: 'All Countries',
        allCountriesLabel: 'All Countries',
        trendData: {
            countries: ['Україна', 'Вірменія', 'Грузія', 'Молдова'],
            periods: hugeUkPeriods,
            periods_meta: hugeUkPeriods.map((y) => ({ type: 'annual', year: Number(y) })),
            indicators: {
                'Кредити': {
                    'Україна': hugeUkPeriods.map((_, i) => 1000000 + i * 250000),
                    'Вірменія': hugeUkPeriods.map((_, i) => 500000 + i * 100000),
                    'Грузія': hugeUkPeriods.map((_, i) => 400000 + i * 80000),
                    'Молдова': hugeUkPeriods.map((_, i) => 300000 + i * 60000),
                },
            },
        },
        lastUpdated: '18 грудня 2026',
        branding: {
            brandTitle: 'Кредитна лінія EU4Business-ЄБРР — Аналітичний звіт',
            signature: 'Кредитна лінія EU4Business-ЄБРР · Офіційний звіт',
            watermark: 'CONFIDENTIAL',
            showGrowth: true,
        },
        generatedAt: new Date('2026-12-30T16:00:00Z'),
    });
    const hugeUkFonts = await loadFontsForModel(hugeUkModel, 'https://example.test/assets/vendors/fonts/', localFetch);
    const hugeUkPdf = renderPdfDocument(jsPDF, hugeUkModel, { registerFonts: hugeUkFonts });
    assert.equal(hugeUkModel.layout.tablePlacement, 'page2');
    assert.equal(hugeUkModel.layout.repeatHeader, true);
    assert.equal(hugeUkPdf.getNumberOfPages(), hugeUkModel.layout.totalPages);
    assert.ok(Buffer.from(hugeUkPdf.output('arraybuffer')).includes('ToUnicode'));
    checks += 4;

    // Graceful fallback when font fetch fails (network/500 error)
    const failingFetch = async () => ({ ok: false, status: 500 });
    const fallbackReg = await loadFontsForModel(
        buildReportModel({ lang: 'en', widgetTitle: 'Offline Fallback' }),
        'https://offline.test/fonts/',
        failingFetch
    );
    assert.equal(fallbackReg, null, 'failed font fetch returns null instead of throwing');
    const fallbackPdf = renderPdfDocument(jsPDF, compact4Rows, { registerFonts: fallbackReg });
    assert.equal(fallbackPdf.getNumberOfPages(), 1);
    checks += 2;

    console.log(`OK: ${checks} PDF report model, Noto Sans 5-locale Unicode, edge-case, and jsPDF A4 checks passed.`);
})().catch((err) => {
    console.error(err);
    process.exitCode = 1;
});
