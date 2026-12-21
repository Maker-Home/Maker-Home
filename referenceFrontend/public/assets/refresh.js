// Pull to refresh, on every page the shell draws but a kiosk's (<x-layouts.page>): a person on a phone
// who drags the page down from its top sees the usual round indicator come down from the top edge, its
// arrow turning as they pull, and the page is loaded again when they let go past the pull's length; let
// go short of it, the indicator goes back up and nothing happens. The indicator is drawn hidden and
// marked data-mh-refresh, so with script off nothing is drawn, and the browser's own pull to refresh,
// where it has one, is turned off only while this script runs, by a class on the root element, so there
// is one indicator and never two (docs/design.md POR-2). It reacts to touches alone, never to a mouse,
// and not while a dialog or a menu's sheet is open, nor to a drag inside a part of the page that is
// itself scrolled down. It keeps nothing, writes nothing to a browser store and talks to no address.
'use strict';

(() => {
    /** How far a finger pulls, in CSS pixels, before letting go refreshes; the indicator moves half as far. */
    const PULL = 144;

    /** The most the indicator moves, as a share of the pull. */
    const MOST = 1.5;

    const indicator = document.querySelector('[data-mh-refresh]');
    if (!(indicator instanceof HTMLElement)) {
        return;
    }
    document.documentElement.classList.add('mh-refresh-on');

    /** Where the touch began, or null while no pull is being followed. */
    let startY = null;

    /** How far the indicator is pulled, as a share of the pull. */
    let pulled = 0;

    /** Whether letting go has asked for the page again. */
    let refreshing = false;

    const still = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /** Whether something under the finger is scrolled down itself, so a drag would scroll it and not the page. */
    const scrolledInside = (target) => {
        for (let element = target instanceof Element ? target : null; element !== null && element !== document.body; element = element.parentElement) {
            if (element.scrollTop > 0) {
                return true;
            }
        }
        return false;
    };

    const open = () => document.querySelector('dialog[open], details.mh-dropdown[open]') !== null;

    const draw = () => {
        indicator.style.setProperty('--mh-pull', String(pulled));
        indicator.classList.toggle('mh-refresh--ready', pulled >= 1);
    };

    const hide = () => {
        indicator.hidden = true;
        indicator.classList.remove('mh-refresh--ready', 'mh-refresh--back', 'mh-refresh--refreshing');
        indicator.style.removeProperty('--mh-pull');
        pulled = 0;
    };

    /** Let the indicator go back up, then hide it. */
    const back = () => {
        if (still() || pulled === 0) {
            hide();
            return;
        }
        indicator.classList.add('mh-refresh--back');
        indicator.addEventListener('transitionend', hide, { once: true });
        pulled = 0;
        draw();
    };

    document.addEventListener('touchstart', (event) => {
        startY = null;
        if (refreshing || event.touches.length !== 1 || window.scrollY > 0 || open() || scrolledInside(event.target)) {
            return;
        }
        startY = event.touches[0].clientY;
    }, { passive: true });

    document.addEventListener('touchmove', (event) => {
        if (startY === null) {
            return;
        }
        const distance = event.touches[0].clientY - startY;
        if (distance <= 0 || window.scrollY > 0) {
            if (pulled > 0) {
                hide();
            }
            if (window.scrollY > 0) {
                startY = null;
            }
            return;
        }
        pulled = Math.min(distance / PULL, MOST);
        indicator.classList.remove('mh-refresh--back');
        indicator.hidden = false;
        draw();
    }, { passive: true });

    const end = () => {
        if (startY === null) {
            return;
        }
        startY = null;
        if (pulled >= 1) {
            refreshing = true;
            indicator.classList.add('mh-refresh--refreshing');
            window.location.reload();
            return;
        }
        back();
    };
    document.addEventListener('touchend', end, { passive: true });
    document.addEventListener('touchcancel', end, { passive: true });

    // A page the browser kept and shows again, after Back, starts over.
    window.addEventListener('pageshow', () => {
        refreshing = false;
        startY = null;
        hide();
    });
})();
