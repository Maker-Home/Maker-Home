// The admin's home in three bands (docs/design.md QUE-1, D262), at 360 pixels wide with the
// accessibility check that openPage makes: first the shortcuts, then Needs Attention, which holds a card
// while something waits, then the numbers to watch with what each means.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test.describe('on a phone', () => {
    test.use({ viewport: { width: 360, height: 740 } });

    test('the three bands stand in their order, a card leads to its task list, and the numbers say what they mean', async ({ page, request }) => {
        await runFixture(request, 'adminScreens', 'minorWithoutGuardian', { name: ownWord('Young') });
        await signInAsAdmin(page, request, AS_ADMIN);
        await openPage(page, '/admin');

        const shortcuts = page.getByTestId('shortcuts');
        const needs = page.getByTestId('needsAttention');
        const numbers = page.getByTestId('numbers');
        await expect(shortcuts.getByRole('link', { name: 'Find a person' })).toBeVisible();
        await expect(needs.getByRole('heading', { name: /^Needs Attention/ })).toBeVisible();
        await expect(needs.getByTestId('need-guardianMissing').getByTestId('count')).toBeVisible();
        await expect(numbers.getByTestId('number-membersInGoodStanding')).toBeVisible();

        const tops = [];
        for (const band of [shortcuts, needs, numbers]) {
            tops.push((await band.boundingBox()).y);
        }
        expect(tops[0]).toBeLessThan(tops[1]);
        expect(tops[1]).toBeLessThan(tops[2]);

        await numbers.getByText('What these numbers mean').click();
        await expect(numbers.getByTestId('numberDefinitions').getByText('Members in good standing', { exact: true })).toBeVisible();

        await needs.getByTestId('need-guardianMissing').getByRole('link').click();
        await expect(page).toHaveURL(/\/admin\/task-lists\/guardianMissing$/);
    });
});
