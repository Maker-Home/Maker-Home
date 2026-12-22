// The session pass's page (docs/design.md EVT-33), on the sample pass that `mh db load-samples` makes
// (SessionPassSampleFixture), at 390 pixels wide. The link's pass is the part after `#`: the page draws it as
// a QR code that the scanner's committed decoder (public/assets/vendor/jsqr/) reads back as the pass, no
// request the page makes carries it, and Print is shown. Printed, the code is 6 cm wide, and the header,
// Print and the footer are not printed. With the part after `#` cut short, the page says the link is not
// complete and draws no code. The shell's links that change the part after `#` (the phone's menu button and
// its close button, the skip link) still open and close the menu and move the focus, the pass's fragment
// is put back each time, and a reload still draws the code. The page passes the accessibility check and does not scroll sideways.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

/** The sample pass: a development value, and no secret. */
const SAMPLE_PASS = 'mhp_devSampleSessionPassForDevelopmentOnly00000';

/** The sample pass's page, its path and query, and the pass after `#`, as the samples print it. */
async function samplePassPage(request) {
    const lines = await runFixture(request, 'sessionPassSample', 'sample');
    const line = lines.find((said) => said.startsWith('Its page: '));
    expect(line, 'the samples print the pass page').toBeTruthy();
    const link = new URL(line.slice('Its page: '.length));
    expect(link.hash).toBe('#' + SAMPLE_PASS);
    return link.pathname + link.search + link.hash;
}

test.use({ viewport: { width: 390, height: 900 } });

test('the pass page draws a code the scanner reads as the pass, and sends the pass nowhere', async ({ page, request }) => {
    const address = await samplePassPage(request);
    const sent = [];
    page.on('request', (made) => sent.push(made.url() + ' ' + (made.postData() || '') + ' ' + JSON.stringify(made.headers())));

    await openPage(page, address);
    await expect(page.getByTestId('passClass')).toHaveText(/^Make and take class /);
    const code = page.locator('#passCode svg');
    await expect(code).toBeVisible();
    await expect(page.getByTestId('passPrint')).toBeVisible();
    await expect(page.getByTestId('pass')).not.toContainText(SAMPLE_PASS);

    await page.addScriptTag({ url: '/assets/vendor/jsqr/jsQR.js' });
    const read = await page.evaluate(async () => {
        const svg = document.querySelector('#passCode svg');
        const picture = new Image();
        picture.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(svg));
        await picture.decode();
        const canvas = document.createElement('canvas');
        canvas.width = 400;
        canvas.height = 400;
        const context = canvas.getContext('2d');
        context.drawImage(picture, 0, 0, 400, 400);
        const pixels = context.getImageData(0, 0, 400, 400);
        const found = window.jsQR(pixels.data, 400, 400);
        return found === null ? null : found.data;
    });
    expect(read, 'the scanner reads the pass').toBe(SAMPLE_PASS);
    expect(sent.filter((said) => said.includes(SAMPLE_PASS)), 'no request carries the pass').toEqual([]);

    await page.emulateMedia({ media: 'print' });
    const box = await code.boundingBox();
    expect(Math.abs(box.width - (6 / 2.54) * 96), 'the printed code is 6 cm wide').toBeLessThan(2);
    await expect(page.getByTestId('passPrint')).toBeHidden();
    await expect(page.locator('.mh-header')).toBeHidden();
    await expect(page.locator('.mh-footer')).toBeHidden();
    await expect(page.getByTestId('passClass')).toBeVisible();
    await expect(page.getByTestId('passShowIt')).toBeVisible();
});

test('a pass cut short says the link is not complete and draws no code', async ({ page, request }) => {
    const address = await samplePassPage(request);

    await openPage(page, address.slice(0, -5));
    await expect(page.getByText('This link is not complete. Open the link in your confirmation email again.')).toBeVisible();
    await expect(page.locator('#passCode svg')).toHaveCount(0);
    await expect(page.getByTestId('passPrint')).toBeHidden();
});

test('the menu and the skip link still work, and the pass stays in the address for a reload', async ({ page, request }) => {
    const address = await samplePassPage(request);
    await openPage(page, address);
    await expect(page.locator('#passCode svg')).toBeVisible();
    const historyLength = await page.evaluate(() => window.history.length);

    await page.locator('.mh-menu-button:not(.mh-menu-button--close)').click();
    await expect(page.getByTestId('publicNavigation')).toBeVisible();
    await expect.poll(() => page.evaluate(() => window.location.hash)).toBe('#' + SAMPLE_PASS);
    await expect(page.getByTestId('publicNavigation'), 'the menu stays open once the pass is put back').toBeVisible();

    await page.locator('.mh-menu-button--close').click();
    await expect(page.getByTestId('publicNavigation')).toBeHidden();
    await expect.poll(() => page.evaluate(() => window.location.hash)).toBe('#' + SAMPLE_PASS);

    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
    await expect(page.locator('#main')).toBeFocused();
    await expect.poll(() => page.evaluate(() => window.location.hash)).toBe('#' + SAMPLE_PASS);
    await expect(page.locator('#main'), 'the focus stays where the skip link put it').toBeFocused();

    await page.reload();
    await expect(page.locator('#passCode svg')).toBeVisible();
    expect(await page.evaluate(() => window.history.length), 'putting the pass back adds nothing the pass is not already in').toBeLessThanOrEqual(historyLength + 3);
});
