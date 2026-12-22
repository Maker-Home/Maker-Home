// The parts that act in place on the kit's page (/components/in-place, public/assets/parts.js), on a phone
// 360 pixels wide. A mark is set on the window before each press, and its surviving the press proves the
// page was not loaded again. The note's modal is refused in place and saved into its card, and Escape and
// Back close it. The guests' sheet stays open through its steps, is refused at its edge, and its card is
// drawn again when it closes. The list's Apply and its next page draw the list in place with the address
// following, and Back draws it as it was. A refusal is drawn beside its press. A form with a password and
// one marked for a passkey are left to the browser, and the page loads; a button with a route of its own
// is sent there, in place. A panel an answer reveals stands with its top below the page's fixed header,
// and holds the focus. The page holds no part that reads itself again, as a page for a person never does,
// so the tests of such a part draw one into it as the page and each read are answered: a read redirected
// to another page of the frontend goes there, and a wait whose sign-in ended loads the page whole.

import { openPage } from '../../helpers/pages.js';
import { smokeTest } from '../../helpers/smoke.js';
import { NO_STATE } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

test.use({ storageState: NO_STATE });

/** The kit's page of parts that act in place. */
const PAGE = '/components/in-place';

/** The header of a part's own read of the page. */
const READ_HEADER = 'mh-read-again';

/**
 * Answer the page's own reads as the frontend answers any request whose sign-in has ended, a redirect to
 * the sign-in page, while `ended` says so for the parts it reads, and count every read.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {(parts: string) => boolean} ended Whether a read of these parts, as its header names them, meets a sign-in that ended.
 * @returns {Promise<string[]>} The parts of each read made, in order, as it grows.
 */
async function endSignInOnReads(page, ended) {
    const reads = [];
    await page.route(`**${PAGE}`, async (route) => {
        const parts = route.request().headers()[READ_HEADER];
        if (route.request().method() !== 'GET' || parts === undefined) {
            await route.fallback();
            return;
        }
        reads.push(parts);
        if (ended(parts)) {
            await route.fulfill({ status: 302, headers: { Location: `/sign-in?returnTo=${encodeURIComponent(PAGE)}`, 'Cache-Control': 'no-store' } });
            return;
        }
        await route.fallback();
    });
    return reads;
}

/**
 * Draw into the page, and into each answer to a read of it, a part that reads itself every second
 * (#inPlaceTicker), with the attributes given beside its own. It is routed first, so a route added after
 * it that falls back reaches it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} [attributes] More attributes of the part.
 * @param {string} [after] Markup drawn after the part, inside the page's main.
 */
async function addTicker(page, attributes = '', after = '') {
    await page.route(`**${PAGE}`, async (route) => {
        if (route.request().method() !== 'GET') {
            await route.continue();
            return;
        }
        const response = await route.fetch();
        const ticker = `<div id="inPlaceTicker" data-mh-part data-mh-read-again="1" ${attributes} data-testid="inPlaceTicker"><p class="mb-0">Read at <span data-testid="inPlaceTickerAt">${Date.now()}</span></p></div>`;
        await route.fulfill({ response, body: (await response.text()).replace('</main>', `${ticker}${after}</main>`) });
    });
}

/**
 * Open the page with the list's bar tour kept as taken, so it does not start over the samples, and set
 * the mark that a load of the page would clear.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function openMarked(page) {
    await page.addInitScript(() => window.localStorage.setItem('mhTour.listBar', '99'));
    await openPage(page, PAGE);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
}

/**
 * Whether the page was not loaded again since the mark was set.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<boolean>}
 */
const notLoaded = (page) => page.evaluate(() => window.mhNotLoaded === true);

/**
 * The first notice that says a sentence.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} text The sentence.
 * @returns {import('@playwright/test').Locator}
 */
const notice = (page, text) => page.getByTestId('notices').getByTestId('notice').filter({ hasText: text });

smokeTest('the page of parts that act in place passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', PAGE);

test('the note\'s modal is refused in place, closes on Escape and Back, and its save redraws the card', async ({ page }) => {
    await openMarked(page);
    const modal = page.getByTestId('modalDialog');
    const edit = page.getByTestId('inPlaceNoteEdit');

    await edit.click();
    await expect(modal).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(modal).toBeHidden();
    await edit.click();
    await expect(modal).toBeVisible();
    await page.goBack();
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(new RegExp(`${PAGE}$`));

    await edit.click();
    await modal.getByLabel('Note').fill(' ');
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal.getByTestId('refusal')).toContainText('Write the note.');
    await modal.getByLabel('Note').fill('Wear closed shoes.');
    await modal.getByRole('button', { name: 'Save' }).click();

    await expect(modal).toBeHidden();
    await expect(page.getByTestId('inPlaceNoteText')).toHaveText('Wear closed shoes.');
    await expect(notice(page, 'Note saved')).toBeVisible();
    expect(await notLoaded(page)).toBe(true);
});

test('the guests\' sheet stays open through its steps, is refused at its edge, and its card follows when it closes', async ({ page }) => {
    await openMarked(page);
    const modal = page.getByTestId('modalDialog');

    await page.getByTestId('inPlaceGuestsChange').click();
    await expect(modal.getByTestId('inPlaceGuestsSheetCount')).toHaveText('3 guests');
    await modal.getByTestId('inPlaceMore').click();
    await expect(modal.getByTestId('inPlaceGuestsSheetCount')).toHaveText('4 guests');
    await modal.getByTestId('inPlaceMore').click();
    await expect(modal.getByTestId('inPlaceGuestsSheetCount')).toHaveText('5 guests');
    await modal.getByTestId('inPlaceMore').click();
    await expect(modal.getByTestId('refusal')).toContainText('You can\'t bring more than 5 guests.');
    await expect(page.getByTestId('inPlaceGuestsCount')).toHaveText('3 guests are coming.');

    await modal.getByTestId('inPlaceGuestsDone').click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('inPlaceGuestsCount')).toHaveText('5 guests are coming.');
    expect(await notLoaded(page)).toBe(true);
});

test('Apply and the next page draw the list in place with the address following, and Back draws it as it was', async ({ page }) => {
    await openMarked(page);
    const results = page.getByTestId('listResults');

    await page.getByRole('searchbox', { name: 'Search the sample people' }).fill('2');
    await page.getByTestId('apply').click();
    await expect(page).toHaveURL(new RegExp(`${PAGE}\\?search=2$`));
    await expect(results.getByTestId('inPlaceListRow').first()).toContainText('Sample Person 2');
    await results.getByTestId('nextPage').click();
    await expect(page).toHaveURL(new RegExp(`${PAGE}\\?search=2&page=2$`));
    await expect(results.getByTestId('inPlaceListRow').first()).toContainText('Sample Person 26');

    await page.goBack();
    await expect(page).toHaveURL(new RegExp(`${PAGE}\\?search=2$`));
    await expect(results.getByTestId('inPlaceListRow').first()).toContainText('Sample Person 2');
    await page.goBack();
    await expect(page).toHaveURL(new RegExp(`${PAGE}$`));
    await expect(results.getByTestId('inPlaceListRow').first()).toContainText('Sample Person 1');
    expect(await notLoaded(page)).toBe(true);
});

test('a refusal is drawn beside its press, inside its part', async ({ page }) => {
    await openMarked(page);
    const part = page.getByTestId('inPlaceRefusal');

    await part.getByTestId('inPlaceRefuse').click();

    await expect(part.getByTestId('refusal')).toContainText('You can\'t check in Sample Person 31');
    await expect(part.getByTestId('inPlaceRefuse')).toBeFocused();
    expect(await notLoaded(page)).toBe(true);
});

test('a form with a password and one marked for a passkey are left to the browser, and the page loads', async ({ page }) => {
    for (const form of ['inPlacePasswordForm', 'inPlacePasskeyForm']) {
        await openMarked(page);

        await page.getByTestId(form).getByRole('button').click();

        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Sample sent');
        expect(await notLoaded(page)).toBe(false);
    }
});

test('a button with a route of its own is sent to that route, in place', async ({ page }) => {
    await openMarked(page);
    const sent = [];
    page.on('request', (request) => {
        if (request.method() === 'POST') {
            sent.push(new URL(request.url()).pathname);
        }
    });
    const part = page.getByTestId('inPlacePages');

    await part.getByTestId('inPlaceSecond').click();
    await expect(part.getByTestId('inPlaceRouted')).toHaveText('Sent last to the second route.');
    await part.getByTestId('inPlaceFirst').click();
    await expect(part.getByTestId('inPlaceRouted')).toHaveText('Sent last to the first route.');

    expect(sent).toEqual([`${PAGE}/second`, `${PAGE}/first`]);
    expect(await notLoaded(page)).toBe(true);
});

test('a revealed panel stands below the page\'s fixed header and holds the focus', async ({ page }) => {
    await openMarked(page);
    const part = page.getByTestId('inPlaceCode');

    await part.getByTestId('inPlaceCodeShow').click();
    const panel = page.getByTestId('inPlaceCodePanel');
    await expect(panel).toBeFocused();
    const header = await page.locator('.mh-header').boundingBox();
    const top = await panel.boundingBox();
    expect(top.y, 'the panel\'s top is at or below the bottom of the header').toBeGreaterThanOrEqual(header.y + header.height - 1);
    await panel.getByTestId('inPlaceCodeClose').click();
    await expect(panel).toHaveCount(0);
    expect(await notLoaded(page)).toBe(true);
});

/**
 * Answer the reads of the part that reads itself every second as `answer` says, while it says one, and
 * count every read of that part.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {() => ?{ status: number, headers?: Record<string, string> }} answer The answer to give; null to let the read through.
 * @returns {Promise<number[]>} One entry for each read made, as it grows.
 */
async function answerTickerReads(page, answer) {
    const reads = [];
    await addTicker(page);
    await page.route(`**${PAGE}`, async (route) => {
        if (route.request().method() !== 'GET' || route.request().headers()[READ_HEADER] !== 'inPlaceTicker') {
            await route.fallback();
            return;
        }
        reads.push(reads.length);
        const given = answer();
        if (given === null) {
            await route.fallback();
            return;
        }
        await route.fulfill({ status: given.status, headers: { 'Content-Type': 'text/html', ...(given.headers || {}) }, body: '<!doctype html><title>Down</title>' });
    });
    return reads;
}

test('a read answered by a redirect to another page goes there, as a press on a link would', async ({ page }) => {
    await answerTickerReads(page, () => ({ status: 303, headers: { Location: '/components' } }));
    await openMarked(page);

    await expect(page).toHaveURL(/\/components$/, { timeout: 8000 });
});

test('a wait whose sign-in ended loads the page whole', async ({ page }) => {
    let ended = false;
    await addTicker(page, 'data-mh-read-again-for="aSampleWait"');
    await endSignInOnReads(page, (parts) => {
        if (ended || parts !== 'inPlaceTicker') {
            return false;
        }
        ended = true;
        return true;
    });
    await openMarked(page);

    // While the load is under way the page cannot be read: the poll asks again.
    await expect.poll(() => notLoaded(page).catch(() => true), { timeout: 8000 }).toBe(false);
    expect(ended).toBe(true);
});
