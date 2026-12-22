// The key "/" for the system's search (docs/design.md D212), on every page of the admin's and the
// member's areas. Pressed outside a field, it puts the focus in the header's box (<x-search-box>, marked
// data-mh-search) where it is drawn, or else in the results page's own box (marked data-mh-search-page),
// or else opens the header's search bar (components/search-bar.blade.php), which holds the same box
// where the header has no room for it, and puts the focus in its field. Every box is the kit's combobox
// (<x-combobox>), whose script, public/assets/combobox.js, searches as a person types. It keeps nothing
// and talks to no address.
'use strict';

(() => {
    /**
     * The field of a box, where it is drawn, so the focus can be put in it.
     *
     * @param {string} mark The attribute that marks the box's form.
     * @returns {HTMLInputElement|null}
     */
    const drawnField = (mark) => {
        const field = document.querySelector(`form[${mark}] input[type="search"]`);
        return field instanceof HTMLInputElement && field.getClientRects().length > 0 && !field.disabled ? field : null;
    };

    document.addEventListener('keydown', (event) => {
        if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey || event.defaultPrevented) {
            return;
        }
        if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable]')) {
            return;
        }
        const field = drawnField('data-mh-search') || drawnField('data-mh-search-page');
        if (field !== null) {
            event.preventDefault();
            field.focus();
            return;
        }
        const bar = document.querySelector('details.mh-search-bar');
        if (bar instanceof HTMLDetailsElement && bar.getClientRects().length > 0) {
            event.preventDefault();
            bar.open = true;
            bar.querySelector('input[type="search"]')?.focus();
        }
    });
})();
