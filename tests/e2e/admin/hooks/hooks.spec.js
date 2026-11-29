// The hooks and webhooks screens, driven as an admin does (docs/design.md ADM-5, INT-8, OPS-13): a
// subscription added in the modal with the reauthentication given and its signing secret shown once, one
// changed on its page, which is its form, with what was not touched kept, one opened and removed from More
// behind its "are you sure", and the two logs opened,
// each under the list's bar, a built-in view opened from Views. Every page passes the shared checks under
// the console watch.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { answerReauthentication, answerReauthenticationToRead, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

/** The setting that names the hosts a call out may reach on a private or loopback address. */
const PRIVATE_HOSTS = 'outboundHttpPrivateHosts';

test.afterEach(async ({ request }) => {
    await runFixture(request, 'setting', 'set', { name: PRIVATE_HOSTS, value: [] });
});

test('adding a subscription asks for a reauthentication and shows its signing secret once', async ({ page, request }) => {
    // A name under .localhost is the machine itself, and nothing listens on port 9, so the address
    // passes the API's check once its host is named as allowed and no delivery leaves the machine.
    const host = `hooks-added-${Date.now().toString(36)}.localhost`;
    await runFixture(request, 'setting', 'set', { name: PRIVATE_HOSTS, value: [host] });
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const address = `https://${host}:9/in`;
    await openPage(page, '/admin/webhooks');
    await page.getByTestId('newSubscription').click();

    await page.getByLabel('URL', { exact: true }).fill(address);
    await page.getByLabel('Person created', { exact: true }).check();
    await page.getByRole('button', { name: 'Add the webhook' }).click();
    await answerReauthentication(page, admin);

    const secret = page.getByTestId('signingSecret');
    await expect(secret).toBeVisible();
    expect((await secret.inputValue()).length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'I have copied it' }).click();
    await expect(page.getByRole('heading', { name: address })).toBeVisible();
    await expect(page.getByTestId('signingSecret')).toHaveCount(0);
});

test('a subscription is removed behind its confirm and leaves the list', async ({ page, request }) => {
    const made = await runFixture(request, 'integrationScreens', 'subscription');
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/webhooks');
    await page.getByRole('link', { name: made.address }).click();

    await page.getByTestId('more').locator('summary').first().click();
    await page.getByTestId('removeSubscription').locator('summary').click();
    const confirm = page.getByTestId('modalDialog');
    await expect(confirm.getByRole('heading', { name: 'Remove this webhook?' })).toBeVisible();
    await expect(confirm).toContainText(made.address);
    await confirm.getByRole('button', { name: 'Remove it' }).click();

    await expect(page.getByTestId('notice')).toContainText('The webhook was removed.');
    await expect(page.getByRole('link', { name: made.address })).toHaveCount(0);
});

test('a subscription changed through the reauthentication keeps what was not touched', async ({ page, request }) => {
    const made = await runFixture(request, 'integrationScreens', 'subscription');
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/webhooks');
    await page.getByRole('link', { name: made.address }).click();
    const subscriptionPage = new URL(page.url()).pathname;

    await page.getByLabel('Membership lapsed', { exact: true }).check();
    await page.getByTestId('save').click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notice')).toHaveText('The webhook was saved.');
    await openPage(page, subscriptionPage);
    await expect(page.getByLabel('Membership lapsed', { exact: true })).toBeChecked();
    await expect(page.getByLabel('Person created', { exact: true })).toBeChecked();
    await expect(page.getByRole('heading', { name: made.address })).toBeVisible();
    await expect(page.getByTestId('signingSecret')).toHaveCount(0);
});

test('the delivery log and the incoming log open after a recent reauthentication', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);

    // Until the reauthentication is given the API refuses the log, and the page answers with that status under the dialog.
    expectErrorStatus(page, '/admin/webhookDeliveries', 403);
    await page.goto('/admin/webhookDeliveries');
    await answerReauthenticationToRead(page, admin);
    await expect(page.getByRole('heading', { name: 'Webhook deliveries' })).toBeVisible();
    await openPage(page, '/admin/webhookDeliveries');
    await page.getByTestId('views').locator('summary').click();
    await page.getByTestId('views').getByRole('link', { name: 'Failed', exact: true }).click();
    await expect(page).toHaveURL(/state=failed/);
    await expect(page.getByTestId('pill-state').locator('summary')).toHaveText('Status: Failed');

    await openPage(page, '/admin/incomingWebhooks');
    await expect(page.getByRole('heading', { name: 'Incoming webhooks' })).toBeVisible();
    await expect(page.getByTestId('pill-pluginId').locator('summary')).toHaveText('Plugin');
});
