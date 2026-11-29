// A certification's page, which is its form (docs/design.md CERT-1, CERT-2, PRM-7, D317), driven as a system
// admin does: a field changed and saved across the dialog that confirms it is you; the dialog canceled, the
// page coming back with what was typed; what it carries changed, Save leading to the review, Go back without
// saving keeping what was typed, and the review's Save; a press on an attached record (Grant) over typed
// changes leaving the form as typed, since it redraws the holders alone; and New certification on a page with
// Create.
//
// It stands on the fixture `certificationPermissions`, whose `orientationCourse` makes a course with its
// instructor certification carrying nothing, granted by hand.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

test('a field saved across the dialog, the dialog canceled, the review and its Go back', async ({ page, request }) => {
    const made = await runFixture(request, 'certificationPermissions', 'orientationCourse', { stem: ownWord('Page') });
    const path = `/admin/certifications/${made.instructorCertification.publicId}`;
    const admin = await signInAsAdmin(page, request, { path });
    const head = page.getByTestId('recordHead');
    const description = page.getByLabel('Description');

    await checkAccessibility(page);
    await expect(head.getByTestId('save')).toBeDisabled();
    await description.fill('Typed once.');
    await head.getByTestId('save').click();
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await page.getByTestId('confirmDialog').getByRole('button', { name: 'Cancel' }).click();
    await expect(description).toHaveValue('Typed once.');
    await head.getByTestId('save').click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('done')).toContainText('saved.');
    await expect(description).toHaveValue('Typed once.');

    const gives = page.getByTestId('sectionGives');
    await gives.getByRole('group', { name: 'Members', exact: true }).getByLabel('View', { exact: true }).check();
    await head.getByTestId('save').click();
    await expect(page.getByTestId('certificationPermissionsPreview')).toContainText(/hold this now/);
    await checkAccessibility(page);
    await page.getByTestId('reviewBack').click();
    await expect(page.getByTestId('sectionGives').getByRole('group', { name: 'Members', exact: true }).getByLabel('View', { exact: true })).toBeChecked();
    await head.getByTestId('save').click();
    await page.getByTestId('reviewSave').click();
    await expect(page.getByTestId('certificationPermissions')).toContainText('Members');
});

test('a press on an attached record over typed changes leaves the form as typed, and a new certification is made on a page', async ({ page, request }) => {
    const made = await runFixture(request, 'certificationPermissions', 'orientationCourse', { stem: ownWord('Grant') });
    await signInAsAdmin(page, request, { path: `/admin/certifications/${made.instructorCertification.publicId}` });

    await page.getByLabel('Description').fill('Not saved yet.');
    await page.getByTestId('grantCertification').click();
    await expect(page.getByTestId('modalDialog')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByLabel('Description')).toHaveValue('Not saved yet.');
    await expect(page.getByTestId('recordHead').getByTestId('save')).toBeEnabled();
    await page.getByTestId('recordHead').getByTestId('discard').click();
    await expect(page.getByLabel('Description')).not.toHaveValue('Not saved yet.');

    await page.goto('/admin/certifications/new');
    const head = page.getByTestId('recordHead');
    await expect(head.getByTestId('save')).toHaveText('Create');
    await expect(head.getByTestId('more')).toHaveCount(0);
    await page.getByLabel('Name', { exact: true }).fill(ownWord('Bandsaw'));
    await head.getByTestId('save').click();
    await expect(page).toHaveURL(/\/admin\/certifications\/[A-Za-z0-9]+$/);
    await checkAccessibility(page);
});
