// The automated accessibility check (docs/design.md D158, docs/codingStandards.md, Browser tests): axe,
// through @axe-core/playwright, with every rule it runs by default, which take in WCAG 2.1 A and AA.
// Any violation fails the test, each named with the elements it was found on.

import AxeBuilder from '@axe-core/playwright';
import { expect } from './watch.js';

/**
 * Run axe over the page as it stands and fail on any violation.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
export async function checkAccessibility(page) {
    const results = await new AxeBuilder({ page }).analyze();
    const violations = results.violations.map((violation) => {
        const where = violation.nodes.map((node) => node.target.join(' ')).join(', ');
        return `${violation.id} (${violation.impact}): ${violation.help}, at ${where}`;
    });
    expect(violations, `Accessibility violations on ${page.url()} at ${page.viewportSize()?.width} pixels wide`).toEqual([]);
}
