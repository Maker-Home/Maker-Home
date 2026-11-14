// A form marked data-mh-send-once is sent once: its submit buttons are switched off as it is sent, so a
// second press does not send it again (the frontend's finish page after a fresh proof).
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-mh-send-once')) {
        return;
    }
    for (const button of form.querySelectorAll('button[type="submit"]')) {
        button.disabled = true;
    }
});
