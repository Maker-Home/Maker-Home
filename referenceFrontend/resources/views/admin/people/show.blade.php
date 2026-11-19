{{--
    One person's page (App\Http\Controllers\Admin\People\ShowPerson, ADM-2), at the full width, its Overview
    tab. It leads with the person's head and tabs (admin.people.head), whose actions are the acts on the whole
    person. Under it, the Details card, the ID check card and the Orientation photo card in the side column (<x-split>), and the person's other cards in the main
    one: the memberships, the items and the agreements first, then the rest in a grid that uses the width.

    Each card is a partial of its own under admin.people, which reads only what the person's read and the
    page's other reads gave, and is drawn only where the API answered what it shows. A card reads: its head
    holds its one button, which opens a form of its own, and a row's act is a confirm on the row. Each act is
    drawn disabled for a caller without its permission, which a flag named may… holds; $birthShown,
    $signInShown and $agreementsShown say whether the date of birth, the Sign-in card and the Agreements card
    are drawn; $cursors the memberships' cursor; $allMemberships whether the ended ones
    are shown, with $memberships every membership ever held, read only then; $recurringItems and
    $agreements, $identityChecks and $certifications their own cards' reads, $ownRecord whether the
    person is the caller, and $noShowHistory the No-shows card's; $orientationPhoto the orientation photo's read; $refreshRun the run a refresh from the import source started;
    $emailLinkKey the idempotency key of the button that sends the confirming link again; $looksLike the
    people a person just made looks like. The page loads public/assets/camera.js for the orientation photo's
    form, which it opens in a modal.

    Each card is a part of the page, drawn always, empty where it shows nothing, and each press and each
    modal's opener names the parts it changes, so it acts in place (public/assets/parts.js): the sets are
    constants of ShowPerson. Merge, Add guardian, Assign membership and a row's link lead to another page.
--}}
@use('App\Support\Admin\PersonTabs')
{{-- Every paged part of the page, which each pager redraws together, so the address describes the screen. --}}
@php($pagedParts = \App\Http\Controllers\Admin\People\ShowPerson::PAGED)
<x-layouts.admin :title="$person->displayName">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.people.head', [
        'tabs' => PersonTabs::of($person, $mayViewBilling),
    ])

    <x-tab-panel>
        @include('admin.shared.done')
        @if ($looksLike !== [])
            <div class="alert alert-warning" role="status" data-testid="looksLike">
                <h2 class="alert-title h4">This person looks like someone already on record</h2>
                <ul class="mb-0">
                    @foreach ($looksLike as $other)
                        <li>
                            <a href="{{ route('admin.people.show', ['personId' => $other->id]) }}">{{ $other->name }}</a>
                            · <x-permitted-action :when="$mayReviewMerge" label="Review a merge" testid="reviewMerge" small><a href="{{ route('admin.people.merge', ['personId' => $other->id, 'mergedPersonId' => $person->id]) }}" data-testid="reviewMerge">Review a merge</a></x-permitted-action>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <x-split>
            <x-slot:side>
                <div class="space-y">
                    @include('admin.people.detailsCard')
                    @include('admin.people.identityChecksCard', ['checks' => $identityChecks, 'mayCheck' => $mayCheckIdentity, 'own' => $ownRecord, 'zone' => $zone])
                    @include('admin.people.orientationPhotoCard', ['photo' => $orientationPhoto, 'maySet' => $maySetPhoto])
                </div>
            </x-slot:side>

            <div class="space-y">
                @include('admin.people.membershipsCard')
                @include('admin.store.personCard', ['holdings' => $recurringItems, 'personId' => $person->id, 'mayGive' => $mayGive])
                @include('admin.certifications.personCard', ['holdings' => $certifications, 'personId' => $person->id, 'mayGrant' => $mayGrant, 'mayRevoke' => $mayRevoke, 'zone' => $zone])
                @include('admin.noShows.personCard', ['history' => $noShowHistory, 'personId' => $person->id, 'mayDecide' => $mayDecide, 'zone' => $zone])
                @include('admin.people.agreementsCard', ['agreements' => $agreements, 'personId' => $person->id, 'personName' => $person->displayName, 'mayRecord' => $mayRecord, 'shown' => $agreementsShown, 'zone' => $zone])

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
    </x-tab-panel>
</x-layouts.admin>
