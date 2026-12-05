// The Guardian group of a new person's page (resources/views/admin/people/newGuardianCard.blade.php,
// docs/design.md ADM-2, AGE-8), which admin/people/create.blade.php loads. The group, marked
// data-mh-minor-only, is drawn always, so it stands with script off. This script shows it only while the date
// of birth typed (data-mh-birth-date) makes the person younger than the age the group names
// (data-mh-adult-age), or a guardian is in it, and while it is hidden its field is not sent. A person picked
// on Find a person (resources/views/admin/people/findNewGuardian.blade.php, a link marked
// data-mh-person-pick for the group's field) is put in the group, their id in the field and their name in its
// line, and the modal closes, sending nothing, so what was typed stays. It reads no markup from text, keeps
// nothing and talks to no address.
'use strict';

(() => {
    if (window.mhNewPerson === true) {
        return;
    }
    window.mhNewPerson = true;

    /**
     * The person's age in whole years on the day, from a date typed as YYYY-MM-DD; null for none.
     *
     * @param {string} typed The date.
     * @returns {number|null}
     */
    const ageOf = (typed) => {
        const found = /^(\d{4})-(\d{2})-(\d{2})$/.exec(typed);
        if (!found) {
            return null;
        }
        const today = new Date();
        const [year, month, day] = [Number(found[1]), Number(found[2]), Number(found[3])];
        let age = today.getFullYear() - year;
        if (today.getMonth() + 1 < month || (today.getMonth() + 1 === month && today.getDate() < day)) {
            age -= 1;
        }
        return age;
    };

    /**
     * Show the group or hide it by the date typed and the guardian in it.
     */
    const sync = () => {
        const group = document.querySelector('[data-mh-minor-only]');
        if (!(group instanceof HTMLElement)) {
            return;
        }
        const birth = document.querySelector('[data-mh-birth-date]');
        const field = group.querySelector('[data-mh-guardian-id]');
        const adult = Number(group.getAttribute('data-mh-adult-age') || '18');
        const age = birth instanceof HTMLInputElement ? ageOf(birth.value) : null;
        const chosen = field instanceof HTMLInputElement && field.value !== '';
        const shown = (age !== null && age < adult) || chosen;
        group.hidden = !shown;
        if (field instanceof HTMLInputElement) {
            field.disabled = !shown;
        }
    };

    document.addEventListener('input', (event) => {
        if (event.target instanceof Element && event.target.matches('[data-mh-birth-date]')) {
            sync();
        }
    });
    document.addEventListener('change', (event) => {
        if (event.target instanceof Element && event.target.matches('[data-mh-birth-date]')) {
            sync();
        }
    });

    // Taken before the modal's script reads the press, so the person's link leads nowhere and the modal closes.
    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const link = target?.closest('a[data-mh-person-pick]');
        const group = document.querySelector('[data-mh-minor-only]');
        const field = group?.querySelector('[data-mh-guardian-id]');
        if (!(link instanceof HTMLAnchorElement) || !(field instanceof HTMLInputElement) || link.getAttribute('data-field') !== field.name) {
            return;
        }
        event.preventDefault();
        field.value = link.getAttribute('data-id') || '';
        const name = group.querySelector('[data-mh-guardian-name]');
        if (name instanceof HTMLElement) {
            name.textContent = link.getAttribute('data-name') || name.getAttribute('data-mh-guardian-none') || '';
            name.classList.remove('text-secondary');
        }
        sync();
        document.dispatchEvent(new CustomEvent('mh:modal-close'));
    }, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', sync);
    } else {
        sync();
    }
})();
