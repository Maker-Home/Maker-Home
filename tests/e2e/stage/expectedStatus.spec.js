// A spec may say that a page it opens answers with an error status (expectErrorStatus in helpers/watch.js),
// and the watch then lets the browser's own console message for that page through and only that: the same
// address with another status, another address with that status and a script's own error are still
// problems.

import { stage } from '../helpers/stage.js';
import { expect, expectErrorStatus, test, watchContext } from '../helpers/watch.js';

/** A frontend address no page is served at, which answers not found. */
const NOWHERE = '/noPageIsHere';

/**
 * A watched context of its own, so a spec can read what the watch found instead of failing on it.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @returns {Promise<{ context: import('@playwright/test').BrowserContext, page: import('@playwright/test').Page, problems: string[] }>}
 */
async function watched(browser) {
    const context = await browser.newContext({ baseURL: stage.frontendUrl });
    const problems = [];
    await watchContext(context, problems);
    return { context, page: await context.newPage(), problems };
}

test('a status the spec said a page answers with is not a problem', async ({ browser }) => {
    const { context, page, problems } = await watched(browser);
    try {
        expectErrorStatus(page, NOWHERE, 404);
        expect((await page.goto(NOWHERE))?.status()).toBe(404);
        await page.evaluate(() => console.error('logged on purpose after the page'));

        await expect.poll(() => problems).toEqual(['Console error: logged on purpose after the page']);
    } finally {
        await context.close();
    }
});

test('another status at that address, and that status at another address, still fail', async ({ browser }) => {
    const { context, page, problems } = await watched(browser);
    try {
        expectErrorStatus(page, NOWHERE, 403);
        expect((await page.goto(NOWHERE))?.status()).toBe(404);
        expectErrorStatus(page, `${NOWHERE}/somewhereElse`, 404);
        expect((await page.goto(`${NOWHERE}/yetAnother`))?.status()).toBe(404);

        await expect.poll(() => problems.filter((problem) => problem.includes('status of 404'))).toHaveLength(2);
    } finally {
        await context.close();
    }
});
