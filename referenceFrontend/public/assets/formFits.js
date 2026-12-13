// Fields shown only where a choice of the same form fits them (docs/design.md SEC-18): no price where
// nobody registers here, no nonmember's price for an event for members, and of a place only the one fact
// its type takes. An element marked data-mh-shown-when="name:value other" is hidden while a radio button
// of that name in its form is chosen with a value not listed, and shown while none is chosen or the one
// chosen is listed. A select of that name is read as a radio button is, its chosen option's value being
// the one chosen: no price or seat typed for a class, whose course states them. A check box of that name
// is read as a radio button is too: ticked, it is chosen with its value; unticked, it is chosen with no
// value, so an element shown for its value is hidden: no day to sign again by while nobody is asked to
// sign again. Where several check boxes share the name, as a list of doors does, those whose values are
// listed are read, and the element is shown while any of them is ticked: a door's line is shown only while
// that door is ticked, and a certification's days of renewal only while one of its ways of renewal is
// ticked. The server draws each such element as it should stand, hidden or not, through <x-fits>
// (App\Support\Kit\Fits), by the same rule and the value the form is drawn with; this keeps it in step
// as the person changes a choice, and with script off it stands as drawn. A field it hides asks nothing:
// one drawn hidden is not required until it is shown. An element that stands in no form, as a record
// head's Save, is read in the form its form attribute names. It works on a form drawn in the page and on
// one a modal shows, and on markup added after, stores nothing and talks to no address.
// Two more marks keep a form's words and numbers with its choices, as the repeat form's "Repeat every 2
// weeks" does. A select marked data-mh-plural-of="name" says each option's data-mh-one while the number
// field of that name in its form holds 1, and its data-mh-many otherwise. A number field marked
// data-mh-value-by="name" with data-mh-values, a JSON object by value, takes the number listed for the
// choice of that name as the choice changes, until the person types in it; a choice not listed leaves it
// as it is. With script off the words stand as drawn and the number as drawn.
// One more keeps a select's words with a day typed, as Repeat's "Weekly on Saturday" follows the event's
// start. A select marked data-mh-day-from="name" reads the day the date-and-time field of that name in its
// form holds: each option says its data-mh-on-day, where {weekday}, {day}, {place} and {month} stand for
// that day's weekday, day of the month, the weekday's place in the month (first to fourth) and month, or,
// with no day, its data-mh-alone. An option marked data-mh-fits is hidden where the day does not fit it:
// workday, a day from Monday to Friday; numbered, the first to the fourth such weekday of its month;
// fifth, a fifth one, or no day; last, the last such weekday of its month. Where the option chosen is
// hidden, the one its data-mh-instead names is chosen.
// One more draws a field that does not fit a choice disabled, where it is to be seen and not hidden, as an
// item's numbered units are drawn for a donation. An element marked data-mh-enabled-when="name:value" is
// read as one marked data-mh-shown-when is, and is disabled where that one would be hidden: a fieldset with
// every field in it, or an option of a select, whose select then takes its first option not disabled where
// the one disabled was chosen. Each element inside it marked data-mh-disabled-words, the few
// words that say why (<x-fits.words>), is shown only while it is disabled. The server draws it enabled or
// disabled, and its words, as <x-fits> decides; with script off it stands as drawn.
// One more shows a field only once others of its form are changed, as an event's Reason for a move is asked
// only where a time or the place changed. An element marked data-mh-shown-on-change="meetings place" is
// hidden while every field of its form whose name is one of those, or starts with one of them and a
// bracket, holds what it held when the element was first seen, and shown once one does not: a row added
// with nothing typed in it is no change, and a row removed is one. With script off it stands as drawn.
// One more fills a key from a name, as a profile field's key follows its name. A text field marked
// data-mh-key-from="name" takes, as the field of that name in its form is typed in, a key made from it:
// its words joined, the first in lower case and each later one with a capital, letters A to Z and digits
// only, leading digits dropped, cut to the field's maxlength ("Ham radio call sign" gives
// hamRadioCallSign), until the person types in the marked field itself. A key drawn with a value the name
// would not give is taken as typed. With script off it stands as drawn.
// One more offers a choice only where a list holds rows enough, as a seat limit on each pricing level is
// offered only where there are several levels. An option marked data-mh-rows-at-least="name:2" is hidden
// while the list of rows of that name in its form (<x-repeater>, data-mh-repeater) holds fewer, unless it
// is the one chosen. With script off it stands as drawn.
// One more shows a field only while another holds something, as a certification's renewal is asked only
// where it expires. An element marked data-mh-shown-when-filled="name" is hidden while every field of that
// name in its form is empty, spaces aside, and shown once one holds something, as the person types. It is
// drawn by <x-fits> and kept as one marked data-mh-shown-when is, and may stand around ones so marked.
// One more shows a field only while a number is not zero, as the cancellation fee after a deadline is asked
// only where the deadline is not at the start. An element marked data-mh-shown-when-not-zero="name" is
// hidden while the field of that name in its form holds 0, and shown while it is empty or holds another
// number, as the person types. It is drawn by <x-fits> and kept as one marked data-mh-shown-when-filled is.
'use strict';

(() => {
    const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const PLACES = ['first', 'second', 'third', 'fourth'];

    /**
     * The facts of the day a date-and-time field holds, or null for none.
     *
     * @param {string} typed What the field holds, `2026-05-14T18:00`.
     * @returns {{weekday: string, workday: boolean, day: number, place: number, last: boolean, month: string}|null}
     */
    const dayOf = (typed) => {
        const parts = /^(\d{4})-(\d{2})-(\d{2})T/.exec(typed);
        if (!parts) {
            return null;
        }
        const [year, month, day] = [Number(parts[1]), Number(parts[2]), Number(parts[3])];
        const date = new Date(Date.UTC(year, month - 1, day));
        if (Number.isNaN(date.getTime()) || date.getUTCDate() !== day) {
            return null;
        }
        const length = new Date(Date.UTC(year, month, 0)).getUTCDate();

        return {
            weekday: WEEKDAYS[date.getUTCDay()],
            workday: date.getUTCDay() >= 1 && date.getUTCDay() <= 5,
            day,
            place: Math.floor((day - 1) / 7) + 1,
            last: day + 7 > length,
            month: MONTHS[month - 1],
        };
    };

    /**
     * Whether an option marked with a fit fits a day.
     *
     * @param {ReturnType<typeof dayOf>} day The day, or null for none.
     * @param {string|null} fit The option's data-mh-fits, or null for an option that fits every day.
     * @returns {boolean}
     */
    const fits = (day, fit) => {
        switch (fit) {
            case null:
                return true;
            case 'workday':
                return day === null || day.workday;
            case 'numbered':
                return day !== null && day.place <= 4;
            case 'fifth':
                return day === null || day.place > 4;
            case 'last':
                return day !== null && day.last;
            default:
                return false;
        }
    };

    /**
     * Word each select marked data-mh-day-from by the day its field holds, under a root.
     *
     * @param {ParentNode} root Where to look.
     */
    const days = (root) => {
        for (const select of root.querySelectorAll('select[data-mh-day-from]')) {
            const field = select.form?.elements.namedItem(select.getAttribute('data-mh-day-from') || '');
            const day = field instanceof HTMLInputElement ? dayOf(field.value) : null;
            for (const option of select.options) {
                option.hidden = !fits(day, option.getAttribute('data-mh-fits'));
                const onDay = option.getAttribute('data-mh-on-day');
                const words = day === null
                    ? option.getAttribute('data-mh-alone')
                    : onDay?.replace('{weekday}', day.weekday).replace('{day}', String(day.day)).replace('{place}', PLACES[day.place - 1] || '').replace('{month}', day.month) ?? null;
                if (words !== null && option.textContent !== words) {
                    option.textContent = words;
                }
            }
            let chosen = select.selectedOptions[0];
            for (let step = 0; chosen?.hidden && step < select.options.length; step++) {
                const instead = chosen.getAttribute('data-mh-instead');
                chosen = Array.from(select.options).find((option) => option.value === instead);
            }
            if (chosen && !chosen.hidden && !chosen.selected) {
                chosen.selected = true;
            }
        }
    };
    /**
     * The form a marked element belongs to: the one it stands in, or, where it stands in none, the one its
     * form attribute names, as a record head's Save names the page's form from outside it.
     *
     * @param {Element} element The marked element.
     * @returns {HTMLFormElement|null}
     */
    const formOf = (element) => {
        const inside = element.closest('form');
        if (inside) {
            return inside;
        }
        const named = document.getElementById(element.getAttribute('form') || '');
        return named instanceof HTMLFormElement ? named : null;
    };

    /**
     * Whether an element fits the choice its rule names, in its own form: true where no field of that name
     * is chosen, or the one chosen is listed; null where it is in no form or its rule is not one.
     *
     * @param {Element} element The marked element.
     * @param {string} rule Its rule, `name:value other`.
     * @returns {boolean|null}
     */
    const fitsChoice = (element, rule) => {
        const form = formOf(element);
        const split = rule.lastIndexOf(':');
        if (!form || split < 1) {
            return null;
        }
        const name = rule.slice(0, split);
        const values = rule.slice(split + 1).split(' ');
        const fields = Array.from(form.elements);
        const listed = fields.filter((field) => field instanceof HTMLInputElement && field.type === 'checkbox' && field.name === name && values.includes(field.value));
        if (listed.length > 0) {
            return listed.some((box) => box instanceof HTMLInputElement && box.checked) || values.includes('');
        }
        const chosen = fields.find((field) =>
            (field instanceof HTMLInputElement && field.type === 'radio' && field.name === name && field.checked)
            || (field instanceof HTMLInputElement && field.type === 'checkbox' && field.name === name)
            || (field instanceof HTMLSelectElement && field.name === name));
        const value = chosen instanceof HTMLInputElement && chosen.type === 'checkbox' && !chosen.checked ? '' : chosen?.value;

        return chosen === undefined || values.includes(value);
    };

    /**
     * Show or hide an element, and the fields it holds that are required with it.
     *
     * @param {Element} element The marked element.
     * @param {boolean} fit Whether it is shown.
     */
    const show = (element, fit) => {
        if (!(element instanceof HTMLElement)) {
            return;
        }
        element.hidden = !fit;
        // A field that is hidden asks nothing: a required field nobody can see would stop the browser
        // sending the form, with nothing said. It is required again once it is shown.
        for (const field of element.querySelectorAll('[required], [data-mh-required-when-shown]')) {
            if (!fit && field.required) {
                field.setAttribute('data-mh-required-when-shown', '');
                field.required = false;
            } else if (fit && field.hasAttribute('data-mh-required-when-shown')) {
                field.removeAttribute('data-mh-required-when-shown');
                field.required = true;
            }
        }
    };

    /**
     * The elements a selector matches under a root, the root itself first where it matches.
     *
     * @param {ParentNode} root Where to look.
     * @param {string} selector The selector.
     * @returns {Element[]}
     */
    const within = (root, selector) => [
        ...(root instanceof Element && root.matches(selector) ? [root] : []),
        ...root.querySelectorAll(selector),
    ];

    /**
     * Show each element marked data-mh-shown-when-filled under a root while a field it names in its form
     * holds something, spaces aside, and hide it while every one is empty.
     *
     * @param {ParentNode} root Where to look.
     */
    const filled = (root) => {
        for (const element of within(root, '[data-mh-shown-when-filled]')) {
            const form = formOf(element);
            const name = element.getAttribute('data-mh-shown-when-filled') || '';
            if (!form || name === '') {
                continue;
            }
            show(element, Array.from(form.elements).some((field) =>
                (field instanceof HTMLTextAreaElement || field instanceof HTMLSelectElement || (field instanceof HTMLInputElement && field.type !== 'checkbox' && field.type !== 'radio'))
                && field.name === name && field.value.trim() !== ''));
        }
    };

    /**
     * Show each element marked data-mh-shown-when-not-zero under a root while the field it names in its
     * form is empty or holds a number other than 0, and hide it while it holds 0.
     *
     * @param {ParentNode} root Where to look.
     */
    const notZero = (root) => {
        for (const element of within(root, '[data-mh-shown-when-not-zero]')) {
            const form = formOf(element);
            const field = form?.elements.namedItem(element.getAttribute('data-mh-shown-when-not-zero') || '');
            if (!(field instanceof HTMLInputElement)) {
                continue;
            }
            const typed = field.value.trim();
            show(element, typed === '' || Number.isNaN(Number(typed)) || Number(typed) !== 0);
        }
    };

    /**
     * Show or hide, or enable or disable, every marked element under a root, by the choices of its own form.
     *
     * @param {ParentNode} root Where to look.
     */
    const apply = (root) => {
        for (const element of within(root, '[data-mh-shown-when]')) {
            const fit = fitsChoice(element, element.getAttribute('data-mh-shown-when') || '');
            if (fit !== null) {
                show(element, fit);
            }
        }
        filled(root);
        notZero(root);
        for (const element of within(root, '[data-mh-enabled-when]')) {
            const fit = fitsChoice(element, element.getAttribute('data-mh-enabled-when') || '');
            if (fit === null || !('disabled' in element)) {
                continue;
            }
            element.disabled = !fit;
            if (!fit && element instanceof HTMLOptionElement && element.selected && element.parentElement instanceof HTMLSelectElement) {
                const instead = Array.from(element.parentElement.options).find((option) => !option.disabled);
                if (instead) {
                    instead.selected = true;
                }
            }
            for (const words of element.querySelectorAll('[data-mh-disabled-words]')) {
                words.hidden = fit;
            }
        }
    };

    /**
     * Hide each option marked data-mh-rows-at-least under a root while its list holds fewer rows than it
     * names, unless it is the one chosen, and show it again once the list holds enough.
     *
     * @param {ParentNode} root Where to look.
     */
    const rows = (root) => {
        for (const option of root.querySelectorAll('option[data-mh-rows-at-least]')) {
            const rule = option.getAttribute('data-mh-rows-at-least') || '';
            const split = rule.lastIndexOf(':');
            const form = option.closest('select')?.form;
            if (!form || split < 1) {
                continue;
            }
            const name = rule.slice(0, split);
            const list = Array.from(form.querySelectorAll('[data-mh-repeater]')).find((found) => found.getAttribute('data-mh-repeater') === name);
            if (!list) {
                continue;
            }
            const held = list.querySelectorAll(':scope > [data-mh-repeater-rows] > [data-mh-repeater-row]').length;
            option.hidden = held < Number(rule.slice(split + 1)) && !option.selected;
        }
    };

    /** What the fields named by each element marked data-mh-shown-on-change held when it was first seen. */
    const firstSeen = new WeakMap();

    /**
     * What the fields of a form named by a list of names hold, in one string: each field with a value, by
     * name, a radio button or a check box only where it is chosen.
     *
     * @param {HTMLFormElement} form The form.
     * @param {string[]} names The names, each a field's own or the start of a group's.
     * @returns {string}
     */
    const heldBy = (form, names) => Array.from(form.elements)
        .filter((field) => (field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement)
            && names.some((name) => field.name === name || field.name.startsWith(name + '['))
            && field.value !== ''
            && !(field instanceof HTMLInputElement && (field.type === 'radio' || field.type === 'checkbox') && !field.checked))
        .map((field) => field.name + '=' + field.value)
        .join('\n');

    /**
     * Show each element marked data-mh-shown-on-change under a root once a field it names has changed.
     *
     * @param {ParentNode} root Where to look.
     */
    const changes = (root) => {
        for (const element of root.querySelectorAll('[data-mh-shown-on-change]')) {
            const form = formOf(element);
            if (!form) {
                continue;
            }
            const held = heldBy(form, (element.getAttribute('data-mh-shown-on-change') || '').split(' ').filter((name) => name !== ''));
            if (!firstSeen.has(element)) {
                firstSeen.set(element, held);
            }
            element.hidden = held === firstSeen.get(element);
        }
    };

    /**
     * Say each marked select's options in the number's form, and give each marked number field the
     * number its choice lists, under a root.
     *
     * @param {ParentNode} root Where to look.
     * @param {Element|null} changed The field the person just changed, or null.
     */
    const follow = (root, changed) => {
        for (const select of root.querySelectorAll('select[data-mh-plural-of]')) {
            const number = select.form?.elements.namedItem(select.getAttribute('data-mh-plural-of') || '');
            if (!(number instanceof HTMLInputElement)) {
                continue;
            }
            const one = number.value.trim() === '1';
            for (const option of select.options) {
                const words = option.getAttribute(one ? 'data-mh-one' : 'data-mh-many');
                if (words !== null && option.textContent !== words) {
                    option.textContent = words;
                }
            }
        }
        for (const number of root.querySelectorAll('input[data-mh-value-by]')) {
            if (!(number instanceof HTMLInputElement) || number.dataset.mhTyped === '1' || !number.form) {
                continue;
            }
            const name = number.getAttribute('data-mh-value-by') || '';
            if (!(changed instanceof HTMLInputElement || changed instanceof HTMLSelectElement) || changed.name !== name || changed.form !== number.form) {
                continue;
            }
            let values = {};
            try {
                values = JSON.parse(number.getAttribute('data-mh-values') || '{}');
            } catch {
                continue;
            }
            const value = values[changed.value];
            if (typeof value === 'number' || typeof value === 'string') {
                number.value = String(value);
            }
        }
    };

    /**
     * The key a name gives: its words joined, the first in lower case and each later one with a capital,
     * letters A to Z and digits only, leading digits dropped, cut to a length.
     *
     * @param {string} name What the name's field holds.
     * @param {number} length The most characters, or less than 1 for no limit.
     * @returns {string}
     */
    const keyOf = (name, length) => {
        const joined = name.normalize('NFD').replace(/[̀-ͯ]/g, '').split(/[^A-Za-z0-9]+/)
            .map((word) => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase())
            .join('')
            .replace(/^[0-9]+/, '');
        const key = joined.charAt(0).toLowerCase() + joined.slice(1);

        return length > 0 ? key.slice(0, length) : key;
    };

    /**
     * Fill each field marked data-mh-key-from under a root from its name, where the name was just typed in
     * and the person has typed no key of their own. A key first seen with a value the name would not give
     * is taken as typed.
     *
     * @param {ParentNode} root Where to look.
     * @param {EventTarget|null} changed The field the person just typed in, or null.
     */
    const keys = (root, changed) => {
        for (const key of root.querySelectorAll('input[data-mh-key-from]')) {
            const name = key instanceof HTMLInputElement ? key.form?.elements.namedItem(key.getAttribute('data-mh-key-from') || '') : null;
            if (!(key instanceof HTMLInputElement) || !(name instanceof HTMLInputElement)) {
                continue;
            }
            if (key.dataset.mhKeySeen !== '1') {
                key.dataset.mhKeySeen = '1';
                if (key.value !== '' && key.value !== keyOf(name.value, key.maxLength)) {
                    key.dataset.mhTyped = '1';
                }
            }
            if (changed === name && key.dataset.mhTyped !== '1') {
                key.value = keyOf(name.value, key.maxLength);
            }
        }
    };

    document.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mh-key-from')) {
            event.target.dataset.mhTyped = '1';
        }
        keys(document, event.target);
    });
    document.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mh-value-by')) {
            event.target.dataset.mhTyped = '1';
        }
        days(document);
        filled(document);
        notZero(document);
        follow(document, null);
        changes(document);
    });
    document.addEventListener('change', (event) => {
        days(document);
        rows(document);
        apply(document);
        follow(document, event.target instanceof Element ? event.target : null);
        changes(document);
    });
    // Markup added after the page loaded, as a modal's or a row's, is drawn by the server as it stands; it
    // is read against the form it now stands in, which may have changed since it was drawn.
    new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            for (const added of mutation.addedNodes) {
                if (added instanceof Element) {
                    apply(added);
                }
            }
        }
        days(document);
        rows(document);
        follow(document, null);
        changes(document);
        keys(document, null);
    }).observe(document.body, { childList: true, subtree: true });
    // The server drew each marked element as it stands; a field it drew hidden is not required until shown.
    for (const element of within(document, '[data-mh-shown-when], [data-mh-shown-when-filled], [data-mh-shown-when-not-zero]')) {
        if (element instanceof HTMLElement && element.hidden) {
            show(element, false);
        }
    }
    days(document);
    rows(document);
    follow(document, null);
    changes(document);
    keys(document, null);
})();
