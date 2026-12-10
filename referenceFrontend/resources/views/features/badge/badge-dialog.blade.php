{{--
    The badge's dialog (docs/design.md POR-4): the badge over the page a person is on, filling the
    screen, with Close, a round button at the top right. The badge button and the badge tile open it, and
    the badge's script (public/assets/portal/badge.js) draws the code in it from the key the phone keeps,
    so it works with no network once the page is shown. Close, Escape and Back close it, and the person is
    on the page they were on. With script off the button and the tile are links to the badge page, and the
    dialog is never shown. The addresses are the badge page's: enrolling this phone, whether its enrollment
    still stands, and the frontend's time.
    Classes: .mh-badge-dialog, .mh-badge-dialog__bar.
--}}
<dialog class="mh-badge-dialog" data-mh-badge-dialog aria-label="Your badge" data-enroll-address="{{ route('portal.badge.enroll', [], false) }}" data-enrollment-address="{{ route('portal.badge.enroll', [], false) }}" data-time-address="{{ route('portal.badge.time', [], false) }}" data-testid="badgeDialog">
    <div class="mh-badge-dialog__bar">
        <button type="button" class="mh-badge-close" aria-label="Close" data-mh-badge-dialog-close data-testid="badgeDialogClose"><x-icon name="x" /></button>
    </div>
    <x-feature::badge.badge-body name="Your badge" heading="h2">
        <x-slot:notice>
            <x-feature::badge.badge-notices />
        </x-slot:notice>
    </x-feature::badge.badge-body>
</dialog>
