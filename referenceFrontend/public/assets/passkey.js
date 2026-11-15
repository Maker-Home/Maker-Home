// The frontend's passkey script (docs/design.md SEC-18, SEC-59, D199): it talks to the browser's
// passkeys through the WebAuthn API and nothing else.
//
// A form marked data-mh-passkey="create" registers a passkey or security key, and one marked
// data-mh-passkey="get" answers a challenge with one. The form's data-mh-passkey-options attribute holds
// the options the server made, in WebAuthn's JSON form with every binary value in base64url. When the
// form is sent, the script asks the browser for the credential, writes it into the form's hidden field
// named answer as the JSON the server's passkeys library reads, and sends the form on. Where it cannot,
// it says why in the form's element marked data-mh-passkey-problem. A form that is answered in other ways
// too marks the one button that asks for the passkey with data-mh-passkey-button: only that button asks,
// any other sends the form as it is, and the form is sent on as that button would send it, its name and
// value included. It loads nothing, stores nothing and talks to no address: the form is the only way
// anything goes back.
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

    const ask = (form) => {
        const options = JSON.parse(form.getAttribute('data-mh-passkey-options'));
        if (form.getAttribute('data-mh-passkey') === 'create') {
            return navigator.credentials.create({ publicKey: creationOptions(options) });
        }
        return navigator.credentials.get({ publicKey: requestOptions(options) });
    };

    for (const form of document.querySelectorAll('form[data-mh-passkey]')) {
        form.addEventListener('submit', (event) => {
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
            if (!window.PublicKeyCredential || !navigator.credentials) {
                say(form, 'This browser cannot use a passkey or security key. Use another way, or another browser.');
                return;
            }
            ask(form).then((credential) => {
                if (!credential) {
                    say(form, 'Nothing was given. Try again.');
                    return;
                }
                answer.value = credentialJson(credential);
                // Sent as a press is, so sendOnce.js sees it and a second click sends nothing more.
                if (marked) {
                    form.requestSubmit(button);
                } else {
                    form.requestSubmit();
                }
            }).catch(() => {
                say(form, 'That did not work, or was cancelled. Try again, or reload the page if it has been more than a minute.');
            });
        });
    }
})();
