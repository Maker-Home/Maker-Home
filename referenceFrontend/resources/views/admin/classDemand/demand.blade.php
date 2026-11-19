{{--
    The Demand tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowDemand, EVT-20, REP-10,
    ADM-1): over the courses stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\ClassDemand\ClassDemandList): one form with Needs a teacher and Not meeting
    demand, sent by its one Apply, then Clear all; $filtered says whether one is set. Then a table of the
    courses ($courses, paged by the API's cursor, $cursor and $kept for the pager; null where the API
    refused, with $refusal then, shown above the rows) with their demand in numbers: the people
    interested, the holders whose certification it refreshes are due or expired, as "Certifications
    expiring" and only while the setting that counts them is on ($expiring, ExpiringDemand), the places on
    the waiting lists, how many of its recent classes had a waitlist, when it was last taught, its next
    class and its status. A course's name leads to its page where $courseLinks has its address, and the
    next class to its page where $classLinks has its (ClassDemandLinks), and is plain words where not.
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
                    <x-table label="The demand for each course" :headings="['Course', 'Interested', ...($expiring ? [ExpiringDemand::LABEL] : []), 'Waitlist', 'Recent classes', 'Last taught', 'Next class', 'Status']">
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
                                    <td>—</td>@if ($expiring)<td>—</td>@endif<td>—</td><td>—</td><td>—</td><td>—</td>
                                @else
                                    <td>{{ $course->demand->requestCount }}</td>
                                    @if ($expiring)
                                        <td>{{ $course->demand->expiringCount }}</td>
                                    @endif
                                    <td>{{ $course->demand->waitlistCount }}</td>
                                    <td>{{ ClassDemandWords::recent($course->demand) }}</td>
                                    <td>
                                        @if ($course->demand->lastTaughtAt === null)
                                            Never
                                        @else
                                            <x-moment :at="$course->demand->lastTaughtAt" />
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
                                        <span @class(['badge', 'bg-warning-lt' => $status === ClassDemandWords::NEEDS_TEACHER, 'bg-danger-lt' => $status !== ClassDemandWords::NEEDS_TEACHER])>{{ $status }}</span>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.classDemand.index', $kept) : null"
                               :next="$courses !== null && $courses->nextCursor !== null ? route('admin.classDemand.index', [...$kept, 'cursor' => $courses->nextCursor]) : null" label="Pages of the courses" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
