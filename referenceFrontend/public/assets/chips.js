// A row of chips kept to one line (the kit's <x-chips one-row>, marked data-mh-chips-row), as the
// calendar's filters are. Every page loads it. With script off the row wraps and shows every chip; here
// it shows as many as fit on the first line, in their order, with the chosen ones always among them, and
// hides the rest behind the row's last button, More, drawn hidden by the component. More is a disclosure
// button: a press shows the rest in place and makes it read Less, with aria-expanded true, and a second
// press folds them away again. The row is laid out as the page is drawn, as its width changes, once the
// site's font has arrived and as a part that holds one is redrawn (the event mh:parts), which draws it
// folded again. It keeps nothing, writes nothing to a browser store and talks to no address.
'use strict';

(() => {
    /** The rows this lays out. */
    const ROW = '[data-mh-chips-row]';

    /** The button of a row that shows and folds the rest. */
    const MORE = '[data-mh-chips-more]';

    /**
     * The chips of a row, its button left out.
     *
     * @param {HTMLElement} row
     * @returns {HTMLElement[]}
     */
    const chipsOf = (row) => Array.from(row.querySelectorAll('.mh-chip')).filter(
        (chip) => chip instanceof HTMLElement && !chip.matches(MORE),
    );

    /**
     * Whether an element stands below the first line of its row.
     *
     * @param {HTMLElement} element
     * @param {number} firstTop
     * @returns {boolean}
     */
    const wrapped = (element, firstTop) => element.offsetTop > firstTop + 1;

    /**
     * Lay one row out: every chip where it is open; otherwise the chips that fit on the first line beside
     * More, the chosen ones kept, and More shown only where some chip is left off.
     *
     * @param {HTMLElement} row
     */
    const layOut = (row) => {
        const more = row.querySelector(MORE);
        if (!(more instanceof HTMLButtonElement)) {
            return;
        }
        const chips = chipsOf(row);
        for (const chip of chips) {
            chip.hidden = false;
        }
        if (more.getAttribute('aria-expanded') === 'true') {
            more.hidden = false;
            return;
        }
        more.hidden = true;
        if (chips.length === 0) {
            return;
        }
        const firstTop = chips[0].offsetTop;
        if (!chips.some((chip) => wrapped(chip, firstTop))) {
            return;
        }
        more.hidden = false;
        const spare = chips.filter((chip) => chip.getAttribute('aria-current') !== 'true');
        while (spare.length > 0 && (wrapped(more, firstTop) || chips.some((chip) => !chip.hidden && wrapped(chip, firstTop)))) {
            const last = spare.pop();
            if (last) {
                last.hidden = true;
            }
        }
    };

    /** Lay out every row of the page. */
    const layOutAll = () => {
        for (const row of document.querySelectorAll(ROW)) {
            if (row instanceof HTMLElement) {
                layOut(row);
            }
        }
    };

    document.addEventListener('click', (event) => {
        const more = event.target instanceof Element ? event.target.closest(MORE) : null;
        const row = more?.closest(ROW);
        if (!(more instanceof HTMLButtonElement) || !(row instanceof HTMLElement)) {
            return;
        }
        const opening = more.getAttribute('aria-expanded') !== 'true';
        more.setAttribute('aria-expanded', opening ? 'true' : 'false');
        more.textContent = opening ? 'Less' : 'More';
        layOut(row);
    });

    /** Whether a layout is already asked for the next frame. */
    let framed = false;

    window.addEventListener('resize', () => {
        if (!framed) {
            framed = true;
            window.requestAnimationFrame(() => {
                framed = false;
                layOutAll();
            });
        }
    });
    document.addEventListener('mh:parts', layOutAll);
    // The site's font can arrive after the page is drawn, and it changes how wide each chip is.
    document.fonts?.ready.then(layOutAll);
    layOutAll();
})();
