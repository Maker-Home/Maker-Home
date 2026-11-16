// The Square plugin's own checkout script (docs/design.md section 8.2, PAY-1, PAY-2): the frontend
// serves it from its own origin, after Square's payment form, which the checkout's presentation names and
// which sets window.Square. It sets window.mhCheckoutPlugin. mount() draws Square's card fields into the
// element it is given, under the application and the location the settings carry; submit() asks Square for
// a single-use token, with the buyer's verification Square's form asks for, and answers, as a promise, the
// object the frontend passes to completeCheckout unread: { sourceId: <the token>, checkout: <the
// checkout's id, as the settings carry it> }, so the token completes only the checkout it was entered
// for. No card number passes through this script: the fields are Square's own frames.
//
// The verification is what Square's form requires and no more: the intent, that the buyer is present and
// typed the card, the amount and its currency for a charge, and a billing contact. Square's form refuses a
// token without a billing contact object; none of its fields is required, and the checkout gives this
// script nothing of the payer, so the contact is empty. A refusal about the card (its number, its date,
// its code, its postal code, as Square names the field) is told as that; any other refusal, such as one of
// this request or a form that is not ready, is told as the payment form not starting, and Square's own
// error (its type, field and message, which hold no card data) is written to the browser's console.
(function () {
    'use strict';

    /** The words for each of Square's card fields, by the name Square gives the field. */
    var CARD_FIELDS = {
        cardNumber: 'card number',
        expirationDate: 'expiry date',
        cvv: 'security code',
        postalCode: 'postal code',
    };

    /** What the page says when Square's form refuses the request itself. */
    var NOT_STARTED = 'The payment form could not start, so nothing was sent. Load this page again to try again, or go back.';

    var card = null;
    var details = null;
    var checkout = null;

    /**
     * The verification details Square's form requires for the checkout's intent.
     *
     * @param {Object} settings The checkout's settings.
     * @return {Object}
     */
    function detailsFor(settings) {
        var intent = String(settings.intent);
        var verification = {
            billingContact: {},
            intent: intent,
            customerInitiated: true,
            sellerKeyedIn: false,
        };
        if (intent !== 'STORE') {
            verification.amount = String(settings.amount);
            verification.currencyCode = String(settings.currency);
        }

        return verification;
    }

    /**
     * Square's own errors, their type, field and message alone, for the console.
     *
     * @param {*} errors What Square answered as its errors, or what was thrown.
     * @return {Array<Object>}
     */
    function described(errors) {
        return (Array.isArray(errors) ? errors : [errors]).map(function (error) {
            return {
                type: error && error.type ? String(error.type) : (error && error.name ? String(error.name) : null),
                field: error && error.field ? String(error.field) : null,
                message: error && error.message ? String(error.message) : String(error),
            };
        });
    }

    /**
     * The refusal of a request Square's form would not start, written to the console with Square's error.
     *
     * @param {*} errors Square's errors, or what was thrown.
     * @return {Error}
     */
    function notStarted(errors) {
        window.console.error('Square\'s payment form refused the request:', JSON.stringify(described(errors)));

        return new Error(NOT_STARTED);
    }

    /**
     * What Square's tokenize answered, as the entry, or the refusal the page shows.
     *
     * @param {Object} result Square's answer.
     * @return {Object}
     */
    function entryOf(result) {
        if (result && result.status === 'OK' && result.token) {
            return { sourceId: result.token, checkout: checkout };
        }
        var errors = result && Array.isArray(result.errors) ? result.errors : [];
        var words = [];
        errors.forEach(function (error) {
            var word = error && Object.prototype.hasOwnProperty.call(CARD_FIELDS, error.field) ? CARD_FIELDS[error.field] : null;
            if (word !== null && words.indexOf(word) === -1) {
                words.push(word);
            }
        });
        if (words.length > 0) {
            throw new Error('Check the ' + words.join(' and the ') + ' and try again.');
        }
        if (result && result.status === 'Invalid' && errors.length === 0) {
            throw new Error('The card could not be read. Check it and try again.');
        }
        throw notStarted(errors.length > 0 ? errors : 'Square answered ' + String(result && result.status) + ' with no error.');
    }

    window.mhCheckoutPlugin = {
        mount: function (element, settings) {
            if (!window.Square || !settings || !settings.applicationId || !settings.locationId || !settings.checkout) {
                return Promise.reject(new Error('Square\'s payment form is not loaded.'));
            }
            element.textContent = '';
            checkout = String(settings.checkout);
            if (!element.id) {
                element.id = 'square-card-fields';
            }
            details = detailsFor(settings);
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
                return Promise.reject(notStarted('Square\'s card fields are not mounted.'));
            }

            return card.then(function (fields) {
                return fields.tokenize(details);
            }).then(entryOf, function (failed) {
                throw notStarted(failed);
            });
        },
    };
}());
