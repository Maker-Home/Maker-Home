{{--
    The text form (App\Http\Controllers\Admin\Documents\DocumentForm, CNT-1, CNT-7): $document is the
    document edited, as it stands, or null for a new one; $input what the form holds (DocumentInput);
    $certification the certification a new document is made for from its page (createCertificationDocument),
    or null. A certification's new document is called New document, starts for the holders of that
    certification, is sent to the certification's own route, goes back to its page, and asks nothing of
    the menu, since the server makes it not in the menu. It
    asks the title and the body, with the marks it may use listed under it. A new document also asks who can
    read it (admin.documents.audienceFields, with $choices) and whether it is shown in the menu, ticked to
    start, its hidden "0" before the tick so an unticked box is sent as no. A document edited asks nothing
    else, and lists its files, each with the mark that puts it in the text. Preview sends the form to be
    drawn again with $preview, the text as members will see it (<x-version-body>), above the fields.
    The form carries $idempotencyKey, so a second press creates no second document and publishes no second
    version; an edit carries $etag, the version tag of the document it was drawn with
    (App\Support\Admin\RecordTags). Where someone else changed the document since, the refusal is drawn in
    the server's words with a link that opens the document's page in a new tab, "Open the current version",
    and what was typed is put back, with the tag of the document as it now stands. For an agreement, a document that must be signed ($document->signing), the form
    publishes its next version: its title and its save say so, its line says the version takes effect
    immediately, and under Preview it asks whether everyone must sign again and by which day, no earlier
    than $tomorrow (admin.documents.signAgain). Where the version it stands at was kept as plain text
    ($fromPlain), the hint under the body says the new one is drawn with formatting. A document edited asks
    first its Type (AGR-1), Text or PDF, starting at the document's own ($input->bodyType) or, after a
    refusal, at the one sent: with Text, the body, its marks, its files and Preview; with PDF, the PDF file
    in their place, which is never put back after a refusal, as its hint says. Each is shown by
    formFits.js while its Type is chosen, and with script off both are drawn and the Type chosen is what is
    sent. Only an agreement can be a PDF: on any other document PDF is drawn disabled with
    DocumentForm::PDF_ONLY_AGREEMENT and Text is chosen. A form's own page (<x-modal-page>), which the list
    or the document's page opens in a modal; a document edited sends it as multipart form data, for the file.

    A new document ($creating, not a certification's) asks first its Type, Text, PDF or Link (CNT-7): PDF
    is drawn disabled with the same words, since a new document is never an agreement, and Link asks the
    Web address in place of the body, its marks and Preview, which formFits.js shows while it is chosen. A
    document that is a link ($link) is edited as a title and a web address alone, with no Type, since a link
    stays a link: no body, no files and no Preview. A text or PDF document's Edit offers no Link. The
    server's refusal of the address is drawn at the field in its words.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentForm')
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = DocumentForm::FORM;
    $agreement = $document?->signing !== null;
    $link = $document?->linkAddress !== null;
    $creating = $document === null && $certification === null;
    $title = $document === null ? ($certification === null ? 'Create document' : 'New document') : ($agreement ? 'Publish a new version of '.$document->title : 'Edit '.$document->title);
    $fromPlain = $agreement && $document->bodyFormat === \App\ApiClient\DocumentBodyFormat::Plain;
    $save = $document === null ? 'Create document' : ($agreement ? 'Publish version '.($document->version + 1) : 'Save');
    $inMenu = $faults->form === $form ? old(DocumentInput::IN_MENU, $input->inMenu ? '1' : '0') === '1' : $input->inMenu;
    $chosen = $faults->form === $form ? old(DocumentInput::BODY_TYPE, $input->bodyType) : $input->bodyType;
    $bodyType = match (true) {
        $link => DocumentInput::LINK,
        $agreement => $chosen === DocumentInput::PDF ? DocumentInput::PDF : DocumentInput::TEXT,
        $creating => $chosen === DocumentInput::LINK ? DocumentInput::LINK : DocumentInput::TEXT,
        default => DocumentInput::TEXT,
    };
    $pdfFault = $faults->fieldFor($form, DocumentInput::PDF) ?? $faults->fieldFor($form, DocumentInput::PDF_BASE64);
    $address = static fn (string $fileId): string => $document === null ? '' : route('admin.documents.file', ['documentId' => $document->id, 'fileId' => $fileId]);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="pageForm" testid="pageForm" :save="$save" :method="$document === null ? 'post' : 'patch'"
                  :back="$document !== null ? route('admin.documents.show', ['documentId' => $document->id]) : ($certification !== null ? route('admin.certifications.show', ['certificationId' => $certification->id]) : route('admin.documents.index'))"
                  :action="$document !== null ? route('admin.documents.change', ['documentId' => $document->id]) : ($certification !== null ? route('admin.certifications.documents.store', ['certificationId' => $certification->id]) : route('admin.documents.store'))"
                  :refusal="$faults->refusalFor($form)" :etag="$etag" :files="$document !== null">
        <x-slot:line>{{ $document === null ? ($certification !== null ? 'For '.$certification->name.'. It is kept as version 1, not in the menu, and added last to its documents. Its files are added from its page once it is created.' : 'It is kept as version 1. A text\'s files are added from its page once it is created.') : ($agreement ? 'It takes effect immediately, and people sign it from then on.' : 'Saving keeps the document as version '.($document->version + 1).'. Every earlier version is kept.') }}</x-slot:line>
        @if ($document !== null && in_array($faults->refusalFor($form)?->knownCode(), [\App\ApiClient\RefusalCode::ChangedSinceRead, \App\ApiClient\RefusalCode::IfMatchNeeded], true))
            <p class="mb-3"><a href="{{ route('admin.documents.show', ['documentId' => $document->id]) }}" target="_blank" rel="noopener" data-testid="openCurrentVersion">Open the current version</a></p>
        @endif
        @if ($preview !== null)
            <section class="card mb-3" aria-labelledby="pagePreviewTitle" data-testid="pagePreview">
                <div class="card-header"><h2 class="card-title" id="pagePreviewTitle">Preview: {{ $input->title }}</h2></div>
                <div class="card-body">
                    <x-version-body :body="$preview" :files="$files" :address="$address" empty="The document has no text, only its title and its files." />
                </div>
            </section>
        @endif
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        @if (($document !== null && ! $link) || $creating)
            <fieldset class="mb-3" data-testid="bodyType">
                <legend class="form-label">Type</legend>
                <label class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="{{ DocumentInput::BODY_TYPE }}" value="{{ DocumentInput::TEXT }}" @checked($bodyType === DocumentInput::TEXT) data-testid="bodyTypeText">
                    <span class="form-check-label">Text</span>
                </label>
                <label class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="{{ DocumentInput::BODY_TYPE }}" value="{{ DocumentInput::PDF }}" @checked($bodyType === DocumentInput::PDF) @disabled(! $agreement)
                           @if (! $agreement) aria-describedby="{{ $form }}-bodyType-hint" @endif data-testid="bodyTypePdf">
                    <span class="form-check-label">PDF</span>
                </label>
                @if ($creating)
                    <label class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="{{ DocumentInput::BODY_TYPE }}" value="{{ DocumentInput::LINK }}" @checked($bodyType === DocumentInput::LINK) data-testid="bodyTypeLink">
                        <span class="form-check-label">Link</span>
                    </label>
                @endif
                @if (! $agreement)
                    <div class="form-hint" id="{{ $form }}-bodyType-hint">{{ DocumentForm::PDF_ONLY_AGREEMENT }}</div>
                @endif
            </fieldset>
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => DocumentInput::TITLE, 'name' => DocumentInput::TITLE, 'label' => 'Title', 'required' => true, 'autocomplete' => 'off', 'value' => $input->title])
        @if ($link || $creating)
            <div @if ($creating) data-mh-shown-when="{{ DocumentInput::BODY_TYPE }}:{{ DocumentInput::LINK }}" @endif data-testid="linkAddressField">
                @include('admin.shared.field', ['form' => $form, 'field' => DocumentInput::LINK_ADDRESS, 'name' => DocumentInput::LINK_ADDRESS, 'label' => 'Web address', 'required' => $link, 'autocomplete' => 'off', 'maxlength' => 2000,
                    'value' => $input->linkAddress, 'testid' => 'linkAddress', 'hint' => 'It starts with http:// or https://, and opens in a new tab.'])
            </div>
        @endif
        @if (! $link)
        @if ($agreement)
            <div class="mb-3" data-mh-shown-when="{{ DocumentInput::BODY_TYPE }}:{{ DocumentInput::PDF }}">
                <label class="form-label required" for="{{ $form }}-pdf">PDF file</label>
                <input type="file" @class(['form-control', 'is-invalid' => $pdfFault !== null]) id="{{ $form }}-pdf" name="{{ DocumentInput::PDF }}" accept="application/pdf" data-testid="pdfFile"
                       aria-describedby="{{ $form }}-pdf-hint{{ $pdfFault !== null ? ' '.$form.'-pdf-error' : '' }}" @if ($pdfFault !== null) aria-invalid="true" @endif>
                <div class="form-hint" id="{{ $form }}-pdf-hint">A PDF, up to 5 MB. If the form comes back, choose the file again.</div>
                @if ($pdfFault !== null)
                    <div class="invalid-feedback" id="{{ $form }}-pdf-error">{{ $pdfFault }}</div>
                @endif
            </div>
        @endif
        <div data-mh-shown-when="{{ DocumentInput::BODY_TYPE }}:{{ DocumentInput::TEXT }}">
            @include('admin.shared.field', ['form' => $form, 'field' => DocumentInput::BODY, 'name' => DocumentInput::BODY, 'label' => 'Body', 'type' => 'textarea', 'rows' => 14, 'value' => $input->body,
                'hint' => 'Plain text with the marks below. Everything else shows exactly as typed, a tag or a script included. It may be empty.'.($fromPlain ? ' '.DocumentForm::FROM_PLAIN : '')])
            <ul class="form-hint mb-3" aria-label="Marks the body may use" data-testid="pageMarks">
                <li><code># Heading</code>, <code>## Heading</code> or <code>### Heading</code> at the start of a line: a heading.</li>
                <li><code>- Item</code> at the start of a line: an item of a list.</li>
                <li><code>*text*</code>: emphasis.</li>
                <li><code>[text](https://example.org)</code>: a link. Only http, https and mailto addresses make a link.</li>
                <li><code>[text](file:id)</code>: a link that saves a file of the document, and <code>![text](file:id)</code>: a picture of the document.</li>
            </ul>
            @if ($document !== null && ($document->files ?? []) !== [])
                <div class="mb-3" data-testid="formFiles">
                    <div class="form-label">Its files, with the mark for each</div>
                    <ul class="list-unstyled mb-0">
                        @foreach ($document->files ?? [] as $file)
                            <li>{{ $file->name }}: <code>{{ DocumentWords::mark($file->id, $file->name, $file->type) }}</code></li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
        @endif
        @if ($document === null)
            @include('admin.documents.audienceFields', ['form' => $form, 'input' => $input, 'choices' => $choices])
        @endif
        @if ($document === null && $certification === null)
            <div class="mb-3">
                <input type="hidden" name="{{ DocumentInput::IN_MENU }}" value="0">
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="{{ DocumentInput::IN_MENU }}" value="1" @checked($inMenu) aria-describedby="documentInMenuHint" data-testid="documentInMenu">
                    <span class="form-check-label">Show it in the menu</span>
                </label>
                <div class="form-hint" id="documentInMenuHint">Members find it on Documents in their menu. Left off, it is still read at its own address.</div>
            </div>
        @endif
        @if (! $link)
        <div class="mb-3" data-mh-shown-when="{{ DocumentInput::BODY_TYPE }}:{{ DocumentInput::TEXT }}">
            <button type="submit" class="btn btn-outline-secondary" name="{{ DocumentInput::PREVIEW }}" value="1" data-testid="preview">Preview</button>
        </div>
        @endif
        @if ($agreement)
            @include('admin.documents.signAgain', ['form' => $form, 'tomorrow' => $tomorrow])
        @endif
    </x-modal-page>
</x-layouts.admin>
