{{--
    The form that changes a course (App\Http\Controllers\Admin\Courses\ShowEditCourse, EVT-1): a form's
    own page (<x-modal-page>), which the course's page opens in a modal and which is a page of its own with
    script off. $course is the course as readCourse answered it; $currency the organization's currency.
    After the fields, its picture (admin.courses.pictureFields), sent as a file: a refusal of the picture
    alone is drawn beside the field and not above the form. $othersSaved says a later call of the save was
    refused after an earlier one saved (App\Support\Admin\SeveralCallSave): the line it holds, that the
    other changes were saved or that some were and the rest is to be sent again, stands above the fields,
    and the refusal at its field.
    $taxChoices are the tax classes the lines of every class of it are offered
    (App\Http\Controllers\Admin\Courses\CourseTaxClasses::choices()), chosen as the course has them; $etag
    the course's version tag as this view read it (App\Support\Admin\RecordTags), which the save
    sends back. Before the picture, its documents (admin.documents.carriedFields): $documentRows the ticks
    and $documentsCarried what it carries as it was read, sent in the same changeCourse only where they
    changed. After them, the Store items it lists (admin.store.listedFields): $itemRows the ticks, $itemsListed
    what it lists as it was read and $itemsWhyOff the kit's sentence where the person may not choose, else null, sent in the same changeCourse
    only where they changed (EVT-45). Its fields, documents and picture are drawn disabled with the kit's sentence where $mayManage
    is false, so none of them is sent. Last, where $pay is given, the group Instructor pay
    (admin.instructorPay.fields), sent by its own call only where it changed, and drawn disabled for a
    person who may not set the pay.
--}}
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Support\Kit\NoPermission')
@php
    $ownWhyOff = $mayManage ? null : NoPermission::WORDS;
    $refusal = $faults->refusalFor('course');
    $pictureOnly = EventPictureInput::isOfThePicture($refusal);
@endphp
<x-layouts.admin title="Edit the course" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Edit the course" id="courseEdit" testid="courseForm" save="Save" method="patch" files
                  :back="route('admin.courses.show', ['courseId' => $course->id])"
                  :action="route('admin.courses.change', ['courseId' => $course->id])"
                  :refusal="$pictureOnly ? null : $refusal" :etag="$etag">
        <x-slot:line>{{ $course->name }}. What it is, who can attend, whether agreements are required, its prices, its duration and its seats apply to every class of it. A person already registered keeps their seat and what they paid.</x-slot:line>
        @if ($othersSaved)
            <div class="alert alert-info" role="status" data-testid="othersSaved">{{ $othersSaved }}</div>
        @endif
        <fieldset @disabled($ownWhyOff !== null) data-testid="courseOwnFields">
            @if ($ownWhyOff !== null)
                <div class="form-hint mb-3" data-testid="courseNoPermission">{{ $ownWhyOff }}</div>
            @endif
            @include('admin.courses.fields', ['course' => $course, 'taxChoices' => $taxChoices])
            @include('admin.documents.carriedFields', ['rows' => $documentRows, 'carried' => $documentsCarried, 'form' => 'course', 'signedInOrder' => true])
            @include('admin.store.listedFields', ['rows' => $itemRows, 'listed' => $itemsListed, 'form' => 'course', 'whyOff' => $itemsWhyOff])
            @include('admin.courses.pictureFields', ['course' => $course, 'form' => 'course', 'pictureAddress' => $course->picture === null ? null : route('admin.courses.picture', ['courseId' => $course->id, 'coursePictureId' => $course->picture->id])])
        </fieldset>
        @if ($pay !== null)
            @include('admin.instructorPay.fields', ['form' => 'course', 'pay' => $pay])
        @endif
    </x-modal-page>
</x-layouts.admin>
