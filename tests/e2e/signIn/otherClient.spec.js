// Signing in as a client that is not first-party, the whole redirect (docs/design.md API-8, API-13, API-14,
// SEC-19, SEC-21): the spec plays that client. It builds the address for /oauth/authorize with PKCE, the
// browser signs in on the server's own sign-in pages, arrives back at the client's return address with a
// code and the state it was sent with, and the client exchanges the code at the token address with its own
// secret and reads the token it got. The reference frontend no longer signs people in this way; every
// other client still does. The client's return address is the stage's client return page, on a third
// name of the loopback on the server's port (helpers/stage.js), which answers a plain page: the return
// crosses origins, as a return to a real client does, so the pages' form-action must name the client's
// origin for the browser to follow it, and no request leaves the stage.

import { createHash, randomBytes } from 'node:crypto';
import { runFixture } from '../helpers/fixtures.js';
import { siblingAddress } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';
import { checkSignInPage, expectOneCookie, serverAddress } from './signInPages.js';

/** A password long enough for any account. */
const PASSWORD = 'a sample password long enough';

/**
 * A value of URL-safe base64 with no padding, as PKCE writes one.
 *
 * @param {Buffer} bytes The bytes.
 * @returns {string} The value.
 */
function base64Url(bytes) {
    return bytes.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

test('a client that is not first-party sends the browser to the server\'s pages and exchanges the code it is given with its own secret', async ({ page, context, request }) => {
    const returnAddress = siblingAddress(`/stage/clientReturns/otherClient${Date.now()}`);
    const client = await runFixture(request, 'frontend', 'otherClient', { returnAddress });
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    const verifier = base64Url(randomBytes(48));
    const state = base64Url(randomBytes(24));
    const authorize = new URL(serverAddress('/oauth/authorize'));
    authorize.search = new URLSearchParams({
        response_type: 'code',
        client_id: client.client.publicId,
        redirect_uri: returnAddress,
        code_challenge: base64Url(createHash('sha256').update(verifier).digest()),
        code_challenge_method: 'S256',
        state,
        scope: 'everything',
    }).toString();

    await page.goto(authorize.href);
    await expect(page).toHaveURL(new RegExp(`^${serverAddress('/signIn').replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`));
    await checkSignInPage(page, null);
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(made.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();

    await expect(page).toHaveURL(new RegExp(`^${returnAddress.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\?`));
    await expect(page.getByText('Back at the client.')).toBeVisible();
    const arrived = new URL(page.url()).searchParams;
    expect(arrived.get('state'), 'the state comes back as it was sent').toBe(state);
    const code = arrived.get('code') ?? '';
    expect(code).not.toBe('');
    await expectOneCookie(context);

    const exchanged = await request.post(serverAddress('/oauth/token'), {
        form: {
            grant_type: 'authorization_code',
            client_id: client.client.publicId,
            client_secret: client.secret,
            redirect_uri: returnAddress,
            code,
            code_verifier: verifier,
        },
    });
    expect(exchanged.status(), 'the token address gives the client its token').toBe(200);
    const tokens = await exchanged.json();
    const current = await request.get(serverAddress('/api/v1/tokens/current'), {
        headers: { Authorization: `Bearer ${tokens.access_token}` },
    });
    expect(current.status()).toBe(200);
    expect(await current.json()).toMatchObject({ person: { id: made.person.publicId }, clientId: client.client.publicId });

    const again = await request.post(serverAddress('/oauth/token'), {
        form: {
            grant_type: 'authorization_code',
            client_id: client.client.publicId,
            client_secret: client.secret,
            redirect_uri: returnAddress,
            code,
            code_verifier: verifier,
        },
    });
    expect(again.status(), 'a code is exchanged once').toBe(400);
});
