{{--
    The Demand tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowDemand, EVT-20, REP-10):
    the filters Needs a teacher and Not meeting demand ($filters, each `yes` or `no` where it is on), and
    a table of the courses ($courses, paged by the API's cursor) with their demand in numbers: the people
    interested, the holders whose certification it refreshes are due or expired, as "Certifications
    expiring" and only while the setting that counts them is on ($expiring, ExpiringDemand), the places on
    the waiting lists, how many of its recent classes had a waitlist, when it was last taught, its next class and its
    status. A course's name leads to its page where the person may open courses ($mayOpenCourse), and the
    next class to its page where they may see every event ($mayOpenClass).
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
@use('App\Http\Controllers\Admin\ClassDemand\ExpiringDemand')
@use('App\Http\Controllers\Admin\ClassDemand\ShowDemand')
<x-layouts.admin title="Class demand">
    @include('admin.classDemand.head')
    <x-filters :action="route('admin.classDemand.index')" id="demandFilters" :active="count($filters)" label="Filter the courses" data-testid="demandFilters">
        @foreach (ShowDemand::FILTERS as $name => $label)
            <x-choices :name="$name" :label="$label" :choices="['' => 'All', 'yes' => 'Yes', 'no' => 'No']" :value="$filters[$name] ?? ''" />
        @endforeach
    </x-filters>
    <x-card title="Demand" id="demandTitle" flush testid="demand">
        @if ($courses->items === [])
            <x-empty icon="calendar-event" testid="noDemand">{{ $filters === [] ? 'No courses yet.' : 'No results.' }}</x-empty>
        @else
            <x-table label="The demand for each course" :headings="['Course', 'Interested', ...($expiring ? [ExpiringDemand::LABEL] : []), 'Waitlist', 'Recent classes', 'Last taught', 'Next class', 'Status']">
                @foreach ($courses->items as $course)
                    <tr data-testid="demandRow">
                        <td>
                            @if ($mayOpenCourse)
                                <a href="{{ route('admin.courses.show', ['courseId' => $course->id]) }}">{{ $course->name }}</a>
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
                            @elseif ($mayOpenClass)
                                <a href="{{ route('admin.events.show', ['eventId' => $course->nextClass->id]) }}">{{ $course->nextClass->title }}</a>, <x-moment :at="$course->nextClass->startsAt" />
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
        <x-admin.pager :cursor="$courses->nextCursor" :filters="array_keys(ShowDemand::FILTERS)" label="Pages of the courses" footer />
    </x-card>
</x-layouts.admin>
