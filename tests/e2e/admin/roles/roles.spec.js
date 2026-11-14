// The admin screens for roles, driven as an admin does (docs/design.md PRM-3, PRM-7, PRM-8): making a
// role through a fresh proof, finding it in the list, changing a held role once its holders are shown,
// giving it to a person, ending the holding and retiring the role; and the roles not offered to a
// member who holds none.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { giveFreshProof, openAdminPage, signInAsAdmin, signInAsMember } from '../adminSession.js';

test('an admin makes a role through a fresh proof and sees it listed with its levels', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const name = `Helpers ${Date.now()}`;

    await openAdminPage(page, '/admin/roles/new');
    await page.getByLabel('Name', { exact: true }).fill(name);
    await page.getByLabel('Members', { exact: true }).selectOption('view');
    await page.getByLabel('Events', { exact: true }).selectOption('work');
    await page.getByRole('button', { name: 'Make the role' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toHaveText('The role was made.');
    await expect(page.getByLabel('Name', { exact: true })).toHaveValue(name);
    await openAdminPage(page, '/admin/roles');
    await expect(page.getByTestId('roles').getByRole('row', { name: new RegExp(name) })).toContainText('View');
});

test('an admin gives a role, sees it in the report, and ends it', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const role = await runFixture(request, 'securityScreens', 'role');
    const person = await runFixture(request, 'person', 'person');

    await openAdminPage(page, `/admin/roles/people/${person.publicId}`);
    await page.getByTestId('giveRoleForm').getByLabel('Role').selectOption(role.publicId);
    await page.getByRole('button', { name: 'Give the role' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The role was given.');
    await expect(page.getByTestId('rolesHeld').getByRole('link').first()).toBeVisible();

    await openAdminPage(page, '/admin/roles/holdings');
    await expect(page.getByTestId('holdings')).toContainText('Never');

    await openAdminPage(page, `/admin/roles/people/${person.publicId}`);
    await page.getByRole('button', { name: 'End it' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'End the role' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The role was ended.');
    await expect(page.getByTestId('rolesHeld')).toContainText('No roles.');
});

test('a role someone holds is not retired, and the API says why', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const held = await runFixture(request, 'securityScreens', 'heldRole');

    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    await page.getByRole('button', { name: 'Retire the role' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Retire' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', 'roleStillHeld');
    await expect(page.getByTestId('roleHolders')).toBeVisible();
});

test('changing a role shows who holds it before it is saved, and saves through a fresh proof', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const held = await runFixture(request, 'securityScreens', 'heldRole');

    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    const holder = (await page.getByTestId('roleHolders').getByRole('link').first().textContent()).trim();
    await page.getByLabel('Members', { exact: true }).selectOption('view');
    await page.getByTestId('roleForm').getByRole('button', { name: 'Save the role' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByTestId('roleChangeReaches').getByRole('listitem')).toHaveText([holder]);
    await dialog.getByRole('button', { name: 'Save the role' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toHaveText('The role was changed.');
    await expect(page.getByLabel('Members', { exact: true })).toHaveValue('view');
});

test('the catalogue and who holds each permission are shown', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/roles' });

    await openAdminPage(page, '/admin/roles/permissions');
    await page.getByTestId('permissions').getByRole('row', { name: /system\.globalAdmin/ }).getByRole('link', { name: 'Who holds it' }).click();

    await expect(page.getByTestId('permissionHolders').getByRole('link').first()).toBeVisible();
});

test('a member who holds no role is not offered the roles, and the page shows the API\'s refusal', async ({ page, request }) => {
    await signInAsMember(page, request);

    await expect(page.getByTestId('adminNavigation').getByRole('link', { name: 'Roles' })).toHaveCount(0);
    expectErrorStatus(page, '/admin/roles', 403);
    const response = await page.goto('/admin/roles');
    expect(response.status()).toBe(403);
    await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', /permissionMissing|secondFactorNeeded/);
});
