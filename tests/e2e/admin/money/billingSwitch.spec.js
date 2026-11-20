// The Billing switch page, driven as an admin does (docs/design.md MIG-14, MIG-16, MIG-29): on a stage
// whose import source is a sample mirror, a member the source bills by hand is refreshed from the source,
// switched to billing here behind the "are you sure" and the dialog that confirms it is you, read as
// "Switched on" a day, and handed back with a reason. Every press acts in place, so the page is never
// loaded again but by the dialog.
//
// It needs the fixture billingSwitchScreens on the server, whose method ground makes a member the sample
// mirror bills by hand, paid through a day ahead, with a saved card, and answers the member's name.

import { expect, test } from '../../helpers/watch.js';
import { runFixture } from '../../helpers/fixtures.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/billingSwitch?billedBy=importSource' };

test('a member is refreshed, switched to billing here and handed back', async ({ page, request }) => {
    const ground = await runFixture(request, 'billingSwitchScreens', 'ground');
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const row = page.getByTestId('switchRow').filter({ hasText: ground.memberName });
    await expect(row).toHaveCount(1);

    await row.getByRole('button', { name: 'Refresh' }).click();
    await expect(row.getByTestId('switchRefreshing')).toBeVisible();
    await expect(async () => {
        await row.getByTestId('switchReload').click();
        await expect(row.getByTestId('switchStatus')).toContainText('Ready', { timeout: 1_000 });
    }).toPass({ timeout: 20_000 });

    await row.getByTestId('switchHere').locator('summary').click();
    const dialog = page.getByTestId('modalDialog');
    await expect(dialog).toContainText(`Switch ${ground.memberName}'s membership to billing here`);
    await expect(dialog).toContainText('This system bills it from the day after');
    await dialog.getByRole('button', { name: 'Switch' }).click();
    await answerReauthentication(page, admin);

    await page.goto('/admin/billingSwitch?billedBy=here');
    const switched = page.getByTestId('switchRow').filter({ hasText: ground.memberName });
    await expect(switched.getByTestId('switchStatus')).toContainText('Switched on');

    await switched.getByTestId('handBack').locator('summary').click();
    await expect(dialog).toContainText('Turn its automatic renewal back on at the source afterwards.');
    await dialog.getByLabel('Reason').fill('The member asked to stay with the source for now.');
    await dialog.getByRole('button', { name: 'Hand back' }).click();
    await answerReauthentication(page, admin);

    await page.goto('/admin/billingSwitch?billedBy=importSource');
    await expect(page.getByTestId('switchRow').filter({ hasText: ground.memberName })).toHaveCount(1);
});
