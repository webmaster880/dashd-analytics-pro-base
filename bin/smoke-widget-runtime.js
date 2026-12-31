/**
 * Standalone Node smoke checks for assets/widget-runtime.js helpers & lazy PDF loader.
 * Usage: node bin/smoke-widget-runtime.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const runtimeCode = fs.readFileSync(path.join(__dirname, '..', 'assets', 'widget-runtime.js'), 'utf8');

const appendedScripts = [];
const documentStub = {
    readyState: 'complete',
    documentElement: { classList: { contains: () => false } },
    body: { classList: { contains: () => false } },
    head: {
        appendChild(node) {
            appendedScripts.push(node);
            setImmediate(() => node.onload && node.onload());
        },
    },
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener: () => {},
    createElement: (tag) => ({ tagName: tag.toUpperCase(), dataset: {} }),
};

class FakeMutationObserver {
    observe() {}
    disconnect() {}
}

const sandbox = {
    window: null,
    document: documentStub,
    MutationObserver: FakeMutationObserver,
    console,
    setTimeout,
    clearTimeout,
};
sandbox.window = sandbox;

vm.runInNewContext(runtimeCode, sandbox);

const rt = sandbox.window.DashDWidgetRuntime;
assert.ok(rt && typeof rt.mount === 'function', 'DashDWidgetRuntime.mount exposed');
assert.ok(typeof rt.mountAll === 'function', 'DashDWidgetRuntime.mountAll exposed');
assert.ok(typeof rt.loadScriptOnce === 'function', 'DashDWidgetRuntime.loadScriptOnce exposed');
assert.ok(typeof rt.sanitizeCsvCell === 'function', 'DashDWidgetRuntime.sanitizeCsvCell exposed');

// 1. CSV sanitizer: preserves negative numbers with thousands/decimals, blocks formula injection.
assert.equal(rt.sanitizeCsvCell('-1,234.56'), '-1,234.56', 'Preserves Anglo negative thousands');
assert.equal(rt.sanitizeCsvCell('-1 234,56'), '-1 234,56', 'Preserves EU space-thousands negative');
assert.equal(rt.sanitizeCsvCell('-42'), '-42', 'Preserves plain negative integer');
assert.equal(rt.sanitizeCsvCell('1234.5'), '1234.5', 'Preserves plain positive float');
assert.equal(rt.sanitizeCsvCell('=SUM(A1:A5)'), "'=SUM(A1:A5)", 'Neutralizes = formula');
assert.equal(rt.sanitizeCsvCell('+cmd|calc'), "'+cmd|calc", 'Neutralizes + formula');
assert.equal(rt.sanitizeCsvCell('@SUM(1,2)'), "'@SUM(1,2)", 'Neutralizes @ formula');
assert.equal(rt.sanitizeCsvCell('-SUM(1,2)'), "'-SUM(1,2)", 'Neutralizes - formula text');

// 2. Lazy script loader deduplicates concurrent/repeated loads.
(async () => {
    await Promise.all([
        rt.loadScriptOnce('https://example.test/jspdf.umd.min.js'),
        rt.loadScriptOnce('https://example.test/jspdf.umd.min.js'),
    ]);
    await rt.loadScriptOnce('https://example.test/jspdf.umd.min.js');
    assert.equal(appendedScripts.length, 1, 'loadScriptOnce injects script tag exactly once');
    console.log('OK: 13 widget runtime helper & lazy-loader checks passed.');
})().catch((err) => {
    console.error(err);
    process.exit(1);
});
