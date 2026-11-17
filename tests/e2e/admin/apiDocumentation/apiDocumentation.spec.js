// The admin's API documentation page (docs/design.md API-9, SEC-18, SEC-19): from the menu, the committed
// viewer draws the running server's contract, read through the frontend's own address, with no console
// error, no breach of the page's policy and no request to another host, which the shared watch fails on;
// search finds an operation and an operation's link opens at it again; the page passes the accessibility
// check at its own width and at 360 pixels; another admin page keeps the strict policy; with script off
// the page links to the file; and a browser nobody is signed in through is sent to sign in.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuLink, openAdminPage, signInAsAdmin } from '../adminSession.js';

/** The page's own policy: the strict one, with the inline styles its viewer writes (ApiDocumentationPage). */
const PAGE_POLICY = "default-src 'self'; img-src 'self' data:; script-src 'self'; style-src 'self' 'unsafe-inline'; "
    + "connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

/** The summary readSpecification carries in the contract. */
const OPERATION = 'Read this specification';

/**
 * Wait for the viewer to have drawn the contract.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function drawn(page) {
    await expect(page.getByTestId('apiDocumentation').getByText(OPERATION).first()).toBeVisible();
}

test('the viewer draws the contract from the menu, reaching no other host, and search finds an operation', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    await openAdminPage(page, '/admin');
    const answered = page.waitForResponse((response) => new URL(response.url()).pathname === '/admin/apiDocumentation');
    await (await menuLink(page, 'API documentation')).click();
    expect((await answered).headers()['content-security-policy']).toBe(PAGE_POLICY);
    await drawn(page);

    const search = page.getByRole('searchbox').or(page.getByPlaceholder(/search/i)).first();
    await search.click();
    await search.fill('specification');
    await expect(page.getByText(OPERATION).first()).toBeVisible();

    await page.getByTestId('apiDocumentation').getByRole('link', { name: OPERATION }).first().click();
    const atOperation = page.url();
    await page.goto(atOperation);
    await drawn(page);
    expect(page.url()).toBe(atOperation);
});

test('the page passes the accessibility check at its own width and at 360 pixels', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    await page.goto('/admin/apiDocumentation');
    await drawn(page);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await page.reload();
    await drawn(page);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});

test('another admin page keeps the strict policy', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    await openPage(page, '/admin');
});

test('a browser nobody is signed in through is sent to sign in from both addresses', async ({ page }) => {
    for (const path of ['/admin/apiDocumentation', '/admin/apiDocumentation/openapi.json']) {
        await page.goto(path);
        await expect(page).toHaveURL(/\/signIn\?returnTo=/);
    }
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the page says it needs JavaScript and links to the OpenAPI file', async ({ page, request }) => {
        await signInAsAdmin(page, request);
        await page.goto('/admin/apiDocumentation');

        await expect(page.getByTestId('needsScript')).toContainText('This page needs JavaScript.');
        await expect(page.getByRole('link', { name: 'Download the OpenAPI file' })).toHaveAttribute('href', '/admin/apiDocumentation/openapi.json');
    });
});
