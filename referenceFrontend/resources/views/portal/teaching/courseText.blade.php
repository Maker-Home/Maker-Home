{{--
    Edit the course, on the member's side (App\Http\Controllers\Portal\Teaching\ShowCourseText), a page of
    its own made for a phone (<x-modal-page>), sent as a file: the course's description, Markdown written in
    the documents' editor with no files (admin.documents.editorAssets, which the pages that open this one in
    the modal load too), with the words that what to bring and wear and the materials go there, and its picture (admin.courses.pictureFields,
    drawn small by <x-picture>, with Remove the picture), then Save. It carries what the description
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
        @include('admin.documents.editorAssets')
    </x-slot:scripts>
    @if (! $allowed)
        <x-page-header :title="ShowCourseText::TITLE" :back="$back">{{ $course->name }}</x-page-header>
        <x-alert tone="info" data-testid="courseTextNotAllowed">{{ ShowCourseText::ONLY_INSTRUCTORS }}</x-alert>
    @else
        <x-modal-page :title="ShowCourseText::TITLE" id="courseText" testid="courseTextForm" save="Save" method="patch" files
                      :back="$back" :action="$action" :refusal="$pictureOnly ? null : $refusal"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Teaching\ChangeCourseText::FORM, $course->etag)">
            <x-slot:line>{{ $course->name }}. Every class of it shows this description and picture.</x-slot:line>
            @if ($othersSaved && $pictureOnly)
                <x-alert tone="info" data-testid="othersSaved">{{ EventWords::OTHERS_SAVED }}</x-alert>
            @endif
            @if ($eventId !== null)
                <input type="hidden" name="{{ ShowCourseText::FROM_EVENT }}" value="{{ $eventId }}">
            @endif
            <input type="hidden" name="{{ ChangeCourseText::DRAWN }}[description]" value="{{ $course->description }}">
            <x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$course->description" hint="Say here what to bring and what to wear, and the materials." rows="8" data-mh-document-editor data-mh-document-files="[]" />
            @include('admin.courses.pictureFields', ['course' => $course, 'form' => $form])
        </x-modal-page>
    @endif
</x-layouts.portal>
