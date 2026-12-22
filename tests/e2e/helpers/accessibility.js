// The automated accessibility check (docs/design.md D158, docs/codingStandards.md, Browser tests): axe,
// through @axe-core/playwright, with every rule it runs by default, which take in WCAG 2.1 A and AA.
// Any violation fails the test, each named with the elements it was found on and what axe found there,
// such as the contrast it measured and the two colors.
//
// axe runs in the page, on the page's own timers, which a browser with script off never fires, so axe
// would wait for ever there. A page of a context made with script off is checked as a copy: the page as
// the browser drew it, its <noscript> parts as drawn with script off, opened in a context of its own at
// the same width with every script the copy asks for refused, so it is drawn as the page was.
//
// A page with script on is checked once every running animation that ends has ended, so axe reads the
// colors the page settles on and not a fade half-way through. An animation driven by scrolling, as a
// table's edge fades, and a paused one are not waited for: neither ends while the page stands still.

import AxeBuilder from '@axe-core/playwright';
import { expect, isScriptOff } from './watch.js';

/**
 * Run axe over a copy of a page drawn with script off, in a context with script on that loads no script.
 *
 * @param {import('@playwright/test').Page} page The page, in a context made with script off.
 * @returns {Promise<import('axe-core').AxeResults>} What axe found.
 */
async function analyzeScriptOff(page) {
    const address = page.url().split('#')[0];
    const drawn = (await page.content()).replace(/<\/?noscript>/g, '');
    const browser = page.context().browser();
    expect(browser, 'the page\'s context belongs to a browser').not.toBeNull();
    // Script is named on, since the test's own options, script off among them, are every new context's defaults.
    const copy = await browser.newContext({ viewport: page.viewportSize(), javaScriptEnabled: true });
    try {
        const shown = await copy.newPage();
        await shown.route('**/*', (route) => {
            const request = route.request();
            if (request.resourceType() === 'document' && request.url() === address) {
                return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: drawn });
            }
            return request.resourceType() === 'script' ? route.abort() : route.continue();
        });
        await shown.goto(address);
        return await new AxeBuilder({ page: shown }).analyze();
    } finally {
        await copy.close();
    }
}

/**
 * Run axe over the page as it stands and fail on any violation.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
export async function checkAccessibility(page) {
    if (!isScriptOff(page.context())) {
        await page.evaluate(() => Promise.all(document.getAnimations()
            .filter((animation) => animation.timeline === document.timeline && animation.playState === 'running'
                && animation.effect?.getComputedTiming().endTime !== Infinity)
            .map((animation) => animation.finished.catch(() => null))));
    }
    const results = isScriptOff(page.context()) ? await analyzeScriptOff(page) : await new AxeBuilder({ page }).analyze();
    const violations = results.violations.map((violation) => {
        const where = violation.nodes.map((node) => {
            const found = [...node.any, ...node.all, ...node.none].find((check) => check.message)?.message;
            return found === undefined ? node.target.join(' ') : `${node.target.join(' ')} (${found})`;
        }).join(', ');
        return `${violation.id} (${violation.impact}): ${violation.help}, at ${where}`;
    });
    expect(violations, `Accessibility violations on ${page.url()} at ${page.viewportSize()?.width} pixels wide`).toEqual([]);
}
