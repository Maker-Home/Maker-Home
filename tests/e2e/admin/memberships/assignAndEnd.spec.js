// Assigning a membership and ending one early (docs/design.md MEM-11, W-13), on a desktop: a volunteer
// membership assigned from the person's page through the recent fresh proof the API asks, read back on
// its own page and in the person's memberships; then ended through the same proof, with the reason the
// page shows afterwards. Ending is what undoes an assignment made by mistake.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a membership is assigned through a fresh proof, then ended early through another', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Assigned');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });
    const plan = await runFixture(request, 'adminScreens', 'plan');

    await openPage(page, `/admin/people/${person.publicId}`);
    await page.getByTestId('memberships').getByRole('link', { name: 'Assign a membership' }).click();
    await openPage(page, `/admin/people/${person.publicId}/memberships/new`);
    const form = page.getByTestId('assignForm');
    await form.getByLabel('Plan').selectOption(plan.publicId);
    await form.getByLabel('Volunteer').check();
    await form.getByLabel('Why').fill('Runs the open night.');
    await form.getByRole('button', { name: 'Assign it' }).click();

    await expect(page).toHaveURL(/\/freshProof\/prove\?state=/);
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The membership was assigned.');
    await expect(page).toHaveURL(/\/admin\/memberships\/[A-Za-z0-9]{22,64}$/);
    const membershipPath = new URL(page.url()).pathname;
    await expect(page.getByTestId('assignmentKind')).toHaveText('Volunteer');
    await expect(page.getByTestId('assignmentReason')).toHaveText('Runs the open night.');

    // The membership as the person's page reads it back from the API.
    await openPage(page, `/admin/people/${person.publicId}`);
    await expect(page.getByTestId('memberships').locator(`a[href$="${membershipPath}"]`)).toHaveCount(1);

    await openPage(page, membershipPath);
    const end = page.getByTestId('endForm');
    await end.getByLabel('Why').fill('Assigned by a slip.');
    await end.getByRole('button', { name: 'End the membership' }).click();

    await expect(page).toHaveURL(/\/freshProof\/prove\?state=/);
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The membership was ended.');
    await expect(page.getByTestId('endReason')).toHaveText('Assigned by a slip.');
    await expect(page.getByTestId('endsOn')).not.toHaveText('—');
});

test('an end the API refuses is shown beside its form in the API\'s words', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Refused') });
    const plan = await runFixture(request, 'adminScreens', 'plan');

    await openPage(page, `/admin/people/${person.publicId}/memberships/new`);
    const form = page.getByTestId('assignForm');
    await form.getByLabel('Plan').selectOption(plan.publicId);
    await form.getByLabel('Sponsored').check();
    await form.getByLabel('Why').fill('A sponsor pays for a month.');
    await form.getByLabel('Ends on').fill(day(30));
    await form.getByRole('button', { name: 'Assign it' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The membership was assigned.');

    const end = page.getByTestId('endForm');
    await end.getByLabel('Why').fill('Moved the end later.');
    await end.getByLabel('Its last day').fill(day(60));
    await end.getByRole('button', { name: 'End the membership' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('refusal')).toContainText('An end moves earlier, never later');
    await expect(page.getByTestId('endsOn')).toHaveText(day(30));
});

/**
 * A day some days from today, as a date field takes it.
 *
 * @param {number} days How many days from today.
 * @returns {string} The day, as YYYY-MM-DD.
 */
function day(days) {
    const moment = new Date();
    moment.setUTCDate(moment.getUTCDate() + days);
    return moment.toISOString().slice(0, 10);
}
