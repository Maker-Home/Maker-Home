// A queue's items (docs/design.md QUE-2), on a desktop: taking an item, adding a note and letting it go,
// each read back from the page as it re-rendered and from the API's answer behind it.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('an item is taken, given a note and let go', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Young');
    await runFixture(request, 'adminScreens', 'minorWithoutGuardian', { name });

    await openPage(page, '/admin/queues/guardianMissing?taken=no');
    let item = page.getByTestId('queueItem').filter({ hasText: name });
    await item.getByRole('button', { name: 'Take it' }).click();
    await expect(page.getByTestId('done')).toContainText('The item is yours.');

    await openPage(page, '/admin/queues/guardianMissing?taken=yes');
    item = page.getByTestId('queueItem').filter({ hasText: name });
    await expect(item.getByTestId('takenBy')).not.toHaveText('Nobody');
    await item.getByLabel('Add a note').fill('Called the family.');
    await item.getByRole('button', { name: 'Add the note' }).click();
    await expect(page.getByTestId('done')).toContainText('The note was added.');
    item = page.getByTestId('queueItem').filter({ hasText: name });
    await expect(item.getByTestId('notes')).toContainText('Called the family.');

    await item.getByRole('button', { name: 'Let it go' }).click();
    await expect(page.getByTestId('done')).toContainText('You let go of the item.');
    await openPage(page, '/admin/queues/guardianMissing?taken=no');
    await expect(page.getByTestId('queueItem').filter({ hasText: name }).getByTestId('takenBy')).toHaveText('Nobody');
});
