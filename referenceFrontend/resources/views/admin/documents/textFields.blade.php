{{--
    The text of a document as a form writes it: one text area that holds the Markdown, the rich text editor
    drawn in its place with script on, and Preview, which shows the text as members will read it and writes
    nothing (CNT-1, CNT-7). $form is the form's name, as its refusal names it; $input what the form holds;
    $preview the text as members will read it after Preview was pressed, or null; $files the document's files by
    id and $address the address of each, for that preview; $editorFiles the files the editor offers to insert;
    $olderFormat whether the text was written in an older format, which a note says; $filesFrom, on a document's
    page, the part of its Files card the editor reads the list of files from, so a file added or removed leaves
    the form as typed; $previewPart the part that holds Preview's card, which Preview alone redraws, leaving the
    form, its tag and the head as they are. The text starts on the line after its tag, since a browser drops a
    line end that follows the tag; with script off the text area shows and is sent; and Preview goes without the
    form's idempotency key, leaving the form free for Save.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentForm')
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@php
    $typedBody = $faults->form === $form ? old(DocumentInput::BODY, $input->body) : $input->body;
    $typedBody = is_string($typedBody) ? $typedBody : '';
    $bodyFault = $faults->fieldFor($form, DocumentInput::BODY);
    $bodyId = $form.'-'.DocumentInput::BODY;
@endphp
@if (($previewPart ?? null) !== null)
    <div id="{{ $previewPart }}" data-mh-part>
@endif
@if ($preview !== null)
    <section class="card mb-3" aria-labelledby="pagePreviewTitle" data-testid="pagePreview">
        <div class="card-header"><h3 class="card-title" id="pagePreviewTitle">Preview: {{ $previewTitle ?? $input->title }}</h3></div>
        <div class="card-body">
            <x-feature::documents.version-body :body="$preview" :files="$files" :address="$address" empty="The document has no text, only its title and its files." />
        </div>
    </section>
@endif
@if (($previewPart ?? null) !== null)
    </div>
@endif
@if ($olderFormat)
    <x-alert tone="info" data-testid="olderFormat">{{ DocumentForm::OLDER_FORMAT }}</x-alert>
@endif
<div class="mb-3">
    <label class="form-label" id="{{ $bodyId }}-label" for="{{ $bodyId }}">Text</label>
    <textarea @class(['form-control', 'is-invalid' => $bodyFault !== null]) id="{{ $bodyId }}" name="{{ DocumentInput::BODY }}" rows="20" data-mh-document-editor data-mh-document-files="{{ json_encode($editorFiles, JSON_THROW_ON_ERROR) }}" @if (($filesFrom ?? null) !== null) data-mh-document-files-from="{{ $filesFrom }}" @endif
              aria-describedby="{{ $bodyId }}-hint{{ $bodyFault !== null ? ' '.$bodyId.'-error' : '' }}" @if ($bodyFault !== null) aria-invalid="true" @endif data-testid="documentBody">
{{ $typedBody }}</textarea>
    <div class="form-hint" id="{{ $bodyId }}-hint" data-testid="previewTells">Written in Markdown. Preview shows the document as members will read it.</div>
    @if ($bodyFault !== null)
        <div class="invalid-feedback d-block" id="{{ $bodyId }}-error">{{ $bodyFault }}</div>
    @endif
</div>
<div class="mb-3">
    <x-button :name="DocumentInput::PREVIEW" value="1" testid="preview" :target="$previewPart ?? null" shows-only>Preview</x-button>
</div>
