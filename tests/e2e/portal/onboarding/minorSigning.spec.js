// A person under 18 signs their own part of an agreement and a parent or guardian signs theirs through the
// one request (docs/design.md AGR-8, MEM-22, AGR-6), on two phones' widths. The admin presses Show code to
// sign where no age is on record, is asked the date of birth, saves one under 18, and presses Show code to sign; on the person's own
// phone the code's page says both sign, draws the text once and the two parts. The person signs theirs:
// that part goes and the page says a parent or guardian signs now, with no load of the page. The parent
// signs theirs on the same phone, and the page ends at "✓ Signed." Where the fixture's person owes no
// agreement, or has an age on record, the test is skipped with the reason.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these pages are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The two phones' widths the page is walked on. */
const PHONES = [{ width: 360, height: 740 }, { width: 390, height: 780 }];

for (const phoneSize of PHONES) {
    test(`a minor and a parent each sign their part on one request, ${phoneSize.width} pixels wide`, async ({ page, request, browser }) => {
        await page.setViewportSize(phoneSize);
        const name = ownWord('Minor');
        const person = await runFixture(request, 'adminScreens', 'personNamed', { name });
        await signInAsAdmin(page, request, { ...AS_ADMIN, path: `/portal/onboarding/${person.publicId}` });
        await openPage(page, `/portal/onboarding/${person.publicId}`);
        const first = page.getByTestId('stepAgreementAction').first();
        test.skip((await first.count()) === 0, 'The fixture\'s person owes no agreement.');
        await first.getByRole('button', { name: 'Show code to sign' }).click();
        const asked = page.getByTestId('stepAgreementDateOfBirth').first();
        test.skip((await asked.count()) === 0, 'The fixture\'s person has an age on record.');

        const born = new Date();
        born.setFullYear(born.getFullYear() - 15);
        await asked.fill(born.toISOString().slice(0, 10));
        await page.getByTestId('stepAgreementAge').first().getByRole('button', { name: 'Save' }).click();
        await expect(page.getByTestId('stepAgreementLine').first()).toContainText('and a parent or guardian sign.');
        await page.getByTestId('stepAgreementAction').first().getByRole('button', { name: 'Show code to sign' }).click();
        await expect(page.getByTestId('signingCodePanel')).toBeVisible();
        const read = await page.request.get(`/portal/onboarding/${person.publicId}`);
        const found = /data-mh-walk-in-code="([^"]+)"/.exec(await read.text());
        expect(found, 'the page holds the code\'s address').not.toBeNull();

        const second = await browser.newContext({ viewport: phoneSize });
        const phone = await second.newPage();
        await phone.goto(found[1].replaceAll('&amp;', '&'));
        await expect(phone.getByTestId('signingMinor')).toContainText('signs, and a parent or guardian signs.');
        await expect(phone.getByTestId('signingText')).toHaveCount(1);
        await expect(phone.getByTestId('signingForm')).toHaveCount(2);
        await checkNoSidewaysScroll(phone);
        await phone.evaluate(() => { window.mhNotReloaded = true; });

        const own = phone.locator('form[data-signer="person"]');
        await own.getByLabel('I have read this agreement and I agree to it').check();
        await own.getByLabel('Your full legal name', { exact: true }).fill(name);
        await own.getByRole('button', { name: 'Sign' }).click();
        await expect(phone.getByTestId('signingDone')).toContainText('signed. Now a parent or guardian signs.');
        await expect(phone.getByTestId('signingForm')).toHaveCount(1);

        const parent = phone.locator('form[data-signer="guardian"]');
        await parent.getByLabel('I have read this agreement and I agree to it').check();
        await parent.getByLabel('Your full legal name (parent or guardian)').fill(`${name} Parent`);
        await parent.getByRole('button', { name: 'Sign' }).click();
        await expect(phone.getByTestId('signingDone')).toContainText('✓ Signed.');
        await expect(phone.getByRole('button', { name: 'Sign' })).toHaveCount(0);
        expect(await phone.evaluate(() => window.mhNotReloaded === true), 'the phone\'s page was not loaded again').toBe(true);
        await checkNoSidewaysScroll(phone);
        await second.close();

        await expect(page.getByTestId('stepAgreementMark').first()).toContainText('Done', { timeout: 10_000 });
    });
}
