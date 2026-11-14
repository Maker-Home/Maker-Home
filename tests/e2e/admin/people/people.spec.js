// The people screens (docs/design.md ADM-1, ADM-2, MEM-14, AGE-8), on a desktop: finding a person on
// the roll, changing their details, making a new person, tying a guardian, and merging two lookalikes.
// Suspending asks a fresh proof on the sign-in pages each time; suspension.spec.js gives it.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a person is found on the roll and their details are changed', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Findable');
    await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, '/admin/people');
    await page.getByLabel('Name or email').fill(name);
    await page.getByRole('button', { name: 'Find' }).click();
    await page.getByTestId('people').getByRole('link', { name }).click();
    await expect(page.getByTestId('personName')).toHaveText(name);
    await openPage(page, new URL(page.url()).pathname);

    const details = page.getByTestId('detailsForm');
    await details.getByLabel('Phone', { exact: true }).fill('+15555550142');
    await details.getByRole('button', { name: 'Save the details' }).click();

    await expect(page.getByTestId('done')).toHaveText('The details were saved.');
    await expect(page.getByTestId('record')).toContainText('+15555550142');
});

test('a new person is made, and a refused address is marked on its field', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Newcomer');

    await openPage(page, '/admin/people/new');
    const form = page.getByTestId('createPerson');
    await form.getByLabel('Name', { exact: true }).fill(name);
    // The browser itself holds back what is not an address at all; this one it sends, and the API refuses.
    await form.getByLabel('Email for messages').fill('two..dots@example.org');
    await form.getByRole('button', { name: 'Add the person' }).click();
    await expect(page.getByTestId('refusal')).toBeVisible();
    await expect(form.getByLabel('Email for messages')).toHaveAttribute('aria-invalid', 'true');

    await form.getByLabel('Email for messages').fill(`${name.toLowerCase()}@example.org`);
    await form.getByRole('button', { name: 'Add the person' }).click();
    await expect(page.getByTestId('done')).toHaveText('The person was added.');
    await expect(page.getByTestId('personName')).toHaveText(name);
});

test('an adult found on the roll is added as a young person\'s guardian, and the queue lets them go', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const young = ownWord('Young');
    const adult = ownWord('Guardian');
    const minor = await runFixture(request, 'adminScreens', 'minorWithoutGuardian', { name: young });
    await runFixture(request, 'adminScreens', 'personNamed', { name: adult });

    await openPage(page, `/admin/people/${minor.publicId}?find=${adult}`);
    await page.getByTestId('found').getByRole('button', { name: 'Add as guardian' }).click();
    const confirm = page.getByRole('dialog', { name: `Add ${adult} as ${young}'s guardian?` });
    await confirm.getByRole('button', { name: 'Add as guardian' }).click();

    await expect(page.getByTestId('done')).toHaveText('The guardian was added.');
    await expect(page.getByTestId('guardians')).toContainText(adult);
    await openPage(page, '/admin/queues/guardianMissing');
    await expect(page.getByTestId('queueItem').filter({ hasText: young })).toHaveCount(0);
});

test('two lookalikes are merged from the possible duplicates', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Twin');
    const pair = await runFixture(request, 'adminScreens', 'lookalikes', { name });

    await openPage(page, `/admin/people/${pair.kept.publicId}`);
    await page.getByTestId('duplicates').getByRole('link', { name: 'Review a merge' }).click();
    await expect(page.getByTestId('merged')).toContainText(name);
    await openPage(page, new URL(page.url()).pathname);
    await page.getByTestId('mergeForm').getByRole('button', { name: 'Merge' }).click();

    await expect(page.getByTestId('done')).toHaveText('The records were merged.');
    await expect(page).toHaveURL(new RegExp(`/admin/people/${pair.kept.publicId}$`));
    await expect(page.getByTestId('duplicates')).toContainText('Nobody on record looks like this person.');
});
