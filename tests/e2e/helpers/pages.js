// What every page the frontend serves must do (docs/codingStandards.md, Pages and JavaScript; docs/design.md
// SEC-18): carry a content security policy that allows no inline script or style and nothing from another
// host, and work at 360 pixels wide with no sideways scrolling. openPage() is the helper a spec opens a
// page with: it checks the policy header, runs axe, and repeats the width check and axe at 360 pixels
// wide, all under the console watch of the test that calls it.

import { checkAccessibility } from './accessibility.js';
import { expect } from './watch.js';

/** The narrowest screen a page must work on, in CSS pixels. */
export const NARROWEST = 360;

/** The fetch directives: each falls back to default-src when it is not given. */
const FETCH_DIRECTIVES = [
    'default-src', 'script-src', 'style-src', 'img-src', 'connect-src', 'font-src', 'media-src', 'object-src',
    'frame-src', 'child-src', 'worker-src', 'manifest-src', 'script-src-elem', 'script-src-attr', 'style-src-elem',
    'style-src-attr',
];

/** What the directives that do not fall back to default-src must be, exactly. */
const FIXED_DIRECTIVES = {
    'object-src': ["'none'"],
    'base-uri': ["'none'"],
    'form-action': ["'self'"],
    'frame-ancestors': ["'none'"],
};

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
 * allows no inline script or style: an allow-list, so a nonce, a hash, 'strict-dynamic', blob: for
 * script or style, or any named host fails it as surely as 'unsafe-inline' does. Every fetch directive
 * given holds 'self' and nothing else, but that img-src may add data: and blob: and media-src blob:,
 * which the Feedback widget's preview of a screenshot and a recording needs (ADM-19); script-src and style-src, after their fall-back to default-src,
 * are exactly 'self', script-src with the extra hosts a page names; and object-src, base-uri,
 * form-action and frame-ancestors are what the frontend sends (ContentSecurityHeaders::POLICY).
 *
 * @param {import('@playwright/test').Response} response The page's answer.
 * @param {{ scriptHosts?: string[] }} [allowed] Hosts a page may load script from besides its own, such
 *     as a payment company's on the checkout page, each as the policy names it.
 */
export function checkPolicyHeader(response, { scriptHosts = [] } = {}) {
    const header = response.headers()['content-security-policy'];
    expect(header, `${response.url()} carries a content security policy`).toBeTruthy();
    const policy = directives(header);
    expect(policy.get('default-src'), 'default-src is the page\'s own host').toEqual(["'self'"]);
    expect(policy.get('script-src') ?? policy.get('default-src'), 'script-src is the page\'s own host and the hosts it names').toEqual(["'self'", ...scriptHosts]);
    expect(policy.get('style-src') ?? policy.get('default-src'), 'style-src is the page\'s own host').toEqual(["'self'"]);
    for (const name of FETCH_DIRECTIVES) {
        if (!policy.has(name) || name === 'script-src' || name === 'object-src') {
            continue;
        }
        const allowed = { 'img-src': ["'self'", 'data:', 'blob:'], 'media-src': ["'self'", 'blob:'] }[name] ?? ["'self'"];
        const other = policy.get(name).filter((source) => !allowed.includes(source));
        expect(other, `${name} allows nothing but ${allowed.join(' ')}`).toEqual([]);
    }
    for (const [name, sources] of Object.entries(FIXED_DIRECTIVES)) {
        expect(policy.get(name), `${name} is ${sources.join(' ')}`).toEqual(sources);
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
 * project's own width. The pointer is moved off the page first: left where the last press was, it can
 * stand over a button of the page opened, which axe would then read half-way through the kit's hover
 * transition.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} address The page's path on the frontend.
 * @param {{ scriptHosts?: string[] }} [allowed] What the page's policy may allow besides its own host
 *     ({@link checkPolicyHeader}).
 * @returns {Promise<import('@playwright/test').Response>} The page's answer.
 */
export async function openPage(page, address, allowed = {}) {
    await page.mouse.move(0, 0);
    const response = await page.goto(address);
    expect(response, `${address} answered`).not.toBeNull();
    expect(response.status(), `${address} answered with a page`).toBe(200);
    checkPolicyHeader(response, allowed);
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

/**
 * An entry of a menu along the top, ready to press: on a phone the menu is a sheet under the header, so
 * its button is pressed first.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} testid The menu's test id, as publicNavigation.
 * @param {string} name What the entry says.
 * @returns {Promise<import('@playwright/test').Locator>} The entry's link, visible.
 */
export async function topMenuLink(page, testid, name) {
    const menu = page.getByTestId(testid);
    if (!(await menu.isVisible())) {
        await page.getByRole('link', { name: 'Show the menu' }).click();
    }
    const link = menu.getByRole('link', { name, exact: true });
    await expect(link).toBeVisible();
    return link;
}

/**
 * A chip of a row kept to one line, ready to press: where it waits behind the row's More, More is
 * pressed first (<x-chips one-row>, public/assets/chips.js).
 *
 * @param {import('@playwright/test').Locator} scope What holds the row, as the calendar.
 * @param {string} name What the chip says.
 * @returns {Promise<import('@playwright/test').Locator>} The chip's link, visible.
 */
export async function chipLink(scope, name) {
    const link = scope.getByRole('link', { name, exact: true });
    const more = scope.getByRole('button', { name: 'More', exact: true });
    if (!(await link.isVisible()) && (await more.isVisible())) {
        await more.click();
    }
    await expect(link).toBeVisible();
    return link;
}
