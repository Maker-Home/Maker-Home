// The small "up" button the page shell draws at the right edge of every page (<x-layouts.page>, marked
// data-mh-up). It is drawn hidden, so with script off nothing is drawn that does nothing, and it is shown
// here once the page is scrolled down about a screen, and hidden again near the top. A press takes the
// page back to its top, smoothly unless the person asked for less motion, and puts the focus on the
// page's main region, as the skip link does, so the keyboard goes on from there. It keeps nothing, writes
// nothing to a browser store and talks to no address.
'use strict';

(() => {
    /** How far down, as a share of the screen's height, the page is scrolled before the button shows. */
    const SHOWN_AFTER = 0.9;

    /** Whether a check of the button is already asked for the next frame. */
    let framed = false;

    /** Show the button where the page is scrolled down far enough, and hide it near the top. */
    const check = () => {
        framed = false;
        const button = document.querySelector('[data-mh-up]');
        if (button instanceof HTMLElement) {
            button.hidden = window.scrollY < window.innerHeight * SHOWN_AFTER;
        }
    };

    window.addEventListener('scroll', () => {
        if (!framed) {
            framed = true;
            window.requestAnimationFrame(check);
        }
    }, { passive: true });

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-mh-up]') : null;
        if (button === null) {
            return;
        }
        event.preventDefault();
        const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        window.scrollTo({ top: 0, behavior: still ? 'auto' : 'smooth' });
        const main = document.getElementById('main');
        if (main instanceof HTMLElement) {
            main.focus({ preventScroll: true });
        }
    });

    check();
})();
