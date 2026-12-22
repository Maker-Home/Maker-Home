// The Billing switch page, driven as an admin does (docs/design.md MIG-14, MIG-16, MIG-29): a member the
// import source bills by hand, refreshed from the source just now, is listed ready, beside one the source
// still renews automatically, listed with that reason. The first is switched to billing here behind the
// "are you sure" and the dialog that confirms it is you, read as "Switched on" a day, and handed back
// with a reason, under the reauthentication that still stands. Refresh itself, which runs the import source, is held by the feature tests: the stage
// reaches no source.
//
// It needs the fixture billingSwitchScreens on the server, whose method ground makes a member the import
// source bills by hand, paid through a day ahead, with a saved card and a finished refresh, and one the
// source still renews automatically, and answers both members' names. The spec signs an admin of its own
// in, so the dialog that confirms it is you is asked here and no standing reauthentication of another
// spec answers it.

import { expect, test } from '../../helpers/watch.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NO_STATE } from '../../helpers/stage.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

test.use({ storageState: NO_STATE });

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/billing-switch?billedBy=importSource' };

test('a member refreshed from the source is switched to billing here and handed back', async ({ page, request }) => {
    const ground = await runFixture(request, 'billingSwitchScreens', 'ground');
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const row = page.getByTestId('switchRow').filter({ hasText: ground.memberName });
    await expect(row).toHaveCount(1);

    await expect(row.getByTestId('switchStatus')).toContainText('Ready');
    await expect(row.getByTestId('switchReasons')).toHaveCount(0);
    const stillRenews = page.getByTestId('switchRow').filter({ hasText: ground.stillRenewsName });
    await expect(stillRenews.getByTestId('switchReasons')).toContainText('Stop the automatic renewal there');

    await row.getByTestId('switchHere').locator('summary').click();
    const dialog = page.getByTestId('modalDialog');
    await expect(dialog).toContainText(`Switch ${ground.memberName}'s membership to billing here`);
    await expect(dialog).toContainText('Its first term here falls due on');
    await dialog.getByRole('button', { name: 'Switch' }).click();
    await answerReauthentication(page, admin);

    await page.goto('/admin/billing-switch?billedBy=here');
    const switched = page.getByTestId('switchRow').filter({ hasText: ground.memberName });
    await expect(switched.getByTestId('switchStatus')).toContainText('Switched on');

    await switched.getByTestId('handBack').locator('summary').click();
    await expect(dialog).toContainText('Turn its automatic renewal back on at the source afterwards.');
    await dialog.getByLabel('Reason').fill('The member asked to stay with the source for now.');
    await dialog.getByRole('button', { name: 'Hand back' }).click();
    // The reauthentication the switch gave still stands, so the hand back is not asked it again.
    await expect(page.getByText(`${ground.memberName}'s membership is billed at the source again.`)).toBeVisible();

    await page.goto('/admin/billing-switch?billedBy=importSource');
    await expect(page.getByTestId('switchRow').filter({ hasText: ground.memberName })).toHaveCount(1);
});
