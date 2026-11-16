// The checkout page's own script (docs/design.md PAY-2, D228, SEC-18; decisions 23 and 58 of the phase 2
// plan). The page loads the payment plugin's own script first, served from this site, which sets
// window.mhCheckoutPlugin with mount(element, settings) and submit(). This file mounts the plugin's fields
// into the element marked data-mh-checkout-fields, with the settings the checkout's presentation carries,
// and on the press asks the plugin for what its fields gave, writes that into the form's one hidden field,
// marked data-mh-checkout-entry, as JSON, and sends the form to the frontend's own completion route. It
// reads nothing of what the fields gave, keeps nothing, and talks to no address: the form goes to this
// site, and the plugin's script talks to its company's hosts alone, which the page's policy allows. A
// second press while the first is being sent sends nothing more. The button shows once the fields are
// drawn. Where the plugin's script did not load, or its fields are not drawn within LOAD_SECONDS, the page
// says so and offers to try again or to go back, and draws no button; where its fields refuse what was
// typed, the page says so beside the button.
'use strict';

(() => {
    /** How long the plugin's fields may take to draw before the page says they did not load. */
    const LOAD_SECONDS = 15;

    const form = document.querySelector('form[data-mh-checkout-form]');
    const element = document.querySelector('[data-mh-checkout-fields]');
    const entry = document.querySelector('[data-mh-checkout-entry]');
    const problem = document.querySelector('[data-mh-checkout-problem]');
    const loading = document.querySelector('[data-mh-checkout-loading]');
    const stuck = document.querySelector('[data-mh-checkout-stuck]');
    const pay = document.querySelector('[data-mh-checkout-pay]');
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

    /**
     * Show or hide one part of the page.
     *
     * @param {Element|null} part The part.
     * @param {boolean} shown Whether it shows.
     */
    const show = (part, shown) => {
        if (part instanceof HTMLElement) {
            part.classList.toggle('d-none', !shown);
        }
    };

    /** Say the fields did not load, offer the way to try again or back, and draw no button. */
    const notLoaded = () => {
        show(loading, false);
        show(pay, false);
        show(stuck, true);
    };

    show(loading, true);
    const plugin = window.mhCheckoutPlugin;
    if (!plugin || typeof plugin.mount !== 'function' || typeof plugin.submit !== 'function') {
        notLoaded();
        return;
    }
    let settings = {};
    try {
        settings = JSON.parse(element.getAttribute('data-mh-checkout-settings') || '{}');
    } catch (unreadable) {
        settings = {};
    }
    let late = null;
    const timedOut = new Promise((resolve, reject) => {
        late = window.setTimeout(() => reject(new Error('The payment fields did not load in time.')), LOAD_SECONDS * 1000);
    });
    Promise.race([Promise.resolve().then(() => plugin.mount(element, settings)), timedOut])
        .then(() => {
            window.clearTimeout(late);
            show(loading, false);
            show(pay, true);
        })
        .catch(() => {
            window.clearTimeout(late);
            notLoaded();
        });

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
