// The admin screens for roles (docs/design.md PRM-3, PRM-7, PRM-8, PRM-9, R132): a member who holds no
// role is not offered the roles, and the page shows the API's refusal.

import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { menuOffers, signInAsMember } from '../adminSession.js';

test('a member who holds no role is not offered the roles, and the page shows the API\'s refusal', async ({ page, request }) => {
    await signInAsMember(page, request);

    expect(await menuOffers(page, 'Roles')).toBe(0);
    await expect(page.getByTestId('areaSwitch')).toHaveCount(0);
    expectErrorStatus(page, '/admin/roles', 403);
    const response = await page.goto('/admin/roles');
    expect(response.status()).toBe(403);
    await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', /permissionMissing|secondFactorNeeded/);
});
