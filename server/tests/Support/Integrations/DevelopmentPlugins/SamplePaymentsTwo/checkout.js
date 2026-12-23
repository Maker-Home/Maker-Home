// The sample payment company's own checkout script (`docs/requirements/payments.md`, PAY-1, PAY-2): the
// frontend serves it from its own origin, and it sets window.mhCheckoutPlugin. Its fields are plain
// test fields whose values choose the outcome; it takes no card, and nothing here reaches another host.
// mount() draws the fields into the element it is given, with the settings the checkout's presentation
// carries; submit() answers, as a promise, the object the frontend passes to completeCheckout unread,
// which names the checkout it was mounted for, so it completes no other.
(function () {
    'use strict';

    var OUTCOMES = [
        ['succeeded', 'Succeeds'],
        ['pending', 'Stays pending for a minute'],
        ['tryAgainLater', 'Declines: try again later'],
        ['neverWorks', 'Declines: this method will never work'],
        ['payerMustAct', 'Declines: the payer must act'],
        ['providerFault', 'Fails at the payment company'],
    ];

    var REFUND_OUTCOMES = [
        ['succeeded', 'Gives back'],
        ['pending', 'Stays pending for a minute'],
        ['tryAgainLater', 'Fails: try again later'],
        ['providerFault', 'Fails at the payment company'],
    ];

    var fields = null;
    var checkout = null;

    function select(element, name, label, outcomes) {
        var id = 'sample-payments-' + name;
        var wrapper = document.createElement('div');
        wrapper.className = 'mb-3';
        var caption = document.createElement('label');
        caption.className = 'form-label';
        caption.htmlFor = id;
        caption.textContent = label;
        var choice = document.createElement('select');
        choice.className = 'form-select';
        choice.id = id;
        choice.name = name;
        choice.autocomplete = 'off';
        outcomes.forEach(function (outcome) {
            var option = document.createElement('option');
            option.value = outcome[0];
            option.textContent = outcome[1];
            choice.appendChild(option);
        });
        wrapper.appendChild(caption);
        wrapper.appendChild(choice);
        element.appendChild(wrapper);

        return choice;
    }

    window.mhCheckoutPlugin = {
        mount: function (element, settings) {
            element.textContent = '';
            checkout = settings && typeof settings.checkout === 'string' ? settings.checkout : null;
            fields = { testOutcome: select(element, 'testOutcome', 'Test outcome', OUTCOMES) };
            if (settings && settings.saveMethod === true) {
                fields.laterOutcome = select(element, 'laterOutcome', 'Later charges to this method', OUTCOMES);
            }
            fields.refundOutcome = select(element, 'refundOutcome', 'Refunds of this payment', REFUND_OUTCOMES);
        },
        submit: function () {
            if (fields === null) {
                return Promise.reject(new Error('The sample fields are not mounted.'));
            }
            var entry = { checkout: checkout, testOutcome: fields.testOutcome.value, refundOutcome: fields.refundOutcome.value };
            if (fields.laterOutcome) {
                entry.laterOutcome = fields.laterOutcome.value;
            }

            return Promise.resolve(entry);
        },
    };
}());
