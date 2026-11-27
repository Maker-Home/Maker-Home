// Suspending a person and lifting it (docs/design.md W-13, W-14, SEC-59), on a desktop: each asks a
// reauthentication in the dialog the frontend draws over the page, given with the admin's second factor,
// whose one answer sends the kept form. Read back from the page as it re-rendered.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a person is suspended through a reauthentication', async ({ page, request }) => {
    // Finding a person on the roll is the people spec's; this one starts on the person's page.
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Suspended') });
    const personPage = `/admin/people/${person.publicId}`;
    // Signing in lands on the person's page; it is checked as every page is once it shows the suspension.
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: personPage });

    // The page leads with the action: an "are you sure" box that asks why, shown as a modal.
    await page.getByTestId('suspend').locator('summary').click();
    const box = page.getByTestId('modalDialog');
    await expect(box.getByRole('heading', { name: /^Suspend / })).toBeVisible();
    await box.getByLabel('Reason').fill('Left the door propped open.');
    await box.getByRole('button', { name: 'Suspend' }).click();
    await answerReauthentication(page, admin);

    await expect(page).toHaveURL(new RegExp(`${personPage}$`));
    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('The person is suspended');
    await expect(page.getByTestId('suspendedBadge')).toBeVisible();
    await expect(page.getByTestId('suspensionLine')).toContainText('Reason: Left the door propped open.');
    await openPage(page, personPage);
});

test('a suspension is lifted through a reauthentication', async ({ page, request }) => {
    const person = await runFixture(request, 'person', 'suspended');
    const personPage = `/admin/people/${person.publicId}`;
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: personPage });
    await expect(page.getByTestId('suspendedBadge')).toBeVisible();

    await page.getByTestId('reinstate').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Reinstate' }).click();
    await answerReauthentication(page, admin);

    await expect(page).toHaveURL(new RegExp(`${personPage}$`));
    await expect(page.getByTestId('suspendedBadge')).toHaveCount(0);
    await expect(page.getByTestId('suspensionLine')).toHaveCount(0);
});
