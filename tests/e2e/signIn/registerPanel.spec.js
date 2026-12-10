// The registration panel (<x-feature::events.register>) on the kit's page of the flows, with sample words: on a wide screen the
// guest's side and the member's side stand side by side with the line upright between them; at 360
// pixels the guest's side is above the member's, the line lies across, and "I am a member: sign in"
// jumps down to the member's side. The member's side alone is drawn for a member. With script off the
// panel is the same, and its sign-in is an ordinary form that comes back to the page.

import { runFixture } from '../helpers/fixtures.js';
import { NARROWEST, openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { frontendAddress, PASSWORD } from './frontendSignInPages.js';

test('on a wide screen the two sides stand side by side with the line upright between them', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await openPage(page, '/components/register');
    const panel = page.getByTestId('registerSample');
    const guest = await panel.getByTestId('registerSampleNonmember').boundingBox();
    const member = await panel.getByTestId('registerSampleMember').boundingBox();

    expect(guest).not.toBeNull();
    expect(member).not.toBeNull();
    expect(member.x, 'the member\'s side is to the right').toBeGreaterThanOrEqual(guest.x + guest.width);
    expect(Math.abs(member.y - guest.y), 'the two sides start on one line').toBeLessThan(2);
    await expect(panel.getByTestId('registerSampleJump')).toBeHidden();
    const rule = await panel.getByTestId('registerSampleRule').boundingBox();
    expect(rule.height, 'the line stands upright').toBeGreaterThan(rule.width);
    await expect(panel.getByTestId('registerSampleRule').getByText('or', { exact: true })).toBeVisible();
});

test('at 360 pixels the guest\'s side is above the member\'s, and the link jumps down to the member\'s side', async ({ page }) => {
    await page.setViewportSize({ width: NARROWEST, height: 800 });
    await openPage(page, '/components/register');
    const panel = page.getByTestId('registerSample');
    const guest = await panel.getByTestId('registerSampleNonmember').boundingBox();
    const member = await panel.getByTestId('registerSampleMember').boundingBox();

    expect(member.y, 'the member\'s side is under the guest\'s').toBeGreaterThanOrEqual(guest.y + guest.height);
    const rule = await panel.getByTestId('registerSampleRule').boundingBox();
    expect(rule.width, 'the line lies across').toBeGreaterThan(rule.height);
    await expect(panel.getByTestId('registerSampleRule').getByText('or', { exact: true })).toBeVisible();
    const jump = panel.getByTestId('registerSampleJump');
    await expect(jump).toBeVisible();
    await jump.click();
    await expect(page).toHaveURL(frontendAddress('/components/register#registerSampleMember'));
    await expect(panel.getByTestId('registerSampleMember').getByLabel('Email address')).toBeInViewport();
});

test('the member\'s side alone stands by itself, with one button and no sign-in form', async ({ page }) => {
    await openPage(page, '/components/register');
    const alone = page.getByTestId('registerAlone');

    await expect(alone.getByTestId('registerAloneNonmember')).toHaveCount(0);
    await expect(alone.getByTestId('registerAloneJump')).toHaveCount(0);
    await expect(alone.getByRole('button', { name: 'Register and pay $160.00' })).toBeVisible();
    await expect(alone.getByLabel('Password')).toHaveCount(0);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the panel is drawn the same and its sign-in comes back to the page', async ({ page, request }) => {
        const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
        await openPage(page, '/components/register');
        const member = page.getByTestId('registerSample').getByTestId('registerSampleMember');

        await member.getByLabel('Email address').fill(made.address);
        await member.getByLabel('Password').fill(PASSWORD);
        await member.getByRole('button', { name: 'Sign in' }).click();

        await expect(page).toHaveURL(frontendAddress('/components/register#registerSample'));
        await expect(page.getByTestId('registerSample').getByRole('button', { name: 'Register and pay $160.00' })).toBeVisible();
    });
});
