// A unit included with a plan (docs/design.md SVC-8, SVC-11), on a phone 360 pixels wide: a member on the
// Supporting plan, whose plan includes a storage tote, takes one from the Store for no charge. An admin, in a
// browser of their own, moves the member to the Regular plan, which includes none. After the tote's due day,
// the member's card Recurring says it is no longer included and until when it is theirs; Keep it opens the
// modal with what keeping it charges, and the press goes on to the page that waits for the charge.
//
// It needs two fixtures the server's stage does not have yet: `includedUnits.supportingMember`, a member on
// a Supporting plan that includes a tote with a free unit, with a saved card, and the Regular plan; and
// `includedUnits.dueDayPassed`, which runs the tote's due day for that member.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signIn, signInAsAdmin } from '../../admin/adminSession.js';
import { openPortalPage } from '../shell/portalPages.js';

test.use({ viewport: { width: NARROWEST, height: 740 } });

test('a tote included with the plan is taken for no charge, and once no longer included is kept and paid for', async ({ page, request, newContext }) => {
    const made = await runFixture(request, 'includedUnits', 'supportingMember');
    await signIn(page, made.member, '/portal/store');
    await openPortalPage(page, '/portal/store');
    await page.getByTestId('storeItems').getByRole('link', { name: /Storage tote/ }).first().click();
    await page.getByRole('link', { name: /^Buy for / }).first().click();
    await expect(page.getByTestId('buyIncluded')).toHaveText('Included with your Supporting membership. No charge.');
    await expect(page.getByTestId('buyCard')).toHaveCount(0);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
    await page.getByTestId('buyForm').getByRole('button').click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('You now have Storage tote.');
    const row = page.getByTestId('recurring').getByTestId('recurringItem').filter({ hasText: 'Storage tote' });
    await expect(row.getByTestId('recurringAmount')).toHaveText('Included');

    const admin = await (await newContext()).newPage();
    await signInAsAdmin(admin, request, { fixture: 'adminScreens', method: 'admin', path: `/admin/memberships/${made.membership.publicId}` });
    await admin.getByRole('link', { name: 'Switch plan' }).click();
    await admin.getByLabel('Plan').selectOption(made.regular.publicId);
    await admin.getByRole('button', { name: 'Switch plan' }).click();
    await expect(admin.getByTestId('notices').getByTestId('notice')).toBeVisible();

    await runFixture(request, 'includedUnits', 'dueDayPassed', { membership: made.membership.publicId });
    await openPortalPage(page, '/portal/store');
    await expect(row.getByTestId('recurringNoLongerIncluded')).toHaveText(/^No longer included\. Yours until .+\.$/);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);

    await row.getByTestId('keepRecurring').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByTestId('keepDays')).toHaveText(/^Keep Storage tote \S+ from .+ to .+\.$/);
    const address = page.url();
    await dialog.getByRole('button', { name: /^Keep it for \$\d+\.\d\d$/ }).click();
    await expect(page).toHaveURL(/\/portal\/store\/charges\/[A-Za-z0-9]{22,64}$/);
    expect(page.url()).not.toBe(address);
});
