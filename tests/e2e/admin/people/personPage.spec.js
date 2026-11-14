// A person's page beyond the record's own forms (docs/design.md ADM-2, AUD-7, MEM-21, MIG-25, SEC-14),
// on a desktop: the history about the person after a change, with the way to the whole trail about them,
// a sign-in address given after a photo ID is checked, through a fresh proof given in the dialog over the page,
// with the check of the ID read back from the audit trail, and the link that confirms an email address
// sent again.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, ownWord, signInAsAdmin } from '../adminSession.js';

test('a change to a person shows in the history of their record and in the whole trail', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const name = ownWord('Recorded');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, `/admin/people/${person.publicId}`);
    const details = page.getByTestId('detailsForm');
    // A field of the record itself: a phone number is a contact point, a record of its own.
    const address = details.getByRole('group', { name: 'Postal address' });
    await address.getByLabel('Line 1').fill(`1 ${name} Street`);
    await address.getByLabel('City').fill('Sampletown');
    await address.getByLabel('Region').fill('FL');
    await address.getByLabel('Postal code').fill('33601');
    await address.getByLabel('Country').fill('US');
    await details.getByRole('button', { name: 'Save the details' }).click();
    await expect(page.getByTestId('done')).toHaveText('The details were saved.');

    const history = page.getByTestId('history');
    await expect(history.getByTestId('historyEntry').first()).toContainText('Person: change, through updatePersonDetails');
    await expect(history.getByTestId('historyEntry').first()).toContainText('To them');
    await history.getByRole('link', { name: 'The whole history' }).click();
    await expect(page).toHaveURL(new RegExp(`/admin/audit\\?aboutPersonId=${person.publicId}$`));
    await expect(page.getByLabel('About the person')).toHaveValue(person.publicId);
    await expect(page.getByTestId('auditEntry').first()).toContainText(person.publicId);
});

test('a sign-in address is given after a photo ID is checked, through a fresh proof', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request);
    const name = ownWord('Unsigned');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, `/admin/people/${person.publicId}`);
    const form = page.getByTestId('signInAddressForm');
    await form.getByLabel('New sign-in address').fill(`${name.toLowerCase()}@example.org`);
    await form.getByLabel('Kind of photo ID checked').fill('Driver license');
    await form.getByRole('button', { name: 'Give the sign-in' }).click();

    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('A message went to the new address if it can be used. The sign-in address changes once the person confirms it from there.');
    await expect(page).toHaveURL(new RegExp(`/admin/people/${person.publicId}$`));

    await openPage(page, `/admin/audit?operationId=changeSignInAddressForPerson&actorPersonId=${admin.person.publicId}`);
    await expect(page.getByTestId('auditEntry').first()).toContainText('changeSignInAddressForPerson');
});

test('the link that confirms an email address not yet confirmed is sent again', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Unconfirmed') });

    await openPage(page, `/admin/people/${person.publicId}`);
    await expect(page.getByTestId('emailNotConfirmed')).toBeVisible();
    await page.getByTestId('emailLink').getByRole('button', { name: 'Send the confirming link again' }).click();

    await expect(page.getByTestId('done')).toHaveText('Where the address can be sent one, a link that confirms it is on its way. An older link still works.');
    await expect(page.getByTestId('refusal')).toHaveCount(0);
    await expect(page.getByTestId('emailNotConfirmed')).toBeVisible();
});
