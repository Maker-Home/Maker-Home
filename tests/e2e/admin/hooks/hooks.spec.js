// The hooks and webhooks screens, driven as an admin does (docs/design.md ADM-5, INT-8, OPS-13): a
// subscription added with the fresh proof given and its signing secret shown once, one opened and
// removed behind its confirm, and the two logs opened. Every page passes the shared checks under the
// console watch.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, signInAsAdmin } from '../integrationScreens.js';

test('adding a subscription asks for a fresh proof and shows its signing secret once', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const address = `https://hooks-added-${Date.now()}.example.org/in`;
    await openPage(page, '/admin/webhooks/new');

    await page.getByLabel('Address').fill(address);
    await page.getByLabel('person.created').check();
    await page.getByRole('button', { name: 'Add the subscription' }).click();
    await giveFreshProof(page);

    const secret = page.getByTestId('signingSecret');
    await expect(secret).toBeVisible();
    expect((await secret.inputValue()).length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'I have copied it' }).click();
    await expect(page.getByRole('heading', { name: address })).toBeVisible();
    await expect(page.getByTestId('signingSecret')).toHaveCount(0);
});

test('a subscription is removed behind its confirm and leaves the list', async ({ page, request }) => {
    const made = await runFixture(request, 'integrationScreens', 'subscription');
    await signInAsAdmin(page, request);
    await openPage(page, '/admin/webhooks');
    await page.getByRole('link', { name: made.address }).click();

    await page.getByRole('button', { name: 'Remove it' }).click();
    const confirm = page.getByRole('dialog', { name: 'Remove this subscription?' });
    await expect(confirm).toContainText(made.address);
    await confirm.getByRole('button', { name: 'Remove' }).click();

    await expect(page.getByTestId('notice')).toContainText('The subscription was removed.');
    await expect(page.getByRole('link', { name: made.address })).toHaveCount(0);
});

test('the delivery log and the incoming log open after a recent proof', async ({ page, request }) => {
    await signInAsAdmin(page, request);

    await page.goto('/admin/webhookDeliveries');
    await giveFreshProof(page);
    await expect(page.getByRole('heading', { name: 'Webhook deliveries' })).toBeVisible();
    await openPage(page, '/admin/webhookDeliveries');

    await openPage(page, '/admin/incomingWebhooks');
    await expect(page.getByRole('heading', { name: 'Incoming webhooks' })).toBeVisible();
});
