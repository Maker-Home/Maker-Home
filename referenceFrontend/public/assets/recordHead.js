// The head of a record's page that stands in sections (resources/views/components/record-head.blade.php): a
// program's page, which is its form, or a page that is no form. Every such head is marked
// data-mh-record-head, and a head over a form names it in data-mh-record-form; Save stands in the head
// and sends that form by its form attribute. The page's sections are marked data-mh-record-section, and
// each link of the head names its section in data-mh-record-link.
//
// On every such page the head's links are tabs (the WAI-ARIA tabs pattern): one section is shown at a
// time, the open tab's, and every other section a tab names is hidden; the open one is the tab panel
// (role tabpanel), labelled by its tab, and its tab is marked selected and is the one the Tab key stops on,
// kept in view in its line on a narrow screen. A press of a tab opens its section where the page is,
// scrolled up to the section's top only where the page stands below it, and writes the tab into the
// address's fragment (history.replaceState), so a reload or a link opens it again. The arrow keys move
// between the tabs and open the one they reach, Home and End to the first and the last. On load, and when
// the fragment changes (a link on the page to #billing), the fragment names the tab to open: a section's
// id opens it, an element inside a section opens that section and scrolls to the element, and otherwise
// the first tab is open. A press of a link on the page to a section, or to an element inside one, does
// the same. With script off every section stands on the page and each tab jumps to it. The head's height
// is kept in the page's style as --mh-record-head, so a section a link jumps to stands below it. More
// itself opens and closes as the kit's other menus do (public/assets/menu.js).
//
// Where the head names a form, as the page is drawn and each time public/assets/parts.js redraws a part
// (mh:parts), this reads what each section's fields hold. A section whose fields hold anything else since
// is changed: its tab shows its dot, whose words a screen reader hears, and while any section is changed
// Save can be pressed (where the head draws Discard: a new record's page and an act's page draw none, and
// their button can be pressed from the start), every Save of a head that draws several (a form saved in
// several ways) held back and let go together, "Unsaved changes" is written into its live region, Discard shows and Discard
// changes, its entry in the head's More on a narrow screen, can be pressed; until then that entry is drawn
// disabled and a press of it does nothing. A head drawn over a form sent back refused
// (data-mh-record-changed) starts changed, the tab of the first field at fault, or else of the form's
// refusal, is opened and the fault scrolled to, and the tab of each section that holds a fault shows its
// dot with words that say so. A field the browser finds at fault as Save is pressed (its own checks: a
// field asked for left empty) is on a tab that may not be open: its tab is opened as the browser says so,
// before it puts the focus on the field.
// Discard is a link to the page itself that parts.js reads in place, so every field is drawn again as the
// record stands. Save's twin for the keyboard (data-mh-record-enter, marked as Save is) is switched with
// Save, and Enter in a field of the form, which presses it, presses Save, or nothing while Save is off.
//
// While a section is changed, leaving the page asks first: the browser's own question as the page is
// left, and the same question before a press that parts.js would answer by redrawing the part that holds
// the form, Discard and the form's own Save excepted. With script off Save sends the form, Discard and its
// entry are not shown, and each tab jumps to its section.
//
// A head marked data-mh-record-renews (a document's page, an event's) keeps the form as typed across a press on an
// attached record, which names its own parts and not the part that holds the form. Before such a press's
// parts move in, parts.js gives the page it fetched (mh:page-read). Where the head is not drawn back from a
// refusal (data-mh-record-changed) and that page holds a form of the same id whose every section's fields
// hold what this form's held when it was drawn, the form takes that form's version tag, so the next Save is
// not refused for the press; nothing else of the form is touched. Where any field differs, or the head is
// drawn back from a refusal, the form keeps its tag, and the next Save is refused as changed since it was
// read, with what was typed kept.
//
// The rule a page marked to renew keeps, since the renewal sees only what the fields hold: every value its
// Save can write is carried, as the record held it when the page was drawn, by a named field inside the
// form's sections that is not disabled while it can be sent, so a value changed on the server since is a
// field drawn otherwise and no new tag is taken over it. A field that is drawn the same whatever the record
// holds (a file field, a box that removes) does not carry its value: the page draws beside it, in the same
// group, a hidden field with the value as drawn, which the Save never reads (an event's picture's id). A
// value drawn empty that the Save sends only together with a change of a field that is compared, as part of
// that change (the reason a published event is moved, the advice a tax class is set on), needs no field of
// its own.
//
// On every head that names a form, a press that redraws the head and not the part that holds the form (a
// claim released, an instructor marked) leaves the head it draws with the mark of a form drawn back from a
// refusal where the head had it, since that form stays as typed: Save stays pressable and leaving still
// asks.
//
// A section marked data-mh-record-review is saved through a review, a step of the save drawn as a page of
// its own (a certification's permissions): where it holds a change, or the head is drawn back from a refusal,
// the form's Save sends the form as a page, as with script off, and not through parts.js, so the review its
// answer draws stands whole. It keeps nothing, writes nothing to a browser store and talks to no address.
'use strict';

(() => {
    /** The question asked before a press in the page would draw the form again with its changes. */
    const LEAVE = 'Leave this page? Changes you made are not saved.';

    /** How far from the edge of its line a tab is kept as it is scrolled into view, in pixels. */
    const MARGIN = 24;

    /** The name of the field of a form that holds the record's version tag (<x-record-tag>). */
    const TAG = 'etag';

    /** The words of the head's live region while the page holds changes not saved. */
    const UNSAVED_WORDS = 'Unsaved changes';

    /** The words a screen reader hears after a link whose section holds a change. */
    const CHANGED_WORDS = ', unsaved changes';

    /** The words a screen reader hears after a link whose section holds a field at fault. */
    const FAULT_WORDS = ', has an error';

    /** What marks a field at fault, or the words of its fault. */
    const FAULT = '.is-invalid, [aria-invalid="true"], .invalid-feedback.d-block';

    /** The form the values below were read from; null on a page with no record head. */
    let form = null;

    /** What each section's fields held when drawn, by the section's id. */
    let drawn = new Map();

    /** Whether the page's own form is being sent, so leaving does not ask. */
    let sending = false;

    /** Whether the form was sent as a page, to its review, so a second press sends it no more. */
    let sentAsPage = false;

    /** The id of the open tab's section; null before one is opened. */
    let open = null;

    /**
     * The page's record head.
     *
     * @returns {HTMLElement|null}
     */
    const headOf = () => {
        const head = document.querySelector('[data-mh-record-head]');
        return head instanceof HTMLElement ? head : null;
    };

    /**
     * The form a head names; null for a head over a page that is no form.
     *
     * @param {HTMLElement} head
     * @returns {HTMLFormElement|null}
     */
    const formOf = (head) => {
        const name = head.getAttribute('data-mh-record-form') || '';
        const named = name === '' ? null : document.getElementById(name);
        return named instanceof HTMLFormElement ? named : null;
    };

    /**
     * The form's sections.
     *
     * @param {HTMLFormElement} of
     * @returns {HTMLElement[]}
     */
    const sectionsOf = (of) => Array.from(of.querySelectorAll('[data-mh-record-section]')).filter((section) => section instanceof HTMLElement);

    /**
     * What a section's fields that the form sends hold now, as one text.
     *
     * @param {HTMLElement} section
     * @param {HTMLFormElement} of
     * @returns {string}
     */
    const valuesOf = (section, of) => {
        const values = [];
        for (const field of section.querySelectorAll('input, select, textarea')) {
            if (!(field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement)
                || field.name === '' || field.form !== of || field.matches(':disabled')) {
                continue;
            }
            if (field instanceof HTMLInputElement && (field.type === 'checkbox' || field.type === 'radio')) {
                if (field.checked) {
                    values.push([field.name, field.value]);
                }
            } else if (field instanceof HTMLInputElement && field.type === 'file') {
                values.push([field.name, Array.from(field.files || []).map((file) => file.name).join('/')]);
            } else if (field instanceof HTMLSelectElement) {
                values.push([field.name, Array.from(field.selectedOptions).map((option) => option.value).join('/')]);
            } else {
                values.push([field.name, field.value]);
            }
        }
        return JSON.stringify(values);
    };

    /**
     * The ids of the sections whose fields hold anything else than they were drawn with.
     *
     * @returns {Set<string>}
     */
    const changedSections = () => new Set(form === null ? [] : sectionsOf(form).filter((section) => drawn.get(section.id) !== valuesOf(section, form)).map((section) => section.id));

    /**
     * Whether the page holds changes not saved.
     *
     * @returns {boolean}
     */
    const unsaved = () => {
        const head = headOf();
        return form !== null && head !== null && (head.hasAttribute('data-mh-record-changed') || changedSections().size > 0);
    };

    /** Draw the head as the form now stands: Save, the words, Discard and each link's dot. */
    const refresh = () => {
        const head = headOf();
        if (head === null || form === null) {
            return;
        }
        const changed = changedSections();
        const faulted = new Set(sectionsOf(form).filter((section) => section.querySelector(FAULT) !== null).map((section) => section.id));
        const any = changed.size > 0 || head.hasAttribute('data-mh-record-changed');
        for (const save of head.querySelectorAll('[data-mh-record-save]')) {
            if (save instanceof HTMLButtonElement) {
                save.disabled = !any && head.querySelector('[data-mh-record-discard]') !== null;
            }
        }
        for (const shown of head.querySelectorAll('[data-mh-record-discard]')) {
            if (shown instanceof HTMLElement) {
                shown.hidden = !any;
            }
        }
        const words = head.querySelector('[data-mh-record-unsaved]');
        if (words instanceof HTMLElement && words.textContent !== (any ? UNSAVED_WORDS : '')) {
            words.textContent = any ? UNSAVED_WORDS : '';
        }
        for (const item of head.querySelectorAll('[data-mh-record-discard-item]')) {
            if (item instanceof HTMLElement) {
                item.hidden = false;
                item.setAttribute('aria-disabled', any ? 'false' : 'true');
                item.tabIndex = any ? 0 : -1;
            }
        }
        for (const link of head.querySelectorAll('[data-mh-record-link]')) {
            const id = link.getAttribute('data-mh-record-link') || '';
            const dot = link.querySelector('[data-mh-record-dot]');
            if (!(dot instanceof HTMLElement)) {
                continue;
            }
            const fault = faulted.has(id);
            dot.hidden = !fault && !changed.has(id);
            dot.classList.toggle('mh-record-head__dot--fault', fault);
            const words = dot.querySelector('.visually-hidden');
            if (words) {
                words.textContent = fault ? FAULT_WORDS : CHANGED_WORDS;
            }
        }
    };

    /**
     * The head's tabs.
     *
     * @returns {HTMLAnchorElement[]}
     */
    const tabsOf = () => {
        const head = headOf();
        return head === null ? [] : Array.from(head.querySelectorAll('a[data-mh-record-link]')).filter((tab) => tab instanceof HTMLAnchorElement);
    };

    /**
     * The section a tab names.
     *
     * @param {Element} tab
     * @returns {HTMLElement|null}
     */
    const panelOf = (tab) => {
        const panel = document.getElementById(tab.getAttribute('data-mh-record-link') || '');
        return panel instanceof HTMLElement && panel.hasAttribute('data-mh-record-section') ? panel : null;
    };

    /**
     * The id of the section a tab names that holds an element, the section itself among them; null where none does.
     *
     * @param {Element|null} element
     * @returns {string|null}
     */
    const sectionHolding = (element) => {
        if (element === null) {
            return null;
        }
        for (const tab of tabsOf()) {
            const panel = panelOf(tab);
            if (panel !== null && panel.contains(element)) {
                return panel.id;
            }
        }
        return null;
    };

    /**
     * Show one section and hide the others the tabs name, and mark its tab.
     *
     * @param {string|null} id The section's id; null, or one no tab names, opens the first.
     */
    const show = (id) => {
        const tabs = tabsOf();
        if (tabs.length === 0) {
            open = null;
            return;
        }
        const chosen = tabs.find((tab) => tab.getAttribute('data-mh-record-link') === id && panelOf(tab) !== null) || tabs[0];
        open = chosen.getAttribute('data-mh-record-link');
        for (const tab of tabs) {
            const here = tab === chosen;
            tab.setAttribute('aria-selected', here ? 'true' : 'false');
            tab.tabIndex = here ? 0 : -1;
            const panel = panelOf(tab);
            if (panel !== null) {
                panel.hidden = !here;
                panel.setAttribute('role', 'tabpanel');
                panel.setAttribute('aria-labelledby', tab.id);
            }
        }
        const strip = chosen.closest('.mh-record-head__links');
        if (strip instanceof HTMLElement
            && (chosen.offsetLeft < strip.scrollLeft || chosen.offsetLeft + chosen.offsetWidth > strip.scrollLeft + strip.clientWidth)) {
            strip.scrollLeft = Math.max(0, chosen.offsetLeft - MARGIN);
        }
    };

    /**
     * Write the open tab into the address's fragment, without a jump.
     *
     * @param {string} fragment
     */
    const remember = (fragment) => {
        if (window.location.hash !== `#${fragment}`) {
            window.history.replaceState(window.history.state, '', `#${fragment}`);
        }
    };

    /**
     * Scroll up to the open section's top where the page stands below it, so a tab opened from far down
     * its neighbour starts at its own top.
     */
    const toTopOfOpen = () => {
        const head = headOf();
        const panel = open === null ? null : document.getElementById(open);
        if (head !== null && panel !== null && panel.getBoundingClientRect().top < head.getBoundingClientRect().bottom) {
            panel.scrollIntoView({ block: 'start' });
        }
    };

    /**
     * Open what a fragment names: a section, or the section that holds the element it names, which is then
     * scrolled to. A fragment that names neither opens the open tab again, or the first.
     *
     * @param {string} fragment The fragment, without its #.
     * @param {boolean} scroll Whether to scroll to what it names.
     * @returns {boolean} Whether the fragment named a section or an element inside one.
     */
    const openFragment = (fragment, scroll) => {
        let named = null;
        try {
            named = fragment === '' ? null : document.getElementById(decodeURIComponent(fragment));
        } catch {
            named = null;
        }
        const section = sectionHolding(named);
        if (section === null) {
            show(open);
            return false;
        }
        show(section);
        if (scroll && named !== null) {
            named.scrollIntoView({ block: 'start' });
        }
        return true;
    };

    /**
     * Open a tab pressed or reached by a key.
     *
     * @param {HTMLAnchorElement} tab
     * @param {boolean} focus Whether to put the focus on it.
     */
    const choose = (tab, focus) => {
        show(tab.getAttribute('data-mh-record-link'));
        if (open !== null) {
            remember(open);
        }
        toTopOfOpen();
        if (focus) {
            tab.focus();
        }
    };

    /** Keep the head's height in the page's style, for the sections' place under it. */
    const measure = () => {
        const head = headOf();
        if (head !== null) {
            document.documentElement.style.setProperty('--mh-record-head', `${head.offsetHeight}px`);
        }
    };

    /** Scroll to the first field at fault of a form sent back refused, or else to its refusal. */
    const showFault = () => {
        const head = headOf();
        if (head === null || form === null || !head.hasAttribute('data-mh-record-changed')) {
            return;
        }
        const fault = form.querySelector(FAULT) || form.querySelector('[role="alert"]');
        if (!(fault instanceof HTMLElement)) {
            return;
        }
        const section = sectionHolding(fault);
        if (section !== null) {
            show(section);
        }
        fault.scrollIntoView({ block: 'center' });
        const field = fault.matches('input, select, textarea') ? fault : fault.closest('.mb-3, fieldset')?.querySelector('input:not([type="hidden"]), select, textarea');
        if (field instanceof HTMLElement && !field.matches(':disabled')) {
            field.focus({ preventScroll: true });
        }
    };

    /** Read the form as it is drawn now, and draw the head from it. */
    const start = () => {
        const head = headOf();
        form = head === null ? null : formOf(head);
        drawn = new Map(form === null ? [] : sectionsOf(form).map((section) => [section.id, valuesOf(section, form)]));
        sending = false;
        measure();
        if (open === null) {
            openFragment(window.location.hash.replace(/^#/, ''), true);
        } else {
            show(open);
        }
        refresh();
        showFault();
    };

    /**
     * Whether a Save of the form leads to a review, a step of its save drawn as a page of its own: a section
     * marked data-mh-record-review holds a change, or the head is drawn back from a refusal over a form that
     * has such a section, whose change the page cannot tell from what it drew.
     *
     * @param {HTMLFormElement} of
     * @returns {boolean}
     */
    const reviewed = (of) => {
        const marked = sectionsOf(of).filter((section) => section.hasAttribute('data-mh-record-review'));
        if (marked.length === 0) {
            return false;
        }
        const head = headOf();
        const changed = changedSections();
        return (head !== null && head.hasAttribute('data-mh-record-changed')) || marked.some((section) => changed.has(section.id));
    };

    /**
     * Whether a press would redraw the part that holds the form, so its changes would be lost.
     *
     * @param {Element} pressed The link or the form pressed.
     * @returns {boolean}
     */
    const redrawsTheForm = (pressed) => {
        if (form === null || pressed === form || pressed.hasAttribute('data-mh-record-discard') || pressed.hasAttribute('data-mh-record-discard-item')) {
            return false;
        }
        const ids = (pressed.getAttribute('data-mh-target') || '').split(/\s+/).filter((id) => id !== '');
        return ids.some((id) => {
            const part = document.getElementById(id);
            return part !== null && form !== null && part.contains(form);
        });
    };

    /**
     * Ask before a press that would lose the changes, and stop it where the person stays.
     *
     * @param {Event} event
     * @param {Element|null} pressed
     */
    const askFirst = (event, pressed) => {
        if (pressed === null || !unsaved() || !redrawsTheForm(pressed)) {
            return;
        }
        if (!window.confirm(LEAVE)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    };

    /**
     * After a press whose parts are about to move in, on any head that names a form: where the press does
     * not redraw the part that holds the form, keep the mark of a form drawn back from a refusal on the head
     * it redraws, since that form stays as it was typed. On a head marked data-mh-record-renews, where the
     * head bears no such mark, take the fetched form's version tag where every section of it holds what this
     * form's held when it was drawn.
     *
     * @param {Event} event mh:page-read, with the page fetched and the ids of the parts it redraws.
     */
    const renew = (event) => {
        const head = headOf();
        const detail = event instanceof CustomEvent && event.detail ? event.detail : null;
        if (head === null || form === null || detail === null || !(detail.page instanceof Document)) {
            return;
        }
        const ids = Array.isArray(detail.ids) ? detail.ids.filter((id) => typeof id === 'string') : [];
        const holder = ids.some((id) => {
            const part = document.getElementById(id);
            return part !== null && form !== null && part.contains(form);
        });
        if (holder) {
            return;
        }
        if (head.hasAttribute('data-mh-record-changed')) {
            const there = ids.includes(head.id) ? detail.page.getElementById(head.id) : null;
            if (there !== null) {
                there.setAttribute('data-mh-record-changed', '');
            }
            return;
        }
        if (!head.hasAttribute('data-mh-record-renews')) {
            return;
        }
        const fetched = detail.page.getElementById(form.id);
        if (fetched === null || fetched.tagName !== 'FORM') {
            return;
        }
        const read = sectionsOf(fetched).map((section) => [section.id, valuesOf(section, fetched)]);
        if (read.length !== drawn.size || read.some(([id, values]) => drawn.get(id) !== values)) {
            return;
        }
        const tagThere = fetched.querySelector(`input[name="${TAG}"]`);
        const tagHere = form.querySelector(`input[name="${TAG}"]`);
        if (tagThere instanceof HTMLInputElement && tagHere instanceof HTMLInputElement) {
            tagHere.value = tagThere.value;
        }
    };

    /** Show the mark that stands for the status on a narrow screen: without script the status is drawn whole. */
    const showMarks = () => {
        document.querySelectorAll('[data-mh-record-mark]').forEach((mark) => {
            mark.hidden = false;
        });
    };

    showMarks();
    document.addEventListener('mh:parts', showMarks);
    document.addEventListener('click', (event) => {
        const mark = event.target instanceof Element ? event.target.closest('[data-mh-record-mark]') : null;
        if (mark !== null) {
            mark.setAttribute('aria-expanded', mark.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
        }
    });
    document.addEventListener('input', refresh);
    document.addEventListener('change', refresh);
    document.addEventListener('mh:rows-changed', refresh);
    document.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-mh-order-move]')) {
            window.setTimeout(refresh);
        }
    });
    document.addEventListener('mh:parts', () => {
        const head = headOf();
        if (head !== null && formOf(head) !== form) {
            start();
            return;
        }
        sending = false;
        measure();
        show(open);
        refresh();
    });
    document.addEventListener('mh:page-read', renew);
    document.addEventListener('mh:release', (event) => {
        if (event.target === form) {
            sending = false;
        }
    });
    document.addEventListener('submit', (event) => {
        if (event.target === form) {
            sending = true;
            if (reviewed(form)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                // Sent as a page once: a second press while the review loads sends nothing more.
                if (!sentAsPage) {
                    sentAsPage = true;
                    HTMLFormElement.prototype.submit.call(form);
                }
            }
            return;
        }
        askFirst(event, event.target instanceof Element ? event.target : null);
    }, true);
    // Enter in a field of the form presses the form's first submit button, the head's twin of Save for the
    // keyboard (data-mh-record-enter), which hands the press to Save itself, so it is Save's in every way:
    // its pair, its address, its parts and the place the focus comes back to. Where the twin is disabled,
    // as Save is, Enter sends nothing: a form whose first submit button is disabled is not submitted by
    // Enter.
    document.addEventListener('click', (event) => {
        const twin = event.target instanceof Element ? event.target.closest('[data-mh-record-enter]') : null;
        if (twin === null) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        const head = headOf();
        const save = head === null ? null : document.getElementById(`${head.id}Save`);
        if (form !== null && save instanceof HTMLButtonElement && !save.disabled && save.form === form) {
            form.requestSubmit(save);
        }
    }, true);
    document.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-mh-record-discard-item][aria-disabled="true"]')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        const link = event.target instanceof Element ? event.target.closest('a[data-mh-target]') : null;
        askFirst(event, link);
    }, true);
    window.addEventListener('beforeunload', (event) => {
        if (!sending && unsaved()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    window.addEventListener('pageshow', () => {
        sentAsPage = false;
    });
    window.addEventListener('resize', measure);
    // A press of a tab, or of a link on the page to a section or an element inside one, opens it in place.
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        const link = event.target instanceof Element ? event.target.closest('a[href^="#"]') : null;
        if (!(link instanceof HTMLAnchorElement)) {
            return;
        }
        if (link.hasAttribute('data-mh-record-link') && headOf()?.contains(link)) {
            event.preventDefault();
            choose(link, false);
            return;
        }
        const fragment = (link.getAttribute('href') || '').slice(1);
        if (fragment !== '' && openFragment(fragment, true)) {
            event.preventDefault();
            remember(fragment);
        }
    });
    // The arrow keys move between the tabs and open the one they reach; Home and End go to the first and the last.
    document.addEventListener('keydown', (event) => {
        const tab = event.target instanceof Element ? event.target.closest('a[data-mh-record-link]') : null;
        const tabs = tabsOf();
        const at = tab instanceof HTMLAnchorElement ? tabs.indexOf(tab) : -1;
        if (at < 0) {
            return;
        }
        const next = {
            ArrowRight: (at + 1) % tabs.length,
            ArrowLeft: (at - 1 + tabs.length) % tabs.length,
            Home: 0,
            End: tabs.length - 1,
        }[event.key];
        if (next === undefined) {
            return;
        }
        event.preventDefault();
        choose(tabs[next], true);
    });
    window.addEventListener('hashchange', () => {
        openFragment(window.location.hash.replace(/^#/, ''), true);
    });
    // A field the browser finds at fault as the form is sent may stand on a tab that is not open: the tab of
    // the first, the one the browser puts the focus on, is opened, so the browser can say what is wrong
    // there. The browser checks every field in one go, so the later ones of the same go are let be.
    let checking = false;
    document.addEventListener('invalid', (event) => {
        const field = event.target instanceof Element ? event.target : null;
        if (checking || form === null || field === null || !('form' in field) || field.form !== form) {
            return;
        }
        checking = true;
        window.setTimeout(() => {
            checking = false;
        });
        const section = sectionHolding(field);
        if (section !== null && section !== open) {
            show(section);
        }
    }, true);
    start();
})();
