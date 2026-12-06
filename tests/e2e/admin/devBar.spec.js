// The development bar at the foot of every page of a signed-in person on a development site, where it is
// on from the start (docs/design.md D236, R571, section 5.4), on a desktop: closed, a thin strip that says
// how many calls the page made to the member system and covers nothing of the page; opened, the list of
// those calls; and whether it is open is remembered for the next page. With script off it is a plain list
// at the foot of the page. A call of the list opens (D275, R665): with script in the modal, over the page,
// with its request and its response, each with its line, its headers and its body, the token shown only as
// hidden, and a Copy button on each body; with script off as a page of its own, with no Copy button.
// Preferences, opened from the account menu in the modal, turns it off and on again.

import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { signInAsAdmin } from './adminSession.js';

test.beforeEach(async ({ page, request }) => {
    await signInAsAdmin(page, request);
});

test('the bar is a closed strip that covers nothing, opens to list the calls and stays open on the next page', async ({ page }) => {
    await openPage(page, '/admin');
    const bar = page.getByTestId('devBar');
    const toggle = bar.getByRole('button', { name: /calls? to the member system/ });

    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(bar.getByTestId('devBarCall').first()).toBeHidden();
    await page.keyboard.press('End');
    const link = await page.getByTestId('sourceLink').boundingBox();
    const strip = await bar.boundingBox();
    expect(link && strip && link.y + link.height <= strip.y).toBe(true);

    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(bar.getByTestId('devBarCall').first()).toBeVisible();
    await expect(bar).toContainText('GET /api/v1/');

    await openPage(page, '/portal');
    await expect(page.getByTestId('devBar').getByRole('button', { name: /calls? to the member system/ })).toHaveAttribute('aria-expanded', 'true');
    await page.getByTestId('devBar').getByRole('button', { name: /calls? to the member system/ }).click();
});

test('a call of the list opens in the modal with its request and its response, and no credential', async ({ page }) => {
    await openPage(page, '/admin');
    const bar = page.getByTestId('devBar');
    const toggle = bar.getByRole('button', { name: /calls? to the member system/ });
    if ((await toggle.getAttribute('aria-expanded')) !== 'true') {
        await toggle.click();
    }

    await bar.getByTestId('devBarCallOpen').first().click();
    const dialog = page.getByTestId('modalDialog');
    await expect(dialog).toBeVisible();
    const request = dialog.getByTestId('devCallRequest');
    const response = dialog.getByTestId('devCallResponse');
    await expect(request.getByRole('heading', { name: 'Request' })).toBeVisible();
    await expect(request).toContainText(/GET \/api\/v1\//);
    await expect(request.getByText('MH-Integration-Key')).toBeVisible();
    await expect(request.getByTestId('devCallRequestHeaders')).toContainText('hidden');
    await expect(response.getByRole('heading', { name: 'Response' })).toBeVisible();
    await expect(response).toContainText(/\b200\b/);
    await expect(response.getByTestId('devCallResponseBody')).toBeVisible();
    await expect(response.getByRole('button', { name: 'Copy' })).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await toggle.click();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the bar is a plain list at the foot of the page', async ({ page }) => {
        await openPage(page, '/admin');
        const bar = page.getByTestId('devBar');

        await expect(bar.getByRole('button')).toHaveCount(0);
        await expect(bar.getByTestId('devBarCall').first()).toBeVisible();
        await expect(bar).toContainText('GET /api/v1/');
    });

    test('a call of the list opens as a page of its own, with no Copy button', async ({ page }) => {
        await openPage(page, '/admin');
        await page.getByTestId('devBar').getByTestId('devBarCallOpen').first().click();

        const call = page.getByTestId('devCall');
        await expect(call.getByRole('heading', { name: 'Request' })).toBeVisible();
        await expect(call.getByRole('heading', { name: 'Response' })).toBeVisible();
        await expect(call.getByTestId('devCallRequest')).toContainText(/GET \/api\/v1\//);
        await expect(call.getByRole('button', { name: 'Copy' })).toHaveCount(0);
    });
});

test('Preferences, opened from the account menu, turns the bar off and on again', async ({ page }) => {
    await openPage(page, '/admin');
    await page.getByTestId('accountMenu').locator('summary').click();
    await page.getByTestId('preferencesEntry').first().click();
    const dialog = page.getByTestId('modalDialog');
    await expect(dialog.getByTestId('preferencesAdvanced')).toBeVisible();

    // The choice acts in place: the modal draws Preferences again and stays open, and the bar under it is
    // drawn again once it closes.
    await dialog.getByTestId('devBar-off').click();
    await expect(dialog.getByTestId('devBar-off')).toHaveAttribute('aria-pressed', 'true');
    await dialog.getByTestId('modalClose').click();
    await expect(page.getByTestId('devBar')).toHaveCount(0);

    await page.getByTestId('accountMenu').locator('summary').click();
    await page.getByTestId('preferencesEntry').first().click();
    await dialog.getByTestId('devBar-on').click();
    await expect(dialog.getByTestId('devBar-on')).toHaveAttribute('aria-pressed', 'true');
    await dialog.getByTestId('modalClose').click();
    await expect(page.getByTestId('devBar')).toBeVisible();
});
