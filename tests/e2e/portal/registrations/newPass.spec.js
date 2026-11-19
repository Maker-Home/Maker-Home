// Send a new pass, on My registrations (docs/design.md EVT-33), at 390 pixels wide: a sample nonmember
// signed in, registered for a class with a working pass, opens the box on the class's row, which says the
// pass they have now stops working, and presses Send. The page is not loaded again: the row is redrawn in
// place and says the new pass is on its way, and a notice says it too. No request the page makes carries
// a pass, and the page draws none.
//
// It builds on the fixture method classPassSample.signedIn, which makes a sample nonmember who signs in
// with the given password and holds a registration with a working pass, and answers them with that
// registration's id.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

/** What the row and the notice say once the server has taken it. */
const DONE = 'A new pass is on its way. The one you had no longer works.';

test.use({ viewport: { width: 390, height: 900 } });

test('a sample nonmember sends themself a new pass from My registrations, in place', async ({ page, request }) => {
    const nonmember = await runFixture(request, 'classPassSample', 'signedIn', { password: PASSWORD });
    await signIn(page, nonmember, '/portal/registrations');
    await openPage(page, '/portal/registrations');
    const sent = [];
    page.on('request', (made) => sent.push(made.url() + ' ' + (made.postData() || '')));
    await page.evaluate(() => {
        window.mhNotLoadedAgain = true;
    });

    const box = page.locator(`#newPass${nonmember.registrationId}`);
    await box.locator('summary').click();
    const dialog = page.getByRole('dialog', { name: 'Send a new pass?' });
    await expect(dialog).toContainText('the pass you have now stops working');
    await dialog.getByRole('button', { name: 'Send', exact: true }).click();

    await expect(page.getByTestId('newPassSent')).toHaveText(DONE);
    await expect(page.locator('[data-mh-notices]')).toContainText(DONE);
    await expect(box).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNotLoadedAgain), 'the page was not loaded again').toBe(true);
    expect(sent.filter((said) => said.includes('mhp_')), 'no request carries a pass').toEqual([]);
    await expect(page.locator('body')).not.toContainText('mhp_');
});
