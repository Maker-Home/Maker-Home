// The kit's filter box, in place (<x-filter-box>, App\Support\Kit\FilterBox). For each form marked
// data-mh-filter-box, as its field changes, it keeps shown each item marked data-mh-filter-item inside the
// element the form names whose words, data-mh-filter-text, hold every word typed, in any case, and hides
// the rest; it hides each group, data-mh-filter-group, with no item shown, and shows the form's line for no
// match while nothing is shown. Enter filters the same way and sends nothing, so the address stays as it is.
// It keeps nothing, writes nothing to a browser store and talks to no address.
'use strict';

(() => {
    /**
     * Whether an item's words hold every word of a search, as App\Support\Kit\FilterBox::keeps() reads them.
     *
     * @param {string} text The item's words.
     * @param {string[]} words The search's words, in small letters.
     * @returns {boolean}
     */
    const keeps = (text, words) => {
        const lower = text.toLowerCase();
        return words.every((word) => lower.includes(word));
    };

    /**
     * Show and hide the items a form names, for what its field holds now.
     *
     * @param {HTMLFormElement} form The form.
     */
    const filter = (form) => {
        const holder = document.getElementById(form.getAttribute('data-mh-filter-box') || '');
        const field = form.querySelector('[data-mh-filter-field]');
        if (holder === null || !(field instanceof HTMLInputElement)) {
            return;
        }
        const words = field.value.toLowerCase().split(/\s+/).filter((word) => word !== '');
        let shown = 0;
        for (const item of holder.querySelectorAll('[data-mh-filter-item]')) {
            if (item instanceof HTMLElement) {
                item.hidden = !keeps(item.getAttribute('data-mh-filter-text') || '', words);
                shown += item.hidden ? 0 : 1;
            }
        }
        for (const group of holder.querySelectorAll('[data-mh-filter-group]')) {
            if (group instanceof HTMLElement) {
                group.hidden = group.querySelector('[data-mh-filter-item]:not([hidden])') === null;
            }
        }
        const empty = form.querySelector('[data-mh-filter-empty]');
        if (empty instanceof HTMLElement) {
            empty.hidden = shown > 0;
        }
    };

    document.addEventListener('input', (event) => {
        const form = event.target instanceof Element ? event.target.closest('form[data-mh-filter-box]') : null;
        if (form instanceof HTMLFormElement && event.target.matches('[data-mh-filter-field]')) {
            filter(form);
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (form instanceof HTMLFormElement && form.matches('[data-mh-filter-box]')) {
            event.preventDefault();
            filter(form);
        }
    });
})();
