// The admin screens for roles, driven as an admin does (docs/design.md PRM-3, PRM-7, PRM-8, PRM-9, R132):
// making a role through a fresh proof, finding it in the list, changing a held role from the step that
// shows the change and its holders, giving it to a person, ending the holding and retiring the role; the
// age bands page; the report's cards of keys and webhooks; saving who has a shell, read back through the
// setting; and the roles not offered to a member who holds none.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { giveFreshProof, menuOffers, openAdminPage, signInAsAdmin, signInAsMember } from '../adminSession.js';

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

test('an admin gives a role and sees it in the report', async ({ page, request }) => {
    const role = await runFixture(request, 'securityScreens', 'role');
    const person = await runFixture(request, 'person', 'person');
    // Signing in lands on the person's roles; the page is checked once, as it stands with the role held.
    const admin = await signInAsAdmin(page, request, { path: `/admin/roles/people/${person.publicId}` });
    await page.getByTestId('giveRoleForm').getByLabel('Role').selectOption(role.publicId);
    await page.getByRole('button', { name: 'Give the role' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The role was given.');
    await openAdminPage(page, `/admin/roles/people/${person.publicId}`);
    await expect(page.getByTestId('rolesHeld').getByRole('link').first()).toBeVisible();

    await openAdminPage(page, '/admin/roles/holdings');
    await expect(page.getByTestId('holdings')).toContainText('Never');
});

test('an admin ends a role someone holds', async ({ page, request }) => {
    const held = await runFixture(request, 'securityScreens', 'heldRole');
    const admin = await signInAsAdmin(page, request, { path: `/admin/roles/people/${held.person.publicId}` });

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

test('changing a role first shows the change beside the role as stored and who holds it, and saves through a fresh proof', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const held = await runFixture(request, 'securityScreens', 'heldRole');

    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    const holder = (await page.getByTestId('roleHolders').getByRole('link').first().textContent()).trim();
    await page.getByLabel('Members', { exact: true }).selectOption('work');
    await page.getByTestId('roleForm').getByRole('button', { name: 'Review the change' }).click();

    await expect(page.getByRole('heading', { level: 1 })).toContainText('Save');
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
    const changed = page.getByTestId('roleChange').getByTestId('changedLevel');
    await expect(changed).toHaveCount(1);
    await expect(changed).toContainText('Members');
    await expect(changed).toContainText('View');
    await expect(changed).toContainText('Work');
    await expect(page.getByTestId('roleChangeReaches').getByRole('listitem')).toHaveText([holder]);
    await page.getByTestId('roleChangeSend').getByRole('button', { name: 'Save the role' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toHaveText('The role was changed.');
    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    await expect(page.getByLabel('Members', { exact: true })).toHaveValue('work');
});

test('going back from the review of a change saves nothing', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/roles' });
    const held = await runFixture(request, 'securityScreens', 'heldRole');

    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    await page.getByLabel('Events', { exact: true }).selectOption('manage');
    await page.getByTestId('roleForm').getByRole('button', { name: 'Review the change' }).click();
    await page.getByRole('link', { name: 'Go back to the role, saving nothing' }).click();

    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    await expect(page.getByLabel('Events', { exact: true })).toHaveValue('none');
});

test('the age bands page lists the bands and the permissions a relationship under 18 gives', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/roles' });

    await openAdminPage(page, '/admin/roles/ageBands');

    await expect(page.getByTestId('ageBands').locator('.list-group-item').first()).toBeVisible();
    await expect(page.getByTestId('ageBands')).not.toContainText('The setting holds no bands');
    await expect(page.getByTestId('permissionsByAge').getByRole('row').nth(1)).toBeVisible();
    await expect(page.getByRole('link', { name: 'Change the bands in Settings' })).toBeVisible();
});

test('the report shows the cards of keys and webhooks, and a key whose maker lost the role is listed as outlived', async ({ page, request }) => {
    test.slow();
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await expect(page.getByTestId('keyState')).toHaveText('Working');
    const keyName = (await page.getByRole('heading', { level: 1 }).textContent()).trim();
    const makerHref = await page.getByTestId('keyMaker').getByRole('link').getAttribute('href');
    const makerId = makerHref.split('/').pop();

    await openAdminPage(page, `/admin/roles/people/${makerId}`);
    await page.getByTestId('rolesHeld').getByRole('button', { name: 'End it' }).first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'End the role' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The role was ended.');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await expect(page.getByTestId('keyState')).toHaveText('Holds nothing now');
    await expect(page.getByTestId('keyOutlivesMaker')).toBeVisible();
    await expect(page.getByTestId('keyPermissionsHeld')).toHaveText('Nothing');
    await openAdminPage(page, '/admin/roles/holdings');
    await expect(page.getByTestId('keysReadingPersonalData')).toBeVisible();
    await expect(page.getByTestId('subscriptionsCarryingPersonalData')).toBeVisible();
    await expect(page.getByTestId('keysOutlivingMaker').getByRole('row').filter({ hasText: keyName })).toContainText('Holds nothing now');
});

test('an admin ticks who has a shell, saves through a fresh proof, and the setting holds it', async ({ page, request }) => {
    test.slow();
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });

    await openAdminPage(page, '/admin/roles/holdings');
    const card = page.getByTestId('shellAccess');
    await card.getByRole('checkbox', { name: admin.name, exact: true }).check();
    await card.getByRole('button', { name: 'Save who has a shell' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toHaveText('The list of who has a shell was saved.');
    await expect(page.getByTestId('shellAccess').getByRole('checkbox', { name: admin.name, exact: true })).toBeChecked();
    await openAdminPage(page, '/admin/settings/shellAccessPersonIds');
    await expect(page.getByTestId('settingNow')).toContainText(admin.person.publicId);

    await openAdminPage(page, '/admin/roles/holdings');
    await page.getByTestId('shellAccess').getByRole('checkbox', { name: admin.name, exact: true }).uncheck();
    await page.getByTestId('shellAccess').getByRole('button', { name: 'Save who has a shell' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The list of who has a shell was saved.');
    await openAdminPage(page, '/admin/settings/shellAccessPersonIds');
    await expect(page.getByTestId('settingNow')).not.toContainText(admin.person.publicId);
});

test('the catalogue and who holds each permission are shown', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/roles' });

    await openAdminPage(page, '/admin/roles/permissions');
    await page.getByTestId('permissions').getByRole('row', { name: /system\.globalAdmin/ }).getByRole('link', { name: 'Who holds it' }).click();

    await expect(page.getByTestId('permissionHolders').getByRole('link').first()).toBeVisible();
});

test('a member who holds no role is not offered the roles, and the page shows the API\'s refusal', async ({ page, request }) => {
    await signInAsMember(page, request);

    expect(await menuOffers(page, 'Roles')).toBe(0);
    await expect(page.getByTestId('areaSwitch')).toHaveCount(0);
    expectErrorStatus(page, '/admin/roles', 403);
    const response = await page.goto('/admin/roles');
    expect(response.status()).toBe(403);
    await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', /permissionMissing|secondFactorNeeded/);
});
