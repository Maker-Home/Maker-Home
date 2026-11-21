// That a guided tour was taken is kept with the person (docs/design.md POR-21, API-27), in the
// frontend's app data for them, beside the browser's own note: a tour taken in one browser is not offered
// in another; a browser's note of a tour taken before is sent up once, so another browser does not offer
// it either; a version raised past the one the person took is offered again; and where the page cannot
// say what the person took (nobody signed in), the browser's note decides, as before. The watch fails any
// breach of the content security policy.

import { expect, test } from '../../helpers/watch.js';
import { signIn, signInAsAdmin, signInAsMember } from '../adminSession.js';

/** The admin these screens are for, with the bar's tour left to start by itself. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', barTour: true };

/** The admin these screens are for, whose browser keeps the bar's tour as taken before. */
const AS_ADMIN_NOTED = { fixture: 'adminScreens', method: 'admin', barTour: false };

/** The list with the bar. */
const PEOPLE = '/admin/people';

/** The kit's page with the sample tour, whose version is 2. */
const SAMPLE = '/components/tour';

/** A wide screen, where the filters stand in the bar's row. */
const WIDE = { width: 1280, height: 800 };

/** The popover is drawn at once, so the checks read it as it stands. */
test.use({ reducedMotion: 'reduce' });

/**
 * The open step's popover.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {import('@playwright/test').Locator}
 */
const popover = (page) => page.getByRole('dialog');

/**
 * Wait for the page's script to send a tour taken, and give what it sent.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<{ name: string, version: number }>}
 */
const sentTaken = async (page) => {
    const sent = await page.waitForRequest((request) => request.method() === 'POST' && new URL(request.url()).pathname === '/tours/taken');
    await sent.response();
    return sent.postDataJSON();
};

test('a tour taken in one browser is not offered in a fresh one', async ({ browser, page, request }) => {
    await page.setViewportSize(WIDE);
    const admin = await signInAsAdmin(page, request, AS_ADMIN);

    const sent = sentTaken(page);
    await page.goto(PEOPLE);
    await expect(popover(page)).toBeVisible();
    expect(await sent).toEqual({ name: 'listBar', version: 1 });
    await page.keyboard.press('Escape');

    const fresh = await browser.newContext({ viewport: WIDE });
    try {
        const other = await fresh.newPage();
        await signIn(other, admin, PEOPLE);
        await expect(other.getByTestId('tour')).toHaveAttribute('data-mh-tour-taken', '1');
        await expect(other.getByTestId('listBar').getByTestId('tourStart')).toBeVisible();
        await expect(popover(other)).toBeHidden();
    } finally {
        await fresh.close();
    }
});

test('a tour this browser took before is sent up once and is then not offered in a fresh one', async ({ browser, page, request }) => {
    await page.setViewportSize(WIDE);
    const admin = await signInAsAdmin(page, request, AS_ADMIN_NOTED);

    const sent = sentTaken(page);
    await page.goto(PEOPLE);
    expect(await sent).toEqual({ name: 'listBar', version: 1 });
    await expect(popover(page)).toBeHidden();

    const fresh = await browser.newContext({ viewport: WIDE });
    try {
        const other = await fresh.newPage();
        await signIn(other, admin, PEOPLE);
        await expect(other.getByTestId('tour')).toHaveAttribute('data-mh-tour-taken', '1');
        await expect(popover(other)).toBeHidden();
    } finally {
        await fresh.close();
    }
});

test('a version raised past the one the person took is offered again', async ({ page, request }) => {
    await signInAsMember(page, request);
    const kept = await page.evaluate(async () => (await window.fetch('/tours/taken', {
        method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: 'kitSample', version: 1 }),
    })).status);
    expect(kept).toBe(204);

    await page.goto(SAMPLE);
    await expect(page.getByTestId('tour')).toHaveAttribute('data-mh-tour-taken', '1');
    await expect(popover(page)).toBeVisible();
});

test('where the page cannot say what the person took, the browser\'s note decides', async ({ page }) => {
    await page.addInitScript(() => window.localStorage.setItem('mhTour.kitSample', '2'));
    await page.goto(SAMPLE);

    await expect(page.getByTestId('tour')).toHaveAttribute('data-mh-tour-taken', 'unknown');
    await expect(page.getByTestId('tourStart')).toBeVisible();
    await expect(popover(page)).toBeHidden();
});
