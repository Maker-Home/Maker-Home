// The site's theme, Light, Dark or Auto (`docs/reference/architecture.md`; resources/views/features/preferences/theme-choice.blade.php,
// App\Services\Theme\ThemeChoice). The page shell loads this file first in the head and does not defer it,
// so it runs before the page is painted.
//
// The server draws the choice on the root element (data-mh-theme) and the kit's theme beside it
// (data-bs-theme), Auto being drawn dark. For Auto this sets the kit's theme from the browser's own setting
// (prefers-color-scheme) at once, and again whenever that setting changes, with no reload.
//
// The page's head names the colour of the browser's bars twice before this file (meta theme-color), the
// kit's light surface for a browser in light mode and its dark surface for one in dark mode. For Light or
// Dark this sets both to that theme's colour, so an installed portal's status bar follows the choice; for
// Auto it puts each back to its own and leaves the choice between them to the browser.
//
// A press on a button of the theme's control (a form marked data-mh-theme-form) shows the page in that
// theme at once, marks that button pressed on every such control of the page, and sends the same form in
// the background, with the button's word, as the form would with script off: the frontend keeps the choice
// in its cookie and, for a person signed in, with them. Nothing of the answer is read, so a send that fails
// leaves the page as chosen, and the next page is drawn as the frontend last kept it. The control stands in
// Preferences, which is often shown in the modal, its content fetched and inserted after this file ran, so
// the press is taken on the document for every form of the page, whenever it was drawn. It is taken as it
// is captured, and this file's listener is the first so registered, before the modal's own
// (public/assets/modal.js), which would otherwise send the form as a form of its dialog, and it goes no
// further: the form is not also sent by the browser, nor switched off as a sent form
// (public/assets/sendOnce.js). It keeps nothing in the browser.
'use strict';

(() => {
    /** The three choices, as the root element and the control's buttons name them. */
    const CHOICES = ['light', 'dark', 'auto'];

    /** The browser's own setting. */
    const DARK = window.matchMedia('(prefers-color-scheme: dark)');

    const root = document.documentElement;

    /** The page's two colours of the browser's bars, each with its own colour and whether it is the dark one. */
    const bars = Array.from(document.querySelectorAll('meta[name="theme-color"][media]')).map((meta) => ({
        meta,
        own: meta.getAttribute('content') || '',
        dark: (meta.getAttribute('media') || '').includes('dark'),
    }));

    /**
     * Set the colour of the browser's bars from the choice: that theme's colour for Light or Dark, and
     * each its own for Auto.
     *
     * @param {?string} choice The choice on the root element.
     * @returns {void}
     */
    const colourBars = (choice) => {
        const chosen = bars.find((bar) => bar.dark === (choice === 'dark'));
        for (const bar of bars) {
            const colour = (choice === 'light' || choice === 'dark') && chosen !== undefined ? chosen.own : bar.own;
            bar.meta.setAttribute('content', colour);
        }
    };

    /**
     * Set the kit's theme from the choice on the root element.
     *
     * @returns {void}
     */
    const apply = () => {
        const choice = root.getAttribute('data-mh-theme');
        if (choice === 'auto') {
            root.setAttribute('data-bs-theme', DARK.matches ? 'dark' : 'light');
        } else if (choice === 'light' || choice === 'dark') {
            root.setAttribute('data-bs-theme', choice);
        }
        colourBars(choice);
    };

    apply();
    DARK.addEventListener('change', apply);

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-mh-theme-form') || event.defaultPrevented) {
            return;
        }
        const button = event.submitter;
        if (!(button instanceof HTMLButtonElement) || !CHOICES.includes(button.value)) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        root.setAttribute('data-mh-theme', button.value);
        apply();
        for (const each of document.querySelectorAll('[data-mh-theme-form] [data-mh-theme-choice]')) {
            each.setAttribute('aria-pressed', each.value === button.value ? 'true' : 'false');
        }
        try {
            window.fetch(form.getAttribute('action') || '', {
                method: 'POST',
                credentials: 'same-origin',
                redirect: 'manual',
                cache: 'no-store',
                body: new FormData(form, button),
            }).catch(() => {});
        } catch {
            // The page stays as chosen; the next page is drawn as the frontend last kept it.
        }
    }, true);
})();
