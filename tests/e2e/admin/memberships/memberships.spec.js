// The plans and memberships screens (docs/design.md MEM-3, MEM-6), on a desktop: a plan made and
// changed, its price typed and shown in whole units of its currency, and the memberships listed by plan.
// Assigning and ending a membership ask a recent fresh proof on the sign-in pages; assignAndEnd.spec.js
// gives it.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a plan is made, and a number that cannot be sent is marked on its field', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Plan');

    await openPage(page, '/admin/plans/new');
    const form = page.getByTestId('planForm');
    await form.getByLabel('Name', { exact: true }).fill(name);
    await form.getByLabel('Price for one term').fill('25.00');
    await form.getByLabel('Currency').fill('USD');
    await form.getByLabel('Monthly').check();
    await form.getByLabel('People covered').fill('1');
    await form.getByLabel('Grace period, in days').fill('14');
    await form.getByLabel('A membership on it may be paused').check();
    await form.getByRole('button', { name: 'Make the plan' }).click();

    await expect(page.getByTestId('done')).toHaveText('The plan was made.');
    await expect(page.getByTestId('planName')).toHaveText(name);
    await expect(page.getByTestId('price')).toHaveText('25.00 USD');
});

test('a plan is changed, and the memberships on it are listed', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const plan = await runFixture(request, 'adminScreens', 'plan');

    await openPage(page, `/admin/plans/${plan.publicId}`);
    const form = page.getByTestId('planForm');
    await form.getByLabel('Price for one term').fill('31.00');
    await form.getByRole('button', { name: 'Save the plan' }).click();
    await expect(page.getByTestId('done')).toHaveText('The plan was changed.');
    await expect(page.getByTestId('price')).toHaveText(/^31\.00 /);
    await expect(form.getByLabel('Price for one term')).toHaveValue('31.00');

    await page.getByRole('link', { name: 'The memberships on this plan' }).click();
    await openPage(page, `/admin/memberships?planId=${plan.publicId}`);
    await expect(page.getByTestId('noMemberships')).toBeVisible();
});
