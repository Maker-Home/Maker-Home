{{--
    The Activity card of the Activity section of a person's page (ADM-2, SEC-8): one list in time order,
    newest first, of what the person did and what happened to them, fifty lines at a time. Above it, a link
    for All and one for each type the server offered, in its order, the one shown marked current, each
    keeping the page's other lists as they are (ShowPerson::KEPT) and starting the activity at its newest;
    for each type the server held back until the caller confirms it is them, a sentence that says so, then
    Confirm it's you, which opens the page again with PersonActivityReader::CONFIRM in its address, the one
    request that asks the dialog that confirms it is you, so the page itself never waits behind it; where
    the API refused to begin the dialog, its refusal ($confirmRefused) under the button. No "Nothing yet."
    where every type asked is held back. Each line is its moment, its sentence (App\Support\Admin\ActivityWords) and, where the admin's
    page of its record exists, a link to it, drawn disabled where the caller may not open it. Under the list, Older, where there
    is a later page, keeping the type and the page's other lists. $activity is the page of listPersonActivity, a ShownRefusal where it
    was refused, or null where the caller may not read the person's activity, which draws the kit's sentence for a
    part the person lacks the permission for in the card's place. The card
    is the part personActivity, which the types' links and Older redraw in place with the page's other
    paged parts (ShowPerson::PAGED), the address following; with script off each is a plain link.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\People\PersonActivityReader')
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Support\Admin\ActivityWords')
@use('App\Support\Api\ShownRefusal')
@if ($activity !== null)
    @php
        $typeValue = static fn (\BackedEnum|string $type): string => $type instanceof \BackedEnum ? (string) $type->value : $type;
    @endphp
    <section id="{{ \App\Http\Controllers\Admin\People\PersonActivityReader::PART }}" data-mh-part class="card" aria-labelledby="personActivityTitle" data-testid="activity">
        <div class="card-header"><h2 class="card-title" id="personActivityTitle">Activity</h2></div>
        @if ($activity instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$activity" /></div>
        @else
            @php
                $chips = [['label' => 'All', 'href' => route(ShowPerson::ROUTE, ['personId' => $person->id, ...ShowPerson::kept(request(), [PersonActivityReader::TYPES => null, PersonActivityReader::CURSOR => null])]), 'current' => $types === null]];
                foreach ($activity->offeredTypes as $offered) {
                    $chips[] = [
                        'label' => ActivityWords::type($offered),
                        'href' => route(ShowPerson::ROUTE, ['personId' => $person->id, ...ShowPerson::kept(request(), [PersonActivityReader::TYPES => $typeValue($offered), PersonActivityReader::CURSOR => null])]),
                        'current' => $types === $typeValue($offered),
                    ];
                }
                $waiting = array_map($typeValue, $activity->waitingOnReauthentication);
                $asked = $types === null ? array_map($typeValue, $activity->offeredTypes) : explode(',', $types);
                $allWaiting = $waiting !== [] && array_diff($asked, $waiting) === [];
            @endphp
            <div class="card-body">
                <x-chips label="Types of activity" :chips="$chips" :target="ShowPerson::PAGED" data-testid="activityTypes" />
                @foreach ($activity->waitingOnReauthentication as $held)
                    <p class="mt-3 mb-0" data-testid="activityWaiting">{{ ActivityWords::waiting($held) }}</p>
                @endforeach
                @if ($activity->waitingOnReauthentication !== [])
                    <div class="mt-3">
                        <x-button variant="primary" :href="route(ShowPerson::ROUTE, ['personId' => $person->id, ...ShowPerson::kept(request(), [PersonActivityReader::CONFIRM => '1'])]).'#'.\App\Support\Admin\PersonSections::ACTIVITY" testid="activityConfirm" data-mh-page>Confirm it's you</x-button>
                    </div>
                    @if ($confirmRefused !== null)
                        <div class="mt-3"><x-refusal :refusal="$confirmRefused" /></div>
                    @endif
                @endif
            </div>
            @if ($activity->items === [] && ! $allWaiting)
                <x-empty testid="noActivity">Nothing yet.</x-empty>
            @elseif ($activity->items !== [])
                <ul class="list-group list-group-flush" data-testid="activityLines">
                    @foreach ($activity->items as $line)
                        @php($link = ActivityWords::link($line, $currentPerson))
                        <li class="list-group-item" data-testid="activityLine">
                            <div class="small text-secondary"><x-moment :at="$line->at" /></div>
                            <div>
                                {{ ActivityWords::sentence($line, $moments->zone()) }}
                                @if ($link !== null)
                                    <x-permitted-action :operation="$link['operation']" :relationships="$link['relationships']" :label="$link['label']" testid="activityLink" small class="ms-1">
                                        <a class="ms-1" href="{{ route($link['route'], $link['parameters']) }}" data-testid="activityLink">{{ $link['label'] }}</a>
                                    </x-permitted-action>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($activity->nextCursor !== null)
                <div class="card-footer text-end">
                    <x-button :href="route(ShowPerson::ROUTE, ['personId' => $person->id, ...ShowPerson::kept(request(), [PersonActivityReader::CURSOR => $activity->nextCursor])])" :target="ShowPerson::PAGED" testid="activityOlder" rel="next">Older</x-button>
                </div>
            @endif
        @endif
    </section>
@else
    <div id="{{ \App\Http\Controllers\Admin\People\PersonActivityReader::PART }}" data-mh-part>
        <x-empty testid="activityNoPermission">{{ \App\Support\Kit\NoPermission::WORDS }}</x-empty>
    </div>
@endif
