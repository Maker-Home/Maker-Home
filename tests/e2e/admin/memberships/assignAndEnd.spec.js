// Assigning a membership and ending one early (docs/design.md MEM-11, W-13), on a desktop: a volunteer
// membership assigned from the person's page through the recent reauthentication the API asks, read back on
// its own page and in the person's memberships; then ended, from the "are you sure" box in the page's
// header, under that same reauthentication, still recent, with the reason the page shows afterwards. Ending is what
// undoes an assignment made by mistake.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a membership is assigned through a reauthentication, then ended early under the same one', async ({ page, request }) => {
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Assigned') });
    const plan = await runFixture(request, 'adminScreens', 'plan');
    // Signing in lands on the person's page; the people specs make its checks.
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: `/admin/people/${person.publicId}` });

    await page.getByTestId('memberships').getByRole('link', { name: 'Assign a membership' }).click();
    await openPage(page, `/admin/people/${person.publicId}/memberships/new`);
    const form = page.getByTestId('assignForm');
    await form.getByLabel('Plan').selectOption(plan.publicId);
    await form.getByLabel('Volunteer').check();
    await form.getByLabel('Why').fill('Runs the open night.');
    await form.getByRole('button', { name: 'Assign it' }).click();

    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The membership was assigned.');
    await expect(page).toHaveURL(/\/admin\/memberships\/[A-Za-z0-9]{22,64}$/);
    const membershipPath = new URL(page.url()).pathname;
    await expect(page.getByTestId('assignmentType')).toHaveText('Volunteer');
    await expect(page.getByTestId('assignmentReason')).toHaveText('Runs the open night.');

    // The membership as the person's page reads it back from the API; the page passed its checks above.
    await page.goto(`/admin/people/${person.publicId}`);
    await expect(page.getByTestId('memberships').locator(`a[href$="${membershipPath}"]`)).toHaveCount(1);

    await openPage(page, membershipPath);
    await page.getByTestId('endForm').getByText('End it early').click();
    const end = page.getByTestId('modalDialog');
    await expect(end).toBeVisible();
    await end.getByLabel('Why').fill('Assigned by a slip.');
    // Ending asks a recent reauthentication, and the assignment's, given moments ago, still counts: no reauthentication is asked.
    await end.getByRole('button', { name: 'End the membership' }).click();

    await expect(page).toHaveURL(new RegExp(`${membershipPath}$`));
    await expect(page.getByTestId('done')).toHaveText('The membership was ended.');
    await expect(page.getByTestId('endReason')).toHaveText('Assigned by a slip.');
    await expect(page.getByTestId('endsOn')).not.toHaveText('No end date');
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
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The membership was assigned.');

    await page.getByTestId('endForm').getByText('End it early').click();
    const end = page.getByTestId('modalDialog');
    await end.getByLabel('Why').fill('Moved the end later.');
    await end.getByLabel('Its last day').fill(day(60));
    // The assignment's reauthentication is recent, so the end goes to the API at once, which refuses it.
    await end.getByRole('button', { name: 'End the membership' }).click();

    // The page is drawn again with the box open in place, the API's words in it and what was typed kept.
    await expect(page.getByTestId('refusal')).toContainText('An end moves earlier, never later');
    await expect(page.getByTestId('endForm').getByLabel('Why')).toHaveValue('Moved the end later.');
    await expect(page.getByTestId('endsOn')).toHaveText(dayShown(30));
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

/**
 * A day some days from today, as the page shows it: the day, the short month and the year.
 *
 * @param {number} days How many days from today.
 * @returns {string} The day, as "4 Nov" followed by the year.
 */
function dayShown(days) {
    const moment = new Date(`${day(days)}T00:00:00Z`);
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return `${moment.getUTCDate()} ${months[moment.getUTCMonth()]} ${moment.getUTCFullYear()}`;
}
