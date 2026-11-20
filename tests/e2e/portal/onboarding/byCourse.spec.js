// Onboarding by course on a phone (docs/design.md MEM-22, MEM-13, EVT-1, POR-12): the sample guide, an
// instructor of the sample orientation who holds no role, opens Onboarding and finds a sample new member
// in Waiting under the course. On the person's page they record the ID check, use the photo the member
// gave as the private photo, confirm the date of birth and the emergency contact, each drawn in place,
// and grant the orientation, after which they are taken back to Waiting, which no longer lists the
// member. The fixture `onboardingSample.guide` loads the sample orientation and answers the guide's
// sign-in address and a sample new member waiting, by their id and name.

import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { signIn } from '../../admin/adminSession.js';

test.use({ viewport: { width: NARROWEST, height: 740 } });

test('the sample guide onboards a sample new member by the course and is taken back to Waiting without them', async ({ page, request }) => {
    const { guide, newMember } = await runFixture(request, 'onboardingSample', 'guide');
    await signIn(page, guide, '/portal/onboarding');

    await openPage(page, '/portal/onboarding');
    const waiting = page.getByTestId('onboardingWaitingCard');
    const row = waiting.getByTestId('onboardingPerson').filter({ has: page.getByTestId('personName').getByText(newMember.name, { exact: true }) });
    await expect(row).toHaveCount(1);
    await checkNoSidewaysScroll(page);
    await row.getByTestId('personOpen').click();
    await expect(page).toHaveURL(new RegExp(`/portal/onboarding/${newMember.publicId}\\?course=`));
    await expect(page.getByTestId('stepAgreements')).toHaveCount(0);

    const modal = page.getByTestId('modalDialog');
    await page.getByTestId('stepIdentityAction').click();
    const check = modal.getByTestId('identityCheckForm');
    await check.getByLabel('Document type').selectOption('drivingLicense');
    await check.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notices')).toContainText('ID check recorded.');

    await page.getByTestId('stepPhotoUse').getByRole('button', { name: 'Use this photo' }).click();
    await expect(page.getByTestId('notices')).toContainText('Photo saved.');
    await expect(page.getByTestId('stepPhotoLine')).toHaveText(/^Photo taken /);

    for (const step of ['stepDateOfBirth', 'stepEmergencyContact']) {
        await page.getByTestId(`${step}Confirm`).getByRole('button', { name: 'Confirm' }).click();
        await expect(page.getByTestId('notices')).toContainText('Confirmed.');
        await expect(page.getByTestId(`${step}Mark`)).toContainText('Done');
    }
    await checkNoSidewaysScroll(page);

    await page.getByTestId('stepOrientationAction').click();
    const grant = modal.getByTestId('grantForm');
    await expect(grant).toBeVisible();
    await grant.getByRole('button', { name: 'Grant' }).click();
    await expect(page).toHaveURL(/\/portal\/onboarding$/);
    await expect(page.getByTestId('notices')).toContainText(`${newMember.name} is granted`);
    await expect(page.getByTestId('onboardingWaitingCard').getByTestId('personName').getByText(newMember.name, { exact: true })).toHaveCount(0);
});
