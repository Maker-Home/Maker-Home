// What a list that drops down from the header does with script (docs/design.md SEC-18; the kit's menu,
// resources/views/components/menu.blade.php, account-menu.blade.php, theme-menu.blade.php and
// list-bar.blade.php, record-head.blade.php). A group of the menu along the top of a wide screen, the account
// menu, a visitor's theme menu, each menu of a list's bar and the More of a record's head are each a
// <details> element, which opens and closes with script off; this only closes one when it is left: on
// Escape, which gives the focus back to its heading, on a press anywhere outside it, and when another
// opens. A group down the side, or in the
// phone's sheet, opens in place and is left as it is. It loads nothing and keeps nothing.
'use strict';

(() => {
    /** The lists that drop down: the account menu, the theme menu, a list bar's menus and a record head's More always, a group of the top menu on a wide screen. */
    const DROPPING = 'details.mh-account, details.mh-theme-menu, details.mh-bar__menu, details.mh-record-head__more, .mh-menu--top details.mh-menu__group';

    /** The width from which the top menu stands in the header, as the stylesheet has it. */
    const WIDE = window.matchMedia('(min-width: 62rem)');

    /**
     * The lists that are open and drop down now.
     *
     * @returns {HTMLDetailsElement[]}
     */
    const openLists = () => Array.from(document.querySelectorAll(DROPPING)).filter(
        (list) => list.open && (!list.classList.contains('mh-menu__group') || WIDE.matches),
    );

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        for (const list of openLists()) {
            list.open = false;
            if (list.contains(document.activeElement)) {
                list.querySelector('summary')?.focus();
            }
        }
    });

    document.addEventListener('click', (event) => {
        for (const list of openLists()) {
            if (!(event.target instanceof Node) || !list.contains(event.target)) {
                list.open = false;
            }
        }
    });

    document.addEventListener('toggle', (event) => {
        const opened = event.target;
        if (!(opened instanceof HTMLDetailsElement) || !opened.open || !opened.matches(DROPPING)) {
            return;
        }
        for (const list of openLists()) {
            if (list !== opened) {
                list.open = false;
            }
        }
    }, true);
})();
