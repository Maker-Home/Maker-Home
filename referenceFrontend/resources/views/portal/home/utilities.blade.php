{{--
    The card "Utilities" on the member's home (App\Providers\PortalTeachingServiceProvider, POR-22), at the
    head of the cards added to it, above "Teaching": Orientation and Roster.

    - Orientation opens onboarding (MEM-22), for a person who holds any of the permissions its steps act
      with (App\Support\Portal\OnboardingPermissions); else it is drawn disabled with the kit's sentence.
    - Roster opens a class's roster (POR-12), for an instructor (App\Services\Portal\TeachingClasses::offered());
      else it is drawn disabled, "For instructors". Where the person teaches exactly one class today, read in
      one call made only for a person who teaches (App\Services\Portal\TeachingClasses::today()), it is a
      link to that class's roster; otherwise it opens, in the kit's modal, which roster to open
      (App\Http\Controllers\Portal\Teaching\ShowRosterChooser), which saves nothing, so it names no part
      under it (data-mh-page).

    The card is not drawn where both are disabled.
--}}
@inject('utilitiesPerson', 'App\Services\Portal\PortalPerson')
@php
    $utilitiesOnboards = \App\Support\Portal\OnboardingPermissions::anyHeld(app(\App\Services\Admin\CurrentPerson::class));
    $utilitiesTeaches = \App\Services\Portal\TeachingClasses::offered($utilitiesPerson);
    $utilitiesToday = \App\Services\Portal\TeachingClasses::teaches($utilitiesPerson) ? app(\App\Services\Portal\TeachingClasses::class)->today() : [];
    $utilitiesOnly = is_array($utilitiesToday) && count($utilitiesToday) === 1 ? $utilitiesToday[0] : null;
@endphp
@if ($utilitiesOnboards || $utilitiesTeaches)
    <x-card plain title="Utilities" id="utilitiesTitle" level="2" testid="utilitiesCard">
        <x-slot:actions>
            <x-permitted-action :when="$utilitiesOnboards" label="Orientation" testid="utilitiesOrientation" small>
                <a class="btn btn-sm mh-btn--soft" href="{{ route('portal.onboarding') }}" data-testid="utilitiesOrientation">Orientation</a>
            </x-permitted-action>
            <x-permitted-action :when="$utilitiesTeaches" label="Roster" testid="utilitiesRoster" words="For instructors" small>
                @if ($utilitiesOnly !== null)
                    <a class="btn btn-sm mh-btn--soft" href="{{ $utilitiesOnly->href }}" data-testid="utilitiesRoster">Roster</a>
                @else
                    <a class="btn btn-sm mh-btn--soft" href="{{ route('portal.teaching.roster') }}" data-mh-modal data-mh-page data-testid="utilitiesRoster">Roster</a>
                @endif
            </x-permitted-action>
        </x-slot:actions>
    </x-card>
@endif
