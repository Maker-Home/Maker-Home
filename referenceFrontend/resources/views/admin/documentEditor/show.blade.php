{{--
    The editor's page (App\Http\Controllers\Admin\DocumentEditor\ShowDocumentEditor, SaveDocumentEditor):
    a form with one text area, labelled Text, holding $text, and Save. public/assets/documentEditor.js
    draws the committed editor in the text area's place, offering the document's files in $files, and
    writes its Markdown back into the text area as the form is sent; its stylesheet,
    public/assets/documentEditor.css, styles the editor alone. With script off the text area shows and
    Save sends it. The text starts on the line after the text area's tag, and the text drawn back on the
    line after its <pre>, since a browser drops a line end that follows either tag, so a text that begins
    with one keeps it. Once the form was sent, $posted is the text received, drawn back under the form as
    plain text.
--}}
@use('App\Http\Controllers\Admin\DocumentEditor\ShowDocumentEditor')
<x-layouts.admin :title="ShowDocumentEditor::TITLE" width="reading">
    <x-slot:scripts>
        <link rel="stylesheet" href="/assets/vendor/stacks-editor/styles.css?v={{ (int) filemtime(public_path('assets/vendor/stacks-editor/styles.css')) }}">
        <link rel="stylesheet" href="/assets/documentEditor.css?v={{ (int) filemtime(public_path('assets/documentEditor.css')) }}">
        <script src="/assets/vendor/stacks-editor/app.bundle.js?v={{ (int) filemtime(public_path('assets/vendor/stacks-editor/app.bundle.js')) }}" defer></script>
        <script src="/assets/documentEditor.js?v={{ (int) filemtime(public_path('assets/documentEditor.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ShowDocumentEditor::TITLE" />
    <div class="card" data-testid="documentEditorCard">
        <div class="card-body">
            <form method="post" action="{{ route('admin.documentEditor.save', [], false) }}" data-mh-page data-testid="documentEditorForm">
                @csrf
                <div class="mb-3">
                    <label class="form-label" id="documentEditorText-label" for="documentEditorText">Text</label>
                    <textarea class="form-control" id="documentEditorText" name="text" rows="14" data-mh-document-editor data-mh-document-files="{{ json_encode($files, JSON_THROW_ON_ERROR) }}" data-testid="documentEditorText">
{{ $text }}</textarea>
                </div>
                <button type="submit" class="btn btn-primary" data-testid="documentEditorSave">Save</button>
            </form>
        </div>
    </div>
    @if ($posted !== null)
        <div class="card mt-3" data-testid="documentEditorPosted">
            <div class="card-body">
                <h2 class="card-title">Text received</h2>
                <pre class="mb-0" data-testid="documentEditorPostedText">
{{ $posted }}</pre>
            </div>
        </div>
    @endif
</x-layouts.admin>
