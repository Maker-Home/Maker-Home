// A person's page beyond the record's own forms (docs/design.md ADM-2, AUD-7, MEM-21, MIG-25), on a
// desktop: the history of the record after a change, with the way to the whole trail, and a sign-in
// address given after a photo ID is checked, which asks a fresh proof on the sign-in pages. These specs
// go as far as the proof page and do not give the proof, as the people specs do for a suspension.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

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
    await expect(history.getByTestId('historyEntry').first()).toContainText('through updatePersonDetails');
    await history.getByRole('link', { name: 'The whole history' }).click();
    await expect(page.getByTestId('auditEntry').first()).toContainText(person.publicId);
});

test('a sign-in address is given after a photo ID is checked, through a fresh proof', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const name = ownWord('Unsigned');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, `/admin/people/${person.publicId}`);
    const form = page.getByTestId('signInAddressForm');
    await form.getByLabel('New sign-in address').fill(`${name.toLowerCase()}@example.org`);
    await form.getByLabel('Kind of photo ID checked').fill('Driver license');
    await form.getByRole('button', { name: 'Give the sign-in' }).click();

    await expect(page).toHaveURL(/\/freshProof\/prove\?state=/);
    await expect(page.getByRole('link', { name: /prove it is you/i })).toBeVisible();
});
