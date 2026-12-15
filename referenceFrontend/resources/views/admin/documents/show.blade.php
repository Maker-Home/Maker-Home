{{--
    With $document null it is a new document's page (App\Http\Controllers\Admin\Documents\DocumentForm::drawNew(),
    CNT-1, CNT-7, D317): "New document" under the record head, Back alone ($steps) to the list, or for a
    certification's new document ($certification) to the certification by its name, and Create where Save
    stands, with no More and no Discard, which can be pressed from the start and is drawn disabled with
    $saveWhyOff where the person may not make the document. Its line says how the document is kept. Its form
    (#documentForm, in the part #documentDetails, sent as a page to admin.documents.store or the
    certification's admin.certifications.documents.store, with its idempotency key $idempotencyKey and no
    version tag) is one section, Details, so the head draws no links: the card Text, with Type (Text, PDF
    drawn disabled with why, or Link; not for a certification's), Title, Description, the web address while Link is
    chosen (admin.documents.linkField) and the text with its editor and Preview while Text is chosen
    (admin.documents.textFields); beside it Who can read it (admin.documents.audienceFields, starting at the
    holders of the certification for a certification's) and Where it is shown (admin.documents.menuField; not
    for a certification's, which the server makes not in the menu), and, while the Type is Text, Signing
    (admin.documents.signingFields, open where $signingOpen), set once the document is made. It draws no Files
    and no Versions, which are of a document that exists. A refusal comes back with what was typed and the head marked as holding changes.

    Otherwise, one document's page, which is its form (App\Http\Controllers\Admin\Documents\ShowDocument, CNT-1,
    CNT-3, CNT-4, CNT-7, AGR-1, D317), for a text, a link and an agreement, under its head (<x-record-head>,
    the part #documentHead), which stays in view: the way back and stepping ($steps), the title with "Deleted"
    beside it where it is, Save, which sends the form, with Discard and "Unsaved changes", drawn disabled with
    $saveWhyOff where no field is open to the person or the document is deleted, and More, which holds Delete
    behind a box that asks first (yours.mayRetire), carrying the document's version tag, with its refusal over
    the sections, drawn as a notice, since it stands in no part a press redraws. The head links to Details, Files and Versions, and to Details and Versions on a link. It is
    marked to renew (`renews`): a press on a file leaves the form as typed and the head's script takes the
    document's new tag into it where that is sound (public/assets/recordHead.js).

    The part #documentDetails holds the form (#documentForm, PATCH to admin.documents.change, acting in place
    and redrawing ShowDocument::DETAILS), with $etag, the idempotency key $idempotencyKey a text's version is
    published under, the form's refusal with Open the current version after a save over a change made since,
    and $othersSaved; all of these stand outside its one section, Details. Its main column is the card Text
    (Link on a link): on a text, Type (Text, PDF drawn disabled with why), Title, Description
    (admin.documents.descriptionField, which changeDocument saves, drawn disabled where who can read it is) and the text in its editor
    with Preview (admin.documents.textFields, reading its files from the part #documentFiles), the card drawn
    with what Preview showed over the editor where it was pressed ($preview), in a part of its own
    (#documentPreview), which Preview alone redraws, so the form and the head stay as typed; where the text is
    not open to the person (not `publish`, a deleted document among them), Title drawn disabled and the text
    as members read it ($text); on a link, Title, Description, Web address
    and Open link to the address as saved; on an agreement, Description and its text as members read it ($text) and Publish
    version N, a link to its own page; under each, "Version N, saved …", the part #documentVersionLine, which
    holds no field. Its side: Who can read it, the choice and its lists (admin.documents.audienceFields, with
    $choices), under the warning where the one it is for is gone, an agreement's as any document's;
    Where it is shown, the menu's tick (admin.documents.menuField) with what carries it under it
    (admin.documents.carriedBy), or on a deleted document that it is listed nowhere; and on a text or an
    agreement Signing (admin.documents.signingFields). Each group is drawn disabled with the kit's sentence
    where the person may not change it ($fieldsOpen), and then is not sent.

    After the form: the section Files (admin.documents.filesCard, the part #documentFiles), or on a link that
    part drawn empty, so every press names the same parts; and the section Versions: one card of the whole
    width (#versionsList), every version of the document, the first first, $versions a page of the API's list
    (a ShownRefusal where it was refused, said in the card) and $cursor its cursor. Each row is a link to the
    version, read only, keeping the list's address, with the title it gave the document, how many files the
    document held, who made it and when, a badge PDF after the title of a version given as a PDF, and for an
    agreement the day by which everyone who signed an earlier version must sign it, where it asks that, and
    Delete (admin.documents.versionRow). On the page that holds the current version, the versions before the
    current one and the ShowDocument::NEWEST_SHOWN - 1 before it are folded under Show older versions, a
    <details> as the kit folds what would make a card long, so it opens in place with script off. Its pager
    redraws the card alone (ShowDocument::VERSIONS), and so does a version deleted, the row then gone and
    nothing said; a refusal of a delete stands in the card, above the rows.
--}}
@use('App\Support\Admin\RecordTags')
@use('App\Support\Kit\NoPermission')
@use('App\Http\Controllers\Admin\Documents\DeleteDocumentVersion')
@use('App\Http\Controllers\Admin\Documents\DocumentForm')
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Http\Controllers\Admin\Documents\RetireDocument')
@use('App\Http\Controllers\Admin\Documents\ShowDocument')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Api\ShownRefusal')
@php
    $new = $document === null;
    $address = static fn (string $fileId): string => $new ? '' : route('admin.documents.file', ['documentId' => $document->id, 'fileId' => $fileId]);
    $open = $new || $document->retiredAt === null;
    $agreement = ! $new && $document->signing !== null;
    $link = ! $new && $document->linkUrl !== null;
@endphp
<x-layouts.admin :title="$document?->title ?? 'New document'">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        @if ($new || ! $link)
            @include('admin.documents.editorAssets')
        @endif
    </x-slot:scripts>
    @if ($new)
        @php
            $form = DocumentForm::FORM;
            $chosenType = $faults->form === $form ? old(DocumentInput::BODY_TYPE, $input->bodyType) : $input->bodyType;
            $chosenType = $certification === null && $chosenType === DocumentInput::LINK ? DocumentInput::LINK : DocumentInput::TEXT;
        @endphp
        <x-record-head title="New document" :steps="$steps" :form="DocumentForm::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="documentHead" :changed="$faults->form === $form" />
        <div id="documentDetails" data-mh-part class="mh-record">
            <p class="text-secondary mh-record__line" data-testid="documentLine">{{ $certification !== null ? 'For '.$certification->name.'. It is kept as version 1, not in the menu, and added last to its documents. Its files are added from its page once it is created.' : 'It is kept as version 1. A text\'s files are added from its page once it is created.' }}</p>
            <form id="{{ DocumentForm::FORM_ID }}" class="mh-record__form" method="post" data-mh-page data-testid="documentForm"
                  action="{{ $certification !== null ? route('admin.certifications.documents.store', ['certificationId' => $certification->id]) : route('admin.documents.store') }}">
                @csrf
                <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @if ($faults->refusalFor($form) !== null)
                    <div class="mh-record__refusal" data-testid="documentRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
                @endif
                @if ($saveWhyOff !== null)
                    <div class="form-hint mb-3" data-testid="documentNoPermission">{{ $saveWhyOff }}</div>
                @endif
                <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                    <x-record-section id="documentDetailsSection" title="Details" testid="sectionDetails">
                        <x-card title="Text" id="documentTextTitle" testid="pageBody" :level="3">
                            @if ($certification === null)
                                <x-choices class="mb-3" :name="DocumentInput::BODY_TYPE" :id="$form.'-bodyType'" label="Type" :value="$chosenType" testid="bodyType"
                                           :choices="[DocumentInput::TEXT => 'Text', DocumentInput::PDF => 'PDF', DocumentInput::LINK => 'Link']"
                                           :disabled-choices="[DocumentInput::PDF]" :hint="DocumentForm::PDF_ONLY_AGREEMENT" />
                            @endif
                            <x-field :form="$form" :faults="$faults" :field="DocumentInput::TITLE" :name="DocumentInput::TITLE" label="Title" width="long" :value="$input->title" required autocomplete="off" />
                            <x-field :form="$form" :faults="$faults" :field="DocumentInput::DESCRIPTION" :name="DocumentInput::DESCRIPTION" label="Description" width="long" :value="$input->description" :hint="DocumentForm::DESCRIPTION_HINT" autocomplete="off" testid="documentDescriptionField" />
                            @if ($certification === null)
                                <x-fits :when="DocumentInput::BODY_TYPE.':'.DocumentInput::LINK" :current="$chosenType" data-testid="linkAddressField">
                                    @include('admin.documents.linkField', ['form' => $form, 'input' => $input, 'required' => false])
                                </x-fits>
                            @endif
                            <x-fits :when="$certification === null ? DocumentInput::BODY_TYPE.':'.DocumentInput::TEXT : null" :current="$chosenType" data-testid="documentText">
                                @include('admin.documents.textFields', ['form' => $form])
                            </x-fits>
                        </x-card>
                        <x-slot:side>
                            <x-card title="Who can read it" id="documentAudienceTitle" testid="documentAudience" :level="3">
                                <div data-testid="audienceGroup">
                                    @include('admin.documents.audienceFields', ['form' => $form, 'input' => $input, 'choices' => $choices, 'carriedByProgram' => false])
                                </div>
                            </x-card>
                            @if ($certification === null)
                                <x-card title="Where it is shown" id="documentMenuTitle" testid="documentMenu" :level="3">
                                    @include('admin.documents.menuField', ['form' => $form, 'input' => $input, 'managesIt' => true])
                                </x-card>
                            @endif
                            <x-fits :when="$certification === null ? DocumentInput::BODY_TYPE.':'.DocumentInput::TEXT : null" :current="$chosenType" data-testid="documentSigningNew">
                                <x-card title="Signing" id="documentSigningTitle" testid="documentSigning" :level="3">
                                    @include('admin.documents.signingFields', ['form' => $form, 'agreement' => false, 'signing' => null, 'audience' => null, 'setOpen' => $signingOpen, 'clearOpen' => false, 'open' => true, 'signingKept' => $preview !== null])
                                </x-card>
                            </x-fits>
                        </x-slot:side>
                    </x-record-section>
                </fieldset>
            </form>
        </div>
    @else
    @php
        $form = DocumentForm::FORM;
        $refusal = $faults->refusalFor($form);
        $typed = $faults->form === $form;
        $sections = $link ? ['documentDetailsSection' => 'Details', 'documentVersions' => 'Versions'] : ['documentDetailsSection' => 'Details', 'documentFilesSection' => 'Files', 'documentVersions' => 'Versions'];
    @endphp
    <x-record-head :title="$document->title" :steps="$steps" :sections="$sections" part="documentHead" :form="DocumentForm::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.documents.show', ['documentId' => $document->id, ...$fromList])" :redraw="ShowDocument::DETAILS" :changed="$typed" renews>
        <x-slot:line>
            @if (! $open)
                <x-status tone="neutral" data-testid="retired">Deleted</x-status>
            @endif
        </x-slot:line>
        <x-slot:actions>
            @if ($open)
                <x-permitted-action item :when="$document->yours->mayRetire" label="Delete" testid="retirePage">
                    <x-confirm-action item id="retirePage" testid="retirePage" label="Delete" title="Delete this document?" confirm="Delete" method="delete" page
                                      :etag="RecordTags::forForm(request(), RetireDocument::FORM, $document->etag)"
                                      :action="route('admin.documents.retire', ['documentId' => $document->id, ...$fromList])">
                        <p class="mb-0">Nobody is shown it from now on, and its files are removed. The document and every version of it are kept, and stay in the list of documents.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-record-head>
    <div class="mh-record">
        @if (! $open)
            <p class="text-secondary mh-record__line" data-testid="retiredLine">Nobody is shown it. It and its versions are kept.</p>
        @endif
        @include('admin.shared.formRefusal', ['form' => RetireDocument::FORM, 'asNotice' => true])
        <div id="{{ ShowDocument::FORM_PART }}" data-mh-part>
            <form id="{{ DocumentForm::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.documents.change', ['documentId' => $document->id, ...$fromList]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::DETAILS }}" data-testid="documentForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @if ($refusal !== null)
                    <div class="mh-record__refusal" data-testid="documentRefused"><x-refusal :refusal="$refusal" /></div>
                    <x-changed-since :refusal="$refusal" :current="route('admin.documents.show', ['documentId' => $document->id])" />
                @endif
                @if ($othersSaved)
                    <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
                @endif
                <x-record-section id="documentDetailsSection" title="Details" testid="sectionDetails">
                    <x-card :title="$link ? 'Link' : 'Text'" id="documentTextTitle" testid="pageBody" :level="3">
                        @if ($agreement)
                            <x-slot:actions>
                                @if ($open)
                                    <x-permitted-action :when="$document->yours->mayPublish" :label="'Publish version '.($document->version + 1)" testid="publishVersion" small>
                                        <x-button variant="primary" small :href="route('admin.documents.versions.create', ['documentId' => $document->id, ...$fromList])" testid="publishVersion">Publish version {{ $document->version + 1 }}</x-button>
                                    </x-permitted-action>
                                @endif
                            </x-slot:actions>
                            @include('admin.documents.descriptionField', ['form' => $form, 'input' => $input, 'editable' => $fieldsOpen['audience'], 'live' => $open])
                            <x-feature::documents.version-body :body="$text" :files="$files" :address="$address" empty="The document has no text, only its title and its files." />
                        @else
                            <fieldset class="mb-0" @disabled(! $fieldsOpen['publish']) data-testid="textGroup">
                                <legend class="visually-hidden">{{ $link ? 'Link' : 'Text' }}</legend>
                                @if (! $fieldsOpen['publish'] && $open)
                                    <div class="form-hint mb-2" data-testid="textNoPermission">{{ NoPermission::WORDS }}</div>
                                @endif
                                @unless ($link)
                                    <x-choices class="mb-3" :name="DocumentInput::BODY_TYPE" :id="$form.'-bodyType'" label="Type" :value="DocumentInput::TEXT" testid="bodyType"
                                               :choices="[DocumentInput::TEXT => 'Text', DocumentInput::PDF => 'PDF']" :disabled-choices="[DocumentInput::PDF]" :hint="DocumentForm::PDF_ONLY_AGREEMENT" />
                                @endunless
                                <x-field :form="$form" :faults="$faults" :field="DocumentInput::TITLE" :name="DocumentInput::TITLE" label="Title" width="long" :value="$input->title" required autocomplete="off" />
                                @include('admin.documents.descriptionField', ['form' => $form, 'input' => $input, 'editable' => $fieldsOpen['audience'], 'live' => $open])
                                @if ($link)
                                    <div data-testid="linkAddressField">
                                        @include('admin.documents.linkField', ['form' => $form, 'input' => $input, 'required' => true])
                                    </div>
                                @elseif ($fieldsOpen['publish'])
                                    <div data-testid="documentText">
                                        @include('admin.documents.textFields', ['form' => $form, 'filesFrom' => 'documentFiles', 'previewPart' => 'documentPreview'])
                                    </div>
                                @else
                                    <div data-testid="documentTextRead">
                                        <x-feature::documents.version-body :body="$text" :files="$files" :address="$address" empty="The document has no text, only its title and its files." />
                                    </div>
                                @endif
                            </fieldset>
                            @if ($link)
                                <x-open-link :address="$document->linkUrl" />
                            @endif
                        @endif
                        <div id="documentVersionLine" data-mh-part class="text-secondary small mt-3" data-testid="version">Version {{ $document->version }}, saved <x-moment :at="$document->changedAt" /></div>
                    </x-card>
                    <x-slot:side>
                        <x-card title="Who can read it" id="documentAudienceTitle" testid="documentAudience" :level="3">
                            @if ($document->audienceInUse === false)
                                <x-status tone="warning" data-testid="shownToNobody">Shown to nobody</x-status>
                                <div class="text-secondary small mb-3">The plan, role or certification it is for is gone. Choose who can read it.</div>
                            @endif
                            <fieldset class="mb-0" @disabled(! $fieldsOpen['audience']) data-testid="audienceGroup">
                                <legend class="visually-hidden">Who can read it</legend>
                                @if (! $fieldsOpen['audience'] && $open)
                                    <div class="form-hint mb-2" data-testid="audienceNoPermission">{{ NoPermission::WORDS }}</div>
                                @endif
                                @include('admin.documents.audienceFields', ['form' => $form, 'input' => $input, 'choices' => $choices, 'carriedByProgram' => ($document->programs ?? []) !== []])
                            </fieldset>
                        </x-card>
                        <x-card title="Where it is shown" id="documentMenuTitle" testid="documentMenu" :level="3">
                            @if (! $open)
                                <p class="mb-0" data-testid="inMenu">A deleted document is listed nowhere.</p>
                            @else
                                @include('admin.documents.menuField', ['form' => $form, 'input' => $input, 'managesIt' => $fieldsOpen['menu']])
                                <div class="mt-3">@include('admin.documents.carriedBy')</div>
                            @endif
                        </x-card>
                        @unless ($link)
                            <x-card title="Signing" id="documentSigningTitle" testid="documentSigning" :level="3">
                                @include('admin.documents.signingFields', ['form' => $form, 'agreement' => $agreement, 'signing' => $document->signing, 'audience' => $document->audience, 'setOpen' => $fieldsOpen['set'], 'clearOpen' => $fieldsOpen['clear'], 'open' => $open])
                            </x-card>
                        @endunless
                    </x-slot:side>
                </x-record-section>
            </form>
        </div>
        @unless ($link)
            <x-record-section id="documentFilesSection" title="Files" testid="sectionFiles">
                @include('admin.documents.filesCard')
            </x-record-section>
        @else
            <div id="documentFiles" data-mh-part></div>
        @endunless
        <x-record-section id="documentVersions" title="Versions" testid="sectionVersions">
            <x-card title="Versions" id="versionsTitle" part="versionsList" flush :level="3" testid="pageVersions">
                <div class="card-body pb-0">
                    <p class="text-secondary" data-testid="versionsLine">Every change to the text or the files is a version, with who made it. The document stands at version {{ $document->version }}.</p>
                </div>
                @if ($faults->refusalFor(DeleteDocumentVersion::FORM) !== null)
                    <div class="card-body pb-0">@include('admin.shared.formRefusal', ['form' => DeleteDocumentVersion::FORM])</div>
                @endif
                @if ($versions instanceof ShownRefusal)
                    <div class="card-body"><x-refusal :refusal="$versions" /></div>
                @elseif ($versions->items === [])
                    <x-empty testid="noVersions">No version on this page of the list.</x-empty>
                @else
                    @php
                        [$older, $newest] = ShowDocument::folded($versions->items, $document->version);
                        $headings = $agreement ? ['Version', 'Title', 'Files', 'Made by', 'Saved', 'Sign again by', 'Actions'] : ['Version', 'Title', 'Files', 'Made by', 'Saved', 'Actions'];
                    @endphp
                    @if ($older !== [])
                        <details class="card-body py-2" data-testid="olderVersions">
                            <summary class="link-primary">Show older versions ({{ count($older) }})</summary>
                            <x-table label="Older versions" :headings="$headings" actions>
                                @foreach ($older as $version)
                                    @include('admin.documents.versionRow')
                                @endforeach
                            </x-table>
                        </details>
                    @endif
                    <x-table label="Versions" :headings="$headings" actions>
                        @foreach ($newest as $version)
                            @include('admin.documents.versionRow')
                        @endforeach
                    </x-table>
                @endif
                @if (! $versions instanceof ShownRefusal)
                    <x-pager :list="$versions" :target="ShowDocument::VERSIONS" footer :first="$cursor !== null ? route('admin.documents.show', ['documentId' => $document->id, ...$fromList]) : null" :previous="$versions->previousCursor !== null ? route('admin.documents.show', ['documentId' => $document->id, ...$fromList, ShowDocument::CURSOR => $versions->previousCursor]) : null" :next="$versions->nextCursor !== null ? route('admin.documents.show', ['documentId' => $document->id, ...$fromList, ShowDocument::CURSOR => $versions->nextCursor]) : null" label="Pages of the versions" />
                @endif
            </x-card>
        </x-record-section>
    </div>
    @endif
</x-layouts.admin>
