// Copy: a button marked data-mh-copy="<id>" puts the value of the field or text box with that id on the
// clipboard, and says for a moment whether it did. The button is drawn hidden and shown here, as the page
// is drawn and as a part that holds one is redrawn (the event mh:parts), so with script off no button is
// drawn that does nothing, and the field can still be selected and copied by hand. It keeps nothing,
// writes nothing to a browser store and talks to no address.
'use strict';

(() => {
    /** How long the button says what happened, in milliseconds. */
    const SAID = 2000;

    /**
     * Put a text on the clipboard, where the browser allows it.
     *
     * @param {string} text
     * @returns {Promise<boolean>} Whether it was copied.
     */
    const copy = async (text) => {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            return false;
        }
    };

    /** Show every Copy button, where the browser can copy. */
    const show = () => {
        for (const button of document.querySelectorAll('button[data-mh-copy]')) {
            if (navigator.clipboard) {
                button.hidden = false;
            }
        }
    };

    show();
    document.addEventListener('mh:parts', show);

    document.addEventListener('click', async (event) => {
        const button = event.target instanceof Element ? event.target.closest('button[data-mh-copy]') : null;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const field = document.getElementById(button.getAttribute('data-mh-copy') || '');
        if (!(field instanceof HTMLInputElement) && !(field instanceof HTMLTextAreaElement)) {
            return;
        }
        const copied = await copy(field.value);
        if (!copied) {
            field.select();
        }
        button.textContent = copied ? 'Copied' : 'Not copied';
        window.setTimeout(() => {
            button.textContent = 'Copy';
        }, SAID);
    });
})();
