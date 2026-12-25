// A set chosen from many, as one line of pills (resources/views/components/pills-field.blade.php,
// docs/reference/frontend.md, Fields), on the pages that draw one, which load this file. A line is marked
// data-mh-pills with its key; it holds its
// pills (data-mh-pill, each with its remove mark, data-mh-pill-remove), "None" (data-mh-pills-none), a
// <template> of a pill for each type of thing (data-mh-pill-template), the add control
// (data-mh-pills-add) and the panel under it (data-mh-pills-panel) with its combobox.
//
// A remove mark takes its pill out. The add control opens the panel and puts the focus in its box, the
// kit's combobox (<x-combobox picks="many">, public/assets/combobox.js), which asks the search page for
// its first things as it takes the focus, and for the words as the person types, and hands each thing
// picked to the line (the event mh:combobox-pick); what the line holds already is hidden from its rows
// (the event mh:combobox-rows). Escape, or a press outside, closes the panel and puts the focus back on
// the add control. A thing added is a pill copied from the template of its type, its id written in for
// the template's mark in each field's name and value, its name and type set as text. Nothing is built
// from text.
//
// After each add and remove the line sends the event mh:rows-changed, which bubbles, so the record's head
// counts the form changed (public/assets/recordHead.js). An element marked data-mh-pills-shown with a
// line's key is shown only while that line holds a pill, and an element marked data-mh-pill-of with
// "<key>:<id>" (what one chosen thing does beyond being chosen) only while that thing is on its line, its
// fields disabled while it is hidden; a thing added again that has such an element leaves to it the
// fields it holds. With script off the remove mark and the add control are buttons of the form, and the
// server draws the form again or opens the search page. It keeps nothing and talks to no address.
'use strict';

(() => {
    if (window.mhPillsField === true) {
        return;
    }
    window.mhPillsField = true;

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
     * @returns {{add: HTMLButtonElement, panel: HTMLElement, find: HTMLInputElement}|null}
     */
    const panelOf = (line) => {
        const add = line.querySelector('[data-mh-pills-add]');
        const panel = line.querySelector('[data-mh-pills-panel]');
        const find = panel?.querySelector('[data-mh-combobox-field]');
        if (!(add instanceof HTMLButtonElement) || !(panel instanceof HTMLElement) || !(find instanceof HTMLInputElement)) {
            return null;
        }
        return { add, panel, find };
    };

    /**
     * Open a line's panel, putting the focus in its box, or close it.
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
        parts.find.value = '';
        if (open) {
            parts.find.focus();
        }
    };

    /**
     * Add a thing to its line, from the template of its type.
     *
     * @param {HTMLElement} line
     * @param {{id: string, name: string, type: string}} thing The thing picked.
     */
    const pick = (line, thing) => {
        const { id, name, type } = thing;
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
        for (const open of document.querySelectorAll('[data-mh-pills-panel]:not([hidden])')) {
            const openLine = lineOf(open);
            if (openLine !== null && openLine !== line) {
                openPanel(openLine, false);
            }
        }
    });

    document.addEventListener('mh:combobox-pick', (event) => {
        const line = lineOf(event.target instanceof Element ? event.target : null);
        const thing = event instanceof CustomEvent ? event.detail : null;
        if (line !== null && thing !== null && typeof thing.id === 'string') {
            pick(line, { id: thing.id, name: String(thing.name || ''), type: String(thing.type || '') });
        }
    });

    document.addEventListener('mh:combobox-rows', (event) => {
        const line = lineOf(event.target instanceof Element ? event.target : null);
        if (line === null || !(event.target instanceof Element)) {
            return;
        }
        const held = idsOf(line);
        for (const row of event.target.querySelectorAll('[data-mh-combobox-list] [data-mh-combobox-option]')) {
            if (row instanceof HTMLElement) {
                row.hidden = held.includes(row.getAttribute('data-id') || '');
            }
        }
    });

    document.addEventListener('keydown', (event) => {
        const line = lineOf(event.target instanceof Element ? event.target : null);
        const parts = line === null ? null : panelOf(line);
        if (line !== null && parts !== null && event.target === parts.find && event.key === 'Escape') {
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
