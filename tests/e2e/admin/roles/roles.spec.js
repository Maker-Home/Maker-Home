// The admin screens for roles, driven as an admin does (docs/design.md PRM-3, PRM-7, PRM-8, PRM-9, R132):
// making a role in a modal over the roles through a reauthentication, which closes the modal so the one dialog
// takes over, and finding it in the list, whose table scrolls in its own box; changing a held role from
// the step that shows the change and its holders; giving it to a person in a modal over their roles, limited
// to a course, and changing what it is limited to, at a phone's width;
// ending the holding and retiring the role from an "are you sure" box; the age bands page; the report's
// cards of keys and webhooks; saving who has a shell, read back through the setting; and the roles not
// offered to a member who holds none.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { answerReauthentication, menuOffers, openAdminPage, signInAsAdmin, signInAsMember } from '../adminSession.js';

/**
 * Choose one area's level among the role form's plain choices.
 *
 * @param {import('@playwright/test').Locator | import('@playwright/test').Page} within Where the form is.
 * @param {string} area The area's heading, as the form shows it.
 * @param {string} level The level's word, as the form shows it.
 */
async function chooseLevel(within, area, level) {
    await within.getByRole('group', { name: area, exact: true }).getByLabel(level, { exact: true }).check();
}

test('an admin makes a role in a modal through a reauthentication and sees it listed with its levels', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const name = `Helpers ${Date.now()}`;
    const modal = page.getByTestId('modalDialog');

    await page.getByTestId('newRole').click();
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/roles$/);
    await checkAccessibility(page);
    await modal.getByLabel('Name', { exact: true }).fill(name);
    await chooseLevel(modal, 'Members', 'View');
    await chooseLevel(modal, 'Events', 'Edit');
    await modal.getByRole('button', { name: 'Create the role' }).click();
    await expect(modal).toBeHidden();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The role was created.');
    await expect(page.getByLabel('Name', { exact: true })).toHaveValue(name);
    await openAdminPage(page, '/admin/roles');
    await expect(page.getByTestId('roles').getByRole('row', { name: new RegExp(name) })).toContainText('View');
});

test('the form that makes a role is also a page of its own, which Cancel leaves for the roles', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/roles' });

    await openAdminPage(page, '/admin/roles/new');
    await expect(page.getByRole('heading', { level: 1, name: 'New role' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Create the role' })).toBeVisible();
    await page.getByRole('link', { name: 'Cancel' }).click();
    await expect(page).toHaveURL(/\/admin\/roles$/);
});

test('an admin gives a role and sees it in the report', async ({ page, request }) => {
    const role = await runFixture(request, 'securityScreens', 'role');
    const person = await runFixture(request, 'person', 'person');
    // Signing in lands on the person's roles; the page is checked once, as it stands with the role held.
    const admin = await signInAsAdmin(page, request, { path: `/admin/roles/people/${person.publicId}` });
    const modal = page.getByTestId('modalDialog');
    await page.getByTestId('giveRole').click();
    await expect(modal).toBeVisible();
    await checkAccessibility(page);
    await modal.getByTestId('giveRoleForm').getByLabel('Role').selectOption(role.publicId);
    await modal.getByRole('button', { name: 'Give the role' }).click();
    await expect(modal).toBeHidden();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The role was given.');
    await openAdminPage(page, `/admin/roles/people/${person.publicId}`);
    await expect(page.getByTestId('rolesHeld').getByRole('link').first()).toBeVisible();

    await openAdminPage(page, '/admin/roles/holdings');
    await expect(page.getByTestId('holdings')).toContainText('Never');
});

/**
 * The value of the first choice of one group of Limited to.
 *
 * @param {import('@playwright/test').Locator} form The form that draws Limited to.
 * @param {string} group The group's label: Areas, Courses or Mailing lists.
 * @returns {Promise<string>} The choice's value.
 */
async function firstLimitIn(form, group) {
    const value = await form.getByTestId('roleLimit').locator(`optgroup[label="${group}"] option:not([disabled])`).first().getAttribute('value');
    expect(value).toBeTruthy();
    return value;
}

test('at a phone\'s width an admin gives a role limited to a course, then changes it to an area', async ({ page, request }) => {
    test.slow();
    const person = await runFixture(request, 'person', 'person');
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    await page.setViewportSize({ width: NARROWEST, height: 740 });
    const modal = page.getByTestId('modalDialog');
    const name = `Bench helpers ${Date.now()}`;

    await page.getByTestId('newRole').click();
    await modal.getByLabel('Name', { exact: true }).fill(name);
    await chooseLevel(modal, 'Certifications', 'View');
    await modal.getByRole('button', { name: 'Create the role' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The role was created.');

    await openAdminPage(page, `/admin/roles/people/${person.publicId}`);
    await page.getByTestId('giveRole').click();
    const give = modal.getByTestId('giveRoleForm');
    await give.getByLabel('Role').selectOption({ label: name });
    await give.getByTestId('roleLimit').selectOption(await firstLimitIn(give, 'Courses'));
    await checkNoSidewaysScroll(page);
    await modal.getByRole('button', { name: 'Give the role' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The role was given.');
    const held = page.getByTestId('rolesHeld').locator('.list-group-item').filter({ hasText: name });
    await expect(held.getByTestId('holdingLimit')).toContainText('Limited to the course');
    await checkNoSidewaysScroll(page);

    await held.getByTestId('changeGivenRole').click();
    await expect(modal).toBeVisible();
    await checkAccessibility(page);
    const change = modal.getByTestId('changeGivenRoleForm');
    await change.getByTestId('roleLimit').selectOption(await firstLimitIn(change, 'Areas'));
    await modal.getByRole('button', { name: 'Save', exact: true }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The role was saved.');
    await expect(page.getByTestId('rolesHeld').locator('.list-group-item').filter({ hasText: name }).getByTestId('holdingLimit')).toContainText('Limited to the area');
});

test('an admin ends a role someone holds', async ({ page, request }) => {
    const held = await runFixture(request, 'securityScreens', 'heldRole');
    const admin = await signInAsAdmin(page, request, { path: `/admin/roles/people/${held.person.publicId}` });

    await page.getByTestId('rolesHeld').locator('summary', { hasText: 'End it' }).click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'End the role' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The role was ended.');
    await expect(page.getByTestId('rolesHeld')).toContainText('No roles.');
});

test('a role someone holds is not retired, and the API says why', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const held = await runFixture(request, 'securityScreens', 'heldRole');

    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('retireRole').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Delete', exact: true }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', 'roleStillHeld');
    await expect(page.getByTestId('roleHolders')).toBeVisible();
});

test('changing a role first shows the change beside the role as stored and who holds it, and saves through a reauthentication', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const held = await runFixture(request, 'securityScreens', 'heldRole');

    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    const holder = (await page.getByTestId('roleHolders').getByRole('link').first().textContent()).trim();
    await chooseLevel(page.getByTestId('roleForm'), 'Members', 'Edit');
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByRole('heading', { level: 1 })).toContainText('Save');
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
    const changed = page.getByTestId('roleChange').getByTestId('changedLevel');
    await expect(changed).toHaveCount(1);
    await expect(changed).toContainText('Members');
    await expect(changed).toContainText('View');
    await expect(changed).toContainText('Edit');
    await expect(page.getByTestId('roleChangeReaches').getByRole('listitem')).toHaveText([holder]);
    await page.getByTestId('roleChangeSend').getByRole('button', { name: 'Save' }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(/saved\.$/);
    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    await expect(page.getByRole('group', { name: 'Members', exact: true }).getByLabel('Edit', { exact: true })).toBeChecked();
});

test('going back from the review of a change brings back what was typed and saves nothing', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/roles' });
    const held = await runFixture(request, 'securityScreens', 'heldRole');

    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    await chooseLevel(page.getByTestId('roleForm'), 'Events', 'Manage');
    await page.getByTestId('recordHead').getByTestId('save').click();
    await page.getByTestId('reviewBack').click();

    await expect(page.getByRole('group', { name: 'Events', exact: true }).getByLabel('Manage', { exact: true })).toBeChecked();
    await openAdminPage(page, `/admin/roles/${held.role.publicId}`);
    await expect(page.getByRole('group', { name: 'Events', exact: true }).getByLabel('None', { exact: true })).toBeChecked();
});

test('the age bands page lists the bands and the permissions a relationship under 18 gives', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/roles' });

    await openAdminPage(page, '/admin/roles/ageBands');

    await expect(page.getByTestId('ageBands').locator('.list-group-item').first()).toBeVisible();
    await expect(page.getByTestId('ageBands')).not.toContainText('The age groups could not be read.');
    await expect(page.getByTestId('permissionsByAge').getByRole('row').nth(1)).toBeVisible();
    await expect(page.getByRole('link', { name: 'Change the age groups in Settings' })).toBeVisible();
});

test('the report shows the cards of keys and webhooks, and a key whose maker lost the role is listed as outlived', async ({ page, request }) => {
    test.slow();
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await expect(page.getByTestId('keyState')).toHaveText('Active');
    const keyName = (await page.getByRole('heading', { level: 1 }).textContent()).trim();
    const makerHref = await page.getByTestId('keyMaker').getByRole('link').getAttribute('href');
    const makerId = makerHref.split('/').pop();

    await openAdminPage(page, `/admin/roles/people/${makerId}`);
    await page.getByTestId('rolesHeld').locator('summary', { hasText: 'End it' }).first().click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'End the role' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The role was ended.');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await expect(page.getByTestId('keyState')).toHaveText('Has no permissions now');
    await expect(page.getByTestId('keyOutlivesMaker')).toBeVisible();
    await expect(page.getByTestId('keyPermissionsHeld')).toHaveText('Nothing');
    await openAdminPage(page, '/admin/roles/holdings');
    await expect(page.getByTestId('keysReadingPersonalData')).toBeVisible();
    await expect(page.getByTestId('subscriptionsCarryingPersonalData')).toBeVisible();
    await expect(page.getByTestId('keysOutlivingMaker').getByRole('row').filter({ hasText: keyName })).toContainText('Has no permissions now');
});

test('an admin ticks who has a shell, saves through a reauthentication, and the setting holds it', async ({ page, request }) => {
    test.slow();
    const admin = await signInAsAdmin(page, request, { path: '/admin/roles' });

    await openAdminPage(page, '/admin/roles/holdings');
    const card = page.getByTestId('shellAccess');
    await card.getByRole('checkbox', { name: admin.name, exact: true }).check();
    await card.getByRole('button', { name: 'Save' }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The list of who has access to the server was saved.');
    await expect(page.getByTestId('shellAccess').getByRole('checkbox', { name: admin.name, exact: true })).toBeChecked();
    await openAdminPage(page, '/admin/settings/shellAccessPersonIds');
    await expect(page.getByTestId('settingNow')).toContainText(admin.person.publicId);

    await openAdminPage(page, '/admin/roles/holdings');
    await page.getByTestId('shellAccess').getByRole('checkbox', { name: admin.name, exact: true }).uncheck();
    await page.getByTestId('shellAccess').getByRole('button', { name: 'Save' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The list of who has access to the server was saved.');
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
