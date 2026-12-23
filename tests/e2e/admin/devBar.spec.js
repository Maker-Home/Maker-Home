// The development bar at the foot of every page of a signed-in person on a development site
// (D236, R571, `docs/reference/architecture.md`), on a desktop: a call of the list opens in the modal with its
// request and its response, the token shown only as hidden (D275, R665); with script off the bar is a
// plain table at the foot of the page and a call opens as a page of its own, with no Copy button; and
// Preferences, opened from the account menu, turns it off and on again. The stage draws no bar until a
// person turns it on, so each test first turns it on there, for an admin of its own: the bar, once on,
// stays on for the person, and would cover the foot of every page of the admin the other specs share.

import { openPage } from '../helpers/pages.js';
import { NO_STATE } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';
import { signInAsAdmin } from './adminSession.js';

test.use({ storageState: NO_STATE });

test.beforeEach(async ({ page, request }) => {
    await signInAsAdmin(page, request);
    await openPage(page, '/admin');
    await page.getByTestId('accountMenu').locator(':scope > summary').click();
    await page.getByTestId('preferencesEntry').first().click();
    // In the modal with script on, on a page of its own with script off.
    await page.getByTestId('devBar-on').click();
    await expect(page.getByTestId('devBar-on')).toHaveAttribute('aria-pressed', 'true');
    const dialog = page.getByTestId('modalDialog');
    if (await dialog.isVisible()) {
        await dialog.getByTestId('modalClose').click();
    }
});

test('a call of the list opens in the modal with its request and its response, and no credential', async ({ page }) => {
    await openPage(page, '/admin');
    const bar = page.getByTestId('devBar');
    const toggle = bar.getByRole('button', { name: /Page [\d,]+ ms/ });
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

    test('the bar is a plain table at the foot of the page, and a call opens as a page of its own, with no Copy button', async ({ page }) => {
        await openPage(page, '/admin');

        const bar = page.getByTestId('devBar');
        await expect(bar.getByRole('button')).toHaveCount(0);
        await expect(bar.getByTestId('devBarCall').first()).toBeVisible();
        await expect(bar).toContainText('GET /api/v1/');
        await expect(bar.getByTestId('devBarCallBar').first()).toHaveAttribute('title', /Server boot [\d,]+ ms · Server work [\d,]+ ms · Database [\d.,]+ ms, \d+ statements? · Wire [\d,]+ ms/);
        await expect(bar.getByTestId('devBarPageAccount')).toContainText(/Frontend [\d,]+ ms/);
        await expect(bar.getByTestId('devBarLegend')).toContainText('Server boot');

        await bar.getByTestId('devBarCallOpen').first().click();
        const call = page.getByTestId('devCall');
        await expect(call.getByRole('heading', { name: 'Request' })).toBeVisible();
        await expect(call.getByRole('heading', { name: 'Response' })).toBeVisible();
        await expect(call.getByTestId('devCallRequest')).toContainText(/GET \/api\/v1\//);
        await expect(call.getByRole('button', { name: 'Copy' })).toHaveCount(0);
    });
});

test('Preferences, opened from the account menu, turns the bar off and on again', async ({ page }) => {
    await openPage(page, '/admin');
    await page.getByTestId('accountMenu').locator(':scope > summary').click();
    await page.getByTestId('preferencesEntry').first().click();
    const dialog = page.getByTestId('modalDialog');
    await expect(dialog.getByTestId('preferencesAdvanced')).toBeVisible();

    // The choice acts in place: the modal draws Preferences again and stays open, and the bar under it is
    // drawn again once it closes.
    await dialog.getByTestId('devBar-off').click();
    await expect(dialog.getByTestId('devBar-off')).toHaveAttribute('aria-pressed', 'true');
    await dialog.getByTestId('modalClose').click();
    await expect(page.getByTestId('devBar')).toHaveCount(0);

    await page.getByTestId('accountMenu').locator(':scope > summary').click();
    await page.getByTestId('preferencesEntry').first().click();
    await dialog.getByTestId('devBar-on').click();
    await expect(dialog.getByTestId('devBar-on')).toHaveAttribute('aria-pressed', 'true');
    await dialog.getByTestId('modalClose').click();
    await expect(page.getByTestId('devBar')).toBeVisible();
});
