{{--
    Require signing and Change signing, the one form that makes a document one that must be signed or
    changes its terms (App\Http\Controllers\Admin\Documents\ShowDocumentSigning, CNT-7, AGR-1, AGR-3,
    MEM-4): $document as it stands. It asks whether the document holds a membership until it is signed,
    one tick, which starts as the document says now and unticked for one not signed, and whether
    signatures expire (admin.documents.expires), which starts as it says now and with "no" chosen for one
    not signed. What was chosen comes back after a refusal, which is drawn in the API's words. It carries
    the version it was drawn from. A form's own page (<x-modal-page>), which the Signing card opens in a
    modal; its save redraws the page's cards.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@use('App\Http\Controllers\Admin\Documents\SetDocumentSigning')
@php
    $form = SetDocumentSigning::FORM;
    $title = $document->signing === null ? 'Require signing' : 'Change signing';
    $holds = $faults->form === $form ? old(SetDocumentSigning::HOLDS) === '1' : $document->signing?->holdsMembershipsFrom !== null;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="documentSigningForm" testid="documentSigningForm" save="Save" method="put"
                  :back="route('admin.documents.show', ['documentId' => $document->id])" :action="route('admin.documents.signing.set', ['documentId' => $document->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>Of {{ $document->title }}. The text and its versions stay as they are.</x-slot:line>
        <input type="hidden" name="{{ DocumentInput::FROM_VERSION }}" value="{{ $document->version }}">
        <div class="mb-3">
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="{{ SetDocumentSigning::HOLDS }}" value="1" @checked($holds) aria-describedby="documentSigningHoldsHint" data-testid="holdsMemberships">
                <span class="form-check-label">Hold a membership until it is signed</span>
            </label>
            <div class="form-hint" id="documentSigningHoldsHint">A membership that begins tomorrow or later stays pending until its member signs this. Nobody who has already joined goes back to pending.</div>
        </div>
        @include('admin.documents.expires', ['form' => $form, 'days' => $document->signing?->signatureLifetimeDays])
    </x-modal-page>
</x-layouts.admin>
