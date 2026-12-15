{{--
    The section "Utilities" at the head of the member's home (portal.home, POR-22): a small muted heading over
    tiles, each an icon above its name (.mh-icon-tiles). It stands first on a phone and at the top of the side
    column on a wide screen.

    - My QR code, on a phone only (under 62rem, as the header's badge button), filled with the main colour:
      it leads to the badge page, which opens the badge's dialog over the page where script runs
      (public/assets/portal/badge.js). Its longer words, "Show my membership QR code. Works with no
      signal.", are its title, which a screen reader reads as its description. It is drawn once the badge
      page exists, that is once the route `portal.badge` is defined.
    - Orientation opens onboarding (MEM-22), for a person who holds any of the permissions its steps act
      with (App\Support\Portal\OnboardingPermissions); else it is drawn disabled with the kit's sentence.
    - Roster opens a class's roster (POR-12), for an instructor (App\Services\Portal\TeachingSessions::offered());
      else it is drawn disabled, "For instructors". Where the person teaches exactly one class today, read in
      one call made only for a person who teaches (App\Services\Portal\TeachingSessions::today()), it is a
      link to that class's roster; otherwise it opens, in the kit's modal, which roster to open
      (App\Http\Controllers\Portal\Teaching\ShowRosterChooser), which saves nothing, so it names no part
      under it (data-mh-page).

    Orientation and Roster are not drawn where both are disabled. The section is drawn where it has a tile
    to draw; where its only tile is My QR code, it is drawn on a phone only.
--}}
@inject('utilitiesPerson', 'App\Services\Portal\PortalPerson')
@php
    $utilitiesBadge = \Illuminate\Support\Facades\Route::has('portal.badge');
    $utilitiesOnboards = \App\Support\Portal\OnboardingPermissions::canCallAny(app(\App\Services\Admin\CurrentPerson::class));
    $utilitiesTeaches = \App\Services\Portal\TeachingSessions::offered($utilitiesPerson);
    $utilitiesWork = $utilitiesOnboards || $utilitiesTeaches;
    $utilitiesToday = \App\Services\Portal\TeachingSessions::teaches($utilitiesPerson) ? app(\App\Services\Portal\TeachingSessions::class)->today() : [];
    $utilitiesOnly = is_array($utilitiesToday) && count($utilitiesToday) === 1 ? $utilitiesToday[0] : null;
@endphp
@if ($utilitiesBadge || $utilitiesWork)
    <section @class(['mh-icon-tiles', 'mh-icon-tiles--phone' => ! $utilitiesWork]) aria-labelledby="utilitiesTitle" data-testid="utilitiesCard">
        <h2 class="mh-icon-tiles__title" id="utilitiesTitle">Utilities</h2>
        <div class="mh-icon-tiles__grid">
            @if ($utilitiesBadge)
                <a class="mh-icon-tile mh-icon-tile--badge" href="{{ route('portal.badge') }}" title="Show my membership QR code. Works with no signal." data-testid="badgeTile"><x-icon name="qrcode" /><span>My QR code</span></a>
            @endif
            @if ($utilitiesWork)
                <x-permitted-action :when="$utilitiesOnboards" label="Orientation" testid="utilitiesOrientation" icon="clipboard-check">
                    <a class="mh-icon-tile" href="{{ route('portal.onboarding') }}" data-testid="utilitiesOrientation"><x-icon name="clipboard-check" /><span>Orientation</span></a>
                </x-permitted-action>
                <x-permitted-action :when="$utilitiesTeaches" label="Roster" testid="utilitiesRoster" words="For instructors" icon="users">
                    @if ($utilitiesOnly !== null)
                        <a class="mh-icon-tile" href="{{ $utilitiesOnly->href }}" data-testid="utilitiesRoster"><x-icon name="users" /><span>Roster</span></a>
                    @else
                        <a class="mh-icon-tile" href="{{ route('portal.teaching.roster') }}" data-mh-modal data-mh-page data-testid="utilitiesRoster"><x-icon name="users" /><span>Roster</span></a>
                    @endif
                </x-permitted-action>
            @endif
        </div>
    </section>
@endif
