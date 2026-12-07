// The admin screens for tools and areas (docs/design.md ACC-29, ACC-12, HW-5, D284, D285): a person who
// only views them is offered nothing that changes one.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin who only reads them: a role at view in access alone. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/tools' };

for (const width of [null, NARROWEST]) {
}

test('a viewer is offered nothing that changes a tool', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    await expect(page.getByTestId('places')).toBeVisible();
    for (const testid of ['addPlace', 'takeOutOfService', 'retirePlace']) {
        await expect(page.getByTestId(testid).first()).toBeDisabled();
    }
    await checkAccessibility(page);
});
