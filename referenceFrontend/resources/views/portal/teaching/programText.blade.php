{{--
    Edit the program, on the member's side (App\Http\Controllers\Portal\Teaching\ShowProgramText), a page of
    its own made for a phone (<x-modal-page>), sent as a file: the program's description, Markdown written in
    the documents' editor with no files (admin.documents.editorAssets, which the pages that open this one in
    the modal load too), with the words that what to bring and wear and the materials go there, and its picture (admin.programs.pictureFields,
    drawn small by <x-picture>, with Remove the picture), then Save. It carries what the description
    was drawn with, so a save sends it only where it was typed otherwise, and $sessionId, the class whose
    card opened it, so the save lands back there. A refusal is drawn once: at the top in the server's
    words, with what was typed kept, or, of the picture alone, beside its field; $othersSaved says the
    description was saved before the picture was refused. Where the person is not on the program's list
    of instructors ($allowed false) the page says only that, with the way back, and draws no field.
--}}
@use('App\Http\Controllers\Admin\Programs\PictureInput')
@use('App\Http\Controllers\Portal\Teaching\ChangeProgramText')
@use('App\Http\Controllers\Portal\Teaching\ShowProgramText')
@use('App\Support\Admin\Sessions\SessionWords')
@php
    $refusal = $faults->refusalFor($form);
    $pictureOnly = PictureInput::isOfThePicture($refusal);
@endphp
<x-layouts.portal :title="ShowProgramText::TITLE" width="reading">
    <x-slot:scripts>
        @include('admin.documents.editorAssets')
    </x-slot:scripts>
    @if (! $allowed)
        <x-page-header :title="ShowProgramText::TITLE" :back="$back">{{ $program->name }}</x-page-header>
        <x-alert tone="info" data-testid="programTextNotAllowed">{{ ShowProgramText::ONLY_INSTRUCTORS }}</x-alert>
    @else
        <x-modal-page :title="ShowProgramText::TITLE" id="programText" testid="programTextForm" save="Save" method="patch" files
                      :back="$back" :action="$action" :refusal="$pictureOnly ? null : $refusal"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Teaching\ChangeProgramText::FORM, $program->etag)">
            <x-slot:line>{{ $program->name }}. Every class of it shows this description and picture.</x-slot:line>
            @if ($othersSaved && $pictureOnly)
                <x-alert tone="info" data-testid="othersSaved">{{ SessionWords::OTHERS_SAVED }}</x-alert>
            @endif
            @if ($sessionId !== null)
                <input type="hidden" name="{{ ShowProgramText::FROM_EVENT }}" value="{{ $sessionId }}">
            @endif
            <input type="hidden" name="{{ ChangeProgramText::DRAWN }}[description]" value="{{ $program->description }}">
            <x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$program->description" hint="Say here what to bring and what to wear, and the materials." rows="8" data-mh-document-editor data-mh-document-files="[]" />
            @include('admin.programs.pictureFields', ['program' => $program, 'form' => $form])
        </x-modal-page>
    @endif
</x-layouts.portal>
