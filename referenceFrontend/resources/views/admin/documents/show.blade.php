{{--
    One document as it stands (App\Http\Controllers\Admin\Documents\ShowDocument, CNT-1, CNT-3, CNT-4,
    CNT-7), one page in two sections under its head (<x-record-head>, the part #documentHead), which stays in
    view: Back, to the list of every document, or, for a person who opened it as the document's writer and
    cannot open that list, to the certification that carries it ($back); its title, with "Deleted" beside it
    where it is, and under them the links to the sections Overview and Versions. More holds Delete, behind a
    box that asks first, drawn disabled where the document's read says the person may not make its call
    (yours.mayRetire: the server's answer, which counts the agreement manager and the steward of its
    certifications, whom the permission alone does not name), and not drawn for a deleted document. Delete's
    box carries the document's version tag as the page read it (App\Support\Admin\RecordTags), and its
    refusal stands over the sections. The page has no main act: Edit stands on the Text card.

    The section Overview: the main column holds the card Text, its text as members see it ($text,
    <x-version-body>) with the version it stands at and when that was saved in its foot, and Edit in its
    header, the document's one Edit: for a text it opens the page that writes it, at the full width, and
    for a link the short form in a modal, whose save redraws every part that shows what it changes
    (ShowDocument::TEXT); and the card Files ($document->files), each a link that saves it, with its type,
    its size and the mark that puts it in the text, and Remove behind a box that asks first, whose press
    redraws the files and the text (ShowDocument::FILES), with its refusal in the files' card, and in its
    head Add file, which opens its form in a modal, drawn disabled where the document says the person may
    not change it, and for an agreement, which holds no file, with the words that say so. The side
    holds the card Who can read it, the audience in words with the name of the plan, role or certification
    ($names, by id), and the warning where the one it is for is gone; and the card Where it is shown,
    whether it is in the menu, and under it "Carried by:" and each course and certification that carries it
    (admin.documents.carriedBy), each a link to its page. Who can read it and whether it is in the menu are
    set in Edit, with the text. Every form drawn here that changes the document carries its version tag as
    this page read it (App\Support\Admin\RecordTags), and every press redraws each part that holds one. Each
    control is drawn disabled where the document says the person may not change it
    ($document->yours->mayChange). A deleted document offers none of them, and says it is listed nowhere.

    Under them, the card Signing (ShowDocument::SIGNING_CARD): for a document that need not be signed,
    "Not signed." and Require signing; for an agreement, one that must be signed, that it must be, whether
    it holds a membership until it is signed and from which day, and how long a signature counts
    (AgreementWords), with Edit signing, which opens the same form in a modal, and Stop requiring
    signing, behind a box that asks first, whose refusal stands in the card. Each redraws every card
    (ShowDocument::SIGNING), and each is drawn disabled for a person who may not make its call
    (setDocumentSigning, clearDocumentSigning); a deleted document draws the card's state alone. Signing is a press of its own and
    not part of Edit, since turning it on makes the document an agreement that people must sign and that
    can hold a membership, and turning it off is refused while a certification requires it. An agreement's
    text is drawn as its version is drawn ($text, <x-version-body>), its Edit reads Publish version and the
    number it publishes, and since an agreement holds no file, its Add file is drawn disabled with the words
    that say so, and its Files card says it has none.

    A document that is a link ($link) holds no text, no file and is never signed: its card Link draws its
    whole address as text and Open link, which opens it in a new tab (<x-open-link>), with Edit, which
    publishes its next version, a title and a web address, and the version in its foot; the cards Files
    and Signing are not drawn, and each leaves its part empty, so every press names the same parts.

    The section Versions: one card of the whole width (#versionsList), every version of the document, the
    first first, $versions a page of the API's list (a ShownRefusal where it was refused, said in the card)
    and $cursor its cursor. Each row is a link to the version, read only, with the title it gave the
    document, how many files the document held, who made it and when, a badge PDF after the title of a
    version given as a PDF (AGR-1), and for an agreement the day by which everyone who signed an earlier
    version must sign it, where it asks that. On a phone the table is a stack of blocks. Its pager leads to
    this page's own address with the list's cursor, and redraws the card alone (ShowDocument::VERSIONS); a
    press that publishes a version redraws it too.
--}}
@use('App\Http\Controllers\Admin\Documents\ClearDocumentSigning')
@use('App\Support\Admin\AgreementWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Kit\NoPermission')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Http\Controllers\Admin\Documents\RemoveDocumentFile')
@use('App\Http\Controllers\Admin\Documents\RetireDocument')
@use('App\Http\Controllers\Admin\Documents\ShowDocument')
@use('App\Support\Admin\Lists\Steps')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Api\ShownRefusal')
@php
    $address = static fn (string $fileId): string => route('admin.documents.file', ['documentId' => $document->id, 'fileId' => $fileId]);
    $open = $document->retiredAt === null;
    $agreement = $document->signing !== null;
    $link = $document->linkAddress !== null;
@endphp
<x-layouts.admin :title="$document->title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$document->title" :steps="Steps::backAlone($back['href'], 'the list')" :sections="['documentOverview' => 'Overview', 'documentVersions' => 'Versions']" part="documentHead">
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
                                      :action="route('admin.documents.retire', ['documentId' => $document->id])">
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
        @include('admin.shared.formRefusal', ['form' => RetireDocument::FORM])
        <x-record-section id="documentOverview" title="Overview" testid="sectionOverview">
            <section id="documentText" data-mh-part class="card" aria-labelledby="documentTextTitle" data-testid="pageBody">
                <div class="card-header">
                    <h3 class="card-title" id="documentTextTitle">{{ $link ? 'Link' : 'Text' }}</h3>
                    @if ($open)
                        <div class="card-actions">
                            @php($edit = $agreement ? 'Publish version '.($document->version + 1) : 'Edit')
                            @if ($link)
                                <x-button variant="primary" small :href="route('admin.documents.edit', ['documentId' => $document->id])" modal :target="\App\Http\Controllers\Admin\Documents\ShowDocument::TEXT" testid="editPage" :when="$document->yours->mayChange">{{ $edit }}</x-button>
                            @else
                                <x-button variant="primary" small :href="route('admin.documents.edit', ['documentId' => $document->id])" testid="editPage" :when="$document->yours->mayChange">{{ $edit }}</x-button>
                            @endif
                        </div>
                    @endif
                </div>
                <div class="card-body">
                    @if ($link)
                        <x-open-link :address="$document->linkAddress" />
                    @else
                        <x-version-body :body="$text" :files="$files" :address="$address" empty="The document has no text, only its title and its files." />
                    @endif
                </div>
                <div class="card-footer text-secondary" data-testid="version">Version {{ $document->version }}, saved <x-moment :at="$document->changedAt" /></div>
            </section>
            @if (! $link)
            <x-card title="Files" id="documentFilesTitle" part="documentFiles" testid="pageFiles" flush :level="3">
                @if ($open)
                    <x-slot:actions>
                        <x-permitted-action :when="$document->yours->mayChange && ! $agreement" label="Add file" testid="addFile" small :words="$agreement ? ShowDocument::NO_FILES : NoPermission::WORDS">
                            <x-button small :href="route('admin.documents.files.create', ['documentId' => $document->id])" modal :target="\App\Http\Controllers\Admin\Documents\ShowDocument::FILES" testid="addFile">Add file</x-button>
                        </x-permitted-action>
                    </x-slot:actions>
                @endif
                @if ($faults->refusalFor(RemoveDocumentFile::FORM) !== null)
                    <div class="card-body pb-0">@include('admin.shared.formRefusal', ['form' => RemoveDocumentFile::FORM])</div>
                @endif
                @if (($document->files ?? []) === [])
                    <x-empty testid="noFiles">{{ ! $open ? 'A deleted document holds no files.' : ($agreement ? \App\Http\Controllers\Admin\Documents\ShowDocument::NO_FILES : 'No file yet.') }}</x-empty>
                @else
                    <x-table label="Files" :headings="['Name', 'Type', 'Size', 'Mark for the text', 'Actions']" actions>
                        @foreach ($document->files ?? [] as $file)
                            <tr data-testid="pageFile">
                                <td><a href="{{ $address($file->id) }}" download>{{ $file->name }}</a></td>
                                <td>{{ DocumentWords::type($file->type) }}</td>
                                <td>{{ DocumentWords::size($file->sizeBytes) }}</td>
                                <td><code>{{ DocumentWords::mark($file->id, $file->name, $file->type) }}</code></td>
                                <td>
                                    <x-permitted-action :when="$document->yours->mayChange" label="Remove" testid="removeFile" small>
                                        <x-confirm-action :id="'removeFile'.$loop->index" testid="removeFile" small :label="'Remove'" :title="'Remove '.$file->name.'?'" confirm="Remove it" method="delete" :target="\App\Http\Controllers\Admin\Documents\ShowDocument::FILES"
                                                          :action="route('admin.documents.files.remove', ['documentId' => $document->id, 'fileId' => $file->id])">
                                            <p class="mb-0">It can no longer be fetched, and its bytes are not kept. The versions that held it still list it. Text that names it shows the mark as typed.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
            @else
            <div id="documentFiles" data-mh-part></div>
            @endif
            <x-slot:side>
                <section id="documentAudience" data-mh-part class="card" aria-labelledby="documentAudienceTitle" data-testid="documentAudience">
                    <div class="card-header">
                        <h3 class="card-title" id="documentAudienceTitle">Who can read it</h3>
                    </div>
                    <div class="card-body">
                        <p @class(['mb-0' => $document->audienceInUse !== false]) data-testid="audience">{{ $agreement ? 'Everyone.' : DocumentWords::audience($document->audience, $names) }}</p>
                        @if ($document->audienceInUse === false)
                            <x-status tone="warning" data-testid="shownToNobody">Shown to nobody</x-status>
                            <div class="text-secondary small">The plan, role or certification it is for is gone. Choose who can read it in Edit.</div>
                        @endif
                    </div>
                </section>
                <section id="documentMenu" data-mh-part class="card" aria-labelledby="documentMenuTitle" data-testid="documentMenu">
                    <div class="card-header">
                        <h3 class="card-title" id="documentMenuTitle">Where it is shown</h3>
                    </div>
                    <div class="card-body">
                        @if (! $open)
                            <p class="mb-0" data-testid="inMenu">A deleted document is listed nowhere.</p>
                        @else
                            <p data-testid="inMenu">{{ $document->inMenu ? 'In the menu, on Documents.' : 'Not in the menu.' }}</p>
                            @include('admin.documents.carriedBy')
                        @endif
                    </div>
                </section>
                @if (! $link)
                <section id="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::SIGNING_CARD }}" data-mh-part class="card" aria-labelledby="documentSigningTitle" data-testid="documentSigning">
                    <div class="card-header">
                        <h3 class="card-title" id="documentSigningTitle">Signing</h3>
                    </div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => ClearDocumentSigning::FORM])
                        @if (! $agreement)
                            <p @class(['mb-0' => ! $open]) data-testid="signing">Not signed.</p>
                        @else
                            <p data-testid="signing">Must be signed.</p>
                            <p data-testid="signingHolds">{{ AgreementWords::holds($document->signing->holdsMembershipsFrom) }}</p>
                            <p @class(['mb-0' => ! $open]) data-testid="signingLifetime">{{ AgreementWords::lifetime($document->signing->signatureLifetimeDays) }}</p>
                        @endif
                        @if ($open)
                            <div class="btn-list">
                                <x-permitted-action operation="setDocumentSigning" :label="$agreement ? 'Edit signing' : 'Require signing'" testid="changeSigning" small>
                                    <x-button small :href="route('admin.documents.signing', ['documentId' => $document->id])" modal :target="\App\Http\Controllers\Admin\Documents\ShowDocument::SIGNING" testid="changeSigning">{{ $agreement ? 'Edit signing' : 'Require signing' }}</x-button>
                                </x-permitted-action>
                                @if ($agreement)
                                    <x-permitted-action operation="clearDocumentSigning" label="Stop requiring signing" testid="clearSigning" small>
                                        <x-confirm-action id="clearSigning" testid="clearSigning" small label="Stop requiring signing" title="Stop requiring signing?" confirm="Stop requiring it" method="delete" :target="\App\Http\Controllers\Admin\Documents\ShowDocument::SIGNING" :etag="RecordTags::forForm(request(), ClearDocumentSigning::FORM, $document->etag)"
                                                          :action="route('admin.documents.signing.clear', ['documentId' => $document->id])">
                                            <p class="mb-0">It is no longer an agreement. Nothing anyone signed is changed.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @endif
                            </div>
                        @endif
                    </div>
                </section>
                @else
                <div id="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::SIGNING_CARD }}" data-mh-part></div>
                @endif
                        </x-slot:side>
        </x-record-section>
        <x-record-section id="documentVersions" title="Versions" testid="sectionVersions">
            <x-card title="Versions" id="versionsTitle" part="versionsList" flush :level="3" testid="pageVersions">
                <div class="card-body pb-0">
                    <p class="text-secondary" data-testid="versionsLine">Every change to the text or the files is a version, with who made it. The document stands at version {{ $document->version }}.</p>
                </div>
                @if ($versions instanceof ShownRefusal)
                    <div class="card-body"><x-refusal :refusal="$versions" /></div>
                @elseif ($versions->items === [])
                    <x-empty testid="noVersions">No version on this page of the list.</x-empty>
                @else
                    <x-table label="Versions" :headings="$agreement ? ['Version', 'Title', 'Files', 'Made by', 'Saved', 'Sign again by'] : ['Version', 'Title', 'Files', 'Made by', 'Saved']">
                        @foreach ($versions->items as $version)
                            <tr data-testid="versionRow">
                                <td><a href="{{ route('admin.documents.version', ['documentId' => $document->id, 'versionNumber' => $version->number]) }}">Version {{ $version->number }}</a></td>
                                <td>{{ $version->title }}@if ($version->bodyFormat === \App\ApiClient\DocumentBodyFormat::Pdf) <x-status tone="neutral" data-testid="versionPdf">PDF</x-status>@endif</td>
                                <td>{{ count($version->files) }}</td>
                                <td>
                                    @if ($version->madeByPersonId !== null)
                                        <a href="{{ route('admin.people.show', ['personId' => $version->madeByPersonId]) }}">Who made it</a>
                                    @elseif ($version->madeByIntegrationKeyId !== null)
                                        An integration key
                                    @endif
                                </td>
                                <td><x-moment :at="$version->createdAt" /></td>
                                @if ($agreement)
                                    <td data-testid="versionSignAgainBy">{{ $version->signAgainBy === null ? '' : MembershipWords::day($version->signAgainBy) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                @if (! $versions instanceof ShownRefusal)
                    <x-admin.pager :list="$versions" :target="ShowDocument::VERSIONS" footer :first="$cursor !== null ? route('admin.documents.show', ['documentId' => $document->id]) : null" :previous="$versions->previousCursor !== null ? route('admin.documents.show', ['documentId' => $document->id, ShowDocument::CURSOR => $versions->previousCursor]) : null" :next="$versions->nextCursor !== null ? route('admin.documents.show', ['documentId' => $document->id, ShowDocument::CURSOR => $versions->nextCursor]) : null" label="Pages of the versions" />
                @endif
            </x-card>
        </x-record-section>
    </div>
</x-layouts.admin>
