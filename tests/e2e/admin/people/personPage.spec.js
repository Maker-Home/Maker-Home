// A person's page (docs/design.md ADM-2, MSG-8), on a desktop: the Messages tab shows the person's
// channels under the same head.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

test('the messages tab shows the person\'s channels under the same head', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const name = ownWord('Reachable');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, `/admin/people/${person.publicId}`);
    await page.getByRole('navigation', { name: 'Sections of this page' }).getByRole('tab', { name: 'Messages' }).click();

    await expect(page).toHaveURL(new RegExp(`/admin/people/${person.publicId}\#messages$`));
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    await expect(page.getByTestId('channels').getByTestId('channel').first()).toContainText('Email:');
    await expect(page.getByTestId('channels')).toBeVisible();
});
