// A set chosen from many, as one line of pills (resources/views/components/pills-field.blade.php,
// docs/codingStandards.md, Pages), on the pages that draw one, which load this file. A line is marked
// data-mh-pills with its key and data-mh-pills-search with the address of its search page; it holds its
// pills (data-mh-pill, each with its remove mark, data-mh-pill-remove), "None" (data-mh-pills-none), a
// <template> of a pill for each type of thing (data-mh-pill-template), the add control
// (data-mh-pills-add) and the panel under it (data-mh-pills-panel) with its box (data-mh-pills-find) and
// its results (data-mh-pills-results).
//
// A remove mark takes its pill out. The add control opens the panel and puts the focus in its box; as the
// person types, after a pause, it asks assets/parts.js, the one script that reads an answer as a document,
// for the results of the search page for the words (the event mh:read, the element marked
// data-mh-pick-results), cleaned of what would run, and moves them into the panel, leaving out what the
// line holds already. The results are a listbox: the focus stays in the box, Down and Up move the choice
// and the box names it, Enter adds the one chosen, a press on one adds it, and Escape or a press outside
// closes the panel and puts the focus back on the add control. A thing added is a pill copied from the
// template of its type, its id written in for the template's mark in each field's name and value, its
// name and type set as text. Nothing is built from text and nothing in an answer runs.
//
// After each add and remove the line sends the event mh:rows-changed, which bubbles, so the record's head
// counts the form changed (public/assets/recordHead.js). An element marked data-mh-pills-shown with a
// line's key is shown only while that line holds a pill, and an element marked data-mh-pill-of with
// "<key>:<id>" (what one chosen thing does beyond being chosen) only while that thing is on its line, its
// fields disabled while it is hidden; a thing added again that has such an element leaves to it the
// fields it holds. With script off the remove mark and the add control are buttons of the form, and the
// server draws the form again or opens the search page. It keeps nothing and talks to no address but the
// frontend's own.
'use strict';

(() => {
    if (window.mhPillsField === true) {
        return;
    }
    window.mhPillsField = true;

    /** How long typing pauses before the search page is asked, in milliseconds. */
    const PAUSE = 250;

    /** The mark a template carries where the thing's id goes (App\Support\Kit\Pills::ID). */
    const ID = '{id}';

    /** The attributes of a template that carry the id. */
    const NAMED = ['name', 'value', 'data-mh-pill'];

    /**
     * The line an element stands in.
     *
     * @param {Element|null} element
     * @returns {HTMLElement|null}
     */
    const lineOf = (element) => {
        const line = element?.closest('[data-mh-pills]');
        return line instanceof HTMLElement ? line : null;
    };

    /**
     * The ids the line holds.
     *
     * @param {HTMLElement} line
     * @returns {string[]}
     */
    const idsOf = (line) => Array.from(line.querySelectorAll('[data-mh-pills-list] > [data-mh-pill]')).map((pill) => pill.getAttribute('data-mh-pill') || '');

    /**
     * Show "None" or the list, and every element that follows the line, as the line now stands.
     *
     * @param {HTMLElement} line
     */
    const showState = (line) => {
        const key = line.getAttribute('data-mh-pills') || '';
        const ids = idsOf(line);
        const none = line.querySelector('[data-mh-pills-none]');
        const list = line.querySelector('[data-mh-pills-list]');
        if (none instanceof HTMLElement) {
            none.hidden = ids.length > 0;
        }
        if (list instanceof HTMLElement) {
            list.hidden = ids.length === 0;
        }
        const form = line.closest('form') || document;
        for (const shown of form.querySelectorAll('[data-mh-pills-shown]')) {
            if (shown instanceof HTMLElement && shown.getAttribute('data-mh-pills-shown') === key) {
                shown.hidden = ids.length === 0;
            }
        }
        for (const own of form.querySelectorAll('[data-mh-pill-of]')) {
            const [ofKey, ofId] = (own.getAttribute('data-mh-pill-of') || '').split(':');
            if (!(own instanceof HTMLElement) || ofKey !== key) {
                continue;
            }
            const held = ids.includes(ofId);
            own.hidden = !held;
            for (const field of own.querySelectorAll('input, select, textarea')) {
                if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement) {
                    field.disabled = !held;
                }
            }
        }
    };

    /**
     * Tell the page the line changed.
     *
     * @param {HTMLElement} line
     */
    const changed = (line) => {
        showState(line);
        line.dispatchEvent(new CustomEvent('mh:rows-changed', { bubbles: true }));
    };

    /**
     * The parts of a line's panel.
     *
     * @param {HTMLElement} line
     * @returns {{add: HTMLButtonElement, panel: HTMLElement, find: HTMLInputElement, results: HTMLElement}|null}
     */
    const panelOf = (line) => {
        const add = line.querySelector('[data-mh-pills-add]');
        const panel = line.querySelector('[data-mh-pills-panel]');
        const find = line.querySelector('[data-mh-pills-find]');
        const results = line.querySelector('[data-mh-pills-results]');
        if (!(add instanceof HTMLButtonElement) || !(panel instanceof HTMLElement) || !(find instanceof HTMLInputElement) || !(results instanceof HTMLElement)) {
            return null;
        }
        return { add, panel, find, results };
    };

    /**
     * The options shown in a panel.
     *
     * @param {HTMLElement} results
     * @returns {HTMLElement[]}
     */
    const optionsOf = (results) => Array.from(results.querySelectorAll('[data-mh-pick]')).filter((option) => option instanceof HTMLElement && !option.hidden);

    /**
     * Choose one option, or none.
     *
     * @param {HTMLElement} line
     * @param {HTMLElement|null} option
     */
    const choose = (line, option) => {
        const parts = panelOf(line);
        if (parts === null) {
            return;
        }
        for (const one of optionsOf(parts.results)) {
            one.setAttribute('aria-selected', one === option ? 'true' : 'false');
        }
        if (option === null) {
            parts.find.removeAttribute('aria-activedescendant');
            return;
        }
        parts.find.setAttribute('aria-activedescendant', option.id);
        option.scrollIntoView({ block: 'nearest' });
    };

    /** The search asked last, by line, so an older answer is dropped. */
    const asked = new WeakMap();

    /**
     * Ask the search page for the words, and put its results in the panel.
     *
     * @param {HTMLElement} line
     */
    const search = (line) => {
        const parts = panelOf(line);
        const base = line.getAttribute('data-mh-pills-search') || '';
        if (parts === null || base === '') {
            return;
        }
        const address = new URL(base, window.location.href);
        address.searchParams.set('q', parts.find.value.trim());
        const mine = (asked.get(line) || 0) + 1;
        asked.set(line, mine);
        const read = new CustomEvent('mh:read', {
            detail: {
                address: address.href,
                select: '[data-mh-pick-results]',
                taken: false,
                answer: (found) => {
                    if (asked.get(line) !== mine || !(found instanceof HTMLElement)) {
                        return;
                    }
                    const held = idsOf(line);
                    parts.results.replaceChildren(...Array.from(found.childNodes));
                    let at = 0;
                    for (const element of parts.results.querySelectorAll('[id]')) {
                        element.removeAttribute('id');
                    }
                    for (const option of parts.results.querySelectorAll('[data-mh-pick]')) {
                        if (!(option instanceof HTMLElement)) {
                            continue;
                        }
                        option.id = `${line.id}-option-${at}`;
                        at += 1;
                        option.hidden = held.includes(option.getAttribute('data-id') || '');
                        for (const link of option.querySelectorAll('a')) {
                            link.tabIndex = -1;
                        }
                    }
                    parts.find.setAttribute('aria-expanded', 'true');
                    choose(line, null);
                },
            },
        });
        document.dispatchEvent(read);
    };

    /**
     * Open a line's panel, or close it.
     *
     * @param {HTMLElement} line
     * @param {boolean} open
     */
    const openPanel = (line, open) => {
        const parts = panelOf(line);
        if (parts === null) {
            return;
        }
        parts.panel.hidden = !open;
        parts.add.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            parts.find.value = '';
            parts.find.focus();
            search(line);
        } else {
            parts.find.setAttribute('aria-expanded', 'false');
            parts.results.replaceChildren();
        }
    };

    /**
     * Add a thing to its line, from the template of its type.
     *
     * @param {HTMLElement} line
     * @param {HTMLElement} option The result picked.
     */
    const pick = (line, option) => {
        const id = option.getAttribute('data-id') || '';
        const name = option.getAttribute('data-name') || '';
        const type = option.getAttribute('data-type') || '';
        const list = line.querySelector('[data-mh-pills-list]');
        if (id === '' || !(list instanceof HTMLElement) || idsOf(line).includes(id)) {
            return;
        }
        const templates = Array.from(line.querySelectorAll('template[data-mh-pill-template]'));
        const template = templates.find((one) => one.getAttribute('data-mh-pill-template') === type)
            || templates.find((one) => one.getAttribute('data-mh-pill-template') === '');
        if (!(template instanceof HTMLTemplateElement)) {
            return;
        }
        const copy = template.content.cloneNode(true);
        for (const element of copy.querySelectorAll('*')) {
            for (const attribute of NAMED) {
                const value = element.getAttribute(attribute);
                if (value !== null && value.includes(ID)) {
                    element.setAttribute(attribute, value.split(ID).join(id));
                }
            }
        }
        const words = copy.querySelector('[data-mh-pill-words]');
        if (words instanceof HTMLInputElement) {
            words.value = name;
        }
        const shown = copy.querySelector('[data-mh-pill-name]');
        if (shown instanceof HTMLElement) {
            shown.textContent = name;
        }
        const remove = copy.querySelector('[data-mh-pill-remove]');
        if (remove instanceof HTMLElement) {
            remove.setAttribute('aria-label', `Remove ${name}`);
        }
        const key = line.getAttribute('data-mh-pills') || '';
        const form = line.closest('form') || document;
        const own = Array.from(form.querySelectorAll('[data-mh-pill-of]')).find((element) => element.getAttribute('data-mh-pill-of') === `${key}:${id}`);
        if (own instanceof HTMLElement) {
            const ownNames = new Set(Array.from(own.querySelectorAll('[name]')).map((field) => field.getAttribute('name')));
            for (const field of copy.querySelectorAll('input[type="hidden"][name]')) {
                if (ownNames.has(field.getAttribute('name')) && !field.hasAttribute('data-mh-pill-words')) {
                    field.remove();
                }
            }
        }
        list.append(copy);
        option.hidden = true;
        changed(line);
    };

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const remove = target?.closest('[data-mh-pill-remove]');
        const line = lineOf(target);
        if (remove instanceof HTMLElement && line !== null) {
            event.preventDefault();
            const pill = remove.closest('[data-mh-pill]');
            const next = pill?.nextElementSibling?.querySelector('[data-mh-pill-remove]') || line.querySelector('[data-mh-pills-add]');
            pill?.remove();
            changed(line);
            if (next instanceof HTMLElement) {
                next.focus();
            }
            return;
        }
        const add = target?.closest('[data-mh-pills-add]');
        if (add instanceof HTMLButtonElement && line !== null) {
            event.preventDefault();
            openPanel(line, add.getAttribute('aria-expanded') !== 'true');
            return;
        }
        const option = target?.closest('[data-mh-pick]');
        if (option instanceof HTMLElement && line !== null && option.closest('[data-mh-pills-results]') !== null) {
            event.preventDefault();
            pick(line, option);
            panelOf(line)?.find.focus();
            return;
        }
        for (const open of document.querySelectorAll('[data-mh-pills-panel]:not([hidden])')) {
            const openLine = lineOf(open);
            if (openLine !== null && openLine !== line) {
                openPanel(openLine, false);
            }
        }
    });

    /** The pause before each line's search, by line. */
    const pauses = new WeakMap();

    document.addEventListener('input', (event) => {
        const find = event.target instanceof Element ? event.target.closest('[data-mh-pills-find]') : null;
        const line = lineOf(find);
        if (line === null) {
            return;
        }
        window.clearTimeout(pauses.get(line));
        pauses.set(line, window.setTimeout(() => search(line), PAUSE));
    });

    document.addEventListener('keydown', (event) => {
        const find = event.target instanceof Element ? event.target.closest('[data-mh-pills-find]') : null;
        const line = lineOf(find);
        const parts = line === null ? null : panelOf(line);
        if (line === null || parts === null) {
            return;
        }
        const options = optionsOf(parts.results);
        const at = options.findIndex((option) => option.getAttribute('aria-selected') === 'true');
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (options.length > 0) {
                const step = event.key === 'ArrowDown' ? 1 : -1;
                choose(line, options[at < 0 ? (step > 0 ? 0 : options.length - 1) : (at + step + options.length) % options.length]);
            }
        } else if (event.key === 'Enter') {
            // Enter in the box adds the one chosen, and never sends the form.
            event.preventDefault();
            event.stopPropagation();
            if (at >= 0) {
                pick(line, options[at]);
                choose(line, null);
            }
        } else if (event.key === 'Escape') {
            event.preventDefault();
            openPanel(line, false);
            parts.add.focus();
        }
    });

    /** Draw every line on the page as it stands. */
    const showAll = () => {
        for (const line of document.querySelectorAll('[data-mh-pills]')) {
            if (line instanceof HTMLElement) {
                showState(line);
            }
        }
    };
    document.addEventListener('mh:parts', showAll);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', showAll);
    } else {
        showAll();
    }
})();
