// The AffiniPay provider's own checkout script (docs/design.md section 8.2, PAY-1, PAY-2): the frontend
// serves it from its own origin, after the gateway's hosted fields script, and it sets
// window.mhCheckoutProvider. mount() draws two places for the gateway's own fields, the card's number and
// its security code, which the gateway frames from its own host, so neither is ever typed into this page;
// beside them it draws plain fields for the expiry month and year and the postal code, which the gateway
// asks with the token, in the browser: none of them is sent to the server. submit() asks the gateway for
// a one-time token and answers, as a promise, the object the frontend passes to completeCheckout unread:
// the token, and the id of the checkout the fields were mounted for, so the entry completes no other.
(function () {
    'use strict';

    var hosted = null;
    var ready = false;
    var plain = null;
    var checkout = null;

    function place(element, id, label) {
        var wrapper = document.createElement('div');
        wrapper.className = 'mb-3';
        var caption = document.createElement('label');
        caption.className = 'form-label';
        caption.id = id + '-label';
        caption.textContent = label;
        var frame = document.createElement('div');
        frame.id = id;
        frame.className = 'form-control';
        frame.setAttribute('aria-labelledby', caption.id);
        wrapper.appendChild(caption);
        wrapper.appendChild(frame);
        element.appendChild(wrapper);
    }

    function input(element, id, label, autocomplete, inputmode, maxLength) {
        var wrapper = document.createElement('div');
        wrapper.className = 'mb-3';
        var caption = document.createElement('label');
        caption.className = 'form-label';
        caption.htmlFor = id;
        caption.textContent = label;
        var field = document.createElement('input');
        field.className = 'form-control';
        field.id = id;
        field.type = 'text';
        field.autocomplete = autocomplete;
        field.inputMode = inputmode;
        field.maxLength = maxLength;
        field.required = true;
        wrapper.appendChild(caption);
        wrapper.appendChild(field);
        element.appendChild(wrapper);

        return field;
    }

    window.mhCheckoutProvider = {
        mount: function (element, settings) {
            element.textContent = '';
            ready = false;
            checkout = typeof settings.checkout === 'string' ? settings.checkout : null;
            place(element, 'mh-affinipay-number', 'Card number');
            plain = {
                month: input(element, 'mh-affinipay-month', 'Expiry month (MM)', 'cc-exp-month', 'numeric', 2),
                year: input(element, 'mh-affinipay-year', 'Expiry year (YYYY)', 'cc-exp-year', 'numeric', 4),
            };
            place(element, 'mh-affinipay-cvv', 'Security code');
            plain.postalCode = input(element, 'mh-affinipay-postal', 'Postal code', 'postal-code', 'text', 10);
            if (!window.AffiniPay || !window.AffiniPay.HostedFields) {
                throw new Error('The payment gateway\'s card fields did not load.');
            }
            hosted = window.AffiniPay.HostedFields.initializeFields({
                publicKey: settings.publicKey,
                fields: [
                    { selector: '#mh-affinipay-number', input: { type: 'credit_card_number' } },
                    { selector: '#mh-affinipay-cvv', input: { type: 'cvv' } },
                ],
            }, function (state) {
                ready = Boolean(state && state.isReady);
            });
        },
        submit: function () {
            if (hosted === null || plain === null || checkout === null) {
                return Promise.reject(new Error('The card fields are not mounted.'));
            }
            if (!ready) {
                return Promise.reject(new Error('Fill in the card number and the security code.'));
            }

            return hosted.getPaymentToken({
                exp_month: plain.month.value.trim(),
                exp_year: plain.year.value.trim(),
                postal_code: plain.postalCode.value.trim(),
            }).then(function (result) {
                if (!result || typeof result.id !== 'string' || result.id === '') {
                    throw new Error('The payment gateway gave no token.');
                }

                return { token: result.id, checkout: checkout };
            });
        },
    };
}());
