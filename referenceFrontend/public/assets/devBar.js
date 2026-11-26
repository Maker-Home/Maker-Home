// The development bar with script (docs/design.md D236, R571; resources/views/components/dev-bar.blade.php),
// loaded on a development site alone. It makes the plain list at the foot of the page a strip fixed to
// the foot of the window, closed until it is opened: the strip's words become a button that opens and
// closes the list, and the page is given room for the strip so it covers nothing. Whether the list is
// open is kept in the browser, as one word and nothing else, for the next page. It loads nothing and
// talks to nothing.
//
// A call of the list opens in the modal (assets/modal.js) or as a page of its own
// (resources/views/devBar/call.blade.php; D275, R665). Each body there has a Copy button, which the page
// draws hidden: this script shows it, by a class on the root element, and copies the body's text when it
// is pressed, in the modal or on the page. It reads the text from the page as it is drawn, never markup.
'use strict';

(() => {
    /** How long a Copy button says it copied, in milliseconds. */
    const SAID = 2000;

    document.documentElement.classList.add('mh-devbar-script');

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

    document.addEventListener('click', async (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-mh-devbar-copy]') : null;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const body = document.getElementById(button.getAttribute('data-mh-devbar-copy') || '');
        if (!body) {
            return;
        }
        const copied = await copy(body.textContent || '');
        button.textContent = copied ? 'Copied' : 'Not copied';
        window.setTimeout(() => {
            button.textContent = 'Copy';
        }, SAID);
    });
})();

(() => {
    /** The key the choice to keep the bar open is kept under. */
    const KEPT = 'mhDevBarOpen';

    const bar = document.querySelector('[data-mh-devbar]');
    const summary = bar?.querySelector('[data-mh-devbar-summary]');
    const list = bar?.querySelector('[data-mh-devbar-list]');
    if (!bar || !summary || !list) {
        return;
    }

    /**
     * Whether the bar was left open on the page before; closed where the browser keeps nothing.
     *
     * @returns {boolean}
     */
    const keptOpen = () => {
        try {
            return window.localStorage.getItem(KEPT) === 'open';
        } catch {
            return false;
        }
    };

    /**
     * Keep whether the bar is open, where the browser allows it.
     *
     * @param {boolean} open
     */
    const keep = (open) => {
        try {
            window.localStorage.setItem(KEPT, open ? 'open' : 'closed');
        } catch {
            // A browser that keeps nothing opens the bar closed on the next page.
        }
    };

    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'mh-devbar__toggle';
    toggle.setAttribute('aria-controls', list.id);
    summary.replaceWith(toggle);
    toggle.append(summary);

    /**
     * Open or close the list.
     *
     * @param {boolean} open
     */
    const show = (open) => {
        list.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    toggle.addEventListener('click', () => {
        const open = list.hidden;
        show(open);
        keep(open);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !list.hidden && bar.contains(document.activeElement)) {
            show(false);
            keep(false);
            toggle.focus();
        }
    });

    bar.classList.add('mh-devbar--live');
    document.body.classList.add('mh-devbar-on');
    // The strip's height, read closed, so what stands above it (the Feedback button) clears it where its words wrap.
    const strip = bar.querySelector('.mh-devbar__strip');
    const measure = () => document.body.style.setProperty('--mh-devbar-strip', `${strip.offsetHeight}px`);
    measure();
    window.addEventListener('resize', measure);
    show(keptOpen());
})();
