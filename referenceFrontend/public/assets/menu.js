// What a list that drops down does with script (SEC-18; the kit's dropdown button,
// resources/views/components/dropdown.blade.php, and the site's menu, menu/group.blade.php). The kit's
// dropdown button, which draws every menu that drops down from a button, a group of the menu along the
// top of a wide screen and the header's search bar (components/search-bar.blade.php) are each a
// <details> element, which opens and closes with script off; this only closes one when it is left: on
// Escape, which gives the focus back to its button, on a press anywhere outside it, and when another
// opens, and it keeps a dropdown button's list on the screen. The search bar takes the focus in its field
// as it opens. A group down the side, or in the phone's sheet, opens in place and
// stays open until the person closes it or opens another group of the same menu: one group is open at a
// time, wherever the menu stands. Below the kit's small breakpoint a dropdown button's list is a sheet from the foot of
// the screen, which the stylesheet draws: this adds Cancel at its foot while it is open, and closes it on a
// press on its backdrop, which is the <details> element itself, on a press on one of its lines, and when
// the screen turns past the breakpoint. The sheet's title is the button's words, which the component writes as
// data-mh-sheet-title and the stylesheet draws, and the button stays above the backdrop, so a press on it closes
// the sheet with script off. A disclosure marked data-mh-closes-on-load, drawn open for script
// off, it closes as the page loads. It loads nothing and keeps nothing.
'use strict';

(() => {
    /**
     * The lists that drop down: the kit's dropdown button and the header's search bar always, a group of
     * the top menu on a wide screen.
     */
    const DROPPING = 'details.mh-dropdown, details.mh-search-bar, .mh-menu--top details.mh-menu__group';

    /** The width from which the top menu stands in the header, as the stylesheet has it. */
    const WIDE = window.matchMedia('(min-width: 62rem)');

    /** The width below which a dropdown button's list is a sheet, the kit's small breakpoint, as the stylesheet has it. */
    const PHONE = window.matchMedia('(width < 36rem)');

    /** The dropdown buttons whose list is a sheet on a phone: all but a sample of the kit's component page. */
    const SHEET = 'details.mh-dropdown:not(.mh-kit-sample *)';

    /** The class of the Cancel this adds to a sheet. */
    const CANCEL = 'mh-dropdown__cancel';

    /**
     * The lists that are open and drop down now.
     *
     * @returns {HTMLDetailsElement[]}
     */
    const openLists = () => Array.from(document.querySelectorAll(DROPPING)).filter(
        (list) => list.open && (!list.classList.contains('mh-menu__group') || WIDE.matches),
    );

    /**
     * Whether a list is drawn as a sheet now.
     *
     * @param {HTMLDetailsElement} list
     * @returns {boolean}
     */
    const isSheet = (list) => PHONE.matches && list.matches(SHEET);

    /**
     * Close a list and, where the focus was inside it, give the focus back to its button.
     *
     * @param {HTMLDetailsElement} list
     */
    const close = (list) => {
        const inside = list.contains(document.activeElement);
        list.open = false;
        if (inside) {
            list.querySelector(':scope > summary')?.focus();
        }
    };

    /** The class that lines a dropdown button's list up with the right edge of its button. */
    const END = 'mh-dropdown--end';

    /**
     * Keep an opened dropdown button's list on the screen: one that would run past the right edge is
     * lined up with the right edge of its button, and is put back when it would fit again.
     *
     * @param {HTMLDetailsElement} opened The list just opened.
     */
    const fit = (opened) => {
        const list = opened.querySelector(':scope > .dropdown-menu');
        if (!opened.classList.contains('mh-dropdown') || !(list instanceof HTMLElement)) {
            return;
        }
        if (opened.hasAttribute('data-mh-dropdown-fitted')) {
            opened.classList.remove(END);
            opened.removeAttribute('data-mh-dropdown-fitted');
        }
        if (!opened.classList.contains(END) && list.getBoundingClientRect().right > document.documentElement.clientWidth - 8) {
            opened.classList.add(END);
            opened.setAttribute('data-mh-dropdown-fitted', '');
        }
    };

    /**
     * Add Cancel at the foot of a sheet just opened, and title a list a script drew without its title with
     * its button's words.
     *
     * @param {HTMLDetailsElement} opened
     */
    const addCancel = (opened) => {
        const list = opened.querySelector(':scope > .dropdown-menu');
        if (!(list instanceof HTMLElement) || list.querySelector(`:scope > .${CANCEL}`) !== null) {
            return;
        }
        if (!list.hasAttribute('data-mh-sheet-title')) {
            const words = opened.querySelector(':scope > summary')?.textContent ?? '';
            list.setAttribute('data-mh-sheet-title', words.replace(/\s+/g, ' ').trim());
        }
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = CANCEL;
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', () => {
            opened.open = false;
            opened.querySelector(':scope > summary')?.focus();
        });
        list.append(cancel);
    };

    /**
     * Whether a press inside a sheet is on one of its lines, which closes it: a link, or a button that is
     * a line of the list, not a line that asks first (its box opens in the sheet), not one that is
     * disabled, and not a control the list holds, as the theme's buttons, which act in place.
     *
     * @param {HTMLDetailsElement} list
     * @param {Element} target
     * @returns {boolean}
     */
    const onLine = (list, target) => {
        const line = target.closest('a[href], button.dropdown-item');
        return line instanceof HTMLElement
            && line.closest('details.mh-dropdown') === list
            && !line.matches('[disabled], [aria-disabled="true"]');
    };

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        for (const list of openLists()) {
            close(list);
        }
    });

    document.addEventListener('click', (event) => {
        for (const list of openLists()) {
            if (!(event.target instanceof Element) || !list.contains(event.target)) {
                list.open = false;
            } else if (event.target === list) {
                close(list);
            } else if (isSheet(list) && onLine(list, event.target)) {
                list.open = false;
            }
        }
    });

    document.addEventListener('toggle', (event) => {
        const toggled = event.target;
        if (toggled instanceof HTMLDetailsElement && toggled.open && toggled.classList.contains('mh-menu__group')) {
            const menu = toggled.closest('.mh-menu, .mh-account');
            for (const group of (menu ?? document).querySelectorAll('details.mh-menu__group[open]')) {
                if (group !== toggled && group instanceof HTMLDetailsElement) {
                    group.open = false;
                }
            }
        }
        if (!(toggled instanceof HTMLDetailsElement) || !toggled.matches(DROPPING)) {
            return;
        }
        if (!toggled.open) {
            toggled.querySelector(`:scope > .dropdown-menu > .${CANCEL}`)?.remove();
            return;
        }
        for (const list of openLists()) {
            if (list !== toggled) {
                list.open = false;
            }
        }
        if (isSheet(toggled)) {
            addCancel(toggled);
        } else {
            fit(toggled);
        }
        if (toggled.classList.contains('mh-search-bar')) {
            toggled.querySelector('input[type="search"]')?.focus();
        }
    }, true);

    // A disclosure drawn open, so that it is open with script off, is closed as the page loads: the account
    // menu's Developer group, which opens only on a press.
    for (const disclosure of document.querySelectorAll('details[data-mh-closes-on-load]')) {
        if (disclosure instanceof HTMLDetailsElement) {
            disclosure.open = false;
        }
    }

    PHONE.addEventListener('change', () => {
        for (const list of document.querySelectorAll(`${SHEET}[open]`)) {
            if (list instanceof HTMLDetailsElement) {
                list.open = false;
            }
        }
    });
})();
