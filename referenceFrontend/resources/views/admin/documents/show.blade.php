{{--
    A document's page, which is its form: a new document's with Create where Save stands when $document is null,
    else one document's with its sections Details, Files and Versions and Delete in More (CNT-1, CNT-3, CNT-4,
    CNT-7, AGR-1). $steps is the way back and the stepping; $certification the certification a new
    document is for, when the page goes back to it and Where it is shown is no field; $saveWhyOff why Save or
    Create is drawn disabled; $etag the version tag and $idempotencyKey the key a text's version is published
    under; $othersSaved the line that a later call was refused after an earlier one saved; $fieldsOpen which
    groups are open, a group drawn disabled with the kit's sentence being not sent; $signingOpen whether Signing
    is open; $preview what Preview showed over the editor, in a part Preview alone redraws, so the form and the
    head stay as typed; $text the text as members read it where it is not open to the person; $choices the lists
    of who can read it; $versions a page of the document's versions, newest first, or the refusal of their read,
    with $cursor its cursor. The head is marked to renew: a press on a file leaves the form as typed and takes
    the document's new tag into it. The form acts in place and redraws Details; the Files card and the Versions
    card are parts that their own presses redraw, a version's delete leaving the row gone and nothing said; and
    the versions before the newest few are folded under Show older versions, which opens in place with script
    off.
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
