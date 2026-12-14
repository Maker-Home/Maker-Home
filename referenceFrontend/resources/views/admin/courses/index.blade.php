{{--
    The courses not retired, by name or by when each was last offered, as the list's Sort asks
    (App\Http\Controllers\Admin\Courses\ListCourses, EVT-1, ADM-1), paged by the API's cursor: each named
    by a link to its page that carries the list's address ($bar->from), so the page steps through the list; each with
    the day of its last class and of its next class, each a link to the class where $classLinks has its
    address, "Never" and "None scheduled" muted where it has none; how many instructors it has, in the
    warning tone at one or none, a column drawn only where the API gives the count ($countsInstructors,
    CERT-11); and the defaults it gives its classes, a default it does not give told apart from zero. Over the list stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Courses\CourseList): the search, then one form with Scheduled, Needs a
    teacher and Deleted, the rest under Add filter, sent by its one Apply, which redraws the bar and the results in
    place; then Clear all. Views holds the built-in view Deleted and the saved views of the list's report; a refusal of a saved
    view's form, such as one that holds a filter the person may not use, is shown above the bar. $filtered says
    whether anything is set, and $kept and $cursor are the address's filters and page, for the pager.
    New course leads to a new course's page, the course's page empty, and is drawn disabled for a person
    who may not call createCourse.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $firstPage = $cursor !== null ? route('admin.courses.index', $kept) : null;
    $zone = $organization->zone();
    $headings = ['Name', 'Last offered', 'Next class', ...($countsInstructors ? ['Instructors'] : []), 'A member\'s price', 'A nonmember\'s price', 'Materials fee', 'Length', 'Seats'];
@endphp
<x-layouts.admin title="Courses">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Courses">
        A course is what its classes are created from: a description, default prices, length and seats, and who may attend by age. A class keeps what it took from its course.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.courses.create')" testid="newCourse" operation="createCourse">New course</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="Courses" class="mb-3" />
    <x-list-bar.results>
        <section class="card" aria-labelledby="coursesTitle">
            <div class="card-header"><h2 class="card-title" id="coursesTitle">Every course</h2></div>
            @if ($courses->items === [] && \App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                <div class="card-body">
                    <x-empty icon="calendar-event" testid="noRetired">No deleted courses.</x-empty>
                </div>
            @elseif ($courses->items === [] && $filtered)
                <div class="card-body">
                    <x-empty icon="calendar-event" testid="noCoursesMatch">
                        No results.
                        <x-slot:action><x-button :href="route('admin.courses.index')" :target="\App\Support\Admin\Lists\ListBar::TARGET">Show every course</x-button></x-slot:action>
                    </x-empty>
                </div>
            @elseif ($courses->items === [])
                <div class="card-body">
                    <x-empty icon="calendar-event" testid="noCourses">
                        No course yet. Create one, and its classes can then be created from it.
                        <x-slot:action>
                            <x-button :href="route('admin.courses.create')" testid="newCourseEmpty" operation="createCourse">New course</x-button>
                        </x-slot:action>
                    </x-empty>
                </div>
            @else
                <x-table label="The courses" :headings="$headings" data-testid="courses">
                    @foreach ($courses->items as $course)
                        <tr>
                            <td><a href="{{ route('admin.courses.show', ['courseId' => $course->id, ...$bar->from]) }}" data-testid="courseLink">{{ $course->name }}</a></td>
                            @foreach ([[$course->lastClass, 'Never', 'lastOffered'], [$course->nextClass, 'None scheduled', 'nextClass']] as [$class, $none, $testid])
                                <td data-testid="{{ $testid }}">
                                    @if ($class === null || $class->startsAt === null)
                                        <span class="text-secondary">{{ $none }}</span>
                                    @elseif (isset($classLinks[$class->id]))
                                        <a href="{{ $classLinks[$class->id] }}">{{ CourseWords::day($class->startsAt, $zone) }}</a>
                                    @else
                                        {{ CourseWords::day($class->startsAt, $zone) }}
                                    @endif
                                </td>
                            @endforeach
                            @if ($countsInstructors)
                                <td data-testid="instructorCount">
                                    @if ($course->instructorCount !== null && CourseWords::fewInstructors($course->instructorCount))
                                        <span class="badge bg-warning-lt" title="One instructor or none">{{ $course->instructorCount }}</span>
                                    @else
                                        {{ $course->instructorCount }}
                                    @endif
                                </td>
                            @endif
                            <td>{{ CourseWords::across($course->pricingLevels, 'memberPrice') }}</td>
                            <td>{{ CourseWords::across($course->pricingLevels, 'nonmemberPrice') }}</td>
                            <td>{{ CourseWords::across($course->pricingLevels, 'materialsFee') }}</td>
                            <td>{{ CourseWords::length($course->lengthSeconds) }}</td>
                            <td>{{ CourseWords::seats($course->seats, $course->pricingLevels) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$courses" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" :previous="$courses->previousCursor !== null ? route('admin.courses.index', [...$kept, 'cursor' => $courses->previousCursor]) : null" :next="$courses->nextCursor !== null ? route('admin.courses.index', [...$kept, 'cursor' => $courses->nextCursor]) : null" label="Pages of the courses" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
