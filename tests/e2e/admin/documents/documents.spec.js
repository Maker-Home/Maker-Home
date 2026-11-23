// The admin screens for documents (docs/design.md CNT-1, CNT-7, POR-15), driven as an admin does on the
// development site's samples: a document for members created on the page that writes it, which goes on
// to the new document's page; then saved by its Edit untouched, which changes nothing; then taken off the
// menu by its Edit, and put back with who can read it changed in the same save, which writes no version,
// each save going back to the document's page with a notice that says what was done; and last a member, in a browser of their own, reads it from Documents. A
// document that is a link is made with Type Link, given a new address by its Edit in a modal, and found on
// Documents as a link that opens in a new tab.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsPortalMember } from '../../portal/shell/portalPages.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';
import { writeText } from './documentText.js';

/** The admin who keeps the documents: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/documents' };

test('an admin creates a document for members, takes it off the menu and puts it back, changes who can read it, and a member reads it from Documents', async ({ page, request, browser }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const title = `Shop hours ${ownWord('doc')}`;

    await page.getByRole('link', { name: 'Create document' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Create document' })).toBeVisible();
    await expect(page.getByLabel('Members in good standing', { exact: true })).toBeChecked();
    await expect(page.getByLabel('Show it in the menu')).toBeChecked();
    await checkAccessibility(page);
    await page.getByLabel('Title').fill(title);
    await writeText(page, '# Hours\nOpen every evening.');
    await page.getByRole('button', { name: 'Create document' }).click();

    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was created.' })).toBeVisible();
    await expect(page.getByTestId('pageBody')).toContainText('Open every evening.');
    await expect(page.getByTestId('audience')).toHaveText('Members in good standing');
    await expect(page.getByTestId('inMenu')).toHaveText('In the menu, on Documents.');
    await checkAccessibility(page);

    // The text was written in the Markdown view, and Edit opens it in rich text, which would write it otherwise: untouched, it is sent as it was loaded.
    await page.getByTestId('editPage').click();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'Nothing was changed.' })).toBeVisible();
    await expect(page.getByTestId('version')).toContainText('Version 1,');

    await page.getByTestId('editPage').click();
    await page.getByLabel('Show it in the menu').uncheck();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved.' })).toBeVisible();
    await expect(page.getByTestId('inMenu')).toHaveText('Not in the menu.');
    await expect(page.getByTestId('version')).toContainText('Version 1,');

    await page.getByTestId('editPage').click();
    await page.getByLabel('Show it in the menu').check();
    await page.getByLabel('Everyone', { exact: true }).check();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved.' })).toBeVisible();
    await expect(page.getByTestId('inMenu')).toHaveText('In the menu, on Documents.');
    await expect(page.getByTestId('audience')).toHaveText('Everyone');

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
    await expect(page.getByLabel('Web address')).toBeHidden();
    await page.getByLabel('Link', { exact: true }).check();
    await expect(page.getByTestId('documentEditor')).toBeHidden();
    await expect(page.getByRole('button', { name: 'Preview' })).toBeHidden();
    await page.getByLabel('Title').fill(title);
    await page.getByLabel('Web address').fill('https://video.example.org/shop');
    await checkAccessibility(page);
    await page.getByRole('button', { name: 'Create document' }).click();

    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await expect(page.getByTestId('linkAddress')).toHaveText('https://video.example.org/shop');
    await expect(page.getByTestId('openLink')).toHaveAttribute('target', '_blank');
    await expect(page.getByTestId('openLink')).toHaveAttribute('rel', 'noopener noreferrer');
    await expect(page.getByTestId('pageFiles')).toHaveCount(0);
    await expect(page.getByTestId('documentSigning')).toHaveCount(0);
    await checkAccessibility(page);

    await page.getByTestId('editPage').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByTestId('documentBody')).toHaveCount(0);
    await modal.getByLabel('Web address').fill('https://video.example.org/shop-2');
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved as version 2.' })).toBeVisible();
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
