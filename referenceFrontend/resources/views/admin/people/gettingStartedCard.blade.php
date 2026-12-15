{{--
    The Getting started card, first in the Overview tab of a person's page (ADM-2), read from what the page
    reads anyway (App\Http\Controllers\Admin\People\PersonOverviewReader): one line for each of four things in
    this order, each with its mark (<x-feature::onboarding.onboarding.step>, App\Enums\OnboardingMark: a check for one done, an
    empty circle for one still to do) and how it stands, and, while it is still to do, the act's own button,
    the same as the card below offers it (its route, its modal or page, drawn disabled for a caller who may not
    make the call):
    - Membership: the current membership's plan and standing, or "None yet", from the memberships the
      person's record carries; Assign membership, the Memberships card's.
    - Agreements: how many asked of the person are not signed, or "All signed", from the include
      `agreements`; Record a paper signature, the Agreements card's.
    - Sign-in: "Has a sign-in" or "None", where the read says whether they have one; Add sign-in email, the
      Sign-in card's on the Account tab.
    - Orientation, last, since it is what sets up their access: "Completed" where the person holds what
      entering requires, "Registered for {class} on {day}" where a coming registration is for a class of a
      program that grants it, "Not registered" otherwise ($orientation); Open Onboarding, which opens the
      onboarding tool on the person (MEM-22), a page of its own, drawn disabled for a caller who may make
      none of the tool's calls.
    A line whose read the caller may not make is left out, as the Summary's are. The card is drawn while a
    line is still to do and not at all once every line drawn is done. It is the part personGettingStarted,
    drawn empty and hidden where there is no card, which the presses that change what it shows redraw with
    the cards they change (ShowPerson::STANDING, ShowPerson::AGREEMENTS, ShowPerson::SIGN_IN, a
    certification granted or revoked). $zone is the organization's time zone, which the day is in.
--}}
@use('App\Enums\OnboardingMark')
@use('App\Support\Admin\MembershipWords')
@php
    $lines = [];
    if ($person->memberships !== null) {
        $current = $person->memberships[0] ?? null;
        $lines['membership'] = ['title' => 'Membership', 'done' => $current !== null,
            'line' => $current === null ? 'None yet' : $current->plan->name.', '.MembershipWords::standing($current->status)];
    }
    if (is_object($agreements ?? null) && ! $agreements instanceof \App\Support\Admin\IncludeStatus && property_exists($agreements, 'items')) {
        $notSigned = count(array_filter($agreements->items, static fn (object $agreement): bool => $agreement->asked && ! $agreement->current));
        $lines['agreements'] = ['title' => 'Agreements', 'done' => $notSigned === 0, 'line' => $notSigned === 0 ? 'All signed' : $notSigned.' not signed'];
    }
    if ($person->secondFactorSetUp !== null) {
        $lines['signIn'] = ['title' => 'Sign-in', 'done' => $person->signInAddress !== null, 'line' => $person->signInAddress !== null ? 'Has a sign-in' : 'None'];
    }
    if (($orientation ?? null) !== null) {
        $stands = match ($orientation['state']) {
            'completed' => 'Completed',
            'registered' => 'Registered for '.$orientation['session'].($orientation['startsAt'] !== null ? ' on '.app(\App\Services\Admin\OrganizationTime::class)->showDay($orientation['startsAt']) : ''),
            default => 'Not registered',
        };
        $lines['orientation'] = ['title' => 'Orientation', 'done' => $orientation['state'] === 'completed', 'line' => $stands.'. Last: it sets up their access.'];
    }
    $drawn = array_filter($lines, static fn (array $line): bool => ! $line['done']) !== [];
    $kept = $fromList ?? [];
@endphp
@if ($drawn)
    <x-card title="Getting started" id="gettingStartedTitle" part="personGettingStarted" testid="gettingStarted" flush class="mh-onboarding">
        <ul class="list-group list-group-flush">
            @foreach ($lines as $key => $line)
                <x-feature::onboarding.onboarding.step :id="'gettingStarted'.ucfirst($key)" :mark="$line['done'] ? OnboardingMark::Done : OnboardingMark::ToDo" :title="$line['title']" :line="$line['line']" :testid="'gettingStarted'.ucfirst($key)">
                    @unless ($line['done'])
                        @if ($key === 'membership')
                            <x-button :href="route('admin.people.memberships.create', ['personId' => $person->id])" modal testid="gettingStartedAssignMembership" data-mh-page operation="assignMembership">Assign membership</x-button>
                        @elseif ($key === 'agreements')
                            <x-button :href="route('admin.people.paperSignatures.create', ['personId' => $person->id, ...$kept])" testid="gettingStartedRecordPaper" operation="recordPaperSignature">Record a paper signature</x-button>
                        @elseif ($key === 'signIn')
                            <x-button :href="route('admin.people.signInAddress.new', ['personId' => $person->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\People\ShowPerson::SIGN_IN" testid="gettingStartedChangeSignIn" operation="changeSignInAddressForPerson">Add sign-in email</x-button>
                        @else
                            <x-button :href="route('portal.onboarding.person', ['personId' => $person->id])" data-mh-page testid="gettingStartedOnboarding" operation="readPerson" :when="\App\Support\Portal\OnboardingPermissions::canCallAny($currentPerson)">Open Onboarding</x-button>
                        @endif
                    @endunless
                </x-feature::onboarding.onboarding.step>
            @endforeach
        </ul>
    </x-card>
@else
    <div id="personGettingStarted" data-mh-part hidden></div>
@endif
