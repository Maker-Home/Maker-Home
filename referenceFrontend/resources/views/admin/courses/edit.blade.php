{{--
    The form that changes a course (App\Http\Controllers\Admin\Courses\ShowEditCourse, EVT-1): a form's
    own page (<x-modal-page>), which the course's page opens in a modal and which is a page of its own with
    script off. $course is the course as readCourse answered it; $currency the organization's currency.
    After the fields, its picture (admin.courses.pictureFields), sent as a file: a refusal of the picture
    alone is drawn beside the field and not above the form; $othersSaved says the other changes were
    saved before the picture was refused, and the form is then drawn from the course as it now stands.
    $taxChoices are the tax classes the lines of every class of it are offered
    (App\Http\Controllers\Admin\Courses\CourseTaxClasses::choices()), chosen as the course has them; $etag
    the course's version tag as this view read it (App\Support\Admin\RecordTags), which the save
    sends back. Before the picture, its documents (admin.documents.carriedFields): $documentRows the ticks
    and $documentsCarried what it carries as it was read, sent in the same changeCourse only where they
    changed.
--}}
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Support\Admin\Events\EventWords')
@php
    $refusal = $faults->refusalFor('course');
    $pictureOnly = EventPictureInput::isOfThePicture($refusal);
@endphp
<x-layouts.admin title="Edit the course" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.shared.done')
    <x-modal-page title="Edit the course" id="courseEdit" testid="courseForm" save="Save the course" method="patch" files
                  :back="route('admin.courses.show', ['courseId' => $course->id])"
                  :action="route('admin.courses.change', ['courseId' => $course->id])"
                  :refusal="$pictureOnly ? null : $refusal" :etag="$etag">
        <x-slot:line>{{ $course->name }}. What it is, who can attend, the waiver, its prices, its duration and its seats apply to every class of it. A person already registered keeps their seat and what they paid.</x-slot:line>
        @if ($othersSaved && $pictureOnly)
            <div class="alert alert-info" role="status" data-testid="othersSaved">{{ EventWords::OTHERS_SAVED }}</div>
        @endif
        @include('admin.courses.fields', ['course' => $course, 'taxChoices' => $taxChoices])
        @include('admin.documents.carriedFields', ['rows' => $documentRows, 'carried' => $documentsCarried, 'form' => 'course', 'signedInOrder' => true])
        @include('admin.courses.pictureFields', ['course' => $course, 'form' => 'course', 'pictureAddress' => $course->picture === null ? null : route('admin.courses.picture', ['courseId' => $course->id, 'coursePictureId' => $course->picture->id])])
    </x-modal-page>
</x-layouts.admin>
