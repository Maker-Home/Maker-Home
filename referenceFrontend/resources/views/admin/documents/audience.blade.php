{{--
    Change, the form that sets who can read a document
    (App\Http\Controllers\Admin\Documents\ShowChangeDocumentAudience, CNT-1, CNT-7): $document as it
    stands, and $input the audience it starts from (DocumentInput), with the plans, roles and
    certifications to choose from ($choices, admin.documents.audienceFields). It asks nothing else, and
    saving writes no version. A form's own page (<x-modal-page>), which the document's page opens in a
    modal; its save redraws the document's cards. It carries $etag, the version tag of the document it was
    drawn with (App\Support\Admin\RecordTags), so a save after someone else changed the document is
    refused in the server's words, with the choice put back and the tag of the document as it now stands.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentForm')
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
                  :refusal="$faults->refusalFor($form)" :etag="$etag">
        <x-slot:line>Of {{ $document->title }}. The text and its versions stay as they are.</x-slot:line>
        @include('admin.documents.audienceFields', ['form' => $form, 'input' => $input, 'choices' => $choices, 'carriedByCourse' => ($document->courses ?? []) !== []])
    </x-modal-page>
</x-layouts.admin>
