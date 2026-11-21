{{--
    The courses not retired, by name (App\Http\Controllers\Admin\Courses\ListCourses, EVT-1), paged by the
    API's cursor: each with the defaults it gives its classes, a default it does not give told apart from
    zero. Over the list stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Courses\CourseList): the search, then one form with Scheduled and Needs a
    teacher, the rest under Add filter, sent by its one Apply, which redraws the bar and the results in
    place; then Clear all. Views holds the saved views of the list's report, and Export of the report, with
    every filter of the address, stands in the header, drawn disabled for a person who may not run it; a
    refusal of Export, or of a saved view's form, such as one that holds a filter the person may not use,
    is shown above the bar. $filtered says
    whether anything is set, and $kept and $cursor are the address's filters and page, for the pager.
    New course opens its form in a modal, whose save leads to the new course's page, so it is a page
    of its own, and is drawn disabled for a person who may not manage courses ($mayManage).
--}}
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@php
    $firstPage = $cursor !== null ? route('admin.courses.index', $kept) : null;
@endphp
<x-layouts.admin title="Courses">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Courses">
        A course is what its classes are created from: a description, default prices, duration and seats, and who may attend by age. A class keeps what it took from its course.
        <x-slot:actions>
            @if ($bar->export !== null)
                <x-admin.list-export :export="$bar->export" />
            @endif
            <x-permitted-action :when="$mayManage" label="New course" testid="newCourse">
                <a class="btn btn-primary" href="{{ route('admin.courses.create') }}" data-mh-modal data-mh-page data-testid="newCourse">New course</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="Courses" class="mb-3" />
    <x-list-bar.results>
        <section class="card" aria-labelledby="coursesTitle">
            <div class="card-header"><h2 class="card-title" id="coursesTitle">Every course</h2></div>
            @if ($courses->items === [] && $filtered)
                <div class="card-body">
                    <x-empty icon="calendar-event" testid="noCoursesMatch">
                        No results.
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.courses.index') }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Show every course</a></x-slot:action>
                    </x-empty>
                </div>
            @elseif ($courses->items === [])
                <div class="card-body">
                    <x-empty icon="calendar-event" testid="noCourses">
                        No course yet. Create one, and its classes can then be created from it.
                        <x-slot:action>
                            <x-permitted-action :when="$mayManage" label="New course" testid="newCourseEmpty">
                                <a class="btn btn-outline-primary" href="{{ route('admin.courses.create') }}" data-mh-modal data-mh-page data-testid="newCourseEmpty">New course</a>
                            </x-permitted-action>
                        </x-slot:action>
                    </x-empty>
                </div>
            @else
                <x-table label="The courses" :headings="['Name', 'A member\'s price', 'A nonmember\'s price', 'Materials fee', 'Duration', 'Seats']" data-testid="courses">
                    @foreach ($courses->items as $course)
                        <tr>
                            <td><a href="{{ route('admin.courses.show', ['courseId' => $course->id]) }}">{{ $course->name }}</a></td>
                            <td>{{ CourseWords::price($course->memberPrice) }}</td>
                            <td>{{ CourseWords::price($course->nonmemberPrice) }}</td>
                            <td>{{ CourseWords::fee($course->materialsFee) }}</td>
                            <td>{{ CourseWords::length($course->lengthSeconds) }}</td>
                            <td>{{ CourseWords::seats($course->seats) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" :next="$courses->nextCursor !== null ? route('admin.courses.index', [...$kept, 'cursor' => $courses->nextCursor]) : null" label="Pages of the courses" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
