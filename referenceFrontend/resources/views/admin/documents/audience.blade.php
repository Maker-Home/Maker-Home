{{--
    Change, the form that sets who can read a document
    (App\Http\Controllers\Admin\Documents\ShowChangeDocumentAudience, CNT-1, CNT-7): $document as it
    stands, and $input the audience it starts from (DocumentInput), with the plans, roles and
    certifications to choose from ($choices, admin.documents.audienceFields). It asks nothing else, and
    saving writes no version. A form's own page (<x-modal-page>), which the document's page opens in a
    modal; its save redraws the card Who can read it. It carries the audience it was drawn from, as the
    document had it, so a save after someone else changed it is not sent, and the form is drawn again from
    the document as it now stands.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentForm')
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Http\Controllers\Admin\Documents\ShowChangeDocumentAudience')
@php
    $form = DocumentForm::AUDIENCE_FORM;
@endphp
<x-layouts.admin :title="ShowChangeDocumentAudience::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowChangeDocumentAudience::TITLE" id="documentAudienceForm" testid="documentAudienceForm" save="Save" method="patch"
                  :back="route('admin.documents.show', ['documentId' => $document->id])" :action="route('admin.documents.audience.change', ['documentId' => $document->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>Of {{ $document->title }}. The text and its versions stay as they are.</x-slot:line>
        <input type="hidden" name="{{ DocumentInput::FROM_AUDIENCE }}" value="{{ DocumentWords::choiceOf($document->audience) }}">
        <input type="hidden" name="{{ DocumentInput::FROM_RECORD }}" value="{{ $document->audience?->recordId ?? '' }}">
        @include('admin.documents.audienceFields', ['form' => $form, 'input' => $input, 'choices' => $choices])
    </x-modal-page>
</x-layouts.admin>
