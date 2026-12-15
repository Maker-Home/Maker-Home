/*
 * The script of the sign-in pages for passkeys (docs/design.md SEC-2, SEC-18, D117): it talks to the
 * browser's passkeys through the WebAuthn API and nothing else. The pages' other script draws the check of
 * a step of signing in (challenge.js).
 *
 * A form marked data-passkey="create" registers a passkey or security key, and one marked
 * data-passkey="get" answers a challenge with one. The form's data-options attribute holds the options
 * the server made, in WebAuthn's JSON form, with every binary value in base64url. When the form is sent,
 * the script asks the browser for the credential, writes it into the form's answer field as the JSON the
 * passkeys library reads, and sends the form on. It loads nothing, stores nothing and talks to no
 * address: the form is the only way anything goes back to the server.
 *
 * A form marked data-passkey="signIn" signs a person in with a passkey alone (SEC-70). Its button, marked
 * data-passkey-button, is drawn switched off, and the script switches it on. Where the browser can offer
 * passkeys in the autofill of the page's address field (autocomplete "username webauthn"), the script
 * asks for one as soon as the page loads, with mediation "conditional", feature-detected as web.dev
 * describes: PublicKeyCredential.getClientCapabilities().conditionalGet, or
 * isConditionalMediationAvailable() where the browser has no getClientCapabilities. A press of the button
 * stops that ask and asks again in the browser's own dialog. Either answer is sent with the form.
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

    function ask(form, extra) {
        const options = JSON.parse(form.getAttribute('data-options'));
        if (form.getAttribute('data-passkey') === 'create') {
            return navigator.credentials.create({ publicKey: creationOptions(options) });
        }
        return navigator.credentials.get(Object.assign({ publicKey: requestOptions(options) }, extra || {}));
    }

    function canOfferInAutofill() {
        if (!window.PublicKeyCredential) {
            return Promise.resolve(false);
        }
        if (typeof PublicKeyCredential.getClientCapabilities === 'function') {
            return PublicKeyCredential.getClientCapabilities().then(function (capabilities) {
                return Boolean(capabilities && capabilities.conditionalGet);
            }).catch(function () {
                return false;
            });
        }
        if (typeof PublicKeyCredential.isConditionalMediationAvailable === 'function') {
            return PublicKeyCredential.isConditionalMediationAvailable().catch(function () {
                return false;
            });
        }
        return Promise.resolve(false);
    }

    function send(form, credential) {
        form.querySelector('input[name="answer"]').value = credentialJson(credential);
        form.submit();
    }

    document.querySelectorAll('form[data-passkey="signIn"]').forEach(function (form) {
        const button = form.querySelector('[data-passkey-button]');
        let autofill = null;
        if (button) {
            button.disabled = false;
        }
        canOfferInAutofill().then(function (available) {
            if (!available) {
                return;
            }
            autofill = new AbortController();
            ask(form, { mediation: 'conditional', signal: autofill.signal }).then(function (credential) {
                if (credential) {
                    send(form, credential);
                }
            }).catch(function () {
                // Stopped by a press of the button, or nothing chosen: the page stays as it is.
            });
        });
        form.addEventListener('submit', function (event) {
            if (form.querySelector('input[name="answer"]').value !== '') {
                return;
            }
            event.preventDefault();
            if (autofill !== null) {
                autofill.abort();
                autofill = null;
            }
            if (!window.PublicKeyCredential || !navigator.credentials) {
                say(form, 'This browser cannot use a passkey. Sign in with your email address and password, or ask for a sign-in link.');
                return;
            }
            ask(form).then(function (credential) {
                if (!credential) {
                    say(form, 'Nothing was given. Try again.');
                    return;
                }
                send(form, credential);
            }).catch(function () {
                say(form, 'That did not work, or was cancelled. Try again, or reload the page if it has been more than a minute.');
            });
        });
    });

    document.querySelectorAll('form[data-passkey="create"], form[data-passkey="get"]').forEach(function (form) {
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
