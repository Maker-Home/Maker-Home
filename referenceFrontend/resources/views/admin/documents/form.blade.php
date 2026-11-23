{{--
    The document's form (App\Http\Controllers\Admin\Documents\DocumentForm, CNT-1, CNT-7, AGR-1): $document
    is the document edited, as it stands, or null for a new one; $input what the form holds (DocumentInput);
    $certification the certification a new document is made for from its page (createCertificationDocument),
    or null. A certification's new document is called New document, starts for the holders of that
    certification, is sent to the certification's own route, goes back to its page, and asks nothing of the
    menu, since the server makes it not in the menu.

    The form that writes a text ($page: every form but a link's Edit) is a page of its own at the full
    width, never opened in a modal, the text and its title in the wide column and who can read it and
    where it is shown beside them, one under the other on a narrow screen. The text is one text area,
    labelled Text, that holds the Markdown, starting on the line after its tag, since a browser drops a line
    end that follows the tag. public/assets/documentEditor.js draws the rich text editor in its place, with
    the editor's own switch to the Markdown and back, offering the document's own files to insert
    ($editorFiles, each a picture drawn from its address on the frontend), and writes the Markdown back into
    the text area as the form is sent, only where it was changed, so an untouched text is sent as loaded; public/assets/documentEditor.css styles the editor alone. With script
    off the text area shows and is sent. Under it, one line says that Preview shows the document as members
    will read it, and, for a document whose current version was written in an older format ($olderFormat),
    one more says that it is now read as Markdown. Then the document's files, each with the mark that puts
    it in the text, and Preview, which sends the form to be drawn again with $preview, the text as members
    will see it (<x-version-body>), above the fields.

    Who can read it (admin.documents.audienceFields, with $choices) is asked of every document but an
    agreement, which is read by everyone: there the group is drawn disabled, Everyone chosen, with the words
    that say so, and nothing of it is sent. Where it is shown is the menu's tick, ticked for a new document
    to start, its hidden "0" before the tick so an unticked box is sent as no; on a document edited it is
    drawn disabled, with the kit's sentence, where the person's roles do not manage the document
    ($managesIt), and nothing of it is sent.

    The form carries $idempotencyKey, so a second press creates no second document and publishes no second
    version; an edit carries $etag, the version tag of the document it was drawn with
    (App\Support\Admin\RecordTags). Where someone else changed the document since, the refusal is drawn in
    the server's words with a link that opens the document's page in a new tab, "Open the current version",
    and what was typed is put back, the text among it, with the tag it was sent with. After a later call of
    the save was refused, $othersSaved says what was saved, in the words of App\Support\Admin\SeveralCallSave,
    and the form carries a new key, since the version published took the one sent. For an agreement, a
    document that must be signed ($document->signing), the form publishes its next version: its title and its save say
    so, its line says the version takes effect immediately, and it asks whether everyone must sign again and
    by which day, no earlier than $tomorrow (admin.documents.signAgain). A document edited asks first its
    Type (AGR-1), Text or PDF, starting at the document's own ($input->bodyType) or, after a refusal, at the
    one sent: with Text, the text, its files and Preview; with PDF, the PDF file in their place, which is
    never put back after a refusal, as its hint says. Each is shown by formFits.js while its Type is chosen,
    and with script off both are drawn and the Type chosen is what is sent. Only an agreement can be a PDF:
    on any other document PDF is drawn disabled with DocumentForm::PDF_ONLY_AGREEMENT and Text is chosen. A
    document edited sends the form as multipart form data, for the file.

    A new document ($creating, not a certification's) asks first its Type, Text, PDF or Link (CNT-7): PDF
    is drawn disabled with the same words, since a new document is never an agreement, and Link asks the
    Web address in place of the text, its files and Preview, which formFits.js shows while it is chosen. A
    document that is a link ($link) keeps the short form, a form's own page (<x-modal-page>) that its page
    opens in a modal: its title, its web address, who can read it and the menu's tick, with no Type, since a
    link stays a link, no text, no files and no Preview. A text or PDF document's Edit offers no Link. The
    server's refusal of the address is drawn at the field in its words.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentForm')
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Http\Controllers\Admin\Documents\ShowDocument')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
@php
    $form = DocumentForm::FORM;
    $agreement = $document?->signing !== null;
    $link = $document?->linkAddress !== null;
    $page = ! $link;
    $creating = $document === null && $certification === null;
    $title = $document === null ? ($certification === null ? 'Create document' : 'New document') : ($agreement ? 'Publish a new version of '.$document->title : 'Edit '.$document->title);
    $save = $document === null ? 'Create document' : ($agreement ? 'Publish version '.($document->version + 1) : 'Save');
    $typed = $faults->form === $form;
    $inMenu = $typed ? old(DocumentInput::IN_MENU, $input->inMenu ? '1' : '0') === '1' : $input->inMenu;
    $chosen = $typed ? old(DocumentInput::BODY_TYPE, $input->bodyType) : $input->bodyType;
    $bodyType = match (true) {
        $link => DocumentInput::LINK,
        $agreement => $chosen === DocumentInput::PDF ? DocumentInput::PDF : DocumentInput::TEXT,
        $creating => $chosen === DocumentInput::LINK ? DocumentInput::LINK : DocumentInput::TEXT,
        default => DocumentInput::TEXT,
    };
    $pdfFault = $faults->fieldFor($form, DocumentInput::PDF) ?? $faults->fieldFor($form, DocumentInput::PDF_BASE64);
    $body = $typed ? old(DocumentInput::BODY, $input->body) : $input->body;
    $body = is_string($body) ? $body : '';
    $bodyFault = $faults->fieldFor($form, DocumentInput::BODY);
    $bodyId = $form.'-'.DocumentInput::BODY;
    $address = static fn (string $fileId): string => $document === null ? '' : route('admin.documents.file', ['documentId' => $document->id, 'fileId' => $fileId]);
    $width = $page ? 'full' : 'reading';
@endphp
<x-layouts.admin :title="$title" :width="$width">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        @if ($page)
            <link rel="stylesheet" href="/assets/vendor/stacks-editor/styles.css?v={{ (int) filemtime(public_path('assets/vendor/stacks-editor/styles.css')) }}">
            <link rel="stylesheet" href="/assets/documentEditor.css?v={{ (int) filemtime(public_path('assets/documentEditor.css')) }}">
            <script src="/assets/vendor/stacks-editor/app.bundle.js?v={{ (int) filemtime(public_path('assets/vendor/stacks-editor/app.bundle.js')) }}" defer></script>
            <script src="/assets/documentEditor.js?v={{ (int) filemtime(public_path('assets/documentEditor.js')) }}" defer></script>
        @endif
    </x-slot:scripts>
    <x-modal-page :title="$title" id="pageForm" testid="pageForm" :save="$save" :method="$document === null ? 'post' : 'patch'" :width="$width"
                  :back="$document !== null ? route('admin.documents.show', ['documentId' => $document->id]) : ($certification !== null ? route('admin.certifications.show', ['certificationId' => $certification->id]) : route('admin.documents.index'))"
                  :action="$document !== null ? route('admin.documents.change', ['documentId' => $document->id]) : ($certification !== null ? route('admin.certifications.documents.store', ['certificationId' => $certification->id]) : route('admin.documents.store'))"
                  :refusal="$faults->refusalFor($form)" :etag="$etag" :files="$document !== null">
        <x-slot:line>{{ $document === null ? ($certification !== null ? 'For '.$certification->name.'. It is kept as version 1, not in the menu, and added last to its documents. Its files are added from its page once it is created.' : 'It is kept as version 1. A text\'s files are added from its page once it is created.') : ($agreement ? 'It takes effect immediately, and people sign it from then on.' : 'A change of its title or its '.($link ? 'web address' : 'text').' is kept as version '.($document->version + 1).'. Every earlier version is kept.') }}</x-slot:line>
        <div data-testid="documentFormFields">
            @if ($othersSaved)
                <div class="alert alert-info" role="status" data-testid="othersSaved">{{ $othersSaved }}</div>
            @endif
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
            <div @class(['row g-4' => $page])>
                <div @class(['col-xl-8' => $page]) data-testid="documentWriting">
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
                    @if ($page)
                        <div data-mh-shown-when="{{ DocumentInput::BODY_TYPE }}:{{ DocumentInput::TEXT }}" data-testid="documentText">
                            @if ($olderFormat)
                                <div class="alert alert-info" role="status" data-testid="olderFormat">{{ DocumentForm::OLDER_FORMAT }}</div>
                            @endif
                            <div class="mb-3">
                                <label class="form-label" id="{{ $bodyId }}-label" for="{{ $bodyId }}">Text</label>
                                <textarea @class(['form-control', 'is-invalid' => $bodyFault !== null]) id="{{ $bodyId }}" name="{{ DocumentInput::BODY }}" rows="20" data-mh-document-editor data-mh-document-files="{{ json_encode($editorFiles, JSON_THROW_ON_ERROR) }}"
                                          aria-describedby="{{ $bodyId }}-hint{{ $bodyFault !== null ? ' '.$bodyId.'-error' : '' }}" @if ($bodyFault !== null) aria-invalid="true" @endif data-testid="documentBody">
{{ $body }}</textarea>
                                <div class="form-hint" id="{{ $bodyId }}-hint" data-testid="previewTells">Written in Markdown. Preview shows the document as members will read it.</div>
                                @if ($bodyFault !== null)
                                    <div class="invalid-feedback d-block" id="{{ $bodyId }}-error">{{ $bodyFault }}</div>
                                @endif
                            </div>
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
                            <div class="mb-3">
                                <button type="submit" class="btn btn-outline-secondary" name="{{ DocumentInput::PREVIEW }}" value="1" data-testid="preview">Preview</button>
                            </div>
                        </div>
                    @endif
                </div>
                <div @class(['col-xl-4' => $page]) data-testid="documentShown">
                    @if ($agreement)
                        <fieldset class="mb-3" disabled data-testid="audienceGroup">
                            <legend class="form-label">Who can read it</legend>
                            <div class="form-hint mb-2" data-testid="audienceReadByEveryone">{{ ShowDocument::READ_BY_EVERYONE }}</div>
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="{{ DocumentInput::AUDIENCE }}" value="{{ DocumentWords::EVERYONE }}" checked>
                                <span class="form-check-label">{{ DocumentWords::AUDIENCES[DocumentWords::EVERYONE] }}</span>
                            </label>
                        </fieldset>
                    @else
                        <div data-testid="audienceGroup">
                            @include('admin.documents.audienceFields', ['form' => $form, 'input' => $input, 'choices' => $choices, 'carriedByCourse' => ($document?->courses ?? []) !== []])
                        </div>
                    @endif
                    @if ($certification === null)
                        <fieldset class="mb-3" @disabled(! $managesIt) data-testid="menuGroup">
                            <legend class="form-label">Where it is shown</legend>
                            @if (! $managesIt)
                                <div class="form-hint mb-2" data-testid="menuNoPermission">{{ NoPermission::WORDS }}</div>
                            @endif
                            <input type="hidden" name="{{ DocumentInput::IN_MENU }}" value="0">
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="{{ DocumentInput::IN_MENU }}" value="1" @checked($inMenu) aria-describedby="documentInMenuHint" data-testid="documentInMenu">
                                <span class="form-check-label">Show it in the menu</span>
                            </label>
                            <div class="form-hint" id="documentInMenuHint">Members find it on Documents in their menu. Left off, it is still read at its own address.</div>
                        </fieldset>
                    @endif
                    @if ($agreement)
                        @include('admin.documents.signAgain', ['form' => $form, 'tomorrow' => $tomorrow])
                    @endif
                </div>
            </div>
        </div>
    </x-modal-page>
</x-layouts.admin>
