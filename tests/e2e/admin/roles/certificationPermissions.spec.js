// A certification that carries permissions, driven as admins do (docs/design.md PRM-3, PRM-5, PRM-7,
// CERT-2, CERT-4, CERT-11, MEM-22): a system admin opens the orientation course's instructor certification,
// ticks the onboarding steps' permissions within its course in the modal, reads what its holders would gain
// in the step before saving, saves through a reauthentication and sees the card What this certification
// gives redrawn in place; an admin who holds those permissions by a role adds a guide as an instructor of
// the course; the guide opens onboarding by Orientation on their home and onboards a person waiting, on the
// spot, with no class; and once the guide's holding is revoked, onboarding's Search is drawn disabled for
// them with the kit's words. Each page passes the
// accessibility check.
//
// It stands on the fixture `certificationPermissions`, whose methods make the orientation course with its
// instructor certification carrying nothing yet (`orientationCourse`), an admin who holds the onboarding
// steps' permissions by a role (`roleHolder`), a member to become a guide (`guide`) and a person waiting
// to be onboarded (`waiting`).

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, openAdminPage, ownWord, signIn, signInAsAdmin } from '../adminSession.js';

/**
 * Choose one area's level among the form's plain choices.
 *
 * @param {import('@playwright/test').Locator} within Where the form is.
 * @param {string} area The area's heading, as the form shows it.
 * @param {string} level The level's word, as the form shows it.
 */
async function chooseLevel(within, area, level) {
    await within.getByRole('group', { name: area, exact: true }).getByLabel(level, { exact: true }).check();
}

test('a system admin sets what the instructor certification carries, a role holder adds a guide, the guide onboards on the spot, and a revoke disables onboarding', async ({ page, request, browser }) => {
    const made = await runFixture(request, 'certificationPermissions', 'orientationCourse', { stem: ownWord('Orientation') });
    const certificationId = made.instructorCertification.publicId;
    const admin = await signInAsAdmin(page, request, { path: `/admin/certifications/${certificationId}` });
    const modal = page.getByTestId('modalDialog');
    const card = page.getByTestId('certificationGives');

    await expect(card).toContainText('Permissions: none.');
    await card.getByTestId('editCertificationPermissions').click();
    await expect(modal).toBeVisible();
    await checkAccessibility(page);
    await chooseLevel(modal, 'Members', 'View');
    await chooseLevel(modal, 'Certifications', 'Edit');
    await modal.getByRole('group', { name: 'Within', exact: true }).getByLabel('Its course', { exact: true }).check();
    await modal.getByRole('button', { name: 'Review the change' }).click();
    await expect(modal.getByTestId('certificationPermissionsPreview')).toContainText(/hold this now/);
    await expect(modal.getByTestId('certificationPermissionsAfter')).toHaveText(/^Permissions: Members: View, Certifications: Edit.*, within its course\.$/);
    await modal.getByRole('button', { name: 'Save permissions' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('certificationGives')).toContainText('within its course');
    await expect(page.getByTestId('certificationGives')).toContainText('Who may grant it: people who hold these permissions by a role.');

    const holder = await runFixture(request, 'certificationPermissions', 'roleHolder');
    const guide = await runFixture(request, 'certificationPermissions', 'guide', { name: ownWord('Guide') });
    const holderContext = await browser.newContext();
    const holderPage = await holderContext.newPage();
    await signIn(holderPage, holder, `/admin/courses/${made.course.publicId}`);
    await holderPage.getByTestId('findCourseInstructor').click();
    await holderPage.getByLabel('Name').fill(guide.name);
    await holderPage.getByRole('button', { name: 'Find' }).click();
    await holderPage.getByRole('button', { name: 'Add' }).first().click();
    await expect(holderPage.getByTestId('notices').getByTestId('notice')).toContainText('is an instructor of this course.');

    const waiting = await runFixture(request, 'certificationPermissions', 'waiting', { name: ownWord('Waiting') });
    const guideContext = await browser.newContext();
    const guidePage = await guideContext.newPage();
    await signIn(guidePage, guide, '/portal');
    await guidePage.getByTestId('utilitiesOrientation').click();
    await expect(guidePage).toHaveURL(/\/portal\/onboarding$/);
    await guidePage.getByLabel('Type a name').fill(waiting.name);
    await guidePage.getByTestId('onboardingSearch').click();
    await guidePage.getByTestId('onboardingPerson').first().getByTestId('personOpen').click();
    await expect(guidePage.getByTestId('stepPhotoAction')).toBeEnabled();
    await checkAccessibility(guidePage);

    await openAdminPage(page, `/admin/people/${guide.person.publicId}/access`);
    await page.getByTestId('revokeCertification').first().click();
    await modal.getByLabel('Reason').fill('No longer teaching the orientation.');
    await modal.getByRole('button', { name: 'Revoke it' }).click();
    await guidePage.goto('/portal/onboarding');
    const onboarding = guidePage.getByTestId('onboardingSearch');
    await expect(onboarding).toBeDisabled();
    await expect(onboarding).toHaveAttribute('title', /permission/);

    await holderContext.close();
    await guideContext.close();
});
