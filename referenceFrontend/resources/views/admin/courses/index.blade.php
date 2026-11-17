{{--
    The courses not retired, by name (App\Http\Controllers\Admin\Courses\ListCourses, EVT-1), paged by the
    API's cursor: each with the defaults it gives its classes, a default it does not give told apart from
    zero. New course opens its form in a modal for a person who may manage courses ($mayManage).
--}}
@use('App\Http\Controllers\Admin\Courses\CourseWords')
<x-layouts.admin title="Courses">
    <x-page-header title="Courses">
        A course is what its classes are created from: a description, default prices, duration and seats, and who may attend by age. A class keeps what it took from its course.
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.courses.create') }}" data-mh-modal data-testid="newCourse">New course</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <section class="card" aria-labelledby="coursesTitle">
        <div class="card-header"><h2 class="card-title" id="coursesTitle">Every course</h2></div>
        @if ($courses->items === [])
            <div class="card-body">
                <x-empty icon="calendar-event" testid="noCourses">
                    @if ($mayManage)
                        No course yet. Create one, and its classes can then be created from it.
                        <x-slot:action><a class="btn btn-outline-primary" href="{{ route('admin.courses.create') }}" data-mh-modal>New course</a></x-slot:action>
                    @else
                        No course yet.
                    @endif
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
        <x-admin.pager footer :first="$cursor !== null ? route('admin.courses.index') : null" :next="$courses->nextCursor !== null ? route('admin.courses.index', ['cursor' => $courses->nextCursor]) : null" label="Pages of the courses" />
    </section>
</x-layouts.admin>
