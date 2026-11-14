// The Square provider's own checkout script (docs/design.md section 8.2, PAY-1, PAY-2): the frontend
// serves it from its own origin, after Square's payment form, which the checkout's presentation names and
// which sets window.Square. It sets window.mhCheckoutProvider. mount() draws Square's card fields into the
// element it is given, under the application and the location the settings carry; submit() asks Square for
// a single-use token, with the buyer's verification Square's form asks for, and answers, as a promise, the
// object the frontend passes to completeCheckout unread: { sourceId: <the token>, checkout: <the
// checkout's id, as the settings carry it> }, so the token completes only the checkout it was entered
// for. No card number passes through this script: the fields are Square's own frames.
(function () {
    'use strict';

    var card = null;
    var details = null;
    var checkout = null;

    window.mhCheckoutProvider = {
        mount: function (element, settings) {
            if (!window.Square || !settings || !settings.applicationId || !settings.locationId || !settings.checkout) {
                return Promise.reject(new Error('Square\'s payment form is not loaded.'));
            }
            element.textContent = '';
            checkout = String(settings.checkout);
            if (!element.id) {
                element.id = 'square-card-fields';
            }
            details = {
                amount: String(settings.amount),
                currencyCode: String(settings.currency),
                intent: String(settings.intent),
                customerInitiated: true,
                sellerKeyedIn: false,
            };
            var payments = window.Square.payments(settings.applicationId, settings.locationId);
            card = payments.card().then(function (fields) {
                return fields.attach('#' + element.id).then(function () {
                    return fields;
                });
            });

            return card;
        },
        submit: function () {
            if (card === null) {
                return Promise.reject(new Error('Square\'s card fields are not mounted.'));
            }

            return card.then(function (fields) {
                return fields.tokenize(details);
            }).then(function (result) {
                if (result.status !== 'OK' || !result.token) {
                    throw new Error('The card could not be read. Check it and try again.');
                }

                return { sourceId: result.token, checkout: checkout };
            });
        },
    };
}());
