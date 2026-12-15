// The development bar with script (docs/design.md D236, R571; resources/views/features/shell/dev-bar.blade.php),
// loaded on a page that draws the bar. It makes the plain table at the foot of the page a strip fixed to the foot of the window,
// closed until it is opened: the strip's words become a button that opens and closes the list, and the
// page is given room for the strip so it covers nothing. It does so as the page loads and again each time
// the bar's part (#devBar) is drawn again (the event mh:parts), and takes the room back where the part
// then holds no bar, as after the choice of Preferences took it away in place. Whether the list is open is kept in the browser, as one word and nothing else, for
// the next page. It loads nothing and talks to nothing.
//
// It places each part of a bar on its timeline: the page draws a part's start and width as shares of its
// timeline, in percent, in the part's data attributes (data-mh-start, data-mh-width), since the content
// security policy allows no style attribute, and this script sets them on the element.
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

    /** The strip's height, read closed, so what stands above it (the Feedback button) clears it where its words wrap. */
    const measure = () => {
        const strip = document.querySelector('.mh-devbar--live .mh-devbar__strip');
        if (strip instanceof HTMLElement) {
            document.body.style.setProperty('--mh-devbar-strip', `${strip.offsetHeight}px`);
        }
    };

    /**
     * Place each part of the bar's timelines at its start, with its width.
     *
     * @param {Element} bar
     */
    const place = (bar) => {
        for (const part of bar.querySelectorAll('[data-mh-width]')) {
            if (part instanceof HTMLElement) {
                part.style.left = `${Number(part.dataset.mhStart) || 0}%`;
                part.style.width = `${Number(part.dataset.mhWidth) || 0}%`;
            }
        }
    };

    /**
     * Make the bar the page holds live: the strip, its button, and the room the page gives it. Where the
     * page holds no bar, as after the choice in Preferences took it away in place, the room is taken back.
     */
    const live = () => {
        const bar = document.querySelector('[data-mh-devbar]');
        const summary = bar?.querySelector('[data-mh-devbar-summary]');
        const list = bar?.querySelector('[data-mh-devbar-list]');
        if (!bar || !summary || !list) {
            document.body.classList.remove('mh-devbar-on');
            document.body.style.removeProperty('--mh-devbar-strip');
            return;
        }
        if (bar.classList.contains('mh-devbar--live')) {
            return;
        }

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
        bar.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !list.hidden) {
                show(false);
                keep(false);
                toggle.focus();
            }
        });

        place(bar);
        bar.classList.add('mh-devbar--live');
        document.body.classList.add('mh-devbar-on');
        measure();
        show(keptOpen());
    };

    window.addEventListener('resize', measure);
    // The choice of Preferences draws the bar's part (#devBar) again in place (assets/parts.js).
    document.addEventListener('mh:parts', (event) => {
        if (event instanceof CustomEvent && Array.isArray(event.detail?.ids) && event.detail.ids.includes('devBar')) {
            live();
        }
    });
    live();
})();
