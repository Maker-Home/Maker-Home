// Your pay (docs/design.md INS-7): on a phone at 360 pixels, a sample instructor opens Your pay from
// Classes and sees the line of the class they taught waiting, with no way to question it. Each run makes
// its own class of two instructors whose attendance is submitted with an arrangement set, the first of
// whom signs in with a password (the fixture adminScreens.instructorPayClassTaughtBySignIn).

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, signIn } from '../../admin/adminSession.js';

test('an instructor opens Your pay on a phone and sees the line of the class they taught waiting', async ({ page, request }) => {
    const made = await runFixture(request, 'adminScreens', 'instructorPayClassTaughtBySignIn', { password: PASSWORD });

    await page.setViewportSize({ width: NARROWEST, height: 800 });
    await signIn(page, made.instructor, '/portal/classes');
    await page.getByTestId('yourPay').click();
    await expect(page).toHaveURL(/\/portal\/teaching\/pay$/);
    await expect(page.getByTestId('payFigures')).toBeVisible();
    const line = page.getByTestId('payEarning').filter({ hasText: made.eventTitle });
    await expect(line.getByTestId('earningStatus')).toHaveText('Waiting');
    await expect(line.getByRole('link')).toHaveCount(0);
    await expect(line.getByRole('button')).toHaveCount(0);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});
