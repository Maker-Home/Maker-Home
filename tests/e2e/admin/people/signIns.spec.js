// The Sign-ins and tokens card of a person's admin page (docs/design.md SEC-21, API-18): a member signs in
// in a second browser and makes a personal token there, then the admin, on the member's page, revokes the
// token and ends the member's sign-in, each through its "are you sure" box, and the card is redrawn in place
// without the row, with no load of the page.

import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, signInAsAdmin } from '../adminSession.js';
import { answerReauthenticationWithPassword, signInAsPortalMember } from '../../portal/shell/portalPages.js';

test('an admin revokes a member\'s token and ends their sign-in from the member\'s page', async ({ page, request, newContext }) => {
    const memberPage = await (await newContext()).newPage();
    const member = await signInAsPortalMember(memberPage, request, '/portal/security');
    const name = `Door script ${Date.now()}`;
    await memberPage.getByLabel('What it is for').fill(name);
    await memberPage.getByRole('button', { name: 'Create the token' }).click();
    await answerReauthenticationWithPassword(memberPage);
    await expect(memberPage.getByLabel('The token')).toBeVisible();

    const personPath = `/admin/people/${member.person.publicId}`;
    await signInAsAdmin(page, request);
    await openAdminPage(page, personPath);
    const card = page.getByTestId('signIns');
    await expect(card).toContainText(name);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    await card.getByRole('row').filter({ hasText: name }).locator('summary').click();
    await expect(page.getByTestId('modalDialog')).toContainText('is told.');
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Revoke', exact: true }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The token was revoked. It no longer works.' })).toBeVisible();
    await expect(card).not.toContainText(name);
    await expect(card).toContainText('No personal access tokens.');

    const sessions = card.getByRole('table', { name: 'Where they are signed in' }).getByRole('row');
    const before = await sessions.count();
    await sessions.nth(1).locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'End', exact: true }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'That device is signed out.' })).toBeVisible();
    if (before > 2) {
        await expect(sessions).toHaveCount(before - 1);
    } else {
        await expect(card).toContainText('Not signed in anywhere.');
    }
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
});
