// The admin screens for documents (docs/design.md CNT-1, CNT-7, POR-15), driven as an admin does on the
// development site's samples: a document for members created through the modal over the list, which
// goes on to the new document's page; then taken off the menu and put back, and who can read it changed,
// each acting in place (public/assets/parts.js), so a mark set on the window before it survives and a
// notice says what was done; and last a member, in a browser of their own, reads it from Documents. A
// document that is a link is made with Type Link, given a new address by Edit, and found on Documents as a
// link that opens in a new tab.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsPortalMember } from '../../portal/shell/portalPages.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the documents: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/documents' };

/**
 * Set the mark on the window that a load of the page would clear.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function mark(page) {
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
}

/**
 * Whether the page was not loaded since its mark was set.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<boolean>} True where the mark survives.
 */
async function notLoaded(page) {
    return page.evaluate(() => window.mhNotLoaded === true);
}

test('an admin creates a document for members, takes it off the menu and puts it back, changes who can read it, and a member reads it from Documents', async ({ page, request, browser }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const title = `Shop hours ${ownWord('doc')}`;
    const modal = page.getByTestId('modalDialog');

    await page.getByRole('link', { name: 'Create document' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Members in good standing', { exact: true })).toBeChecked();
    await expect(modal.getByLabel('Show it in the menu')).toBeChecked();
    await checkAccessibility(page);
    await modal.getByLabel('Title').fill(title);
    await modal.getByLabel('Body').fill('# Hours\nOpen every evening.');
    await modal.getByRole('button', { name: 'Create document' }).click();

    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await expect(page.getByTestId('notice').filter({ hasText: 'The document was created.' })).toBeVisible();
    await expect(page.getByTestId('pageBody')).toContainText('Open every evening.');
    await expect(page.getByTestId('audience')).toHaveText('Members in good standing');
    await expect(page.getByTestId('inMenu')).toHaveText('In the menu, on Documents.');
    await checkAccessibility(page);

    await mark(page);
    await page.getByRole('button', { name: 'Remove from the menu' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The document was removed from the menu.' })).toBeVisible();
    await expect(page.getByTestId('inMenu')).toHaveText('Not in the menu.');
    await page.getByRole('button', { name: 'Add to the menu' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The document was added to the menu.' })).toBeVisible();
    await expect(page.getByTestId('inMenu')).toHaveText('In the menu, on Documents.');
    expect(await notLoaded(page)).toBe(true);

    await page.getByTestId('changeAudience').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Holders of one certification')).toBeVisible();
    await expect(modal.getByLabel('Title')).toHaveCount(0);
    await modal.getByLabel('Everyone', { exact: true }).check();
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: 'Who can read it was changed.' })).toBeVisible();
    await expect(page.getByTestId('audience')).toHaveText('Everyone');
    expect(await notLoaded(page)).toBe(true);

    const member = await browser.newContext();
    const memberPage = await member.newPage();
    await signInAsPortalMember(memberPage, request, '/portal/documents');
    await memberPage.getByRole('link', { name: title }).click();
    await expect(memberPage.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await expect(memberPage.getByTestId('pageBody')).toContainText('Open every evening.');
    await member.close();
});

test('an admin creates a document that is a link, publishes its next address, and a member finds it on Documents as a link that opens in a new tab', async ({ page, request, browser }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const title = `Shop video ${ownWord('link')}`;
    const modal = page.getByTestId('modalDialog');

    await page.getByRole('link', { name: 'Create document' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Web address')).toBeHidden();
    await modal.getByLabel('Link', { exact: true }).check();
    await expect(modal.getByLabel('Body')).toBeHidden();
    await expect(modal.getByRole('button', { name: 'Preview' })).toBeHidden();
    await modal.getByLabel('Title').fill(title);
    await modal.getByLabel('Web address').fill('https://video.example.org/shop');
    await checkAccessibility(page);
    await modal.getByRole('button', { name: 'Create document' }).click();

    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await expect(page.getByTestId('linkAddress')).toHaveText('https://video.example.org/shop');
    await expect(page.getByTestId('openLink')).toHaveAttribute('target', '_blank');
    await expect(page.getByTestId('openLink')).toHaveAttribute('rel', 'noopener noreferrer');
    await expect(page.getByTestId('pageFiles')).toHaveCount(0);
    await expect(page.getByTestId('documentSigning')).toHaveCount(0);
    await checkAccessibility(page);

    await page.getByTestId('editPage').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Body')).toHaveCount(0);
    await modal.getByLabel('Web address').fill('https://video.example.org/shop-2');
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: 'The document was saved as version 2.' })).toBeVisible();
    await expect(page.getByTestId('linkAddress')).toHaveText('https://video.example.org/shop-2');

    const member = await browser.newContext();
    const memberPage = await member.newPage();
    await signInAsPortalMember(memberPage, request, '/portal/documents');
    const link = memberPage.getByRole('link', { name: title });
    await expect(link).toHaveAttribute('href', 'https://video.example.org/shop-2');
    await expect(link).toHaveAttribute('target', '_blank');
    await expect(memberPage.getByText('video.example.org, opens in a new tab')).toBeVisible();
    await member.close();
});
