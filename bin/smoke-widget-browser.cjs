// Run with PLAYWRIGHT_MODULE pointing to an external playwright installation.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

async function main() {
    const url = new URL(process.argv[2] || '');
    assert.equal(url.protocol, 'https:');
    assert.match(url.hostname, /(?:^|\.)stage\.eu4business-ebrdcreditline\.wss-develope\.uk$/);
    const browser = await chromium.launch({ headless: true });
    try {
        for (const viewport of [{ width: 1440, height: 900 }, { width: 393, height: 851 }]) {
            const context = await browser.newContext({ viewport, acceptDownloads: true });
            try {
                const page = await context.newPage();
                const errors = [];
                page.on('pageerror', error => errors.push(error.message));
                await page.goto(url.href, { waitUntil: 'load', timeout: 60000 });
                await page.waitForFunction(() => {
                    const firstCanvas = document.querySelector('.dashd-widget-container .dashd-canvas');
                    return Boolean(window.Chart && firstCanvas && Chart.getChart(firstCanvas));
                }, { timeout: 30000 });
                const result = await page.evaluate(async () => {
                    const root = document.querySelector('.dashd-widget-container');
                    const canvas = root.querySelector('.dashd-canvas');
                    const parent = root.parentNode, next = root.nextSibling;
                    const html = document.documentElement, body = document.body;
                    const htmlDark = html.classList.contains('wp-dark-mode-active');
                    const bodyDark = body.classList.contains('wp-dark-mode-active');
                    const defaults = [Chart.defaults.color, Chart.defaults.borderColor];
                    const wait = () => new Promise(resolve => setTimeout(resolve, 100));
                    const until = async predicate => {
                        for (let i = 0; i < 100; i++) {
                            if (predicate()) return true;
                            await wait();
                        }
                        return false;
                    };
                    try {
                        html.classList.remove('wp-dark-mode-active');
                        body.classList.remove('wp-dark-mode-active');
                        await until(() => Chart.getChart(canvas)?.options.color === '#666');
                        html.classList.add('wp-dark-mode-active');
                        const dark = await until(() => Chart.getChart(canvas)?.options.color === '#94a3b8');
                        const isolated = defaults[0] === Chart.defaults.color && defaults[1] === Chart.defaults.borderColor;
                        root.dispatchEvent(new Event('dashd-reinit'));
                        root.dispatchEvent(new Event('dashd-reinit'));
                        await wait();
                        root.remove();
                        const disposed = await until(() => !Chart.getChart(canvas) && !root.dataset.dashdInited);
                        parent.insertBefore(root, next);
                        const remounted = await until(() => !!Chart.getChart(canvas));
                        return { dark, isolated, disposed, remounted };
                    } finally {
                        if (!root.isConnected) parent.insertBefore(root, next);
                        html.classList.toggle('wp-dark-mode-active', htmlDark);
                        body.classList.toggle('wp-dark-mode-active', bodyDark);
                    }
                });
                for (const [key, value] of Object.entries(result)) assert.equal(value, true, key);
                const download = page.waitForEvent('download', { timeout: 60000 });
                await page.locator('.dashd-export-pdf').first().click();
                const pdf = await download;
                assert.match(pdf.suggestedFilename(), /\.pdf$/i);
                assert.equal(await pdf.failure(), null);
                const pdfPath = await pdf.path();
                assert.ok(pdfPath, 'downloaded PDF should be saved to a readable path');
                const pdfBytes = fs.readFileSync(pdfPath);
                assert.ok(pdfBytes.length > 500, 'downloaded PDF should not be empty');
                assert.equal(pdfBytes.subarray(0, 5).toString('ascii'), '%PDF-', 'downloaded file must start with %PDF-');
                assert.deepEqual(errors, []);
                console.log(`PASS ${viewport.width}x${viewport.height}: theme, lifecycle, PDF (${pdfBytes.length} bytes)`);
            } finally {
                await context.close();
            }
        }
    } finally {
        await browser.close();
    }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
