{{--
    The Demand tab of the Demand page (App\Http\Controllers\Admin\Demand\ShowDemand, EVT-20, REP-10,
    ADM-1): over the classes stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Demand\DemandList): one form with Needs a teacher, Unmet
    demand and Show, sent by its one Apply, then Clear all; $filtered says whether one is set. The list
    lists programs of type class alone, and opens on those with demand: while it does, $showAll is the
    address of every class, drawn as Show all in the card's head, or under "No class has demand." where
    none has. Then a table of the
    classes ($programs, paged by the API's cursor, $cursor and $kept for the pager; null where the API
    refused, with $refusal then, shown above the rows), a row for each: the people interested, which
    opens them in the tab's panel, drawn disabled where the person may not call listSessionRequests; the days and the times that suit most of them, each with its count (DemandWords); the
    holders whose certification it refreshes are due or expired, as "Certifications expiring" and only
    while the setting that counts them is on ($expiring, ExpiringDemand); the places on the waiting lists;
    its open offers to teach, which opens the Offers tab narrowed to the program, drawn disabled where
    the person may not call listTeachingOffers; when it was last taught; its next class; its status, Unmet
    demand with how many of its recent classes had a waitlist beside it, and Needs more instructors only
    while Needs a teacher is set ($needsTeacherView); and Schedule a class,
    which opens the session form with the program chosen in a modal, drawn disabled where the person may not
    call createSession. A program's name leads to its page where $programLinks has its address,
    and the next class to its page where $classLinks has its (DemandLinks), and is plain words where
    not.
--}}
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\Demand\DemandWords')
@use('App\Http\Controllers\Admin\Demand\ExpiringDemand')
<x-layouts.admin title="Demand">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.demand.head')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="Classes" class="mb-3" />

        <x-list-bar.results>
            <x-card title="Demand" id="demandTitle" flush testid="demand" :subtitle="$showAll !== null ? 'Classes with demand.' : null">
                @if ($showAll !== null && $refusal === null && $programs->items !== [])
                    <x-slot:actions><x-button small :href="$showAll" :target="\App\Support\Admin\Lists\ListBar::TARGET" testid="demandShowAll">Show all</x-button></x-slot:actions>
                @endif
                @if ($refusal !== null)
                    <div class="card-body"><x-refusal :refusal="$refusal" /></div>
                @elseif ($programs->items === [] && $showAll !== null)
                    <x-empty icon="calendar-event" testid="noDemand">{{ $filtered ? 'No results.' : 'No class has demand.' }}
                        <x-slot:action><x-button :href="$showAll" :target="\App\Support\Admin\Lists\ListBar::TARGET" testid="demandShowAll">Show all</x-button></x-slot:action>
                    </x-empty>
                @elseif ($programs->items === [])
                    <x-empty icon="calendar-event" testid="noDemand">{{ $filtered ? 'No results.' : 'No classes yet.' }}</x-empty>
                @else
                    <x-table label="The demand for each class" :headings="['Class', 'Interested', 'Days and times', ...($expiring ? [ExpiringDemand::LABEL] : []), 'Waitlist', 'Offers', 'Last taught', 'Next class', 'Status', 'Actions']" actions>
                        @foreach ($programs->items as $program)
                            <tr data-testid="demandRow">
                                <td>
                                    @if (isset($programLinks[$program->id]))
                                        <a href="{{ $programLinks[$program->id] }}">{{ $program->name }}</a>
                                    @else
                                        {{ $program->name }}
                                    @endif
                                </td>
                                @if ($program->demand === null)
                                    <td>—</td><td>—</td>@if ($expiring)<td>—</td>@endif<td>—</td><td>—</td><td>—</td>
                                @else
                                    <td>
                                        <x-permitted-action operation="listSessionRequests" :label="(string) $program->demand->requestCount" testid="interested" small>
                                            <a href="{{ route('admin.demand.requests', ['programId' => $program->id, ...\App\Http\Controllers\Admin\Demand\DemandTabs::openQuery()]) }}" data-mh-target="tabStrip tabPanel" data-mh-tab data-testid="interested">{{ $program->demand->requestCount }}</a>
                                        </x-permitted-action>
                                    </td>
                                    <td data-testid="demandDays">
                                        <div>{{ DemandWords::mostDays($program->demand) }}</div>
                                        <div>{{ DemandWords::mostTimes($program->demand) }}</div>
                                    </td>
                                    @if ($expiring)
                                        <td>{{ $program->demand->expiringCount }}</td>
                                    @endif
                                    <td>{{ $program->demand->waitlistCount }}</td>
                                    <td>
                                        <x-permitted-action operation="listTeachingOffers" :label="(string) $program->demand->openOfferCount" testid="offers" small>
                                            <a href="{{ route('admin.demand.offers', ['programId' => $program->id, ...\App\Http\Controllers\Admin\Demand\DemandTabs::openQuery()]) }}" data-mh-target="tabStrip tabPanel" data-mh-tab data-testid="offers">{{ $program->demand->openOfferCount }}</a>
                                        </x-permitted-action>
                                    </td>
                                    <td>
                                        @if ($program->lastSession === null)
                                            Never
                                        @else
                                            <x-moment :at="$program->lastSession->startsAt" />
                                        @endif
                                    </td>
                                @endif
                                <td>
                                    @if ($program->nextSession === null)
                                        None
                                    @elseif (isset($classLinks[$program->nextSession->id]))
                                        <a href="{{ $classLinks[$program->nextSession->id] }}">{{ $program->nextSession->title }}</a>, <x-moment :at="$program->nextSession->startsAt" />
                                    @else
                                        {{ $program->nextSession->title }}, <x-moment :at="$program->nextSession->startsAt" />
                                    @endif
                                </td>
                                <td data-testid="demandStatus">
                                    @foreach (DemandWords::status($program->demand) as $status)
                                        <div>
                                            <x-status :tone="$status === DemandWords::NEEDS_TEACHER ? Tone::Warning : Tone::Danger">{{ $status }}</x-status>
                                            @if ($status === DemandWords::UNMET_DEMAND && $program->demand !== null)
                                                <span class="text-secondary">{{ DemandWords::waitingReason($program->demand) }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                    @if ($needsTeacherView && $program->needsMoreInstructors)
                                        <div><x-status tone="warning">{{ DemandWords::NEEDS_INSTRUCTORS }}</x-status></div>
                                    @endif
                                </td>
                                <td>
                                    <x-button small :href="route('admin.sessions.new', ['program' => $program->id])" testid="scheduleClass" operation="createSession">Schedule a class</x-button>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :list="$programs" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.demand.index', $kept) : null"
                               :previous="$programs !== null && $programs->previousCursor !== null ? route('admin.demand.index', [...$kept, 'cursor' => $programs->previousCursor]) : null"
                               :next="$programs !== null && $programs->nextCursor !== null ? route('admin.demand.index', [...$kept, 'cursor' => $programs->nextCursor]) : null" label="Pages of the programs" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
