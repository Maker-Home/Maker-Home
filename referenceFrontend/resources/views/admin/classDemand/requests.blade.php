{{--
    The people interested in one course (App\Http\Controllers\Admin\ClassDemand\ShowClassRequests, EVT-17,
    EVT-20), opened from the course's row of the Demand tab or from the course's page, under the strip
    with Demand marked. Its title names the course ($course, null where it could not be read). Over the
    rows: All courses, back to the Demand tab; the course's days and times, every day and every time with
    how many named it (ClassDemandWords), where its demand is given; and Schedule a class, on a course not
    retired, which opens the event form with the course chosen in a modal, drawn disabled where the person
    may not call createEvent. Then each open request for the course ($listed, paged by the
    API's cursor): the person as the server names them, leading to their page where $personLinks has its
    address, or nothing where it names nobody; the days and the times that suit; since when; and Close
    (admin.classDemand.close). The list is the part #classRequests, which Close redraws in place, with a
    refusal at its top.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
<x-layouts.admin title="Class demand">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.classDemand.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-list-bar :bar="$bar" label="People interested" class="mb-3" />
        <x-list-bar.results>
            <x-card :title="$course !== null ? 'People interested in '.$course->name : 'People interested'" id="requestsTitle" part="classRequests" flush testid="requests">
                @include('admin.classDemand.rowRefusal')
                <div class="card-body">
                    <a href="{{ route('admin.classDemand.index') }}" data-mh-target="tabStrip tabPanel" data-mh-tab data-testid="allCourses">All courses</a>
                    @if ($course !== null)
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mt-3">
                            @if ($course->demand !== null)
                                <dl class="mb-0" data-testid="courseDaysAndTimes">
                                    <div><dt class="d-inline text-secondary">Days</dt> <dd class="d-inline mb-0">{{ ClassDemandWords::everyDay($course->demand) }}</dd></div>
                                    <div><dt class="d-inline text-secondary">Times</dt> <dd class="d-inline mb-0">{{ ClassDemandWords::everyTime($course->demand) }}</dd></div>
                                </dl>
                            @endif
                            @if ($course->retiredAt === null)
                                <x-permitted-action operation="createEvent" label="Schedule a class" testid="scheduleClass">
                                    <a class="btn btn-primary" href="{{ route('admin.events.new', ['course' => $course->id]) }}" data-mh-modal data-mh-page data-testid="scheduleClass">Schedule a class</a>
                                </x-permitted-action>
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
                                    @if ($asked->person !== null && isset($personLinks[$asked->person->id]))
                                        <a href="{{ $personLinks[$asked->person->id] }}">{{ $asked->person->name }}</a>
                                    @else
                                        {{ $asked->person?->name }}
                                    @endif
                                </td>
                                <td>{{ ClassDemandWords::days($asked->weekdays) }}</td>
                                <td>{{ ClassDemandWords::times($asked->timesOfDay) }}</td>
                                <td><x-moment :at="$asked->createdAt" /></td>
                                <td>
                                    @if ($asked->status->value === 'open')
                                        @include('admin.classDemand.close', ['asked' => $asked, 'from' => 'requests'])
                                    @else
                                        <span class="text-secondary" data-testid="rowStatus">{{ \App\Support\Admin\Words::of($asked->status) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys($kept)" label="Pages of the requests" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
