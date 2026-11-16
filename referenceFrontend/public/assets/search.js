// The search box in the header shows what it finds under itself as a person types (docs/design.md D212).
// The box is a plain form that sends its words to the area's results page, so with script off Enter
// opens that page, and this file is only an enhancement of it. As a person types, after a pause and from
// two characters, it fetches that same page from the frontend, reads the answer as a document, takes the
// element marked data-mh-search-results and moves its nodes into the element under the box marked
// data-mh-search-under, as the modal's script does. Nothing is built from text, and a script in the
// answer never runs. An id in the moved nodes is given a prefix, so it is never the same as one of the
// page's, and what names it follows.
//
// The arrow keys move from the box into the lines and through them, and back up into the box; Enter on a
// line opens it, and Enter in the box opens the results page. Escape, a press outside, or the focus
// moving on past the box and its lines closes them. A newer word typed drops the answer to an older one. It
// keeps nothing and talks to no address but the frontend's own.
'use strict';

(() => {
    const form = document.querySelector('form[data-mh-search]');
    const under = form ? form.querySelector('[data-mh-search-under]') : null;
    const input = form ? form.querySelector('input[name="search"]') : null;
    if (!(form instanceof HTMLFormElement) || !(under instanceof HTMLElement) || !(input instanceof HTMLInputElement)
        || typeof fetch !== 'function' || typeof DOMParser !== 'function' || typeof AbortController !== 'function') {
        return;
    }

    /** How long typing pauses before the page is asked, in milliseconds. */
    const PAUSE = 250;

    /** The fewest characters a search is asked with, as the results page holds. */
    const FEWEST = 2;

    /** The prefix given to an id in what is moved under the box. */
    const PREFIX = 'under-';

    /** The pause under way, if any. */
    let pausing = null;

    /** The fetch under way, which a newer word drops. */
    let asking = null;

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', under.id);

    /**
     * The lines under the box that can be opened, in order.
     *
     * @returns {HTMLAnchorElement[]}
     */
    const lines = () => Array.from(under.querySelectorAll('a[href]'));

    /**
     * Close what is under the box, and drop any answer still to come.
     */
    const close = () => {
        if (asking) {
            asking.abort();
            asking = null;
        }
        under.hidden = true;
        under.replaceChildren();
        input.setAttribute('aria-expanded', 'false');
    };

    /**
     * Show nodes under the box, each id given the prefix and every reference to one followed.
     *
     * @param {Node[]} nodes The nodes, adopted into this document.
     */
    const show = (nodes) => {
        under.replaceChildren(...nodes);
        for (const named of under.querySelectorAll('[id]')) {
            named.id = PREFIX + named.id;
        }
        for (const naming of under.querySelectorAll('[aria-labelledby]')) {
            naming.setAttribute('aria-labelledby', PREFIX + naming.getAttribute('aria-labelledby'));
        }
        under.hidden = nodes.length === 0;
        input.setAttribute('aria-expanded', under.hidden ? 'false' : 'true');
    };

    /**
     * Ask the results page for words, and show what it found under the box.
     *
     * @param {string} words The words typed.
     */
    const ask = async (words) => {
        const address = new URL(form.action, window.location.href);
        if (address.origin !== window.location.origin) {
            return;
        }
        address.searchParams.set('search', words);
        if (asking) {
            asking.abort();
        }
        const mine = new AbortController();
        asking = mine;
        try {
            const answer = await fetch(address.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin', signal: mine.signal });
            if (!(answer.headers.get('Content-Type') || '').startsWith('text/html')) {
                return;
            }
            const page = new DOMParser().parseFromString(await answer.text(), 'text/html');
            const results = page.querySelector('[data-mh-search-results]');
            if (asking !== mine || !(results instanceof HTMLElement) || input.value.trim() !== words) {
                return;
            }
            show(Array.from(results.childNodes).map((node) => document.adoptNode(node)));
        } catch {
            // Dropped for newer words, or the frontend could not be reached: the next word typed asks again.
        } finally {
            if (asking === mine) {
                asking = null;
            }
        }
    };

    input.addEventListener('input', () => {
        window.clearTimeout(pausing);
        const words = input.value.trim();
        if (words.length < FEWEST) {
            close();
            return;
        }
        pausing = window.setTimeout(() => ask(words), PAUSE);
    });

    form.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !under.hidden) {
            event.preventDefault();
            close();
            input.focus();
            return;
        }
        if ((event.key !== 'ArrowDown' && event.key !== 'ArrowUp') || under.hidden) {
            return;
        }
        const all = lines();
        if (all.length === 0) {
            return;
        }
        event.preventDefault();
        const at = all.indexOf(document.activeElement);
        if (event.key === 'ArrowDown') {
            all[Math.min(at + 1, all.length - 1)].focus();
        } else if (at <= 0) {
            input.focus();
        } else {
            all[at - 1].focus();
        }
    });

    document.addEventListener('click', (event) => {
        if (!form.contains(event.target)) {
            close();
        }
    });

    form.addEventListener('focusout', (event) => {
        if (event.relatedTarget instanceof Node && !form.contains(event.relatedTarget)) {
            close();
        }
    });
})();
