{{--
    The badge's dialog for a member: the badge over the page a person is on, filling the screen, with Close
    (POR-4). The badge button and the badge tile open it, and the badge's script draws the code in it from
    the key the phone keeps, so it works with no network once the page is shown; with script off the dialog
    is never shown and the button and the tile are links to the badge page. The addresses are the badge
    page's.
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
