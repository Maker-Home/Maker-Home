// What a list that drops down does with script (docs/design.md SEC-18; the kit's dropdown button,
// resources/views/components/dropdown.blade.php, and the site's menu, menu/group.blade.php). The kit's
// dropdown button, which draws every menu that drops down from a button, and a group of the menu along the
// top of a wide screen are each a <details> element, which opens and closes with script off; this only
// closes one when it is left: on Escape, which gives the focus back to its button, on a press anywhere
// outside it, and when another opens, and it keeps a dropdown button's list on the screen. A group down the side, or in the phone's sheet, opens in place and
// is left as it is. It loads nothing and keeps nothing.
'use strict';

(() => {
    /** The lists that drop down: the kit's dropdown button always, a group of the top menu on a wide screen. */
    const DROPPING = 'details.mh-dropdown, .mh-menu--top details.mh-menu__group';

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
        fit(opened);
    }, true);
})();
