// The PayPal plugin's own checkout script (docs/design.md section 8.2, PAY-1, PAY-2): the frontend
// serves it from its own origin, after PayPal's JavaScript SDK, which the checkout's presentation names
// with its card fields component and which sets window.paypal. It sets window.mhCheckoutPlugin. mount()
// draws PayPal's card fields into the element it is given, for the order or the setup token the plugin
// made at PayPal for this checkout, as the settings carry it; submit() has PayPal attach the card typed
// there to it, with the check of the card's bank where PayPal asks one, and answers, as a promise, the
// object the frontend passes to completeCheckout unread: { checkout: <PayPal's id, as the settings carry
// it>, orderId: <the order PayPal's fields answered with> } for a checkout that charges, or { checkout,
// setupToken } for one that only saves, so the entry completes only the checkout it was typed for. No
// card number passes through this script: the fields are PayPal's own frames.
(function () {
    'use strict';

    var fields = null;
    var checkout = null;
    var type = null;
    var approved = null;

    window.mhCheckoutPlugin = {
        mount: function (element, settings) {
            if (!window.paypal || typeof window.paypal.CardFields !== 'function' || !settings || !settings.checkout
                || (settings.type !== 'order' && settings.type !== 'setup')) {
                return Promise.reject(new Error('PayPal\'s card fields are not loaded.'));
            }
            element.textContent = '';
            checkout = String(settings.checkout);
            type = String(settings.type);
            var resolve = null;
            var reject = null;
            approved = new Promise(function (yes, no) {
                resolve = yes;
                reject = no;
            });
            var options = {
                onApprove: function (data) {
                    resolve(data || {});
                },
                onError: function () {
                    reject(new Error('The card could not be read. Check it and try again.'));
                },
            };
            if (type === 'order') {
                options.createOrder = function () {
                    return checkout;
                };
            } else {
                options.createVaultSetupToken = function () {
                    return checkout;
                };
            }
            fields = window.paypal.CardFields(options);
            if (!fields.isEligible()) {
                fields = null;

                return Promise.reject(new Error('PayPal cannot take a card here. Choose another way to pay.'));
            }
            ['NameField', 'NumberField', 'ExpiryField', 'CVVField'].forEach(function (name) {
                var holder = document.createElement('div');
                element.appendChild(holder);
                fields[name]().render(holder);
            });

            return Promise.resolve();
        },
        submit: function () {
            if (fields === null) {
                return Promise.reject(new Error('PayPal\'s card fields are not mounted.'));
            }

            return fields.submit().then(function () {
                return approved;
            }).then(function (data) {
                if (type === 'order') {
                    return { checkout: checkout, orderId: String(data.orderID || '') };
                }

                return { checkout: checkout, setupToken: String(data.vaultSetupToken || '') };
            });
        },
    };
}());
