// Agreements on the documents' screens (docs/design.md CNT-7, AGR-1, AGR-3), driven as an admin does: a
// document created through the modal over the list, then made one that must be signed from its Signing
// card, with no membership held and signatures that never expire; then its version 2 published from its
// Text card with everyone asked to sign again by a day, which the Versions tab shows; each acting in place
// (public/assets/parts.js), so a mark set on the window before it survives. Last a member, in a browser of
// their own, signs version 2 from their profile.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsPortalMember } from '../../portal/shell/portalPages.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the documents and the agreements: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/documents' };

/**
 * A day some days from today, as a date field takes it.
 *
 * @param {number} days How many days from today.
 * @returns {string} The day, year-month-day.
 */
function daysFromToday(days) {
    const day = new Date();
    day.setDate(day.getDate() + days);
    return day.toISOString().slice(0, 10);
}

test('an admin makes a document, requires signing, publishes version 2 with a day, and a member signs it from the profile', async ({ page, request, browser }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const title = `Waiver ${ownWord('agr')}`;
    const modal = page.getByTestId('modalDialog');

    await page.getByRole('link', { name: 'Create document' }).click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Title').fill(title);
    await modal.getByLabel('Body').fill('I take part at my own risk.');
    await modal.getByLabel('Everyone', { exact: true }).check();
    await modal.getByLabel('Show it in the menu').uncheck();
    await modal.getByRole('button', { name: 'Create document' }).click();
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await expect(page.getByTestId('signing')).toHaveText('Not signed.');

    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByRole('link', { name: 'Require signing' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Hold a membership until it is signed')).not.toBeChecked();
    await expect(modal.getByLabel('No, a signature never expires')).toBeChecked();
    await checkAccessibility(page);
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: `${title} must be signed.` })).toBeVisible();
    await expect(page.getByTestId('signing')).toHaveText('Must be signed.');
    await expect(page.getByTestId('signingLifetime')).toHaveText('A signature never runs out.');
    await expect(page.getByTestId('changeAudience')).toBeDisabled();
    await expect(page.getByTestId('addFile')).toBeDisabled();

    await page.getByRole('link', { name: 'Publish version 2' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByText('It takes effect immediately, and people sign it from then on.')).toBeVisible();
    await modal.getByLabel('Body').fill('I take part at my own risk.\nI wear eye protection.');
    await modal.getByLabel('Require everyone to sign again').check();
    await modal.getByLabel('By').fill(daysFromToday(14));
    await checkAccessibility(page);
    await modal.getByRole('button', { name: 'Publish version 2' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: `Version 2 of ${title} is published. Everyone who signed an earlier version must sign it by` })).toBeVisible();
    await expect(page.getByTestId('pageBody')).toContainText('I wear eye protection.');
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);

    await page.getByRole('link', { name: 'Versions' }).click();
    await expect(page.getByTestId('versionSignAgainBy').last()).not.toBeEmpty();

    const member = await browser.newContext();
    const memberPage = await member.newPage();
    await signInAsPortalMember(memberPage, request, '/portal/profile');
    const line = memberPage.getByTestId('agreements').getByText(title).locator('xpath=ancestor::*[self::li or self::tr][1]');
    await line.getByRole('link', { name: 'Sign it' }).click();
    await expect(memberPage.getByTestId('agreementText')).toContainText('I wear eye protection.');
    await memberPage.getByLabel('I have read this and I agree.').check();
    await memberPage.getByLabel('Full name').fill('Sample Member');
    await memberPage.getByRole('button', { name: 'Sign' }).click();
    await expect(memberPage.getByTestId('notice').filter({ hasText: 'Signed. It is kept on your profile.' })).toBeVisible();
    await member.close();
});
