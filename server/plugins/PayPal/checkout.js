// The PayPal plugin's own checkout script (docs/design.md section 8.2, PAY-1, PAY-2, D228): the frontend
// serves it from its own origin, after PayPal's JavaScript SDK, which the checkout's presentation names
// with its buttons and card fields components and which sets window.paypal. It sets
// window.mhCheckoutPlugin.
//
// mount() draws, into the element it is given, PayPal's button for the order or the setup token the plugin
// made at PayPal for it, and, where PayPal says the card fields can be used here, the four card fields for
// the order or the setup token made for them, as the settings carry their ids. It draws what it can, and
// fails only when it can draw neither. The page's own button sends the card fields. When the payer
// approves in PayPal's window, the script asks the page's form to submit, as the page's button does.
// submit() answers, as a promise, the object the frontend passes to completeCheckout unread:
// { checkout: <the checkout's id, as the settings carry it>, orderId: <the order PayPal approved> } for a
// checkout that charges, or { checkout, setupToken } for one that only saves, so the entry completes only
// the checkout it was entered for. Closing PayPal's window, or the check of the card's bank, leaves the
// page as it was and says nothing was charged. No card number passes through this script: the fields
// and the window are PayPal's own. It writes no inline script and no inline style: a line is shown or
// hidden by the hidden attribute, and spaced by the page's own classes.
//
// PayPal's script lays out its button and its fields' frames with style attributes on the elements it
// puts into the mount, and the page's policy, which allows no inline style, blocks those, so the browser
// still reports each one. A script the page trusts may set an element's styles through its style object,
// which the policy allows, so this script watches the mount, and only the mount, and carries each style
// attribute PayPal's script writes there, as it adds or changes it, onto that element's style object.
// What PayPal's script asks for is then what is laid out, however it changes from one version to the
// next.
(function () {
    'use strict';

    /** What the page says, by the moment it is said at. */
    var WORDS = {
        windowOpen: 'Finish in the PayPal window. This page waits for you.',
        windowClosed: 'The PayPal window was closed, so nothing was charged. You can try again.',
        bankClosed: 'The check with your bank was closed, so nothing was charged. You can try again.',
        cardRefused: 'The card could not be used. Check the card details, or use another card.',
        notStarted: 'PayPal could not start, so nothing was charged. Load this page again to try again.',
        noCard: 'A card cannot be used here. Use the PayPal button above.',
        notReady: 'The payment fields are not ready yet. Wait a moment and try again.',
    };

    /** The four card fields, by the name PayPal gives each. */
    var CARD_FIELDS = ['NameField', 'NumberField', 'ExpiryField', 'CVVField'];

    var type = null;
    var checkout = null;
    var fields = null;
    var approved = null;
    var waiting = null;
    var status = null;
    var watcher = null;

    /** The style attribute last carried onto each element, as the element then wrote it back. */
    var carried = typeof WeakMap === 'function' ? new WeakMap() : null;

    /**
     * Carry an element's style attribute onto its style object, where it is not carried already.
     *
     * @param {Node} node The element.
     */
    function carryStyle(node) {
        if (carried === null || node.nodeType !== 1 || !node.hasAttribute('style')) {
            return;
        }
        var text = node.getAttribute('style');
        if (carried.get(node) === text) {
            return;
        }
        node.style.cssText = text;
        carried.set(node, node.getAttribute('style'));
    }

    /**
     * Carry the style attributes of an element and of every element under it.
     *
     * @param {Node} node The element.
     */
    function carryStyles(node) {
        carryStyle(node);
        if (node.nodeType === 1) {
            Array.prototype.forEach.call(node.querySelectorAll('[style]'), carryStyle);
        }
    }

    /**
     * Watch the mount, and only the mount, for the style attributes PayPal's script writes there.
     *
     * @param {HTMLElement} element The mount.
     */
    function watchStyles(element) {
        if (watcher !== null) {
            watcher.disconnect();
            watcher = null;
        }
        if (typeof window.MutationObserver !== 'function') {
            return;
        }
        watcher = new window.MutationObserver(function (changes) {
            changes.forEach(function (change) {
                if (change.type === 'attributes') {
                    carryStyle(change.target);
                } else {
                    Array.prototype.forEach.call(change.addedNodes, carryStyles);
                }
            });
        });
        watcher.observe(element, { subtree: true, childList: true, attributes: true, attributeFilter: ['style'] });
    }

    /**
     * Show a sentence in the line under the button, or hide the line.
     *
     * @param {string} sentence What to say; empty to say nothing.
     */
    function say(sentence) {
        if (status !== null) {
            status.textContent = sentence;
            status.hidden = sentence === '';
        }
    }

    /**
     * The entry for an id PayPal approved.
     *
     * @param {*} id The id PayPal gave.
     * @return {Object}
     */
    function entryOf(id) {
        return type === 'order'
            ? { checkout: checkout, orderId: String(id || '') }
            : { checkout: checkout, setupToken: String(id || '') };
    }

    /**
     * The id PayPal's approval names, for the checkout's type.
     *
     * @param {Object} data What PayPal's onApprove gave.
     * @return {*}
     */
    function approvedId(data) {
        return data ? (type === 'order' ? data.orderID : data.vaultSetupToken) : null;
    }

    /**
     * Settle the card fields' submit that waits, once.
     *
     * @param {boolean} done Whether PayPal approved.
     * @param {*} value The entry, or the refusal.
     */
    function settle(done, value) {
        var pending = waiting;
        waiting = null;
        if (pending !== null) {
            if (done) {
                pending.resolve(value);
            } else {
                pending.reject(value);
            }
        }
    }

    /**
     * The options that tell one of PayPal's components which order or setup token it is for.
     *
     * @param {string} id PayPal's id for it.
     * @return {Object}
     */
    function madeFor(id) {
        var options = {};
        options[type === 'order' ? 'createOrder' : 'createVaultSetupToken'] = function () {
            return id;
        };

        return options;
    }

    /**
     * Draw PayPal's button into a holder.
     *
     * @param {HTMLElement} holder Where.
     * @param {string} id PayPal's id for its order or setup token.
     * @param {HTMLFormElement|null} form The page's form.
     * @return {Promise<boolean>} Whether it was drawn.
     */
    function drawButton(holder, id, form) {
        if (typeof window.paypal.Buttons !== 'function') {
            return Promise.resolve(false);
        }
        var options = madeFor(id);
        options.onClick = function () {
            say(WORDS.windowOpen);
        };
        options.onApprove = function (data) {
            approved = entryOf(approvedId(data));
            say('');
            if (form !== null && typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            }
        };
        options.onCancel = function () {
            say(WORDS.windowClosed);
        };
        options.onError = function () {
            say(WORDS.notStarted);
        };
        var buttons = window.paypal.Buttons(options);
        if (typeof buttons.isEligible === 'function' && !buttons.isEligible()) {
            return Promise.resolve(false);
        }

        return Promise.resolve(buttons.render(holder)).then(function () {
            return true;
        });
    }

    /**
     * Draw PayPal's four card fields into a holder, where PayPal says they can be used here.
     *
     * @param {HTMLElement} holder Where.
     * @param {string} id PayPal's id for their order or setup token.
     * @return {Promise<boolean>} Whether they were drawn.
     */
    function drawCardFields(holder, id) {
        if (typeof window.paypal.CardFields !== 'function') {
            return Promise.resolve(false);
        }
        var options = madeFor(id);
        options.onApprove = function (data) {
            settle(true, entryOf(approvedId(data)));
        };
        options.onError = function () {
            settle(false, new Error(WORDS.cardRefused));
        };
        options.onCancel = function () {
            settle(false, new Error(WORDS.bankClosed));
        };
        var made = window.paypal.CardFields(options);
        if (!made.isEligible()) {
            return Promise.resolve(false);
        }
        var drawn = CARD_FIELDS.map(function (name) {
            var field = document.createElement('div');
            field.className = 'mb-2';
            holder.appendChild(field);

            return made[name]().render(field);
        });

        return Promise.all(drawn).then(function () {
            fields = made;

            return true;
        });
    }

    window.mhCheckoutPlugin = {
        mount: function (element, settings) {
            if (!window.paypal || !settings || !settings.checkout || (settings.type !== 'order' && settings.type !== 'setup')
                || (!settings.paypal && !settings.card)) {
                return Promise.reject(new Error(WORDS.notStarted));
            }
            element.textContent = '';
            watchStyles(element);
            type = String(settings.type);
            checkout = String(settings.checkout);
            fields = null;
            approved = null;
            var form = typeof element.closest === 'function' ? element.closest('form') : null;
            var button = document.createElement('div');
            button.className = 'mb-2';
            status = document.createElement('p');
            status.className = 'text-secondary';
            status.setAttribute('role', 'status');
            status.hidden = true;
            var card = document.createElement('div');
            element.appendChild(button);
            element.appendChild(status);
            element.appendChild(card);

            return Promise.all([
                settings.paypal ? drawButton(button, String(settings.paypal), form) : Promise.resolve(false),
                settings.card ? drawCardFields(card, String(settings.card)) : Promise.resolve(false),
            ]).then(function (drawn) {
                if (!drawn[0] && !drawn[1]) {
                    throw new Error(WORDS.notStarted);
                }
            });
        },
        submit: function () {
            if (approved !== null) {
                return Promise.resolve(approved);
            }
            if (checkout === null) {
                return Promise.reject(new Error(WORDS.notReady));
            }
            if (fields === null) {
                return Promise.reject(new Error(WORDS.noCard));
            }
            say('');
            var answered = new Promise(function (resolve, reject) {
                waiting = { resolve: resolve, reject: reject };
            });
            Promise.resolve(fields.submit()).catch(function () {
                settle(false, new Error(WORDS.cardRefused));
            });

            return answered;
        },
    };
}());
