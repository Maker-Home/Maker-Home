{{--
    The form that adds a file to a document (App\Http\Controllers\Admin\Documents\ShowAddDocumentFile, CNT-3, CNT-4):
    the file, and the name it is put at, the file's own name where none is given. $document's files are
    listed by name, since a file added at a name the document already has replaces that file; so it carries
    $etag, the version tag of the document it was drawn with (App\Support\Admin\RecordTags). A form's own
    page (<x-modal-page>), sent as multipart form data, which the document's page opens in a modal.
--}}
@use('App\Http\Controllers\Admin\Documents\AddDocumentFile')
@php
    $form = AddDocumentFile::FORM;
    $fileFault = $faults->fieldFor($form, AddDocumentFile::FILE_FIELD);
@endphp
<x-layouts.admin title="Add a file" width="reading">
    <x-modal-page title="Add a file" id="pageFileForm" testid="pageFileForm" save="Add file" files
                  :back="route('admin.documents.show', ['documentId' => $document->id])" :action="route('admin.documents.files.store', ['documentId' => $document->id])"
                  :refusal="$faults->refusalFor($form)" :etag="$etag">
        <x-slot:line>To {{ $document->title }}. Adding a file saves the document as version {{ $document->version + 1 }}.</x-slot:line>
        <div class="mb-3">
            <label class="form-label required" for="pageFile-file">File</label>
            <input type="file" @class(['form-control', 'is-invalid' => $fileFault !== null]) id="pageFile-file" name="{{ AddDocumentFile::FILE_FIELD }}" required
                   aria-describedby="pageFile-file-hint{{ $fileFault !== null ? ' pageFile-file-error' : '' }}">
            <div class="form-hint" id="pageFile-file-hint">A picture (PNG, JPEG, GIF or WebP), a PDF, plain text or a CSV file. Its type is read from the file itself.</div>
            @if ($fileFault !== null)
                <div class="invalid-feedback" id="pageFile-file-error">{{ $fileFault }}</div>
            @endif
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => AddDocumentFile::NAME_FIELD, 'name' => AddDocumentFile::NAME_FIELD, 'label' => 'Name', 'autocomplete' => 'off',
            'hint' => 'Letters, digits, dots, hyphens and underscores, such as rules.pdf. Left empty, the file keeps its own name. A name the document already has replaces that file, and the body still shows it.'])
        @if (($document->files ?? []) !== [])
            <div class="mb-3" data-testid="existingFiles">
                <div class="form-label">Files the document has now</div>
                <ul class="list-unstyled mb-0">
                    @foreach ($document->files ?? [] as $file)
                        <li>{{ $file->name }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </x-modal-page>
</x-layouts.admin>
