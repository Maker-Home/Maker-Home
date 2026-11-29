// The parts that act in place on the kit's page (/components/inPlace, public/assets/parts.js), on a phone
// 360 pixels wide. A mark is set on the window before each press, and its surviving the press proves the
// page was not loaded again. A check-in in the long list moves its row to Here, the row stays where it
// stood on the screen and keeps the focus, the count follows, and a notice says what was done; a double
// press sends once, and two rows pressed one after the other each send their own key. The note's modal
// is refused in place and saved into its card, and Escape and Back close it. The guests' sheet stays
// open through its steps, is refused at its edge, and its card is drawn again when it closes. A file's
// confirm box removes its row, and the focus, whose row is gone, goes to the heading of the part. The
// list's Apply and its next page draw the list in place with the address following, with only what is
// set in it and in the order the list writes it, and Back draws it as it was.
// A refusal is drawn beside its press. An answer that does not arrive says it may have gone through and
// the part is read again. A press the sample answers with a fault is sent once, says so in a notice
// that stays, and its part is read again. A part whose answer holds a script, an inline handler, a
// javascript: link and a refresh is drawn with none of them. A form with a password and one marked for a
// passkey are left to the browser, and the page loads; a button with a route of its own is sent there,
// in place. A press that takes its own button away, whose set begins with a part that draws nothing,
// puts the focus on the heading of the part that held the button, never on the empty part or the body.
// A panel an answer reveals stands with its top below the page's fixed header, and holds the focus.
// One success shows at a time in the shell's place for notices. The page holds no part that reads itself
// again, as a page for a person never does, so the tests of such a part draw one into it as the page and
// each read are answered: a part that reads itself every second. A read that fails is tried again,
// slower each time to at most five minutes, and at its own pace once answered; a read redirected to
// another page of the frontend goes there, and one redirected to another site is tried again; a part
// that declares how long it stays good is drawn with its own words once no read is answered for that
// long; and a wait that meets the stop loads the page whole.
// With script off each press draws the page whole.

import { NARROWEST, openPage } from '../../helpers/pages.js';
import { smokeTest } from '../../helpers/smoke.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';

/** The kit's page of parts that act in place. */
const PAGE = '/components/inPlace';

/** What the notice says when an answer did not arrive (public/assets/parts.js). */
const LOST = 'The answer did not arrive, so it may have gone through. Look before you send it again.';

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
            await route.fulfill({ status: 302, headers: { Location: `/signIn?returnTo=${encodeURIComponent(PAGE)}`, 'Cache-Control': 'no-store' } });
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

test('a check-in in a long list keeps its row where it stood and the focus on it, the count follows and a notice says it', async ({ page }) => {
    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await openMarked(page);
    const row = page.locator('#inPlaceRow-20');
    await row.scrollIntoViewIfNeeded();
    const before = await row.boundingBox();

    await row.getByRole('button', { name: 'Check in Sample Person 20' }).click();

    await expect(notice(page, 'Checked in Sample Person 20')).toBeVisible();
    await expect(page.getByTestId('inPlaceCount')).toHaveText('3 of 30 here');
    await expect(row.getByRole('button', { name: 'Undo Sample Person 20' })).toBeFocused();
    const after = await row.boundingBox();
    expect(Math.abs((after?.y ?? 0) - (before?.y ?? 0))).toBeLessThanOrEqual(2);
    expect(await notLoaded(page)).toBe(true);
});

test('a double press sends once, and two rows pressed one after the other each send their own key', async ({ page }) => {
    await openMarked(page);
    const sent = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === `${PAGE}/checkIn`) {
            sent.push(new URLSearchParams(request.postData() || ''));
        }
    });

    await page.locator('#inPlaceRow-21').getByRole('button').dblclick();
    await expect(notice(page, 'Checked in Sample Person 21')).toBeVisible();
    expect(sent).toHaveLength(1);

    await page.locator('#inPlaceRow-22').getByRole('button').click();
    await page.locator('#inPlaceRow-23').getByRole('button').click();
    await expect(page.getByTestId('inPlaceCount')).toHaveText('5 of 30 here');
    expect(sent).toHaveLength(3);
    expect(new Set(sent.map((fields) => fields.get('idempotencyKey'))).size).toBe(3);
    expect(await notLoaded(page)).toBe(true);
});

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
    await expect(notice(page, 'The note was saved.')).toBeVisible();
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

test('a confirm box\'s Delete closes it and removes the row, the focus goes to the part\'s heading, and Put them back lists it again', async ({ page }) => {
    await openMarked(page);
    const modal = page.getByTestId('modalDialog');
    const files = page.getByTestId('inPlaceFiles');

    await files.getByTestId('inPlaceDelete').nth(1).locator('summary').click();
    await expect(modal.getByRole('heading', { name: 'Delete The price list?' })).toBeVisible();
    await modal.getByRole('button', { name: 'Delete' }).click();

    await expect(modal).toBeHidden();
    await expect(files.getByTestId('inPlaceFile')).toHaveCount(2);
    await expect(notice(page, 'The price list was deleted.')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'A confirm that removes a row' })).toBeFocused();
    await files.getByTestId('inPlacePutBack').click();
    await expect(files.getByTestId('inPlaceFile')).toHaveCount(3);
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

test('the address Apply adds holds only what is set, in the order the list\'s own links write it', async ({ page }) => {
    await openMarked(page);

    await page.getByTestId('sort').locator('summary').click();
    await page.getByRole('radio', { name: 'Name, last to first' }).check();
    await page.getByRole('searchbox', { name: 'Search the sample people' }).fill('2');
    await page.getByTestId('apply').click();

    await expect(page).toHaveURL(new RegExp(`${PAGE}\\?search=2&order=nameDesc$`));
    await expect(page.getByTestId('listResults').getByTestId('nextPage')).toHaveAttribute('href', `${PAGE}?search=2&order=nameDesc&page=2`);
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

test('an answer that does not arrive says it may have gone through, and the part is read again', async ({ page }) => {
    await page.route(`**${PAGE}/lost`, async (route) => {
        await route.fetch();
        await route.abort();
    });
    await openMarked(page);
    const part = page.getByTestId('inPlaceLost');

    await part.getByTestId('inPlaceSend').click();

    await expect(notice(page, LOST)).toBeVisible();
    await expect(part).toContainText('Sent once.');
    expect(await notLoaded(page)).toBe(true);
});

test('a press answered with a fault is sent once, says so in a notice that stays, and its part is read again', async ({ page }) => {
    await openMarked(page);
    expectErrorStatus(page, `${PAGE}/fail`, 500);
    const sent = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === `${PAGE}/fail`) {
            sent.push(request.url());
        }
    });
    const part = page.getByTestId('inPlaceFail');

    await part.getByTestId('inPlaceFailSend').click();

    await expect(notice(page, 'Something went wrong')).toBeVisible();
    await expect(part.getByTestId('inPlaceReached')).toHaveText('Its route was reached once.');
    expect(sent).toHaveLength(1);
    expect(await notLoaded(page)).toBe(true);
});

test('a part whose answer holds a script, an inline handler, a javascript: link and a refresh is drawn with none of them', async ({ page }) => {
    await openMarked(page);
    const part = page.getByTestId('inPlaceHostile');

    await part.getByTestId('inPlaceHostileDraw').click();

    await expect(notice(page, 'The part was drawn.')).toBeVisible();
    await expect(part.getByTestId('inPlaceHandler')).toBeVisible();
    await expect(part.locator('script, meta')).toHaveCount(0);
    await expect(part.getByTestId('inPlaceHandler')).not.toHaveAttribute('onclick', /.*/);
    await expect(part.getByTestId('inPlaceScriptLink')).not.toHaveAttribute('href', /.*/);
    await expect(page.getByTestId('inPlaceRan')).toHaveText('Nothing in the part ran.');
    await expect(page).toHaveURL(new RegExp(`${PAGE}$`));
    expect(await notLoaded(page)).toBe(true);
});

test('a form with a password and one marked for a passkey are left to the browser, and the page loads', async ({ page }) => {
    for (const form of ['inPlacePasswordForm', 'inPlacePasskeyForm']) {
        await openMarked(page);

        await page.getByTestId(form).getByRole('button').click();

        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Sent as a page of its own.');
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

test('a press that takes its own button away puts the focus on the heading of the part that held it, never the empty part first in its set', async ({ page }) => {
    await openMarked(page);
    const part = page.getByTestId('inPlaceStart');

    await part.getByTestId('inPlaceStartButton').click();
    await expect(notice(page, 'Started.')).toBeVisible();
    await expect(part.getByRole('heading', { name: 'Started' })).toBeFocused();
    expect(await page.evaluate(() => document.getElementById('inPlaceStartEarly').contains(document.activeElement)), 'not the empty part').toBe(false);

    await part.getByTestId('inPlaceUndoStart').click();
    await expect(part.getByTestId('inPlaceStartButton')).toBeVisible();
    expect(await page.evaluate(() => document.activeElement !== document.body), 'the focus is not left on the body').toBe(true);
    expect(await page.evaluate(() => document.getElementById('inPlaceStart').contains(document.activeElement) || document.activeElement.id === 'inPlaceStartTitle'), 'it is in the part that held the button, or its heading').toBe(true);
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

test('one success shows at a time in the shell\'s place for notices, a status', async ({ page }) => {
    await openMarked(page);
    await page.getByTestId('inPlaceCodeShow').click();
    await expect(notice(page, 'The code is shown.')).toBeVisible();
    await page.getByTestId('inPlaceCodeClose').click();
    await expect(notice(page, 'The code is closed.')).toBeVisible();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveCount(1);
    await expect(page.getByTestId('notices')).toHaveAttribute('role', 'status');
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

test('a read that fails is tried again, slower each time to at most five minutes, and at its own pace once it is answered', async ({ page }) => {
    let failing = true;
    const reads = await answerTickerReads(page, () => (failing ? { status: 502 } : null));
    await page.clock.install();
    await openMarked(page);
    await page.clock.pauseAt(await page.evaluate(() => Date.now() + 1000));

    await page.clock.runFor(63_000);
    expect(reads.length, 'reads at 1, 2, 4, 8, 16 and 32 seconds, never once a second').toBeGreaterThanOrEqual(5);
    expect(reads.length).toBeLessThanOrEqual(7);
    await page.clock.runFor(1_200_000);
    const slowest = reads.length;
    await page.clock.runFor(600_000);
    expect(reads.length - slowest, 'no slower than once every five minutes, and no faster').toBe(2);

    failing = false;
    await page.clock.runFor(301_000);
    const answered = reads.length;
    await page.clock.runFor(10_000);
    expect(reads.length - answered, 'back at once a second after the first read answered').toBeGreaterThanOrEqual(8);
    expect(await notLoaded(page)).toBe(true);
});

test('a read answered by a redirect to another page goes there, as a press on a link would', async ({ page }) => {
    await answerTickerReads(page, () => ({ status: 303, headers: { Location: '/components' } }));
    await openMarked(page);

    await expect(page).toHaveURL(/\/components$/, { timeout: 8000 });
});

test('a part that declares how long it stays good is drawn with its own words once no read is answered for that long', async ({ page }) => {
    await addTicker(page, 'data-mh-good-for="3"', '<template data-mh-stale-for="inPlaceTicker"><p data-testid="inPlaceTickerStale">Not updated for a while.</p></template>');
    await page.route(`**${PAGE}`, async (route) => {
        if (route.request().method() === 'GET' && route.request().headers()[READ_HEADER] !== undefined) {
            await route.abort('internetdisconnected');
            return;
        }
        await route.fallback();
    });
    await page.clock.install();
    await openMarked(page);
    const ticker = page.getByTestId('inPlaceTicker');
    await expect(ticker.getByTestId('inPlaceTickerStale')).toHaveCount(0);

    await page.clock.runFor(2_000);
    await expect(ticker.getByTestId('inPlaceTickerStale'), 'still good before its time').toHaveCount(0);
    await page.clock.runFor(2_000);
    await expect(ticker.getByTestId('inPlaceTickerStale'), 'drawn with its own words, with no answer at all').toHaveCount(1);
    expect(await notLoaded(page)).toBe(true);
});

test('a read redirected to another site is not followed, and is tried again as a read that failed', async ({ page }) => {
    const reads = await answerTickerReads(page, () => ({ status: 303, headers: { Location: 'https://elsewhere.example/' } }));
    await page.clock.install();
    await openMarked(page);
    await page.clock.runFor(10_000);

    await expect(page).toHaveURL(new RegExp(`${PAGE}$`));
    expect(reads.length, 'read again, slower each time').toBeGreaterThanOrEqual(2);
    expect(await notLoaded(page)).toBe(true);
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

    await expect.poll(() => notLoaded(page), { timeout: 8000 }).toBe(false);
    expect(ended).toBe(true);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('a press draws the page whole and says what it did at its top', async ({ page }) => {
        await page.goto(PAGE);
        await page.locator('#inPlaceRow-9').getByRole('button').click();

        await expect(page).toHaveURL(new RegExp(`${PAGE}$`));
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Checked in Sample Person 9');
        await expect(page.locator('#inPlaceRow-9').getByRole('button')).toHaveText('Undo Sample Person 9');
    });
});
