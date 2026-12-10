// The permissions component, in place (docs/design.md PRM-3; resources/views/features/permissions/permissions.blade.php),
// loaded by the scripts slot of each page that draws it or opens a modal that does. It starts each component
// drawn with the page, in a modal (mh:modal-shown) or in a part redrawn in place (mh:parts), once. For each component marked data-mh-perms it shows the
// toolbar, the cards' All and None, and the cards' titles and the rows' names as buttons, which work by
// script alone, and closes every row. On a form it enables each cell's and tick's box, but those the maker can't use, and keeps
// them true to the single boxes under them: ticked when all are ticked, half-ticked when some are. A box
// sets every single box under it that can be used; the tick before a row's name sets its four cells and
// none of its extra ticks; All and None on a card set every single box of its rows, and are disabled while
// a search or Given only narrows the card; All permissions ticks and disables every box while it is
// ticked, and puts each back as it was when it is taken off. Each card's count follows. A card's title
// opens and closes it, and a row's name opens the row, in place; Expand all opens every card and row. The search keeps a row where its name, a tick's label or
// sentence, or a single permission's words or key match, opens a row whose match is a single permission,
// and closes a card with nothing left, which then says "No match"; Given only does the same for what is
// ticked or half-ticked, and hides the built-in blocks. While Advanced is closed the search does not look
// inside it, and Advanced says how many of its lines match. A press on an information mark opens its
// sentence, as the pointer and the focus do, so a tap on a phone shows it; Escape or a press elsewhere
// closes it. Nothing is built from text, it sends nothing and keeps nothing: what a form sends is its
// single boxes, as they stand.
'use strict';

(() => {
    /** The class the component carries once this script runs. */
    const SCRIPTED = 'mh-perms--scripted';

    /** The class of a row opened by its name or by Expand all. */
    const OPEN = 'mh-perms__row--open';

    /** The class of a row opened because the search found one of its single permissions. */
    const FOUND = 'mh-perms__row--found';

    /** The class of an information mark whose sentence a press opened. */
    const INFO_OPEN = 'mh-perms__info--open';

    /** The class of what a search or Given only leaves out. */
    const OUT = 'mh-perms__out';

    /**
     * Everything inside a component that a selector finds, as a list.
     *
     * @param {Element} root The element to look in.
     * @param {string} selector The selector.
     * @returns {HTMLElement[]} What it finds.
     */
    const all = (root, selector) => Array.from(root.querySelectorAll(selector)).filter((element) => element instanceof HTMLElement);

    /**
     * The single boxes under a cell or a tick.
     *
     * @param {HTMLElement} component The component.
     * @param {string} boxId The box's id.
     * @returns {HTMLInputElement[]} Its single boxes.
     */
    const singlesOf = (component, boxId) => all(component, `input[data-mh-perms-in="${CSS.escape(boxId)}"]`).filter((input) => input instanceof HTMLInputElement);

    /**
     * Whether a single box can be set by a cell, a tick, a row or a card: not drawn disabled for the maker.
     *
     * @param {HTMLInputElement} input The single box.
     * @returns {boolean} Whether it can be set.
     */
    const settable = (input) => !input.hasAttribute('data-mh-perms-withheld') && !input.disabled;

    /**
     * How much of a list of single boxes is ticked: all, some or none, as the component's states say it.
     *
     * @param {HTMLInputElement[]} inputs The single boxes.
     * @returns {string} 'all', 'some' or 'none'.
     */
    const stateOf = (inputs) => {
        const ticked = inputs.filter((input) => input.checked).length;
        if (inputs.length > 0 && ticked === inputs.length) {
            return 'all';
        }

        return ticked > 0 ? 'some' : 'none';
    };

    /**
     * Show a box as ticked, half-ticked or clear, with the state a filter reads.
     *
     * @param {HTMLInputElement} box The box.
     * @param {string} state 'all', 'some' or 'none'.
     */
    const showState = (box, state) => {
        box.checked = state === 'all';
        box.indeterminate = state === 'some';
        box.setAttribute('data-mh-perms-state', state);
    };

    /**
     * Bring every box, row tick, row and count of a form in line with its single boxes.
     *
     * @param {HTMLElement} component The component.
     */
    const recount = (component) => {
        const everything = component.querySelector('input[data-mh-perms-all]');
        const allTicked = everything instanceof HTMLInputElement && everything.checked;
        const some = component.getAttribute('data-mh-perms-some') || '';
        for (const box of all(component, 'input[data-mh-perms-box]')) {
            if (!(box instanceof HTMLInputElement)) {
                continue;
            }
            const state = stateOf(singlesOf(component, box.id));
            showState(box, state);
            box.disabled = allTicked || box.hasAttribute('data-mh-perms-withheld');
            for (const words of all(component, `[data-mh-perms-words-of="${CSS.escape(box.id)}"], #${CSS.escape(box.id)}-words`)) {
                if (words.getAttribute('data-mh-perms-said') === null) {
                    words.setAttribute('data-mh-perms-said', words.textContent === some ? '' : (words.textContent || ''));
                }
                const said = words.getAttribute('data-mh-perms-said') || '';
                words.textContent = said !== '' ? said : (state === 'some' ? some : '');
            }
        }
        for (const row of all(component, '[data-mh-perms-row]')) {
            const singles = all(row, 'input[data-mh-perms-single]').filter((input) => input instanceof HTMLInputElement);
            const cells = all(row, '.mh-perms__cell input[data-mh-perms-box]').flatMap((box) => singlesOf(component, box.id));
            const tick = row.querySelector('input[data-mh-perms-row-tick]');
            if (tick instanceof HTMLInputElement) {
                showState(tick, stateOf(cells.length > 0 ? cells : singles));
                tick.disabled = allTicked || !(cells.length > 0 ? cells : singles).some(settable);
            }
            row.setAttribute('data-mh-perms-state', stateOf(singles));
            for (const input of singles) {
                input.closest('[data-mh-perms-single-of]')?.setAttribute('data-mh-perms-state', input.checked ? 'all' : 'none');
            }
        }
        for (const card of all(component, '[data-mh-perms-card]')) {
            const count = card.querySelector('[data-mh-perms-count]');
            if (count instanceof HTMLElement) {
                const ticked = all(card, 'input[data-mh-perms-in]').filter((input) => input instanceof HTMLInputElement && input.checked).length;
                count.textContent = allTicked ? 'All' : `${ticked} of ${count.getAttribute('data-mh-perms-total') || '0'}`;
            }
        }
    };

    /**
     * Whether every single box of a list that can be set is ticked, which a click on the box or the row tick
     * over them reads: it clears them where so and ticks them where not, whatever it holds that can't be
     * set, so a box half-ticked by what can't be given is still taken off by a click.
     *
     * @param {HTMLInputElement[]} inputs The single boxes.
     * @returns {boolean}
     */
    const allSet = (inputs) => {
        const settableOnes = inputs.filter(settable);
        return settableOnes.length > 0 && settableOnes.every((input) => input.checked);
    };

    /**
     * Tick or clear single boxes that can be set, and bring the rest in line.
     *
     * @param {HTMLElement} component The component.
     * @param {HTMLInputElement[]} inputs The single boxes.
     * @param {boolean} ticked Whether to tick them.
     */
    const setSingles = (component, inputs, ticked) => {
        for (const input of inputs.filter(settable)) {
            input.checked = ticked;
        }
        recount(component);
        filter(component);
    };

    /**
     * Tick or take off All permissions: every single box ticked and disabled while it is ticked, and each put
     * back as it stood when it is taken off.
     *
     * @param {HTMLElement} component The component.
     * @param {HTMLInputElement} everything All permissions' box.
     */
    const setEverything = (component, everything) => {
        for (const input of all(component, 'input[data-mh-perms-single]')) {
            if (!(input instanceof HTMLInputElement) || input.closest('[data-mh-perms-also]')) {
                continue;
            }
            if (everything.checked) {
                input.setAttribute('data-mh-perms-was', input.checked ? '1' : '0');
                input.checked = true;
                input.disabled = true;
            } else {
                const was = input.getAttribute('data-mh-perms-was');
                input.checked = was === null ? input.hasAttribute('data-mh-perms-given') : was === '1';
                input.disabled = input.hasAttribute('data-mh-perms-withheld');
            }
        }
        component.classList.toggle('mh-perms--all', everything.checked);
        recount(component);
        filter(component);
    };

    /**
     * Open or close a row, as its name says it is.
     *
     * @param {HTMLElement} row The row.
     * @param {boolean} open Whether to open it.
     */
    const openRow = (row, open) => {
        row.classList.toggle(OPEN, open);
        row.querySelector('[data-mh-perms-open]')?.setAttribute('aria-expanded', open || row.classList.contains(FOUND) ? 'true' : 'false');
    };

    /**
     * Open or close a card: its title's button says which, and its body is hidden while it is closed.
     *
     * @param {Element} card The card.
     * @param {boolean} open Whether to open it.
     */
    const openCard = (card, open) => {
        card.querySelector('[data-mh-perms-card-open]')?.setAttribute('aria-expanded', open ? 'true' : 'false');
        const body = card.querySelector('[data-mh-perms-card-body]');
        if (body instanceof HTMLElement) {
            body.hidden = !open;
        }
    };

    /**
     * Whether a card is open.
     *
     * @param {Element} card The card.
     * @returns {boolean} Whether it is open.
     */
    const cardOpen = (card) => card.querySelector('[data-mh-perms-card-open]')?.getAttribute('aria-expanded') !== 'false';

    /**
     * Whether an element's text for the search holds the words searched for.
     *
     * @param {Element} element The element.
     * @param {string} words The words searched for, in lower case.
     * @returns {boolean} Whether it matches; everything matches no words.
     */
    const matches = (element, words) => words === '' || (element.getAttribute('data-mh-perms-search') || '').toLowerCase().includes(words);

    /**
     * Narrow the component to what the search and Given only leave, as the component's comment says.
     *
     * @param {HTMLElement} component The component.
     */
    const filter = (component) => {
        const box = component.querySelector('[data-mh-perms-search-box]');
        const words = box instanceof HTMLInputElement ? box.value.trim().toLowerCase() : '';
        const switched = component.querySelector('[data-mh-perms-given-only]');
        const givenOnly = switched instanceof HTMLInputElement && switched.checked;
        const advanced = component.querySelector('[data-mh-perms-advanced]');
        const advancedOpen = advanced instanceof HTMLDetailsElement && advanced.open;
        const narrowing = words !== '' || givenOnly;
        component.classList.toggle('mh-perms--given-only', givenOnly);
        let hidden = 0;
        for (const card of all(component, '[data-mh-perms-card]')) {
            let left = 0;
            let narrowed = false;
            for (const row of all(card, '[data-mh-perms-row]')) {
                const rowMatch = matches(row, words);
                const rowGiven = !givenOnly || row.getAttribute('data-mh-perms-state') !== 'none';
                let singleMatch = false;
                for (const single of all(row, '[data-mh-perms-single-of]')) {
                    const kept = (rowMatch || matches(single, words)) && (!givenOnly || single.getAttribute('data-mh-perms-state') !== 'none');
                    singleMatch = singleMatch || (words !== '' && !rowMatch && matches(single, words));
                    single.classList.toggle(OUT, !kept);
                    narrowed = narrowed || !kept;
                }
                for (const place of all(row, '.mh-perms__place')) {
                    place.classList.toggle(OUT, all(place, '[data-mh-perms-single-of]').every((single) => single.classList.contains(OUT)));
                }
                const shown = (rowMatch || singleMatch) && rowGiven;
                row.classList.toggle(OUT, !shown);
                row.classList.toggle(FOUND, shown && singleMatch);
                openRow(row, row.classList.contains(OPEN));
                narrowed = narrowed || !shown;
                left += shown ? 1 : 0;
            }
            for (const single of all(card, '.mh-perms__also [data-mh-perms-single-of]')) {
                const kept = matches(single, words) && (!givenOnly || single.getAttribute('data-mh-perms-state') !== 'none');
                single.classList.toggle(OUT, !kept);
                left += kept ? 1 : 0;
            }
            for (const block of all(card, '[data-mh-perms-built-in]')) {
                let lines = 0;
                for (const line of all(block, '[data-mh-perms-built-in-line]')) {
                    const kept = matches(line, words);
                    line.classList.toggle(OUT, advancedOpen && !kept);
                    lines += kept ? 1 : 0;
                    hidden += !advancedOpen && words !== '' && kept ? 1 : 0;
                }
                block.classList.toggle(OUT, advancedOpen && lines === 0);
                left += advancedOpen && !givenOnly ? lines : 0;
            }
            const noMatch = card.querySelector('[data-mh-perms-no-match]');
            if (noMatch instanceof HTMLElement) {
                noMatch.hidden = !narrowing || left > 0;
            }
            if (narrowing) {
                if (left === 0 && cardOpen(card)) {
                    card.setAttribute('data-mh-perms-shut', '');
                }
                openCard(card, left > 0);
            } else if (card.hasAttribute('data-mh-perms-shut')) {
                card.removeAttribute('data-mh-perms-shut');
                openCard(card, true);
            }
            const narrowedWords = card.querySelector('[data-mh-perms-narrowed]');
            if (narrowedWords instanceof HTMLElement) {
                narrowedWords.hidden = !narrowed;
            }
            for (const link of all(card, '[data-mh-perms-card-set]')) {
                if (link instanceof HTMLButtonElement) {
                    link.disabled = narrowed || component.classList.contains('mh-perms--all');
                    link.title = narrowed && narrowedWords ? (narrowedWords.textContent || '') : '';
                }
            }
        }
        const label = component.querySelector('[data-mh-perms-advanced-label]');
        if (label instanceof HTMLElement) {
            label.textContent = hidden > 0 ? `Advanced (${hidden} match)` : 'Advanced';
        }
    };

    /**
     * Start one component.
     *
     * @param {HTMLElement} component The component.
     */
    const start = (component) => {
        const form = component.getAttribute('data-mh-perms-mode') === 'form';
        component.classList.add(SCRIPTED);
        for (const hidden of all(component, '[data-mh-perms-tools], [data-mh-perms-links], [data-mh-perms-open], [data-mh-perms-card-open]')) {
            hidden.hidden = false;
        }
        for (const name of all(component, '[data-mh-perms-name], [data-mh-perms-card-name]')) {
            name.hidden = true;
        }
        for (const row of all(component, '[data-mh-perms-row]')) {
            openRow(row, false);
        }
        if (form) {
            const everything = component.querySelector('input[data-mh-perms-all]');
            for (const box of all(component, 'input[data-mh-perms-box]')) {
                if (box instanceof HTMLInputElement) {
                    box.indeterminate = box.getAttribute('data-mh-perms-state') === 'some';
                }
            }
            if (everything instanceof HTMLInputElement && everything.checked) {
                component.classList.add('mh-perms--all');
            }
            recount(component);
        }
        filter(component);

        component.addEventListener('change', (event) => {
            const input = event.target;
            if (!(input instanceof HTMLInputElement)) {
                return;
            }
            if (input.hasAttribute('data-mh-perms-box')) {
                const singles = singlesOf(component, input.id);
                setSingles(component, singles, !allSet(singles));
            } else if (input.hasAttribute('data-mh-perms-row-tick')) {
                const row = input.closest('[data-mh-perms-row]');
                if (row instanceof HTMLElement) {
                    const cells = all(row, '.mh-perms__cell input[data-mh-perms-box]').flatMap((box) => singlesOf(component, box.id));
                    const singles = cells.length > 0 ? cells : all(row, 'input[data-mh-perms-single]').filter((single) => single instanceof HTMLInputElement);
                    setSingles(component, singles, !allSet(singles));
                }
            } else if (input.hasAttribute('data-mh-perms-all')) {
                setEverything(component, input);
            } else if (input.hasAttribute('data-mh-perms-single')) {
                recount(component);
                filter(component);
            } else if (input.hasAttribute('data-mh-perms-given-only')) {
                filter(component);
            }
        });
        component.addEventListener('input', (event) => {
            if (event.target instanceof HTMLElement && event.target.hasAttribute('data-mh-perms-search-box')) {
                filter(component);
            }
        });
        component.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && event.target instanceof HTMLElement && event.target.hasAttribute('data-mh-perms-search-box')) {
                event.preventDefault();
            }
        });
        component.addEventListener('click', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            const opener = target?.closest('[data-mh-perms-open]');
            const cardOpener = target?.closest('[data-mh-perms-card-open]');
            const set = target?.closest('[data-mh-perms-card-set]');
            const expand = target?.closest('[data-mh-perms-expand]');
            if (opener) {
                const row = opener.closest('[data-mh-perms-row]');
                if (row instanceof HTMLElement) {
                    openRow(row, !(row.classList.contains(OPEN) || row.classList.contains(FOUND)));
                    row.classList.remove(FOUND);
                }
            } else if (cardOpener) {
                const card = cardOpener.closest('[data-mh-perms-card]');
                if (card) {
                    card.removeAttribute('data-mh-perms-shut');
                    openCard(card, !cardOpen(card));
                }
            } else if (set instanceof HTMLButtonElement) {
                const card = set.closest('[data-mh-perms-card]');
                if (card instanceof HTMLElement && !set.disabled) {
                    setSingles(component, all(card, '[data-mh-perms-row] input[data-mh-perms-single]').filter((input) => input instanceof HTMLInputElement), set.getAttribute('data-mh-perms-card-set') === 'all');
                }
            } else if (expand instanceof HTMLButtonElement) {
                const opening = expand.getAttribute('aria-pressed') !== 'true';
                expand.setAttribute('aria-pressed', opening ? 'true' : 'false');
                expand.textContent = opening ? 'Collapse all' : 'Expand all';
                for (const row of all(component, '[data-mh-perms-row]')) {
                    openRow(row, opening);
                }
                for (const card of all(component, '[data-mh-perms-card]')) {
                    if (opening && !card.classList.contains(OUT)) {
                        openCard(card, true);
                    }
                }
            }
        });
        component.querySelector('[data-mh-perms-advanced]')?.addEventListener('toggle', () => filter(component));
    };

    /** Start every component on the page not started yet: one drawn with the page, in a modal, or in a part redrawn in place. */
    const startAll = () => {
        for (const component of all(document, '[data-mh-perms]')) {
            if (!component.classList.contains(SCRIPTED)) {
                start(component);
            }
        }
    };

    /**
     * Open one information mark's sentence, or none, and close every other.
     *
     * @param {Element|null} opened The mark's holder to open, or null to close them all.
     */
    const openInfo = (opened) => {
        for (const info of all(document, `.${INFO_OPEN}`)) {
            if (info !== opened) {
                info.classList.remove(INFO_OPEN);
                info.querySelector('[data-mh-perms-info-mark]')?.setAttribute('aria-expanded', 'false');
            }
        }
        if (opened) {
            const opening = !opened.classList.contains(INFO_OPEN);
            opened.classList.toggle(INFO_OPEN, opening);
            opened.querySelector('[data-mh-perms-info-mark]')?.setAttribute('aria-expanded', opening ? 'true' : 'false');
        }
    };

    document.addEventListener('click', (event) => {
        const mark = event.target instanceof Element ? event.target.closest('[data-mh-perms-info-mark]') : null;
        if (mark) {
            event.preventDefault();
        }
        openInfo(mark ? mark.closest('[data-mh-perms-info]') : null);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && document.querySelector(`.${INFO_OPEN}`)) {
            openInfo(null);
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startAll);
    } else {
        startAll();
    }
    document.addEventListener('mh:modal-shown', startAll);
    document.addEventListener('mh:parts', startAll);
})();
