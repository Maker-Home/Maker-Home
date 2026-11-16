// The checkout page's own script (docs/design.md PAY-2, D228, SEC-18; decisions 23 and 58 of the phase 2
// plan). The page loads the payment plugin's own script first, served from this site, which sets
// window.mhCheckoutPlugin with mount(element, settings) and submit(). This file mounts the plugin's fields
// into the element marked data-mh-checkout-fields, with the settings the checkout's presentation carries,
// and on the press asks the plugin for what its fields gave, writes that into the form's one hidden field,
// marked data-mh-checkout-entry, as JSON, and sends the form to the frontend's own completion route. It
// reads nothing of what the fields gave, keeps nothing, and talks to no address: the form goes to this
// site, and the plugin's script talks to its company's hosts alone, which the page's policy allows. A
// second press while the first is being sent sends nothing more. Where the plugin's script did not load,
// or its fields refuse what was typed, the page says so beside the button.
'use strict';

(() => {
    const form = document.querySelector('form[data-mh-checkout-form]');
    const element = document.querySelector('[data-mh-checkout-fields]');
    const entry = document.querySelector('[data-mh-checkout-entry]');
    const problem = document.querySelector('[data-mh-checkout-problem]');
    if (!(form instanceof HTMLFormElement) || !(element instanceof HTMLElement) || !(entry instanceof HTMLInputElement)) {
        return;
    }

    /**
     * Say beside the button why nothing was sent.
     *
     * @param {string} sentence What to say.
     */
    const say = (sentence) => {
        if (problem instanceof HTMLElement) {
            problem.textContent = sentence;
            problem.classList.remove('d-none');
        }
    };

    const plugin = window.mhCheckoutPlugin;
    if (!plugin || typeof plugin.mount !== 'function' || typeof plugin.submit !== 'function') {
        say('The payment fields could not be loaded. Load the page again, or try again later.');
        return;
    }
    let settings = {};
    try {
        settings = JSON.parse(element.getAttribute('data-mh-checkout-settings') || '{}');
    } catch (unreadable) {
        settings = {};
    }
    plugin.mount(element, settings);

    let sending = false;
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (sending) {
            return;
        }
        sending = true;
        if (problem instanceof HTMLElement) {
            problem.classList.add('d-none');
        }
        Promise.resolve()
            .then(() => plugin.submit())
            .then((given) => {
                entry.value = JSON.stringify(given);
                form.submit();
            })
            .catch((refused) => {
                sending = false;
                say(refused instanceof Error && refused.message !== '' ? refused.message : 'Look at the payment fields, and press the button again.');
            });
    });
})();
