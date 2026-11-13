/*
 * The one script of the sign-in pages (docs/design.md SEC-2, SEC-18, D117): it talks to the browser's
 * passkeys through the WebAuthn API and nothing else.
 *
 * A form marked data-passkey="create" registers a passkey or security key, and one marked
 * data-passkey="get" answers a challenge with one. The form's data-options attribute holds the options
 * the server made, in WebAuthn's JSON form, with every binary value in base64url. When the form is sent,
 * the script asks the browser for the credential, writes it into the form's answer field as the JSON the
 * passkeys library reads, and sends the form on. It loads nothing, stores nothing and talks to no
 * address: the form is the only way anything goes back to the server.
 */
'use strict';

(function () {
    function fromBase64Url(text) {
        const base64 = text.replace(/-/g, '+').replace(/_/g, '/');
        const padded = base64 + '='.repeat((4 - (base64.length % 4)) % 4);
        const binary = atob(padded);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    }

    function toBase64Url(buffer) {
        const bytes = new Uint8Array(buffer);
        let binary = '';
        for (let i = 0; i < bytes.length; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function withIds(list) {
        return (list || []).map(function (credential) {
            return Object.assign({}, credential, { id: fromBase64Url(credential.id) });
        });
    }

    function creationOptions(options) {
        return Object.assign({}, options, {
            challenge: fromBase64Url(options.challenge),
            user: Object.assign({}, options.user, { id: fromBase64Url(options.user.id) }),
            excludeCredentials: withIds(options.excludeCredentials),
        });
    }

    function requestOptions(options) {
        return Object.assign({}, options, {
            challenge: fromBase64Url(options.challenge),
            allowCredentials: withIds(options.allowCredentials),
        });
    }

    function credentialJson(credential) {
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
    }

    function say(form, words) {
        const problem = form.querySelector('[data-passkey-problem]');
        if (problem) {
            problem.textContent = words;
            problem.hidden = false;
        }
    }

    function ask(form) {
        const options = JSON.parse(form.getAttribute('data-options'));
        if (form.getAttribute('data-passkey') === 'create') {
            return navigator.credentials.create({ publicKey: creationOptions(options) });
        }
        return navigator.credentials.get({ publicKey: requestOptions(options) });
    }

    document.querySelectorAll('form[data-passkey]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            const answer = form.querySelector('input[name="answer"]');
            if (answer.value !== '') {
                return;
            }
            event.preventDefault();
            if (!window.PublicKeyCredential || !navigator.credentials) {
                say(form, 'This browser cannot use a passkey or security key. Use another way, or another browser.');
                return;
            }
            ask(form).then(function (credential) {
                if (!credential) {
                    say(form, 'Nothing was given. Try again.');
                    return;
                }
                answer.value = credentialJson(credential);
                form.submit();
            }).catch(function () {
                say(form, 'That did not work, or was cancelled. Try again, or reload the page if it has been more than a minute.');
            });
        });
    });
}());
