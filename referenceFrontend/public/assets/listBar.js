// What the bar over an admin list does with script (ADM-1;
// resources/views/components/list-bar.blade.php). The bar's filters, search and sort are one form, sent by
// its one Apply, and nothing here sends anything of its own. A radio picked in a pill rewrites the pill's
// words ("Standing: Lapsed") and its look, filled while it holds a choice and plain at "Any", and closes
// it. A range of days says its preset by name ("Raised: Last 14 days"), the quarter its days are ("Raised:
// Q3 2026") or the days it includes ("Raised: Oct 1 – Oct 15"); where it offers presets, its day fields are
// shown only while Custom range is chosen and sent only while it or Quarter is, the line of the days a mode
// covers only while a mode is, and picking a mode, or changing Last's number or unit or Quarter's quarter,
// leaves the pill open and chooses that mode. Last's radio sends the one preset its number and unit make
// (last14Days), Quarter sets the range's own days, and the fields of Last and Quarter are never sent. A filter picked under Add filter becomes a pill of its own, opened, its fields moved into it from the
// menu. Remove filter clears the filter's fields, takes its pill off the bar and offers it under Add filter
// again, so Apply sends it cleared. At Apply the fields left empty are left out, so the address holds only
// what is set. A person picked in the kit's search of the roll, which a person's pill opens in a modal
// (resources/views/admin/lists/findPerson.blade.php), is put into that pill as its chosen radio, the pill's
// words rewritten, a filter under Add filter made a pill first, and the modal closed (the event
// mh:modal-close), sending nothing. A record's pill whose choices were not read when the page opened
// (data-mh-choices-from) fetches its choices, as JSON, the first time it is opened, adds each as a radio
// beside "Any" and takes away its link "Show choices…", sending nothing; where the fetch fails the link
// stays, and leads to that page as it does with script off. Save view and Save as new view save what the form holds now, applied or not. With script
// off the same form works as it is drawn: every field is in the form, Remove filter is a link, and a view
// is saved as the address last applied. Where the bar names the parts its Apply redraws, the parts'
// script (public/assets/parts.js) sends it in place, once this file has left the empty fields out, and a
// bar it draws again is made ready in the same way as one drawn with the page (the event mh:parts). It
// loads nothing and keeps nothing.
'use strict';

(() => {
    /** The Add filter menu's text while every filter is on the bar. */
    const EMPTY = '[data-mh-add-empty]';

    /**
     * Whether a field holds nothing to send: an empty text or day, or a radio of "Any" or the list's own order.
     *
     * @param {Element} field The field.
     * @returns {boolean}
     */
    const blank = (field) => field instanceof HTMLInputElement && field.type !== 'hidden' && field.value === '';

    /** The months as the bar writes a day. */
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /**
     * A day of a date field as the bar writes it: "Oct 1", with its year where it is not this year's.
     *
     * @param {string} value The day, `Y-m-d`.
     * @param {number} shift Days to move it by: -1 for the day before a range's end.
     * @param {string} year This year.
     * @returns {string}
     */
    const day = (value, shift, year) => {
        const [y, m, d] = value.split('-').map(Number);
        const moved = new Date(Date.UTC(y, m - 1, d + shift));
        const text = `${MONTHS[moved.getUTCMonth()]} ${moved.getUTCDate()}`;
        return String(moved.getUTCFullYear()) === year ? text : `${text}, ${moved.getUTCFullYear()}`;
    };

    /**
     * A day, `Y-m-d`, as a date in UTC, so arithmetic on it never meets a clock change.
     *
     * @param {string} value The day.
     * @returns {Date}
     */
    const utcDay = (value) => {
        const [y, m, d] = value.split('-').map(Number);
        return new Date(Date.UTC(y, m - 1, d));
    };

    /**
     * A date in UTC as a day, `Y-m-d`.
     *
     * @param {Date} date The date.
     * @returns {string}
     */
    const dayOf = (date) => date.toISOString().slice(0, 10);

    /**
     * The first and last day of Last at a number and a unit, counted from today, by the table the
     * contract states: N days or weeks back with today the first of them, or the day after the day N months
     * or years before, that month's last day taken where it lacks today's day.
     *
     * @param {number} count The number, 1 to 999.
     * @param {string} unit Days, Weeks, Months or Years.
     * @param {string} today Today, `Y-m-d`.
     * @returns {[string, string]}
     */
    const countedDays = (count, unit, today) => {
        const end = utcDay(today);
        if (unit === 'Days' || unit === 'Weeks') {
            const back = (unit === 'Days' ? 1 : 7) * count - 1;
            return [dayOf(new Date(end.getTime() - back * 86400000)), today];
        }
        const months = (unit === 'Months' ? 1 : 12) * count;
        const index = end.getUTCFullYear() * 12 + end.getUTCMonth() - months;
        const year = Math.floor(index / 12);
        const month = index % 12;
        const length = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
        const before = new Date(Date.UTC(year, month, Math.min(end.getUTCDate(), length) + 1));
        return [dayOf(before), today];
    };

    /**
     * Last's number and unit as one preset, `last14Days`, its name and the days it covers today; null
     * while the number is not one a preset takes.
     *
     * @param {Element} range The range's panel.
     * @returns {{value: string, name: string, days: string}|null}
     */
    const counted = (range) => {
        const count = range.querySelector('[data-mh-range-count]');
        const unit = range.querySelector('[data-mh-range-unit]');
        if (!(count instanceof HTMLInputElement) || !(unit instanceof HTMLSelectElement) || !/^[1-9][0-9]{0,2}$/.test(count.value)) {
            return null;
        }
        const number = Number(count.value);
        const year = range.getAttribute('data-year') || '';
        const [from, until] = countedDays(number, unit.value, range.getAttribute('data-today') || '');
        const first = day(from, 0, year);
        const last = day(until, 0, year);
        const words = unit.value.toLowerCase();
        return {
            value: `last${number}${unit.value}`,
            name: `Last ${number} ${number === 1 ? words.slice(0, -1) : words}`,
            days: first === last ? first : `${first} – ${last}`,
        };
    };

    /**
     * The quarter Quarter's field names now.
     *
     * @param {Element} range The range's panel.
     * @returns {HTMLOptionElement|null}
     */
    const quarterOf = (range) => {
        const quarters = range.querySelector('[data-mh-range-quarters]');
        return quarters instanceof HTMLSelectElement ? quarters.selectedOptions[0] || null : null;
    };

    /**
     * The name of the calendar quarter two days are exactly, "Q3 2026"; empty where they are not one.
     *
     * @param {string} from The first day, `Y-m-d`.
     * @param {string} last The last day included, `Y-m-d`.
     * @returns {string}
     */
    const quarterName = (from, last) => {
        const first = utcDay(from);
        const month = first.getUTCMonth();
        if (first.getUTCDate() !== 1 || month % 3 !== 0) {
            return '';
        }
        const end = new Date(Date.UTC(first.getUTCFullYear(), month + 3, 0));
        return dayOf(end) === last ? `Q${month / 3 + 1} ${first.getUTCFullYear()}` : '';
    };

    /**
     * What a range of days says, as its fields stand: its preset's name, the quarter, or the days it includes.
     *
     * @param {HTMLElement} range The range's panel.
     * @returns {string} Empty while nothing is set.
     */
    const rangeWords = (range) => {
        const checked = range.querySelector('input[type="radio"]:checked');
        if (checked instanceof HTMLInputElement && checked.hasAttribute('data-mh-range-last')) {
            return counted(range)?.name || '';
        }
        if (checked instanceof HTMLInputElement && checked.hasAttribute('data-mh-range-quarter')) {
            return quarterOf(range)?.textContent?.trim() || '';
        }
        if (checked instanceof HTMLInputElement && checked.value !== '') {
            return checked.getAttribute('data-name') || checked.closest('label')?.textContent?.trim() || '';
        }
        const year = range.getAttribute('data-year') || '';
        const through = range.getAttribute('data-through') === 'yes';
        const [from, until] = Array.from(range.querySelectorAll('input[type="date"]')).map((field) => (field instanceof HTMLInputElement ? field.value : ''));
        const lastDay = until ? dayOf(new Date(utcDay(until).getTime() - (through ? 0 : 86400000))) : '';
        const quarter = from && lastDay ? quarterName(from, lastDay) : '';
        if (quarter) {
            return quarter;
        }
        const first = from ? day(from, 0, year) : '';
        const last = until ? day(until, through ? 0 : -1, year) : '';
        if (first && last) {
            return first === last ? first : `${first} – ${last}`;
        }
        return first ? `from ${first}` : (last ? `until ${last}` : '');
    };

    /**
     * Make a range's fields send what its chosen mode means, and show what it covers: Last's radio sends
     * the one preset its number and unit make; Quarter sets the day fields to its quarter's days and sends
     * them; the day fields are shown only while Custom range is chosen and sent only while it or Quarter
     * is; the line of days is shown while any other mode is. A range that offers no preset keeps its fields
     * as they are.
     *
     * @param {Element} range The range's panel.
     */
    const syncRange = (range) => {
        const custom = range.querySelector('input[data-mh-range-custom]');
        if (!(custom instanceof HTMLInputElement)) {
            return;
        }
        const last = range.querySelector('input[data-mh-range-last]');
        const count = counted(range);
        if (last instanceof HTMLInputElement) {
            last.value = count?.value || '';
            last.setAttribute('data-days', count?.days || '');
        }
        const checked = range.querySelector('input[type="radio"]:checked');
        const isQuarter = checked instanceof HTMLInputElement && checked.hasAttribute('data-mh-range-quarter');
        const quarter = isQuarter ? quarterOf(range) : null;
        const dates = Array.from(range.querySelectorAll('input[type="date"]'));
        if (quarter) {
            const [from, until] = dates;
            if (from instanceof HTMLInputElement && until instanceof HTMLInputElement) {
                from.value = quarter.getAttribute('data-from') || '';
                until.value = quarter.getAttribute('data-until') || '';
            }
        }
        const chosen = checked instanceof HTMLInputElement && checked !== custom ? checked : null;
        const fields = range.querySelector('[data-mh-range-fields]');
        if (fields instanceof HTMLElement) {
            fields.hidden = chosen !== null;
            for (const field of dates) {
                if (field instanceof HTMLInputElement) {
                    field.disabled = chosen !== null && !isQuarter;
                }
            }
        }
        const line = range.querySelector('[data-mh-range-days]');
        if (line instanceof HTMLElement) {
            const days = quarter ? quarter.getAttribute('data-days') : chosen?.getAttribute('data-days');
            line.hidden = chosen === null;
            line.textContent = days || '';
        }
    };

    /**
     * What a pill says for its fields as they stand: its label, and what a field is set to.
     *
     * @param {HTMLElement} pill The pill's <details> element.
     * @returns {{text: string, set: boolean}}
     */
    const words = (pill) => {
        const label = pill.getAttribute('data-label') || '';
        const range = pill.querySelector('[data-mh-range]');
        if (range instanceof HTMLElement) {
            const said = rangeWords(range);
            return said === '' ? { text: label, set: false } : { text: `${label}: ${said}`, set: true };
        }
        const checked = pill.querySelector('input[type="radio"]:checked');
        if (checked instanceof HTMLInputElement) {
            const text = checked.closest('label')?.textContent?.trim() || '';
            return checked.value === '' ? { text: label, set: false } : { text: `${label}: ${text}`, set: true };
        }
        const typed = Array.from(pill.querySelectorAll('input:not([type="radio"])'))
            .filter((field) => field instanceof HTMLInputElement && field.value !== '')
            .map((field) => field.value);
        return typed.length === 0 ? { text: label, set: false } : { text: `${label}: ${typed.join(', ')}`, set: true };
    };

    /**
     * Write a pill's words into its summary, keeping the summary's icon, and give it the look they ask.
     * Sort, drawn as a button and not a pill, keeps its button's look.
     *
     * @param {HTMLElement} pill The pill's <details> element.
     */
    const rewrite = (pill) => {
        const summary = pill.querySelector('summary');
        if (!summary) {
            return;
        }
        const { text, set } = words(pill);
        const node = Array.from(summary.childNodes).find((child) => child.nodeType === Node.TEXT_NODE);
        if (node) {
            node.textContent = text;
        } else {
            summary.prepend(document.createTextNode(text));
        }
        if (summary.classList.contains('mh-pill')) {
            summary.classList.toggle('mh-pill--set', set);
        }
        if (set) {
            summary.setAttribute('aria-current', 'true');
        } else {
            summary.removeAttribute('aria-current');
        }
    };

    /**
     * Show "All filters added" in the Add filter menu only while it offers no filter.
     *
     * @param {Element} menu The Add filter menu.
     */
    const syncMenu = (menu) => {
        const empty = menu.querySelector(EMPTY);
        if (empty instanceof HTMLElement) {
            empty.hidden = Array.from(menu.querySelectorAll('[data-mh-add]')).some((group) => group instanceof HTMLElement && !group.hidden);
        }
    };

    /**
     * Make a filter under Add filter a pill of its own, opened, before Add filter.
     *
     * @param {HTMLElement} group The filter's group in the Add filter menu.
     */
    const add = (group) => {
        const fields = group.querySelector('[data-mh-add-fields]');
        const menu = group.closest('[data-mh-add-menu]');
        if (!(fields instanceof HTMLElement) || !(menu instanceof HTMLDetailsElement)) {
            return;
        }
        const pill = document.createElement('details');
        pill.className = 'dropdown mh-dropdown';
        pill.setAttribute('data-mh-pill', '');
        pill.setAttribute('data-field', group.getAttribute('data-mh-add') || '');
        pill.setAttribute('data-label', group.getAttribute('data-label') || '');
        const summary = document.createElement('summary');
        summary.className = 'btn mh-btn--soft mh-pill';
        const list = document.createElement('div');
        list.className = 'dropdown-menu';
        pill.append(summary, list);
        fields.hidden = false;
        list.append(fields);
        fields.querySelector('[data-mh-bar-remove]')?.removeAttribute('hidden');
        rewrite(pill);
        menu.before(pill);
        group.hidden = true;
        syncMenu(menu);
        menu.open = false;
        pill.open = true;
    };

    /**
     * Clear a filter's fields, take its pill off the bar, and offer the filter under Add filter again.
     *
     * @param {HTMLDetailsElement} pill The pill's <details> element.
     */
    const remove = (pill) => {
        for (const field of pill.querySelectorAll('input:not([data-mh-range-count])')) {
            if (field.type === 'radio') {
                field.checked = field.value === '';
            } else {
                field.value = '';
            }
        }
        for (const range of pill.querySelectorAll('[data-mh-range]')) {
            syncRange(range);
        }
        const menu = pill.closest('[data-mh-list-bar]')?.querySelector('[data-mh-add-menu]');
        const name = pill.getAttribute('data-field') || '';
        if (!(menu instanceof HTMLDetailsElement)) {
            pill.hidden = true;
            return;
        }
        let group = Array.from(menu.querySelectorAll('[data-mh-add]')).find((one) => one.getAttribute('data-mh-add') === name);
        if (!(group instanceof HTMLElement)) {
            group = document.createElement('div');
            group.className = 'mh-bar__group';
            group.setAttribute('data-mh-add', name);
            group.setAttribute('data-label', pill.getAttribute('data-label') || '');
            const pick = document.createElement('button');
            pick.type = 'button';
            pick.className = 'dropdown-item';
            pick.setAttribute('data-mh-add-pick', '');
            pick.textContent = pill.getAttribute('data-label') || '';
            group.append(pick);
            menu.querySelector(':scope > .dropdown-menu')?.append(group);
        }
        let fields = pill.querySelector('[data-mh-add-fields]');
        if (!(fields instanceof HTMLElement)) {
            fields = document.createElement('div');
            fields.className = 'mh-bar__fields';
            fields.setAttribute('data-mh-add-fields', '');
            for (const child of Array.from(pill.querySelector(':scope > .dropdown-menu')?.children || [])) {
                fields.append(child);
            }
        }
        fields.hidden = true;
        group.append(fields);
        group.hidden = false;
        pill.remove();
        syncMenu(menu);
    };

    /**
     * Put a person picked in the search of the roll into their filter's pill on the bar, as its one chosen
     * radio beside "Any", and rewrite its words; a filter still under Add filter becomes a pill first.
     *
     * @param {HTMLAnchorElement} link The person's link, which names the field, the person's id and their name.
     * @returns {boolean} Whether the bar has the filter, so the person was put in it.
     */
    const pickPerson = (link) => {
        const field = link.getAttribute('data-field') || '';
        const id = link.getAttribute('data-id') || '';
        const bar = document.querySelector('[data-mh-list-bar]');
        if (!bar || field === '' || id === '') {
            return false;
        }
        const pillOf = () => Array.from(bar.querySelectorAll('[data-mh-pill]')).find((one) => one.getAttribute('data-field') === field);
        if (!pillOf()) {
            const group = Array.from(bar.querySelectorAll('[data-mh-add]')).find((one) => one.getAttribute('data-mh-add') === field);
            if (group instanceof HTMLElement) {
                add(group);
            }
        }
        const pill = pillOf();
        const radios = pill?.querySelector('[data-mh-person-radios]');
        if (!(pill instanceof HTMLDetailsElement) || !(radios instanceof HTMLElement)) {
            return false;
        }
        for (const radio of Array.from(radios.querySelectorAll('input[type="radio"]'))) {
            if (radio instanceof HTMLInputElement && radio.value !== '') {
                radio.closest('label')?.remove();
            }
        }
        const label = document.createElement('label');
        label.className = 'mh-bar__choice mh-bar__radio';
        const radio = document.createElement('input');
        radio.type = 'radio';
        radio.className = 'form-check-input';
        radio.name = field;
        radio.value = id;
        radio.checked = true;
        const name = document.createElement('span');
        name.textContent = link.getAttribute('data-name') || '';
        label.append(radio, name);
        radios.append(label);
        rewrite(pill);
        pill.open = false;
        return true;
    };

    /**
     * The list's address as the bar's form holds it now, the empty fields left out: its path and query.
     *
     * @param {HTMLFormElement} form The bar's form.
     * @returns {string}
     */
    const heldNow = (form) => {
        const query = new URLSearchParams();
        for (const field of Array.from(form.elements)) {
            if (!(field instanceof HTMLInputElement) || field.disabled || !field.name || blank(field) || field.hasAttribute('data-mh-range-helper')) {
                continue;
            }
            if ((field.type === 'radio' || field.type === 'checkbox') && !field.checked) {
                continue;
            }
            query.append(field.name, field.value);
        }
        const path = new URL(form.action, window.location.href).pathname;
        const text = query.toString();
        return text === '' ? path : `${path}?${text}`;
    };

    /**
     * The bar's own form, beside an element of the bar.
     *
     * @param {Element} element An element of the bar.
     * @returns {HTMLFormElement|null}
     */
    const barForm = (element) => {
        const form = element.closest('[data-mh-list-bar]')?.querySelector('form[data-testid="listForm"]');
        return form instanceof HTMLFormElement ? form : null;
    };

    /**
     * Make the bars on the page ready for script: each range of days shows the fields of its chosen mode,
     * and each filter under Add filter is offered as a button that makes it a pill, its heading and its
     * fields folded away.
     */
    const prepare = () => {
        for (const range of document.querySelectorAll('[data-mh-list-bar] [data-mh-range]')) {
            syncRange(range);
        }
        for (const group of document.querySelectorAll('[data-mh-list-bar] [data-mh-add]')) {
            group.querySelector('[data-mh-add-pick]')?.removeAttribute('hidden');
            const heading = group.querySelector('[data-mh-add-heading]');
            const fields = group.querySelector('[data-mh-add-fields]');
            if (heading instanceof HTMLElement && fields instanceof HTMLElement) {
                heading.hidden = true;
                fields.hidden = true;
            }
        }
    };

    prepare();
    document.addEventListener('mh:parts', prepare);

    /**
     * Fetch the choices of a record's pill the first time it is opened, as JSON from the page its radios
     * name, and add each as a radio of the filter's field beside "Any", in place of the link to that page.
     *
     * @param {HTMLDetailsElement} pill The pill, just opened.
     * @returns {Promise<void>}
     */
    const fetchChoices = async (pill) => {
        const radios = pill.querySelector('[data-mh-choices-from]');
        if (!(radios instanceof HTMLElement) || radios.hasAttribute('data-mh-choices-asked')) {
            return;
        }
        radios.setAttribute('data-mh-choices-asked', '');
        const field = pill.getAttribute('data-field') || '';
        let given;
        try {
            const answer = await fetch(radios.getAttribute('data-mh-choices-from') || '', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!answer.ok) {
                throw new Error(String(answer.status));
            }
            given = await answer.json();
        } catch {
            radios.removeAttribute('data-mh-choices-asked');
            return;
        }
        if (!given || given.field !== field || !Array.isArray(given.choices)) {
            radios.removeAttribute('data-mh-choices-asked');
            return;
        }
        const drawn = new Set(Array.from(radios.querySelectorAll('input[type="radio"]')).map((radio) => radio instanceof HTMLInputElement ? radio.value : ''));
        for (const choice of given.choices) {
            const value = typeof choice?.value === 'string' ? choice.value : '';
            if (value === '' || drawn.has(value)) {
                continue;
            }
            const label = document.createElement('label');
            label.className = 'mh-bar__choice mh-bar__radio';
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.className = 'form-check-input';
            radio.name = field;
            radio.value = value;
            const name = document.createElement('span');
            name.textContent = typeof choice.name === 'string' ? choice.name : '';
            label.append(radio, name);
            radios.append(label);
        }
        radios.removeAttribute('data-mh-choices-from');
        pill.querySelector('[data-mh-choices-link]')?.closest('li, a')?.remove();
    };

    // The toggle of a menu does not bubble, so it is taken on its way down.
    document.addEventListener('toggle', (event) => {
        const pill = event.target;
        if (pill instanceof HTMLDetailsElement && pill.open && pill.matches('[data-mh-list-bar] [data-mh-pill]')) {
            void fetchChoices(pill);
        }
    }, true);

    /**
     * Follow a change of a field of the bar: a range shows what its mode now covers, Last's number or unit
     * or Quarter's quarter chooses its mode, and the pill's words are rewritten.
     *
     * @param {Event} event The change, or the typing of Last's number.
     */
    const changed = (event) => {
        const field = event.target;
        const own = field instanceof HTMLInputElement || field instanceof HTMLSelectElement;
        const range = own ? field.closest('[data-mh-list-bar] [data-mh-range]') : null;
        if (range && field instanceof HTMLSelectElement && field.hasAttribute('data-mh-range-unit')) {
            // The number is held to the most the chosen unit takes, so no count covers more days than the list does.
            const count = range.querySelector('[data-mh-range-count]');
            const most = field.selectedOptions[0] ? field.selectedOptions[0].getAttribute('data-most') : null;
            if (count instanceof HTMLInputElement && most) {
                count.max = most;
                if (Number(count.value) > Number(most)) {
                    count.value = most;
                }
            }
        }
        if (range && (field.hasAttribute('data-mh-range-count') || field.hasAttribute('data-mh-range-unit'))) {
            const last = range.querySelector('input[data-mh-range-last]');
            if (last instanceof HTMLInputElement) {
                last.checked = true;
            }
        }
        if (range && field.hasAttribute('data-mh-range-quarters')) {
            const quarter = range.querySelector('input[data-mh-range-quarter]');
            if (quarter instanceof HTMLInputElement) {
                quarter.checked = true;
            }
        }
        if (range) {
            syncRange(range);
        }
        const pill = own ? field.closest('[data-mh-list-bar] [data-mh-pill]') : null;
        if (!(pill instanceof HTMLDetailsElement)) {
            return;
        }
        rewrite(pill);
        if (field instanceof HTMLInputElement && field.type === 'radio' && !range) {
            pill.open = false;
        }
    };

    document.addEventListener('change', changed);
    document.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mh-range-count')) {
            changed(event);
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        const own = barForm(form);
        if (form === own) {
            for (const range of form.querySelectorAll('[data-mh-range]')) {
                syncRange(range);
            }
            for (const field of Array.from(form.elements)) {
                if ((field instanceof HTMLInputElement && blank(field)) || ((field instanceof HTMLInputElement || field instanceof HTMLSelectElement) && field.hasAttribute('data-mh-range-helper'))) {
                    field.disabled = true;
                }
            }
            return;
        }
        const from = form.querySelector('input[name="from"]');
        if (own && form.hasAttribute('data-mh-bar-save') && from instanceof HTMLInputElement) {
            from.value = heldNow(own);
        }
    }, true);

    // Taken before the modal's script reads the link, so the form it opens saves what the bar holds now.
    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const saveNew = target?.closest('a[data-mh-bar-save]');
        const own = saveNew ? barForm(saveNew) : null;
        if (saveNew instanceof HTMLAnchorElement && own) {
            const link = new URL(saveNew.href);
            link.searchParams.set('from', heldNow(own));
            saveNew.href = link.toString();
        }
    }, true);

    // Taken before the modal's script reads the press, so the person's link leads nowhere and the modal closes.
    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const person = target?.closest('a[data-mh-person-pick]');
        if (person instanceof HTMLAnchorElement && pickPerson(person)) {
            event.preventDefault();
            document.dispatchEvent(new CustomEvent('mh:modal-close'));
        }
    }, true);

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const pick = target?.closest('[data-mh-list-bar] [data-mh-add-pick]');
        if (pick) {
            event.preventDefault();
            const group = pick.closest('[data-mh-add]');
            if (group instanceof HTMLElement) {
                add(group);
            }
            return;
        }
        const removing = target?.closest('[data-mh-list-bar] [data-mh-bar-remove]');
        const pill = removing?.closest('[data-mh-pill]');
        if (removing && pill instanceof HTMLDetailsElement) {
            event.preventDefault();
            remove(pill);
        }
    });
})();
