{{--
    The text of a document as a form writes it (CNT-1, CNT-7), the one view every page that writes a
    document's text draws it with: New document and a certification's New document (show.blade.php with no
    document), Publish version of an agreement (publish.blade.php) and a document's page (show.blade.php).
    $form is the form's name, as its refusal names it; $input what the form holds (DocumentInput);
    $preview the text as members will read it after Preview was pressed, or null; $files the document's
    files by id and $address the address of each, for that preview; $editorFiles the files the editor offers
    to insert; $olderFormat whether the text was written in an older format. On a document's page
    ($filesFrom, the part of its Files card) the editor reads the list of files from that part, which a file
    added or removed redraws while the form stays as typed. There $previewPart names a part that holds
    Preview's card, and Preview names it alone (data-mh-target on the button), so a press of Preview redraws
    the card and leaves the form, its tag and the head as they are.

    Preview's card stands over the editor where Preview was pressed. Then the note of a text in an older
    format, and the text: one text area, labelled Text, that holds the Markdown, starting on the line after
    its tag, since a browser drops a line end that follows the tag. public/assets/documentEditor.js draws
    the rich text editor in its place (the page loads it, admin.documents.editorAssets), and writes the
    Markdown back into the text area as it changes. With script off the text area shows and is sent. Under
    it, one line says that Preview shows the document as members will read it, and Preview, a button of the
    form named preview, which sends the form to be drawn again with what was typed. Preview only shows and
    writes nothing (`shows-only`), so in place it goes without the form's idempotency key and leaves the
    form free for Save.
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
