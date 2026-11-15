// The development bar at the foot of every page of a development site (docs/design.md D236, R571), on
// a desktop and on a phone 360 pixels wide: closed, a thin strip that says how many calls the page made
// to the member system and covers nothing of the page; opened, the list of those calls; and whether it is
// open is remembered for the next page. With script off it is a plain list at the foot of the page.

import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

test('the bar is a closed strip that covers nothing, opens to list the calls and stays open on the next page', async ({ page }) => {
    await openPage(page, '/');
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

    await openPage(page, '/events');
    await expect(page.getByTestId('devBar').getByRole('button', { name: /calls? to the member system/ })).toHaveAttribute('aria-expanded', 'true');
    await page.getByTestId('devBar').getByRole('button', { name: /calls? to the member system/ }).click();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the bar is a plain list at the foot of the page', async ({ page }) => {
        await openPage(page, '/');
        const bar = page.getByTestId('devBar');

        await expect(bar.getByRole('button')).toHaveCount(0);
        await expect(bar.getByTestId('devBarCall').first()).toBeVisible();
        await expect(bar).toContainText('GET /api/v1/');
    });
});
