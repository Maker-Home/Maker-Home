// A person's page (docs/design.md ADM-2, AUD-7, MEM-21, MSG-8, SEC-14), on a desktop: the Overview's cards
// read, and each opens its own form; a change saved in the Details section, the page's form, shows in the
// history the History card of the Activity section leads to; a sign-in address is given from the Sign-in card's form after a photo ID is checked, through a
// reauthentication given in the dialog over the page, with the check read back from the audit trail; the
// link that confirms an email address is sent again from the head's More, Save and the link each
// acting in place, with no load of the page; and the Messages tab shows the
// person's channels.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

test('a change saved in the details section shows in the history the activity section\'s history card leads to', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const name = ownWord('Recorded');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, `/admin/people/${person.publicId}`);
    await expect(page.getByTestId('editDetails')).toHaveCount(0);
    const form = page.getByTestId('personForm');
    const address = form.getByRole('group', { name: 'Address' });
    await address.getByLabel('Address line 1').fill(`1 ${name} Street`);
    await address.getByLabel('City').fill('Sampletown');
    await address.getByLabel('State or region').fill('FL');
    await address.getByLabel('Postal code').fill('33601');
    await address.getByLabel('Country').fill('US');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The details were saved.' })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await expect(page.getByTestId('personForm').getByLabel('Address line 1')).toHaveValue(`1 ${name} Street`);

    await page.getByRole('navigation', { name: 'Sections of this page' }).getByRole('link', { name: 'Activity' }).click();
    await expect(page).toHaveURL(new RegExp(`/admin/people/${person.publicId}\#activity$`));
    await page.getByTestId('history').getByRole('link', { name: 'Changes to this person' }).click();
    await expect(page).toHaveURL(new RegExp(`/admin/audit\\?aboutPersonId=${person.publicId}$`));
    await expect(page.getByLabel('About the person')).toHaveValue(person.publicId);
    await expect(page.getByTestId('auditEntry').first()).toContainText(person.publicId);
});

test('a sign-in address is given from the sign-in card after a photo ID is checked, through a reauthentication', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request);
    const name = ownWord('Unsigned');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, `/admin/people/${person.publicId}`);
    await page.getByTestId('signIn').getByRole('link', { name: 'Add sign-in email' }).click();
    const form = page.getByTestId('modalDialog').getByTestId('signInAddressForm');
    await form.getByLabel('New sign-in email').fill(`${name.toLowerCase()}@example.org`);
    await form.getByLabel('Photo ID type').fill('Driver license');
    await form.getByRole('button', { name: 'Send' }).click();

    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('If the new email address can be used, a message was sent to it. The sign-in email changes once the person confirms it from that message.');
    await expect(page).toHaveURL(new RegExp(`/admin/people/${person.publicId}$`));

    await openPage(page, `/admin/audit?operationId=changeSignInAddressForPerson&actorPersonId=${admin.person.publicId}`);
    await expect(page.getByTestId('auditEntry').first()).toContainText('changeSignInAddressForPerson');
});

test('the link that confirms an email address not yet confirmed is sent again from more in the head', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Unconfirmed') });

    await openPage(page, `/admin/people/${person.publicId}`);
    await expect(page.getByTestId('personForm').getByTestId('emailNotConfirmed')).toBeVisible();
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('recordHead').getByTestId('more').locator('summary').click();
    await page.getByTestId('recordHead').getByRole('button', { name: 'Resend confirmation email' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'A confirmation link is on its way, if the address can get one. An earlier link still works.' })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await expect(page.getByTestId('refusal')).toHaveCount(0);
    await expect(page.getByTestId('emailNotConfirmed')).toBeVisible();
});

test('the messages tab shows the person\'s channels under the same head', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const name = ownWord('Reachable');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, `/admin/people/${person.publicId}`);
    await page.getByRole('navigation', { name: 'Sections of this page' }).getByRole('link', { name: 'Messages' }).click();

    await expect(page).toHaveURL(new RegExp(`/admin/people/${person.publicId}\#messages$`));
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    await expect(page.getByTestId('channels').getByTestId('channel').first()).toContainText('Email:');
    await expect(page.getByTestId('channels')).toBeVisible();
});
