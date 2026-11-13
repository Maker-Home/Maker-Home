// What every page the frontend serves must do (docs/codingStandards.md, Pages and JavaScript): carry a
// content security policy that allows no inline script or style and nothing from another host, and work
// at 360 pixels wide with no sideways scrolling. openPage() is the helper a spec opens a page with: it
// checks the policy header, runs axe, and repeats the width check and axe at 360 pixels wide, all under
// the console watch of the test that calls it.

import { checkAccessibility } from './accessibility.js';
import { expect } from './watch.js';

/** The narrowest screen a page must work on, in CSS pixels. */
export const NARROWEST = 360;

/** Sources that would let in an inline script or style, evaluated code, or any host at all. */
const UNSAFE_SOURCES = ["'unsafe-inline'", "'unsafe-eval'", "'unsafe-hashes'", "'wasm-unsafe-eval'", '*', 'data:', 'http:', 'https:'];

/**
 * A content security policy, parsed into its directives.
 *
 * @param {string} header The header's value.
 * @returns {Map<string, string[]>} Each directive's sources.
 */
function directives(header) {
    const parsed = new Map();
    for (const part of header.split(';')) {
        const [name, ...sources] = part.trim().split(/\s+/);
        if (name) {
            parsed.set(name.toLowerCase(), sources);
        }
    }
    return parsed;
}

/**
 * Assert that an answer carries a content security policy that keeps the page to its own host and
 * allows no inline script or style.
 *
 * @param {import('@playwright/test').Response} response The page's answer.
 */
export function checkPolicyHeader(response) {
    const header = response.headers()['content-security-policy'];
    expect(header, `${response.url()} carries a content security policy`).toBeTruthy();
    const policy = directives(header);
    expect(policy.get('default-src'), 'default-src is the page\'s own host').toEqual(["'self'"]);
    for (const name of ['script-src', 'style-src']) {
        const sources = policy.get(name) ?? policy.get('default-src');
        const unsafe = sources.filter((source) => UNSAFE_SOURCES.includes(source));
        expect(unsafe, `${name} allows no inline code and no other host`).toEqual([]);
    }
}

/**
 * Assert that the page does not scroll sideways at its current width.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
export async function checkNoSidewaysScroll(page) {
    const width = page.viewportSize()?.width;
    await expect
        .poll(
            () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth),
            { message: `${page.url()} scrolls sideways at ${width} pixels wide` },
        )
        .toBeLessThanOrEqual(0);
}

/**
 * Open a page of the frontend and make the checks every page owes: the policy header, axe, and no
 * sideways scrolling, at the project's own width and again at 360 pixels wide. The page is left at the
 * project's own width.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} address The page's path on the frontend.
 * @returns {Promise<import('@playwright/test').Response>} The page's answer.
 */
export async function openPage(page, address) {
    const response = await page.goto(address);
    expect(response, `${address} answered`).not.toBeNull();
    expect(response.status(), `${address} answered with a page`).toBe(200);
    checkPolicyHeader(response);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    const size = page.viewportSize();
    if (size !== null && size.width !== NARROWEST) {
        await page.setViewportSize({ width: NARROWEST, height: size.height });
        await page.reload();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        await page.setViewportSize(size);
    }
    return response;
}
