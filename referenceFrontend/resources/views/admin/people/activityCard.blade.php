{{--
    The Activity card of a person's Activity tab (ADM-2, SEC-8): one list in time order, newest first, of
    what the person did and what happened to them, fifty lines at a time. Above it, a link for All and one
    for each type the server offered, in its order, the one shown marked current, each keeping nothing but
    its type; for each type the server held back until the caller confirms it is them, a sentence that
    says so, and no "Nothing yet." where every type asked is held back. Each line is its moment, its sentence (App\Support\Admin\ActivityWords) and, where the admin's
    page of its record exists, a link to it, drawn disabled where the caller may not open it. Under the list, Older, where there
    is a later page, keeping the type. $activity is the page of listPersonActivity, a ShownRefusal where it
    was refused, or null where the caller may not read the person's activity, which draws the kit's sentence for a
    part the person lacks the permission for in the card's place. The card
    is the part personActivity, which the types' links and Older redraw in place, the address following;
    with script off each is a plain link.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\People\ShowPersonActivity')
@use('App\Support\Admin\ActivityWords')
@use('App\Support\Api\ShownRefusal')
@if ($activity !== null)
    @php
        $typeValue = static fn (\BackedEnum|string $type): string => $type instanceof \BackedEnum ? (string) $type->value : $type;
    @endphp
    <section id="{{ \App\Http\Controllers\Admin\People\ShowPersonActivity::PART }}" data-mh-part class="card" aria-labelledby="activityTitle" data-testid="activity">
        <div class="card-header"><h2 class="card-title" id="activityTitle">Activity</h2></div>
        @if ($activity instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$activity" /></div>
        @else
            @php
                $chips = [['label' => 'All', 'href' => route('admin.people.activity', ['personId' => $person->id]), 'current' => $types === null]];
                foreach ($activity->offeredTypes as $offered) {
                    $chips[] = [
                        'label' => ActivityWords::type($offered),
                        'href' => route('admin.people.activity', ['personId' => $person->id, ShowPersonActivity::TYPES => $typeValue($offered)]),
                        'current' => $types === $typeValue($offered),
                    ];
                }
                $waiting = array_map($typeValue, $activity->waitingOnReauthentication);
                $asked = $types === null ? array_map($typeValue, $activity->offeredTypes) : explode(',', $types);
                $allWaiting = $waiting !== [] && array_diff($asked, $waiting) === [];
            @endphp
            <div class="card-body">
                <x-chips label="Types of activity" :chips="$chips" :target="\App\Http\Controllers\Admin\People\ShowPersonActivity::PART" data-testid="activityTypes" />
                @foreach ($activity->waitingOnReauthentication as $held)
                    <p class="mt-3 mb-0" data-testid="activityWaiting">{{ ActivityWords::waiting($held) }}</p>
                @endforeach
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
                    <a class="btn btn-outline-secondary" href="{{ route('admin.people.activity', array_filter(['personId' => $person->id, ShowPersonActivity::TYPES => $types, ShowPersonActivity::CURSOR => $activity->nextCursor], static fn (?string $field): bool => $field !== null)) }}" rel="next" data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPersonActivity::PART }}" data-testid="activityOlder">Older</a>
                </div>
            @endif
        @endif
    </section>
@else
    <div id="{{ \App\Http\Controllers\Admin\People\ShowPersonActivity::PART }}" data-mh-part>
        <x-empty testid="activityNoPermission">{{ \App\Support\Kit\NoPermission::WORDS }}</x-empty>
    </div>
@endif
