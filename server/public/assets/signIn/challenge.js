/*
 * The check a sign-in page draws while a step of signing in asks one (docs/design.md SEC-15, SEC-18). The
 * page declares it on one element marked data-mh-challenge, with the challenge's id: the address of the
 * service's script (data-mh-widget-script), the script's function that draws a widget into an element
 * (data-mh-widget-render) and the widget's options as a JSON object (data-mh-widget-options). The script
 * is loaded once, and the widget drawn into the element. With a token from the widget, the challenge's id,
 * a full stop and the token are written into each form's hidden field for it, marked
 * data-mh-challenge-answer, and each button marked data-mh-challenge-send, drawn switched off, is switched
 * on. A token that runs out empties the fields, and the widget gives a fresh one; a form sent without one
 * is asked the check again. Where the widget cannot be drawn, the page says so. It keeps nothing, and
 * talks to no address itself: the service's script talks to its own.
 */
'use strict';

(function () {
    /** What a function's name must be: names of letters, digits, _ and $ joined by dots. */
    const FUNCTION = /^[A-Za-z_$][\w$]{0,39}(\.[A-Za-z_$][\w$]{0,39}){0,3}$/;

    /**
     * A function of the page's scripts by its dotted name, with what it is called on; null where there is none.
     *
     * @param {string} name The name.
     * @returns {{call: Function, on: object}|null}
     */
    function named(name) {
        if (!FUNCTION.test(name)) {
            return null;
        }
        let on = window;
        let value = window;
        for (const part of name.split('.')) {
            on = value;
            value = value !== null && (typeof value === 'object' || typeof value === 'function') && Object.prototype.hasOwnProperty.call(value, part) ? value[part] : undefined;
        }
        return typeof value === 'function' ? { call: value, on: on } : null;
    }

    /**
     * Write an answer into every form's field for it, and switch the buttons on where there is one.
     *
     * @param {string} answer The answer, or nothing.
     */
    function write(answer) {
        for (const field of document.querySelectorAll('input[data-mh-challenge-answer]')) {
            field.value = answer;
        }
        if (answer !== '') {
            for (const button of document.querySelectorAll('button[data-mh-challenge-send]')) {
                button.disabled = false;
            }
        }
    }

    /**
     * Say that the check cannot be shown.
     *
     * @param {HTMLElement} element The check's element.
     */
    function failed(element) {
        const problem = element.parentElement ? element.parentElement.querySelector('[data-mh-challenge-problem]') : null;
        if (problem) {
            problem.hidden = false;
        }
    }

    /**
     * Draw the widget into its element.
     *
     * @param {HTMLElement} element The element.
     */
    function draw(element) {
        const address = element.getAttribute('data-mh-widget-script') || '';
        const id = element.getAttribute('data-mh-challenge') || '';
        let options = null;
        try {
            options = JSON.parse(element.getAttribute('data-mh-widget-options') || '{}');
        } catch (error) {
            options = null;
        }
        if (!address.startsWith('https://') || id === '' || options === null || typeof options !== 'object' || Array.isArray(options)) {
            failed(element);
            return;
        }
        const script = document.createElement('script');
        script.src = address;
        script.async = true;
        script.addEventListener('error', function () {
            failed(element);
        });
        script.addEventListener('load', function () {
            const render = named(element.getAttribute('data-mh-widget-render') || '');
            if (render === null) {
                failed(element);
                return;
            }
            try {
                render.call.call(render.on, element, Object.assign({}, options, {
                    callback: function (token) {
                        if (typeof token === 'string' && token !== '') {
                            write(id + '.' + token);
                        }
                    },
                    'expired-callback': function () {
                        write('');
                    },
                    'error-callback': function () {
                        failed(element);
                    },
                }));
            } catch (error) {
                failed(element);
            }
        });
        document.head.append(script);
    }

    function start() {
        const element = document.querySelector('[data-mh-challenge]');
        if (element instanceof HTMLElement) {
            draw(element);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
