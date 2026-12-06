// The Add of a card whose one field is a file (resources/views/components/choose-file.blade.php): a link to
// the form's own page, marked data-mh-choose-file with the id of the <template> that holds what the press
// sends. With script off, or where the template is missing, the link opens that page, in the modal where it
// is marked so. With this script a press of it opens the browser's file chooser at once instead, and the
// file chosen is sent as soon as it is chosen: a form is made beside the template, of the template's
// fields and the address it names, marked with the parts the link names (data-mh-target), and sent as a
// press, so public/assets/parts.js sends it in place and draws the card again, and public/assets/camera.js
// makes a picture smaller first, as it does for any picture field. Choosing nothing makes and sends
// nothing. A link drawn disabled is never taken.
'use strict';
(() => {
    window.addEventListener('click', (event) => {
        const opener = event.target instanceof Element ? event.target.closest('a[data-mh-choose-file]') : null;
        if (!(opener instanceof HTMLAnchorElement) || opener.getAttribute('aria-disabled') === 'true') {
            return;
        }
        const template = document.getElementById(opener.dataset.mhChooseFile || '');
        if (!(template instanceof HTMLTemplateElement) || !template.dataset.mhAction) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        const form = document.createElement('form');
        form.method = 'post';
        form.action = template.dataset.mhAction;
        form.enctype = 'multipart/form-data';
        form.hidden = true;
        const target = opener.getAttribute('data-mh-target');
        if (target) {
            form.setAttribute('data-mh-target', target);
        }
        form.append(template.content.cloneNode(true));
        const field = form.querySelector('input[type="file"]');
        if (!(field instanceof HTMLInputElement)) {
            return;
        }
        template.after(form);
        field.addEventListener('change', () => {
            if (!field.files || field.files.length === 0) {
                form.remove();
                return;
            }
            // camera.js, which listens on the document, starts making a picture smaller before the press,
            // and holds the press until it is done.
            window.setTimeout(() => form.requestSubmit(), 0);
        });
        field.addEventListener('cancel', () => form.remove());
        field.click();
    }, true);
})();
