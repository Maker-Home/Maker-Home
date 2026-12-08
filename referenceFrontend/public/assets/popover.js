// The kit's popover (<x-popover>, marked data-mh-popover), as a calendar's day opens what is on that
// day. Every page loads it. The box is the browser's own popover, so the browser keeps one open at a
// time and closes it on Escape and on a press elsewhere; this opens it from its host, the element marked
// data-mh-popover-host with the box's id: after the pointer rests on the host a moment, closing it a
// moment after the pointer leaves both the host and the box; and while the keyboard's focus is on a
// control of the host marked data-mh-popover-focus, closing it once the focus leaves both. A press on its
// button (<x-popover.button>, data-mh-popover-button) opens and closes it as the browser's own popover
// button does, which is how a touch opens it, and a press while the pointer holds it open keeps it open
// until it is closed. The box is placed under its host, or over it where there is no room below, inside
// the screen, and follows it as the page scrolls. The buttons are drawn hidden and shown here, as the page
// is drawn and as a part that holds one is redrawn (the event mh:parts); a browser without popovers
// shows none, and nothing opens. It keeps nothing, writes nothing to a browser store and talks to no
// address.
'use strict';

(() => {
    if (!('showPopover' in HTMLElement.prototype)) {
        return;
    }

    /** How long the pointer rests on a host before its box opens, in milliseconds. */
    const OPEN_AFTER = 150;

    /** How long after the pointer leaves the host and the box the box closes, in milliseconds. */
    const CLOSE_AFTER = 250;

    /** The space between a host and its box, and between the box and the screen's edge, in pixels. */
    const GAP = 6;

    /** @type {number} The open or close waiting to happen; 0 for none. */
    let waiting = 0;

    /** @type {WeakMap<HTMLElement, string>} How each open box was opened: by `pointer`, `focus` or `press`. */
    const openedBy = new WeakMap();

    /**
     * The element an event happened on, where it is one.
     *
     * @param {Event} event
     * @returns {Element|null}
     */
    const targetOf = (event) => (event.target instanceof Element ? event.target : null);

    /**
     * The box a host or a button names.
     *
     * @param {Element} element
     * @param {string} attribute
     * @returns {HTMLElement|null}
     */
    const boxNamedBy = (element, attribute) => {
        const box = document.getElementById(element.getAttribute(attribute) || '');
        return box instanceof HTMLElement && box.matches('[data-mh-popover]') ? box : null;
    };

    /**
     * The host of a box.
     *
     * @param {HTMLElement} box
     * @returns {HTMLElement|null}
     */
    const hostOf = (box) => {
        const host = document.querySelector(`[data-mh-popover-host="${CSS.escape(box.id)}"]`);
        return host instanceof HTMLElement ? host : null;
    };

    /** Forget the open or close waiting to happen. */
    const stopWaiting = () => {
        window.clearTimeout(waiting);
        waiting = 0;
    };

    /**
     * Do something after a while, in place of whatever was waiting.
     *
     * @param {() => void} act
     * @param {number} after
     */
    const later = (act, after) => {
        stopWaiting();
        waiting = window.setTimeout(act, after);
    };

    /**
     * Open a box, saying how.
     *
     * @param {HTMLElement} box
     * @param {string} how
     */
    const open = (box, how) => {
        stopWaiting();
        if (!box.matches(':popover-open')) {
            openedBy.set(box, how);
            try {
                box.showPopover();
            } catch {
                // The browser was opening another box as this one was asked for: that one stands.
                openedBy.delete(box);
            }
        }
    };

    /**
     * Close a box where it is open.
     *
     * @param {HTMLElement} box
     */
    const close = (box) => {
        stopWaiting();
        if (box.matches(':popover-open')) {
            box.hidePopover();
        }
    };

    /**
     * Place an open box under its host, or over it where there is no room below, inside the screen.
     *
     * @param {HTMLElement} box
     */
    const place = (box) => {
        const host = hostOf(box);
        if (!host) {
            return;
        }
        const around = host.getBoundingClientRect();
        const width = box.offsetWidth;
        const height = box.offsetHeight;
        const left = Math.max(GAP, Math.min(around.left, window.innerWidth - width - GAP));
        let top = around.bottom + GAP;
        if (top + height > window.innerHeight - GAP && around.top - GAP - height >= GAP) {
            top = around.top - GAP - height;
        }
        box.style.left = `${left}px`;
        box.style.top = `${top}px`;
    };

    /** Show every popover's button. */
    const showButtons = () => {
        for (const button of document.querySelectorAll('[data-mh-popover-button]')) {
            if (button instanceof HTMLElement) {
                button.hidden = false;
            }
        }
    };

    // The pointer: a mouse or a pen, never a touch, which presses the button.
    document.addEventListener('pointerenter', (event) => {
        const element = targetOf(event);
        if (!element || (event instanceof PointerEvent && event.pointerType === 'touch')) {
            return;
        }
        if (element.matches('[data-mh-popover]')) {
            stopWaiting();
            return;
        }
        if (!element.matches('[data-mh-popover-host]')) {
            return;
        }
        const box = boxNamedBy(element, 'data-mh-popover-host');
        if (!box) {
            return;
        }
        if (box.matches(':popover-open')) {
            stopWaiting();
            return;
        }
        later(() => open(box, 'pointer'), OPEN_AFTER);
    }, true);

    document.addEventListener('pointerleave', (event) => {
        const element = targetOf(event);
        if (!element || (event instanceof PointerEvent && event.pointerType === 'touch')) {
            return;
        }
        const box = element.matches('[data-mh-popover]') ? element : (element.matches('[data-mh-popover-host]') ? boxNamedBy(element, 'data-mh-popover-host') : null);
        if (!(box instanceof HTMLElement)) {
            return;
        }
        if (!box.matches(':popover-open')) {
            stopWaiting();
            return;
        }
        if (openedBy.get(box) === 'pointer') {
            later(() => close(box), CLOSE_AFTER);
        }
    }, true);

    // The keyboard: a host's control marked data-mh-popover-focus opens it as the focus arrives by key.
    document.addEventListener('focusin', (event) => {
        const element = targetOf(event);
        if (!element || !element.matches('[data-mh-popover-focus]') || !element.matches(':focus-visible')) {
            return;
        }
        const host = element.closest('[data-mh-popover-host]');
        const box = host ? boxNamedBy(host, 'data-mh-popover-host') : null;
        if (box) {
            open(box, 'focus');
        }
    });

    document.addEventListener('focusout', (event) => {
        const element = targetOf(event);
        const next = event instanceof FocusEvent && event.relatedTarget instanceof Element ? event.relatedTarget : null;
        if (!element) {
            return;
        }
        const box = element.closest('[data-mh-popover]') ?? (() => {
            const host = element.closest('[data-mh-popover-host]');
            return host ? boxNamedBy(host, 'data-mh-popover-host') : null;
        })();
        if (!(box instanceof HTMLElement) || !box.matches(':popover-open') || openedBy.get(box) === 'press') {
            return;
        }
        const host = hostOf(box);
        if (next && (box.contains(next) || host?.contains(next))) {
            return;
        }
        close(box);
    });

    // A press on the button: the browser opens and closes the box; one the pointer holds open stays.
    document.addEventListener('click', (event) => {
        const button = targetOf(event)?.closest('[data-mh-popover-button]');
        const box = button ? boxNamedBy(button, 'popovertarget') : null;
        if (!box) {
            return;
        }
        stopWaiting();
        if (box.matches(':popover-open') && openedBy.get(box) !== 'press') {
            event.preventDefault();
        }
        openedBy.set(box, 'press');
    });

    // The browser's own toggle, however it came: place the box as it opens, and forget how once it closes.
    document.addEventListener('toggle', (event) => {
        const box = targetOf(event);
        if (!(box instanceof HTMLElement) || !box.matches('[data-mh-popover]')) {
            return;
        }
        if (event instanceof ToggleEvent && event.newState === 'open') {
            place(box);
        } else {
            openedBy.delete(box);
        }
    }, true);

    /** Whether placing the open boxes is already asked for the next frame. */
    let framed = false;

    const follow = () => {
        if (framed) {
            return;
        }
        framed = true;
        window.requestAnimationFrame(() => {
            framed = false;
            for (const box of document.querySelectorAll('[data-mh-popover]:popover-open')) {
                if (box instanceof HTMLElement) {
                    place(box);
                }
            }
        });
    };

    window.addEventListener('scroll', follow, { passive: true, capture: true });
    window.addEventListener('resize', follow);
    document.addEventListener('mh:parts', showButtons);
    showButtons();
})();
