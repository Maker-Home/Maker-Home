{{--
    Edit the course, on the member's side (App\Http\Controllers\Portal\Teaching\ShowCourseText), a page of
    its own made for a phone (<x-modal-page>), sent as a file: the course's description, with the words
    that what to bring and wear and the materials go there, and its picture (admin.courses.pictureFields,
    drawn small from $pictureAddress, with Remove the picture), then Save. It carries what the description
    was drawn with, so a save sends it only where it was typed otherwise, and $eventId, the class whose
    card opened it, so the save lands back there. A refusal is drawn once: at the top in the server's
    words, with what was typed kept, or, of the picture alone, beside its field; $othersSaved says the
    description was saved before the picture was refused. Where the person is not on the course's list
    of instructors ($allowed false) the page says only that, with the way back, and draws no field.
--}}
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Http\Controllers\Portal\Teaching\ChangeCourseText')
@use('App\Http\Controllers\Portal\Teaching\ShowCourseText')
@use('App\Support\Admin\Events\EventWords')
@php
    $refusal = $faults->refusalFor($form);
    $pictureOnly = EventPictureInput::isOfThePicture($refusal);
@endphp
<x-layouts.portal :title="ShowCourseText::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    @if (! $allowed)
        <h1 class="h2">{{ ShowCourseText::TITLE }}</h1>
        <p class="mb-1 fw-medium">{{ $course->name }}</p>
        <div class="alert alert-info" role="status" data-testid="courseTextNotAllowed">{{ ShowCourseText::ONLY_INSTRUCTORS }}</div>
        <a class="btn btn-outline-secondary" href="{{ $back }}">Back</a>
    @else
        <x-modal-page :title="ShowCourseText::TITLE" id="courseText" testid="courseTextForm" save="Save" method="patch" files
                      :back="$back" :action="$action" :refusal="$pictureOnly ? null : $refusal"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Teaching\ChangeCourseText::FORM, $course->etag)">
            <x-slot:line>{{ $course->name }}. Every class of it shows this description and picture.</x-slot:line>
            @if ($othersSaved && $pictureOnly)
                <div class="alert alert-info" role="status" data-testid="othersSaved">{{ EventWords::OTHERS_SAVED }}</div>
            @endif
            @if ($eventId !== null)
                <input type="hidden" name="{{ ShowCourseText::FROM_EVENT }}" value="{{ $eventId }}">
            @endif
            <input type="hidden" name="{{ ChangeCourseText::DRAWN }}[description]" value="{{ $course->description }}">
            @include('admin.shared.field', ['form' => $form, 'field' => 'description', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'rows' => 8, 'value' => $course->description,
                'hint' => 'Plain text. Say here what to bring and what to wear, and the materials.'])
            @include('admin.courses.pictureFields', ['course' => $course, 'form' => $form, 'pictureAddress' => $pictureAddress])
        </x-modal-page>
    @endif
</x-layouts.portal>
