{{--
    Set course (App\Http\Controllers\Admin\ClassDemand\ShowSetCourse, EVT-17), a form's own page
    (<x-modal-page>): the suggestion's name ($suggestion), Course, a choice among $courses (what
    listCourses gave, or a ShownRefusal), and Set course. A refusal is drawn at the top in the server's
    words and at the course where it names it, with the choice kept.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\SetCourse')
@use('App\Http\Controllers\Admin\ClassDemand\ShowSetCourse')
@use('App\Support\Api\ShownRefusal')
@php
    $form = SetCourse::FORM;
    $chosen = $faults->form === $form && is_string(old('courseId')) ? old('courseId') : '';
@endphp
<x-layouts.admin :title="ShowSetCourse::TITLE" width="reading">
    <x-modal-page operation="changeClassRequest" :title="ShowSetCourse::TITLE" id="setCourse" testid="setCourseForm" save="Set course" method="patch"
                  :back="route('admin.classDemand.suggestions')" :action="route('admin.classDemand.suggestions.course.set', ['classRequestId' => $suggestion->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $suggestion->etag)">
        <x-slot:line>{{ $suggestion->suggestion?->name }}</x-slot:line>
        @if ($courses instanceof ShownRefusal)
            <x-refusal :refusal="$courses" />
        @else
            <x-field :form="$form" :faults="$faults" field="courseId" label="Course" type="select" required>
                <option value="">Choose a course</option>
                @foreach ($courses as $course)
                    <option value="{{ $course->id }}" @selected($chosen === $course->id)>{{ $course->name }}</option>
                @endforeach
            </x-field>
        @endif
    </x-modal-page>
</x-layouts.admin>
