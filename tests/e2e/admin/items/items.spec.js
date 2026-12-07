// The admin screens for extra services (docs/design.md SVC-1 to SVC-12, W-20 to W-24): a person who may
// not keep services is shown no entry for them in the menu.

import { NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuOffers, signInAsAdmin } from '../adminSession.js';

/** A person who keeps the hardware alone, and may not keep services. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/tools' };

for (const width of [null, NARROWEST]) {
}

test('a person who may not keep services is shown no entry for them', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    expect(await menuOffers(page, 'Services')).toBe(0);
});
