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
// Two more marks keep a form's words and numbers with its choices, as the repeat form's "Repeat every 2
// weeks" does. A select marked data-mh-plural-of="name" says each option's data-mh-one while the number
// field of that name in its form holds 1, and its data-mh-many otherwise. A number field marked
// data-mh-value-by="name" with data-mh-values, a JSON object by value, takes the number listed for the
// choice of that name as the choice changes, until the person types in it; a choice not listed leaves it
// as it is. With script off the words stand as drawn and the number as drawn.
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

    /**
     * Say each marked select's options in the number's form, and give each marked number field the
     * number its choice lists, under a root.
     *
     * @param {ParentNode} root Where to look.
     * @param {Element|null} changed The field the person just changed, or null.
     */
    const follow = (root, changed) => {
        for (const select of root.querySelectorAll('select[data-mh-plural-of]')) {
            const number = select.form?.elements.namedItem(select.getAttribute('data-mh-plural-of') || '');
            if (!(number instanceof HTMLInputElement)) {
                continue;
            }
            const one = number.value.trim() === '1';
            for (const option of select.options) {
                const words = option.getAttribute(one ? 'data-mh-one' : 'data-mh-many');
                if (words !== null && option.textContent !== words) {
                    option.textContent = words;
                }
            }
        }
        for (const number of root.querySelectorAll('input[data-mh-value-by]')) {
            if (!(number instanceof HTMLInputElement) || number.dataset.mhTyped === '1' || !number.form) {
                continue;
            }
            const name = number.getAttribute('data-mh-value-by') || '';
            if (!(changed instanceof HTMLInputElement || changed instanceof HTMLSelectElement) || changed.name !== name || changed.form !== number.form) {
                continue;
            }
            let values = {};
            try {
                values = JSON.parse(number.getAttribute('data-mh-values') || '{}');
            } catch {
                continue;
            }
            const value = values[changed.value];
            if (typeof value === 'number' || typeof value === 'string') {
                number.value = String(value);
            }
        }
    };

    document.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mh-value-by')) {
            event.target.dataset.mhTyped = '1';
        }
        follow(document, null);
    });
    document.addEventListener('change', (event) => {
        apply(document);
        follow(document, event.target instanceof Element ? event.target : null);
    });
    new MutationObserver(() => {
        apply(document);
        follow(document, null);
    }).observe(document.body, { childList: true, subtree: true });
    apply(document);
    follow(document, null);
})();
