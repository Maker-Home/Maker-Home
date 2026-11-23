// The code and the link on step 1 of onboarding, and Grant on step 5 (docs/design.md MEM-22, AGR-6,
// CERT-15, SEC-59), on two phones 390 pixels wide. The admin presses Show code to sign; the new member, on
// their own phone, opens the code's address and signs there; the admin's row turns done within ten
// seconds, with no reload. Email the link to an address typed says "Link sent to another address". Grant
// is disabled until Check ID is saved; then Grant, confirmed with the admin's second factor, turns step 5
// done. The spec needs a person who owes an agreement and an install where a certification is required
// to enter; where the fixture's person gives neither, the steps are skipped with the reason.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these pages are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** A phone's width. */
const PHONE = { width: 390, height: 780 };

test.use({ viewport: PHONE });

test('a code shown on one phone is signed on another and the row turns done with no reload', async ({ page, request, browser }) => {
    const name = ownWord('Signing');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: `/portal/onboarding/${person.publicId}` });
    await openPage(page, `/portal/onboarding/${person.publicId}`);
    const show = page.getByTestId('stepAgreementAction').first();
    test.skip((await show.count()) === 0, 'The fixture\'s person owes no agreement.');
    await page.evaluate(() => { window.mhNotReloaded = true; });

    await show.getByRole('button', { name: 'Show code to sign' }).click();
    const panel = page.getByTestId('signingCodePanel');
    await expect(panel).toBeVisible();
    await expect(panel.getByTestId('signingCodePanelSteps')).toContainText('They scan this code with their phone.');
    await checkNoSidewaysScroll(page);
    await expect(page.locator('#onboardingCode .mh-code__place svg')).toHaveCount(1);
    const read = await page.request.get(`/portal/onboarding/${person.publicId}`);
    const found = /data-mh-walk-in-code="([^"]+)"/.exec(await read.text());
    expect(found, 'the page holds the code\'s address').not.toBeNull();
    const opened = found[1].replaceAll('&amp;', '&');

    const second = await browser.newContext({ viewport: PHONE });
    const phone = await second.newPage();
    await phone.goto(opened);
    await phone.getByLabel(/Your full legal name/).fill(name);
    await phone.getByTestId('signingButton').click();
    await expect(phone.getByTestId('signingDone')).toBeVisible();
    await second.close();

    await expect(page.getByTestId('stepAgreementMark').first()).toContainText('Done', { timeout: 10_000 });
    await expect(page.getByTestId('signingCodePanelStatus')).toContainText('signed the');
    expect(await page.evaluate(() => window.mhNotReloaded === true), 'the page was not loaded again').toBe(true);
});

test('Email the link to an address typed says where it went', async ({ page, request }) => {
    const name = ownWord('Emailed');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: `/portal/onboarding/${person.publicId}` });
    await openPage(page, `/portal/onboarding/${person.publicId}`);
    const more = page.getByTestId('stepAgreementMore').first();
    test.skip((await more.count()) === 0, 'The fixture\'s person owes no agreement.');

    await more.locator('summary').click();
    await page.getByTestId('stepAgreementMore1').first().click();
    const modal = page.getByTestId('modalDialog');
    const form = modal.getByTestId('emailLinkForm');
    await expect(form).toBeVisible();
    await form.getByLabel(/email address/i).fill(`${name.toLowerCase()}@example.org`);
    await form.getByRole('button', { name: 'Send' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notices')).toContainText('Link sent.');
    await expect(page.getByTestId('stepAgreementLine').first()).toContainText('Link sent to another address');
});

test('Grant waits on the ID check, then grants behind confirm it is you', async ({ page, request }) => {
    const name = ownWord('Granted');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: `/portal/onboarding/${person.publicId}` });
    await openPage(page, `/portal/onboarding/${person.publicId}`);
    const grant = page.getByTestId('stepOrientationAction');
    test.skip((await grant.count()) === 0, 'No certification is required to enter on this install.');
    await expect(grant).toBeDisabled();
    await expect(grant).toHaveAttribute('title', /^Still needed: /);

    await page.getByTestId('stepIdentityAction').click();
    const modal = page.getByTestId('modalDialog');
    const check = modal.getByTestId('identityCheckForm');
    await check.getByLabel('Document type').selectOption('drivingLicense');
    await check.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('stepOrientationAction')).toBeEnabled();

    await page.getByTestId('stepOrientationAction').click();
    const confirm = modal.getByTestId('grantOrientationForm');
    await expect(confirm).toBeVisible();
    await expect(confirm.getByTestId('grantOrientationNote')).toHaveValue('Onboarded after the tour.');
    await confirm.getByRole('button', { name: 'Grant' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices')).toContainText('granted.');
    await expect(page.getByTestId('stepOrientationMark')).toContainText('Done');
    await checkNoSidewaysScroll(page);
});
