// The registration panel (<x-feature::events.register>) on the kit's page of the flows, with sample words:
// with script off its sign-in is an ordinary form that comes back to the page, signed in.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { frontendUrl, PASSWORD } from './frontendSignInPages.js';

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the panel is drawn the same and its sign-in comes back to the page', async ({ page, request }) => {
        const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
        await openPage(page, '/components/register');
        const member = page.getByTestId('registerSample').getByTestId('registerSampleMember');

        await member.getByLabel('Email address').fill(made.address);
        await member.getByLabel('Password').fill(PASSWORD);
        await member.getByRole('button', { name: 'Sign in' }).click();

        await expect(page).toHaveURL(frontendUrl('/components/register#registerSample'));
        await expect(page.getByTestId('registerSample').getByRole('button', { name: 'Register and pay $160.00' })).toBeVisible();
    });
});
