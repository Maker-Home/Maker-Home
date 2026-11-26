{{--
    The Demand tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowDemand, EVT-20, REP-10,
    ADM-1): over the courses stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\ClassDemand\ClassDemandList): one form with Needs a teacher and Not meeting
    demand, sent by its one Apply, then Clear all; $filtered says whether one is set. Then a table of the
    courses ($courses, paged by the API's cursor, $cursor and $kept for the pager; null where the API
    refused, with $refusal then, shown above the rows), a row for each: the people interested, which
    opens them in the tab's panel, drawn disabled where the person may not call listClassRequests; the days and the times that suit most of them, each with its count (ClassDemandWords); the
    holders whose certification it refreshes are due or expired, as "Certifications expiring" and only
    while the setting that counts them is on ($expiring, ExpiringDemand); the places on the waiting lists;
    its open offers to teach, which opens the Offers tab narrowed to the course, drawn disabled where
    the person may not call listTeachingOffers; when it was last taught; its next class; its status, Not
    meeting demand with how many of its recent classes had a waitlist beside it; and Schedule a class,
    which opens the event form with the course chosen in a modal, drawn disabled where the person may not
    call createEvent. A course's name leads to its page where $courseLinks has its address,
    and the next class to its page where $classLinks has its (ClassDemandLinks), and is plain words where
    not.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
@use('App\Http\Controllers\Admin\ClassDemand\ExpiringDemand')
<x-layouts.admin title="Class demand">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.classDemand.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-list-bar :bar="$bar" label="Courses" class="mb-3" />

        <x-list-bar.results>
            <x-card title="Demand" id="demandTitle" flush testid="demand">
                @if ($refusal !== null)
                    <div class="card-body"><x-refusal :refusal="$refusal" /></div>
                @elseif ($courses->items === [])
                    <x-empty icon="calendar-event" testid="noDemand">{{ $filtered ? 'No results.' : 'No courses yet.' }}</x-empty>
                @else
                    <x-table label="The demand for each course" :headings="['Course', 'Interested', 'Days and times', ...($expiring ? [ExpiringDemand::LABEL] : []), 'Waitlist', 'Offers', 'Last taught', 'Next class', 'Status', 'Actions']" actions>
                        @foreach ($courses->items as $course)
                            <tr data-testid="demandRow">
                                <td>
                                    @if (isset($courseLinks[$course->id]))
                                        <a href="{{ $courseLinks[$course->id] }}">{{ $course->name }}</a>
                                    @else
                                        {{ $course->name }}
                                    @endif
                                </td>
                                @if ($course->demand === null)
                                    <td>—</td><td>—</td>@if ($expiring)<td>—</td>@endif<td>—</td><td>—</td><td>—</td>
                                @else
                                    <td>
                                        <x-permitted-action operation="listClassRequests" :label="(string) $course->demand->requestCount" testid="interested" small>
                                            <a href="{{ route('admin.classDemand.requests', ['courseId' => $course->id, ...\App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs::openQuery()]) }}" data-mh-target="tabStrip tabPanel" data-mh-tab data-testid="interested">{{ $course->demand->requestCount }}</a>
                                        </x-permitted-action>
                                    </td>
                                    <td data-testid="demandDays">
                                        <div>{{ ClassDemandWords::mostDays($course->demand) }}</div>
                                        <div>{{ ClassDemandWords::mostTimes($course->demand) }}</div>
                                    </td>
                                    @if ($expiring)
                                        <td>{{ $course->demand->expiringCount }}</td>
                                    @endif
                                    <td>{{ $course->demand->waitlistCount }}</td>
                                    <td>
                                        <x-permitted-action operation="listTeachingOffers" :label="(string) $course->demand->openOfferCount" testid="offers" small>
                                            <a href="{{ route('admin.classDemand.offers', ['courseId' => $course->id, ...\App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs::openQuery()]) }}" data-mh-target="tabStrip tabPanel" data-mh-tab data-testid="offers">{{ $course->demand->openOfferCount }}</a>
                                        </x-permitted-action>
                                    </td>
                                    <td>
                                        @if ($course->lastClass?->startsAt === null)
                                            Never
                                        @else
                                            <x-moment :at="$course->lastClass->startsAt" />
                                        @endif
                                    </td>
                                @endif
                                <td>
                                    @if ($course->nextClass === null)
                                        None
                                    @elseif (isset($classLinks[$course->nextClass->id]))
                                        <a href="{{ $classLinks[$course->nextClass->id] }}">{{ $course->nextClass->title }}</a>, <x-moment :at="$course->nextClass->startsAt" />
                                    @else
                                        {{ $course->nextClass->title }}, <x-moment :at="$course->nextClass->startsAt" />
                                    @endif
                                </td>
                                <td data-testid="demandStatus">
                                    @foreach (ClassDemandWords::status($course->demand) as $status)
                                        <div>
                                            <span @class(['badge', 'bg-warning-lt' => $status === ClassDemandWords::NEEDS_TEACHER, 'bg-danger-lt' => $status !== ClassDemandWords::NEEDS_TEACHER])>{{ $status }}</span>
                                            @if ($status === ClassDemandWords::NOT_MEETING_DEMAND && $course->demand !== null)
                                                <span class="text-secondary">{{ ClassDemandWords::waitingReason($course->demand) }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                    @if ($course->needsMoreInstructors)
                                        <div><span class="badge bg-warning-lt">{{ ClassDemandWords::NEEDS_INSTRUCTORS }}</span></div>
                                    @endif
                                </td>
                                <td>
                                    <x-permitted-action operation="createEvent" label="Schedule a class" testid="scheduleClass" small>
                                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.events.new', ['course' => $course->id]) }}" data-mh-modal data-mh-page data-testid="scheduleClass">Schedule a class</a>
                                    </x-permitted-action>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :list="$courses" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.classDemand.index', $kept) : null"
                               :previous="$courses !== null && $courses->previousCursor !== null ? route('admin.classDemand.index', [...$kept, 'cursor' => $courses->previousCursor]) : null"
                               :next="$courses !== null && $courses->nextCursor !== null ? route('admin.classDemand.index', [...$kept, 'cursor' => $courses->nextCursor]) : null" label="Pages of the courses" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
