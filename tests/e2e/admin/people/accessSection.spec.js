// A person's Access section on a phone (docs/design.md ADM-2, ACC-18): an admin opens a sample member's page,
// switches to Access, and opens Unassign on the member's access card, whose "are you sure" says what it
// does, then cancels it, and the card is still current. The spec unassigns nothing: the bench's samples,
// loaded again, would assign the sample card as a new row and leave the unassigned one beside it, so an unassign
// could not be put back and the stage would not be left as it was found. Unassigning itself, and the card
// redrawn in place, are the frontend's feature tests' (PersonAccessTabTest).

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The sample member in good standing, who holds one sample card (server/database/fixtures/AccessBenchFixture.php). */
const MEMBER = 'Ansel Sample';

/** The name every sample card is given. */
const CARD = 'Sample card';

test.use({ viewport: { width: 390, height: 844 } });

test('an admin opens Unassign on a sample member\'s access card from their Access section and cancels it', async ({ page, request }) => {
    await runFixture(request, 'accessBench', 'bench');
    await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, `/admin/people?search=${encodeURIComponent(MEMBER)}`);
    await page.getByRole('link', { name: MEMBER }).first().click();
    await page.getByRole('navigation', { name: 'Sections of this page' }).getByRole('link', { name: 'Access' }).click();
    await expect(page).toHaveURL(/\/admin\/people\/[^/#]+#access$/);

    const cards = page.getByTestId('accessCards');
    const row = cards.getByTestId('accessCard').filter({ hasText: 'Current' }).filter({ hasText: CARD }).first();
    await expect(row).toBeVisible();
    await row.getByTestId('unassignAccessCard').locator('summary').click();
    const box = page.getByTestId('modalDialog');
    await expect(box.getByRole('heading', { name: `Unassign ${CARD}?` })).toBeVisible();
    await expect(box).toContainText('It stops opening doors and machines now.');
    await box.getByRole('link', { name: 'Cancel' }).click();
    await expect(box).toBeHidden();

    await expect(row).toContainText('Current');
    await openPage(page, new URL(page.url()).pathname);
});
