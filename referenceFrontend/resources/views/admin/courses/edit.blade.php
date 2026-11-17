{{--
    The form that changes a course (App\Http\Controllers\Admin\Courses\ShowEditCourse, EVT-1): a form's
    own page (<x-modal-page>), which the course's page opens in a modal and which is a page of its own with
    script off. $course is the course as readCourse answered it; $currency the organization's currency.
--}}
<x-layouts.admin title="Edit the course" width="reading">
    @include('admin.shared.done')
    <x-modal-page title="Edit the course" id="courseEdit" testid="courseForm" save="Save the course" method="patch"
                  :back="route('admin.courses.show', ['courseId' => $course->id])"
                  :action="route('admin.courses.change', ['courseId' => $course->id])"
                  :refusal="$faults->refusalFor('course')">
        <x-slot:line>{{ $course->name }}. What it is, who can attend and the waiver apply to every class of it. A change to its prices, duration or seats reaches only the classes created after it.</x-slot:line>
        @include('admin.courses.fields', ['course' => $course])
    </x-modal-page>
</x-layouts.admin>
