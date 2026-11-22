// Fields shown only where a choice of the same form fits them (docs/design.md SEC-18): no price where
// nobody registers here, no nonmember's price for an event for members, and of a place only the one fact
// its type takes. An element marked data-mh-shown-when="name:value other" is hidden while a radio button
// of that name in its form is chosen with a value not listed, and shown while none is chosen or the one
// chosen is listed. A select of that name is read as a radio button is, its chosen option's value being
// the one chosen: no price or seat typed for a class, whose course states them. A check box of that name
// is read as a radio button is too: ticked, it is chosen with its value; unticked, it is chosen with no
// value, so an element shown for its value is hidden: no day to sign again by while nobody is asked to
// sign again. Where several check boxes share the name, as a list of doors does, the one whose value is
// listed is read: a door's line is shown only while that door is ticked. It is only an enhancement: with script off every field shows, and the frontend's
// server sends nothing that does not fit. It works on a form drawn in the page and on one a modal shows,
// stores nothing and talks to no address.
'use strict';

(() => {
    /**
     * Show or hide every marked element under a root, by the choices of its own form.
     *
     * @param {ParentNode} root Where to look.
     */
    const apply = (root) => {
        for (const element of root.querySelectorAll('[data-mh-shown-when]')) {
            const form = element.closest('form');
            const rule = element.getAttribute('data-mh-shown-when') || '';
            const split = rule.lastIndexOf(':');
            if (!form || split < 1) {
                continue;
            }
            const name = rule.slice(0, split);
            const values = rule.slice(split + 1).split(' ');
            const fields = Array.from(form.elements);
            const chosen = fields.find((field) => field instanceof HTMLInputElement && field.type === 'checkbox' && field.name === name && values.includes(field.value))
                || fields.find((field) =>
                    (field instanceof HTMLInputElement && field.type === 'radio' && field.name === name && field.checked)
                    || (field instanceof HTMLInputElement && field.type === 'checkbox' && field.name === name)
                    || (field instanceof HTMLSelectElement && field.name === name));
            const value = chosen instanceof HTMLInputElement && chosen.type === 'checkbox' && !chosen.checked ? '' : chosen?.value;
            element.hidden = chosen !== undefined && !values.includes(value);
        }
    };

    document.addEventListener('change', () => apply(document));
    new MutationObserver(() => apply(document)).observe(document.body, { childList: true, subtree: true });
    apply(document);
})();
