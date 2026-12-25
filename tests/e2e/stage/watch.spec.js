// The console watch (helpers/watch.js) is on the browser context, so it covers a page a spec opens itself
// and a popup as surely as the page fixture, the newContext fixture gives a second context with the
// project's own options, watched by the same code, and a call from Node to a .localhost name reaches the
// stage (helpers/loopback.js), not the development web server.

import { stage } from '../helpers/stage.js';
import { expect, test, watchContext } from '../helpers/watch.js';

test('the watch catches a console error on a page opened with newPage and in a popup', async ({ browser }) => {
    const context = await browser.newContext({ baseURL: stage.frontendUrl });
    const problems = [];
    await watchContext(context, problems);
    try {
        const page = await context.newPage();
        expect((await page.goto('/'))?.status()).toBe(200);
        await page.evaluate(() => console.error('logged on purpose by the opened page'));

        const popupOpened = context.waitForEvent('page');
        await page.evaluate((address) => window.open(address), stage.frontendUrl);
        const popup = await popupOpened;
        await popup.waitForLoadState();
        await popup.evaluate(() => console.error('logged on purpose by the popup'));

        await expect.poll(() => problems).toEqual([
            'Console error: logged on purpose by the opened page',
            'Console error: logged on purpose by the popup',
        ]);
    } finally {
        await context.close();
    }
});

test('the watch catches an uncaught page error and a request to another host', async ({ browser }) => {
    const context = await browser.newContext({ baseURL: stage.frontendUrl });
    const problems = [];
    await watchContext(context, problems);
    try {
        const page = await context.newPage();
        await page.goto('/');
        await page.evaluate(() => {
            setTimeout(() => {
                throw new Error('thrown on purpose');
            });
        });
        await expect.poll(() => problems.some((problem) => problem.includes('Page error: thrown on purpose'))).toBe(true);

        // The page's policy blocks a fetch before it is a request, so a navigation stands for the leak;
        // it is stopped before it leaves the browser.
        await context.route('https://elsewhere.example.org/**', (route) => route.abort());
        await page.goto('https://elsewhere.example.org/x').catch(() => {});

        await expect.poll(() => problems.includes('A request to a host that is not the stage\'s: https://elsewhere.example.org')).toBe(true);
    } finally {
        await context.close();
    }
});

test('newContext gives a second context of its own with the project\'s address', async ({ page, newContext }) => {
    await page.goto('/');
    const second = await newContext();
    const other = await second.newPage();

    expect((await other.goto('/'))?.status()).toBe(200);
    expect(other.context()).not.toBe(page.context());
});

test('a call from Node to the frontend\'s .localhost address reaches the stage', async ({ request }) => {
    const response = await request.get('/');

    expect(response.status()).toBe(200);
    expect(new URL(response.url()).host).toBe(new URL(stage.frontendUrl).host);
});
