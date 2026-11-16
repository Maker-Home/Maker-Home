// Search as a person types (docs/design.md D212), in two places, each an enhancement of a plain form
// that sends its words to the area's results page, so with script off Enter opens that page.
//
// The words typed are sent in the body of a POST to the results page's own address, with the forgery
// secret the page's sign-out form carries, so no address the browser keeps, and no line of a log that
// writes addresses, holds them. Only the plain form, sent with Enter or with script off, opens the page
// by an address that holds the words, which a person may keep or share.
//
// The box in the header (form[data-mh-search]). After a pause and from two characters, it fetches the
// results page from the frontend, reads the answer as a document, takes the element marked
// data-mh-search-results and moves its nodes under the box, into the element marked
// data-mh-search-under, as the modal's script does. Nothing is built from text, and a script in the
// answer never runs. An id in the moved nodes is given a prefix, so it is never the same as one of the
// page's, and what names it follows. There the groups (marked data-mh-search-group) go into one list,
// a listbox whose groups are named by their headings and whose lines (each link marked
// data-mh-search-result, and every other line, which cannot be chosen) are its options; what the page
// says beside the groups, such as that search is not working, stands above the list, and a foot under
// it says which keys move and open. The focus never leaves the box: Down and Up move the choice through
// the lines and wrap, and the box names the chosen line; Enter opens the chosen line, or sends the form
// with none chosen; Escape closes the list and empties the box; a press outside closes it.
//
// The results page's own form (form[data-mh-search-page]), at every width. As a person types in it,
// after the same pause and from two characters, it fetches the page for the words, puts the results in
// place of the page's own, and sets the address to the page's for the words, once the person stops.
//
// "/" pressed outside a field puts the focus in the header's box, or in the page's field where the box
// is not shown. A newer word typed drops the answer to an older one. It keeps nothing and talks to no
// address but the frontend's own.
'use strict';

(() => {
    if (typeof fetch !== 'function' || typeof DOMParser !== 'function' || typeof AbortController !== 'function') {
        return;
    }

    /** How long typing pauses before the page is asked, in milliseconds. */
    const PAUSE = 300;

    /** The fewest characters a search is asked with, as the results page holds. */
    const FEWEST = 2;

    /** The prefix given to an id in what is moved under the box. */
    const PREFIX = 'under-';

    /** The words of the foot of the list under the box. */
    const FOOT = '↑ ↓ to move · Enter to open';

    /**
     * Something that asks the results page for words, and drops what it asked before when asked again.
     *
     * @param {HTMLFormElement} form The form whose action is the results page.
     * @returns {(words: string) => Promise<{results: HTMLElement, address: string}|null>} Resolves to
     *     the page's results and the page's own address for the words, or to null where the answer was dropped for newer
     *     words, was not a page of the frontend's, or the frontend could not be reached.
     */
    const asker = (form) => {
        /** The fetch under way, which a newer word drops. */
        let asking = null;
        return async (words) => {
            const action = new URL(form.action, window.location.href);
            if (action.origin !== window.location.origin) {
                return null;
            }
            const address = new URL(action.href);
            address.searchParams.set('search', words);
            const body = new URLSearchParams({ search: words });
            const secret = document.querySelector('input[name="_token"]');
            if (secret instanceof HTMLInputElement && secret.value !== '') {
                body.set('_token', secret.value);
            }
            if (asking) {
                asking.abort();
            }
            const mine = new AbortController();
            asking = mine;
            try {
                const answer = await fetch(action.href, { method: 'POST', body, headers: { Accept: 'text/html' }, credentials: 'same-origin', signal: mine.signal });
                if (!(answer.headers.get('Content-Type') || '').startsWith('text/html')) {
                    return null;
                }
                const page = new DOMParser().parseFromString(await answer.text(), 'text/html');
                const results = page.querySelector('[data-mh-search-results]');
                if (asking !== mine || !(results instanceof HTMLElement)) {
                    return null;
                }
                return { results, address: address.href };
            } catch {
                // Dropped for newer words, or the frontend could not be reached: the next word typed asks again.
                return null;
            } finally {
                if (asking === mine) {
                    asking = null;
                }
            }
        };
    };

    /**
     * Call a function with the words typed in a field, after the pause and from the fewest characters.
     *
     * @param {HTMLInputElement} input The field.
     * @param {(words: string) => void} then Called with the words, trimmed.
     * @param {() => void} tooFew Called at once when fewer characters are typed.
     */
    const afterPause = (input, then, tooFew) => {
        let pausing = null;
        input.addEventListener('input', () => {
            window.clearTimeout(pausing);
            const words = input.value.trim();
            if (words.length < FEWEST) {
                tooFew();
                return;
            }
            pausing = window.setTimeout(() => then(words), PAUSE);
        });
    };

    /**
     * Whether an element is drawn, so the focus can be put in it.
     *
     * @param {HTMLElement} element The element.
     * @returns {boolean}
     */
    const drawn = (element) => element.getClientRects().length > 0;

    const box = document.querySelector('form[data-mh-search]');
    const under = box ? box.querySelector('[data-mh-search-under]') : null;
    const boxInput = box ? box.querySelector('input[name="search"]') : null;
    const boxReady = box instanceof HTMLFormElement && under instanceof HTMLElement && boxInput instanceof HTMLInputElement;

    if (boxReady) {
        const ask = asker(box);

        /** The list of the groups under the box, which the box controls, kept from the start so the box always names it. */
        const list = document.createElement('div');
        list.id = under.id + 'List';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', 'Results');
        list.hidden = true;
        under.replaceChildren(list);

        /** The line chosen with the keys, if any. */
        let chosen = null;

        boxInput.setAttribute('role', 'combobox');
        boxInput.setAttribute('aria-autocomplete', 'list');
        boxInput.setAttribute('aria-expanded', 'false');
        boxInput.setAttribute('aria-controls', list.id);

        /**
         * The lines under the box that can be chosen, in order.
         *
         * @returns {HTMLAnchorElement[]}
         */
        const lines = () => Array.from(under.querySelectorAll('a[data-mh-search-result]'));

        /**
         * Choose a line, or none, and have the box name it.
         *
         * @param {HTMLAnchorElement|null} line The line, or null for none.
         */
        const choose = (line) => {
            if (chosen) {
                chosen.classList.remove('is-chosen');
                chosen.setAttribute('aria-selected', 'false');
            }
            chosen = line;
            if (!line) {
                boxInput.removeAttribute('aria-activedescendant');
                return;
            }
            line.classList.add('is-chosen');
            line.setAttribute('aria-selected', 'true');
            boxInput.setAttribute('aria-activedescendant', line.id);
            line.scrollIntoView({ block: 'nearest' });
        };

        /**
         * Close what is under the box.
         */
        const close = () => {
            choose(null);
            under.hidden = true;
            list.replaceChildren();
            list.hidden = true;
            under.replaceChildren(list);
            boxInput.setAttribute('aria-expanded', 'false');
        };

        /**
         * Give the roles of a list to a group moved under the box: the group named by its heading, the
         * heading and what holds the lines drawn for their words alone, each line an option.
         *
         * @param {HTMLElement} group The group.
         */
        const listGroup = (group) => {
            group.setAttribute('role', 'group');
            for (const holder of group.children) {
                holder.setAttribute('role', 'none');
            }
            for (const heading of group.querySelectorAll('h2, h3, h4')) {
                heading.setAttribute('role', 'presentation');
            }
            for (const line of group.querySelectorAll('.list-group-item')) {
                line.setAttribute('role', 'option');
                line.setAttribute('aria-selected', 'false');
                if (line.matches('a[data-mh-search-result]')) {
                    line.tabIndex = -1;
                } else {
                    line.setAttribute('aria-disabled', 'true');
                }
            }
        };

        /**
         * Show the page's results under the box: what it says above, the groups in one list, the foot.
         *
         * @param {HTMLElement} results The results element of the page fetched.
         */
        const show = (results) => {
            const nodes = Array.from(results.childNodes).map((node) => document.adoptNode(node));
            const notes = document.createElement('div');
            notes.className = 'mh-search__notes';
            choose(null);
            list.replaceChildren();
            for (const node of nodes) {
                if (node instanceof HTMLElement && node.hasAttribute('data-mh-search-group')) {
                    list.append(node);
                } else if (node instanceof HTMLElement) {
                    notes.append(node);
                }
            }
            for (const named of [...notes.querySelectorAll('[id]'), ...list.querySelectorAll('[id]')]) {
                named.id = PREFIX + named.id;
            }
            for (const naming of [...notes.querySelectorAll('[aria-labelledby]'), ...list.querySelectorAll('[aria-labelledby]')]) {
                naming.setAttribute('aria-labelledby', PREFIX + naming.getAttribute('aria-labelledby'));
            }
            for (const group of list.children) {
                listGroup(group);
            }
            under.replaceChildren(notes, list);
            const all = lines();
            all.forEach((line, at) => {
                line.id = PREFIX + 'line' + at;
            });
            if (all.length > 0) {
                const foot = document.createElement('div');
                foot.className = 'mh-search__foot';
                foot.textContent = FOOT;
                under.append(foot);
            }
            list.hidden = list.children.length === 0;
            under.hidden = notes.children.length === 0 && list.hidden;
            boxInput.setAttribute('aria-expanded', list.hidden ? 'false' : 'true');
        };

        afterPause(boxInput, async (words) => {
            const found = await ask(words);
            if (found && boxInput.value.trim() === words) {
                show(found.results);
            }
        }, close);

        boxInput.addEventListener('input', () => choose(null));

        boxInput.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                if (!under.hidden || boxInput.value !== '') {
                    event.preventDefault();
                    close();
                    boxInput.value = '';
                }
                return;
            }
            if (event.key === 'Enter') {
                if (chosen && !under.hidden) {
                    event.preventDefault();
                    chosen.click();
                }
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
            const at = all.indexOf(chosen);
            if (event.key === 'ArrowDown') {
                choose(all[(at + 1) % all.length]);
            } else {
                choose(all[at <= 0 ? all.length - 1 : at - 1]);
            }
        });

        // A press on the list keeps the focus in the box; a press on a line still opens it.
        under.addEventListener('mousedown', (event) => event.preventDefault());

        document.addEventListener('click', (event) => {
            if (!box.contains(event.target)) {
                close();
            }
        });

        box.addEventListener('focusout', (event) => {
            if (event.relatedTarget instanceof Node && !box.contains(event.relatedTarget)) {
                close();
            }
        });
    }

    const pageForm = document.querySelector('form[data-mh-search-page]');
    const pageInput = pageForm ? pageForm.querySelector('input[name="search"]') : null;
    const pageReady = pageForm instanceof HTMLFormElement && pageInput instanceof HTMLInputElement;

    if (pageReady) {
        const ask = asker(pageForm);
        afterPause(pageInput, async (words) => {
            const found = await ask(words);
            const current = document.querySelector('[data-mh-search-results]');
            if (!found || pageInput.value.trim() !== words || !(current instanceof HTMLElement)) {
                return;
            }
            current.replaceWith(document.adoptNode(found.results));
            window.history.replaceState(null, '', found.address);
        }, () => {});
    }

    document.addEventListener('keydown', (event) => {
        if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey || event.defaultPrevented) {
            return;
        }
        if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable]')) {
            return;
        }
        const field = boxReady && drawn(boxInput) ? boxInput : (pageReady && drawn(pageInput) ? pageInput : null);
        if (field) {
            event.preventDefault();
            field.focus();
        }
    });
})();
