{{--
    One person's page (App\Http\Controllers\Admin\People\ShowPerson, ADM-2), at the full width, its Overview
    tab. It leads with the person's head and tabs (admin.people.head), whose actions are the acts on the whole
    person. Under it, the Details card and the Orientation photo card in the side column (<x-split>), and the person's other cards in the main
    one: the memberships, the items and the agreements first, then the rest in a grid that uses the width.

    Each card is a partial of its own under admin.people, which reads only what the person's read and the
    page's other reads gave, and is drawn only where the API answered what it shows. A card reads: its head
    holds its one button, which opens a form of its own, and a row's act is a confirm on the row. $may holds
    each permission the caller has; $cursors the memberships' cursor; $allMemberships whether the ended ones
    are shown, with $memberships every membership ever held, read only then; $recurringItems and
    $agreements and $certifications their own cards' reads, and $noShowHistory the No-shows card's; $orientationPhoto the orientation photo's read; $refreshRun the run a refresh from the import source started;
    $emailLinkKey the idempotency key of the button that sends the confirming link again; $looksLike the
    people a person just made looks like. The page loads public/assets/camera.js for the orientation photo's
    form, which it opens in a modal.
--}}
@use('App\Support\Admin\PersonTabs')
@php
    $mayMerge = $may['members.person.merge'] || $may['members.person.mergeWithSignIn'];
@endphp
<x-layouts.admin :title="$person->displayName">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.people.head', [
        'tabs' => PersonTabs::of($person, $may['money.account.view']),
        'maySuspend' => $may['members.person.suspend'] && $person->suspended !== null,
        'mayReset' => $person->secondFactorSetUp === true && $may['members.secondFactor.reset'],
        'mayMerge' => $may['members.person.list'] && ($may['members.person.merge'] || $may['members.person.mergeWithSignIn']),
    ])

    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => 'suspend'])
    @include('admin.shared.formRefusal', ['form' => 'reinstate'])
    @if ($looksLike !== [])
        <div class="alert alert-warning" role="status" data-testid="looksLike">
            <h2 class="alert-title h4">This person looks like someone already on record</h2>
            <ul class="mb-0">
                @foreach ($looksLike as $other)
                    <li>
                        <a href="{{ route('admin.people.show', ['personId' => $other->id]) }}">{{ $other->name }}</a>
                        @if ($mayMerge)
                            · <a href="{{ route('admin.people.merge', ['personId' => $other->id, 'mergedPersonId' => $person->id]) }}">Review a merge</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <x-split>
        <x-slot:side>
            <div class="space-y">
                @include('admin.people.detailsCard')
                @include('admin.people.orientationPhotoCard', ['photo' => $orientationPhoto, 'maySet' => $may['members.orientationPhoto.set']])
            </div>
        </x-slot:side>

        <div class="space-y">
            @include('admin.people.membershipsCard')
            @include('admin.store.personCard', ['holdings' => $recurringItems, 'personId' => $person->id, 'mayGive' => $may['members.recurringItem.assign']])
            @include('admin.certifications.personCard', ['holdings' => $certifications, 'personId' => $person->id, 'mayGrant' => $may['certifications.holding.grant'], 'mayRevoke' => $may['certifications.holding.revoke'], 'zone' => $zone])
            @include('admin.noShows.personCard', ['history' => $noShowHistory, 'personId' => $person->id, 'mayDecide' => $may['events.registrationBlock.decide'], 'zone' => $zone])
            @include('admin.people.agreementsCard', ['agreements' => $agreements, 'personId' => $person->id, 'mayRecord' => $may['members.agreement.recordPaper'], 'zone' => $zone])

            <x-grid>
                @include('admin.people.signInCard')
                @include('admin.people.rolesCard')
                @include('admin.people.householdCard')
                @include('admin.people.guardiansCard')
                @include('admin.people.importCard')
                @include('admin.people.historyCard')
            </x-grid>
        </div>
    </x-split>
</x-layouts.admin>
