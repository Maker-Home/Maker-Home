// The frontend's passkey script (docs/design.md SEC-18, SEC-59, SEC-70, D199): it talks to the browser's
// passkeys through the WebAuthn API and nothing else.
//
// A form marked data-mh-passkey="create" registers a passkey or security key, one marked
// data-mh-passkey="get" answers a challenge with one, and one marked data-mh-passkey="signIn" signs a
// person in with a passkey alone. The form's data-mh-passkey-options attribute holds the options the
// server made, in WebAuthn's JSON form with every binary value in base64url. When the form is sent, the
// script asks the browser for the credential, writes it into the form's hidden field named answer as the
// JSON the server's passkeys library reads, and sends the form on. Where it cannot, it says why in the
// form's element marked data-mh-passkey-problem. A form that is answered in other ways too marks the one
// button that asks for the passkey with data-mh-passkey-button: only that button asks, any other sends the
// form as it is, and the form is sent on as that button would send it, its name and value included. The
// script listens for every form's sending on the document, before any other script, so a form drawn
// again in place (public/assets/parts.js) is answered as one drawn with the page.
//
// A sign-in's form draws its button disabled, and the script enables it as the page loads. Where the
// browser can offer passkeys in the autofill of the page's address field (autocomplete "username
// webauthn"), the script asks for one as soon as the page loads, with mediation "conditional",
// feature-detected as web.dev describes: PublicKeyCredential.getClientCapabilities().conditionalGet, or
// isConditionalMediationAvailable() where the browser has no getClientCapabilities. A press of the button
// stops that ask and asks again in the browser's own dialog. Either answer is sent with the form.
//
// It loads nothing, stores nothing and talks to no address: the form is the only way anything goes back.
'use strict';

(() => {
    const fromBase64Url = (text) => {
        const base64 = text.replace(/-/g, '+').replace(/_/g, '/');
        const binary = atob(base64 + '='.repeat((4 - (base64.length % 4)) % 4));
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    };

    const toBase64Url = (buffer) => {
        const bytes = new Uint8Array(buffer);
        let binary = '';
        for (let i = 0; i < bytes.length; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    };

    const withIds = (list) => (list || []).map((credential) => Object.assign({}, credential, { id: fromBase64Url(credential.id) }));

    const creationOptions = (options) => Object.assign({}, options, {
        challenge: fromBase64Url(options.challenge),
        user: Object.assign({}, options.user, { id: fromBase64Url(options.user.id) }),
        excludeCredentials: withIds(options.excludeCredentials),
    });

    const requestOptions = (options) => Object.assign({}, options, {
        challenge: fromBase64Url(options.challenge),
        allowCredentials: withIds(options.allowCredentials),
    });

    const credentialJson = (credential) => {
        const response = credential.response;
        const answer = { clientDataJSON: toBase64Url(response.clientDataJSON) };
        if (response.attestationObject) {
            answer.attestationObject = toBase64Url(response.attestationObject);
            answer.transports = typeof response.getTransports === 'function' ? response.getTransports() : [];
        } else {
            answer.authenticatorData = toBase64Url(response.authenticatorData);
            answer.signature = toBase64Url(response.signature);
            if (response.userHandle) {
                answer.userHandle = toBase64Url(response.userHandle);
            }
        }
        return JSON.stringify({
            id: credential.id,
            rawId: toBase64Url(credential.rawId),
            type: credential.type,
            response: answer,
            clientExtensionResults: credential.getClientExtensionResults(),
            authenticatorAttachment: credential.authenticatorAttachment || undefined,
        });
    };

    const say = (form, words) => {
        const problem = form.querySelector('[data-mh-passkey-problem]');
        if (problem) {
            problem.textContent = words;
            problem.hidden = false;
        }
    };

    const ask = (form, extra) => {
        const options = JSON.parse(form.getAttribute('data-mh-passkey-options'));
        if (form.getAttribute('data-mh-passkey') === 'create') {
            return navigator.credentials.create({ publicKey: creationOptions(options) });
        }
        return navigator.credentials.get(Object.assign({ publicKey: requestOptions(options) }, extra || {}));
    };

    const canOfferInAutofill = async () => {
        if (!window.PublicKeyCredential) {
            return false;
        }
        try {
            if (typeof PublicKeyCredential.getClientCapabilities === 'function') {
                const capabilities = await PublicKeyCredential.getClientCapabilities();
                return Boolean(capabilities && capabilities.conditionalGet);
            }
            if (typeof PublicKeyCredential.isConditionalMediationAvailable === 'function') {
                return await PublicKeyCredential.isConditionalMediationAvailable();
            }
        } catch {
            return false;
        }
        return false;
    };

    // The ask of each sign-in's form made through the autofill, which a press of its button stops.
    const autofills = new WeakMap();

    const send = (form, answer, credential, button) => {
        answer.value = credentialJson(credential);
        // Sent as a press is, so sendOnce.js sees it and a second click sends nothing more.
        if (button) {
            form.requestSubmit(button);
        } else {
            form.requestSubmit();
        }
    };

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-mh-passkey')) {
            return;
        }
        const marked = form.querySelector('[data-mh-passkey-button]') !== null;
        const button = event.submitter || null;
        if (marked && !(button && button.hasAttribute('data-mh-passkey-button'))) {
            return;
        }
        const answer = form.querySelector('input[name="answer"]');
        if (!answer || answer.value !== '') {
            return;
        }
        event.preventDefault();
        const autofill = autofills.get(form);
        if (autofill) {
            autofill.abort();
            autofills.delete(form);
        }
        if (!window.PublicKeyCredential || !navigator.credentials) {
            say(form, form.getAttribute('data-mh-passkey') === 'signIn'
                ? 'This browser cannot use a passkey. Sign in with your email address and password, or ask for a sign-in link.'
                : 'This browser cannot use a passkey or security key. Use another way, or another browser.');
            return;
        }
        ask(form).then((credential) => {
            if (!credential) {
                say(form, 'Nothing was given. Try again.');
                return;
            }
            send(form, answer, credential, marked ? button : null);
        }).catch(() => {
            say(form, 'That did not work, or was cancelled. Try again, or reload the page if it has been more than a minute.');
        });
    }, true);

    for (const form of document.querySelectorAll('form[data-mh-passkey="signIn"]')) {
        const button = form.querySelector('[data-mh-passkey-button]');
        if (button) {
            button.disabled = false;
        }
        canOfferInAutofill().then((available) => {
            if (!available) {
                return;
            }
            const autofill = new AbortController();
            autofills.set(form, autofill);
            ask(form, { mediation: 'conditional', signal: autofill.signal }).then((credential) => {
                const answer = form.querySelector('input[name="answer"]');
                if (credential && answer && answer.value === '') {
                    autofills.delete(form);
                    send(form, answer, credential, button);
                }
            }).catch(() => {
                // Stopped by a press of the button, or nothing chosen: the page stays as it is.
            });
        });
    }
})();
