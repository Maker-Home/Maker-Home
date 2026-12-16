// The admin's API documentation page (docs/design.md API-9, SEC-18, SEC-19): another admin page keeps the
// strict policy; with script off the page links to the file; and a browser nobody is signed in through is
// sent to sign in.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

test('another admin page keeps the strict policy', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    await openPage(page, '/admin');
});

test('a browser nobody is signed in through is sent to sign in from both addresses', async ({ page }) => {
    for (const path of ['/admin/api-documentation', '/admin/api-documentation/openapi.json']) {
        await page.goto(path);
        await expect(page).toHaveURL(/\/sign-in\?returnTo=/);
    }
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the page says it needs JavaScript and links to the OpenAPI file', async ({ page, request }) => {
        await signInAsAdmin(page, request);
        await page.goto('/admin/api-documentation');

        await expect(page.getByTestId('needsScript')).toContainText('This page needs JavaScript.');
        await expect(page.getByRole('link', { name: 'Download the OpenAPI file' })).toHaveAttribute('href', '/admin/api-documentation/openapi.json');
    });
});
