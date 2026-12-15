{{--
    The people interested in one program (App\Http\Controllers\Admin\Demand\ShowSessionRequests, EVT-17,
    EVT-20), opened from the program's row of the Demand tab or from the program's page, under the strip
    with Demand marked. Its title names the program ($program, null where it could not be read). Over the
    rows: All programs, back to the Demand tab; the program's days and times, every day and every time with
    how many named it (DemandWords), where its demand is given; and Schedule a class, on a program not
    retired, which opens the session form with the program chosen in a modal, drawn disabled where the person
    may not call createSession. Then each open request for the program ($listed, paged by the
    API's cursor): the person as the server names them, leading to their page where $personLinks has its
    address, or nothing where it names nobody; the days and the times that suit; since when; and Close
    (admin.classDemand.close). The list is the part #sessionRequests, which Close redraws in place, with a
    refusal at its top.
--}}
@use('App\Http\Controllers\Admin\Demand\DemandWords')
<x-layouts.admin title="Demand">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.demand.head')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="People interested" class="mb-3" />
        <x-list-bar.results>
            <x-card :title="$program !== null ? 'People interested in '.$program->name : 'People interested'" id="requestsTitle" part="sessionRequests" flush testid="requests">
                @include('admin.demand.rowRefusal')
                <div class="card-body">
                    <a href="{{ route('admin.demand.index') }}" data-mh-target="tabStrip tabPanel" data-mh-tab data-testid="allPrograms">All programs</a>
                    @if ($program !== null)
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mt-3">
                            @if ($program->demand !== null)
                                <dl class="mb-0" data-testid="programDaysAndTimes">
                                    <div><dt class="d-inline text-secondary">Days</dt> <dd class="d-inline mb-0">{{ DemandWords::everyDay($program->demand) }}</dd></div>
                                    <div><dt class="d-inline text-secondary">Times</dt> <dd class="d-inline mb-0">{{ DemandWords::everyTime($program->demand) }}</dd></div>
                                </dl>
                            @endif
                            @if ($program->retiredAt === null)
                                <x-button variant="primary" :href="route('admin.sessions.new', ['program' => $program->id])" testid="scheduleClass" operation="createSession">Schedule a class</x-button>
                            @endif
                        </div>
                    @endif
                </div>
                @if ($listed->items === [])
                    <x-empty icon="inbox" testid="noRequests">{{ $filtered ? 'Nobody in this list.' : 'Nobody is interested yet.' }}</x-empty>
                @else
                    <x-table label="People interested" :headings="['Person', 'Days', 'Times', 'Since', 'Close']" actions>
                        @foreach ($listed->items as $asked)
                            <tr data-testid="requestRow">
                                <td>
                                    @if ($asked->person !== null)
                                        <x-person-link :person="$asked->person" :href="$personLinks[$asked->person->id] ?? false" />
                                    @endif
                                </td>
                                <td>{{ DemandWords::days($asked->weekdays) }}</td>
                                <td>{{ DemandWords::times($asked->timesOfDay) }}</td>
                                <td><x-moment :at="$asked->createdAt" /></td>
                                <td>
                                    @if ($asked->status->value === 'open')
                                        @include('admin.demand.close', ['asked' => $asked, 'from' => 'requests'])
                                    @else
                                        <span class="text-secondary" data-testid="rowStatus">{{ \App\Support\Admin\Words::of($asked->status) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys($kept)" label="Pages of the requests" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
