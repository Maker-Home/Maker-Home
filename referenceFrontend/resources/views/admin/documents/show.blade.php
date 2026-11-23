{{--
    One document as it stands (App\Http\Controllers\Admin\Documents\ShowDocument, CNT-1, CNT-3, CNT-4,
    CNT-7), the Overview tab of its page (admin/documents/head.blade.php); the Versions tab lists every
    version of it. The main column holds the card Text, its text as members see it ($text,
    <x-version-body>) with the version it stands at and when that was saved in its foot, and Edit in its
    header, which opens the form in a modal and whose save redraws the head and the text in place
    (ShowDocument::TEXT); and the card Files ($document->files), each a link that saves it, with its type,
    its size and the mark that puts it in the text, and Remove behind a box that asks first, whose press
    redraws the files and the text (ShowDocument::FILES), with its refusal in the files' card. The side
    holds the card Who can read it, the audience in words with the name of the plan, role or certification
    ($names, by id), the warning where the one it is for is gone, and Change, which opens its form in a
    modal and redraws the card (ShowDocument::AUDIENCE); and the card Where it is shown, whether it is in
    the menu, with the one button that adds it or removes it in place (ShowDocument::MENU), its refusal in
    that card, drawn disabled as well where the person's roles do not manage documents ($managesIt; on an agreement, managing agreements),
    as for the steward of the certifications that carry it, who opens this page for those; and under the
    menu's line, "Carried by:" and each course and certification that carries it
    (admin.documents.carriedBy), each a link to its page. Every form drawn here that changes the document carries its version tag as this page read
    it (App\Support\Admin\RecordTags), and every press redraws each part that holds one. Each control is drawn disabled where the document says the person may not change it
    ($document->yours->mayChange). A deleted document offers none of them, and says it is listed nowhere.

    Under them, the card Signing (ShowDocument::SIGNING_CARD): for a document that need not be signed,
    "Not signed." and Require signing; for an agreement, one that must be signed, that it must be, whether
    it holds a membership until it is signed and from which day, and how long a signature counts
    (AgreementWords), with Change signing, which opens the same form in a modal, and Stop requiring
    signing, behind a box that asks first, whose refusal stands in the card. Each redraws every card
    (ShowDocument::SIGNING), and each is drawn disabled for a person who may not manage agreements
    ($mayManageSigning); a deleted document draws the card's state alone. An agreement's text is drawn as
    its version is drawn ($text, <x-version-body>), its Edit reads Publish version and the number it
    publishes, and since an agreement is read by everyone and holds no file, its Change and Add file are
    drawn disabled with the words that say so, and its Files card says it has none.

    A document that is a link ($link) holds no text, no file and is never signed: its card Link draws its
    whole address as text and Open link, which opens it in a new tab (<x-open-link>), with Edit, which
    publishes its next version, a title and a web address, and the version in its foot; the cards Files
    and Signing are not drawn, and each leaves its part empty, so every press names the same parts.
--}}
@use('App\Http\Controllers\Admin\Documents\ChangeDocumentMenu')
@use('App\Http\Controllers\Admin\Documents\ClearDocumentSigning')
@use('App\Support\Admin\AgreementWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Kit\NoPermission')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Http\Controllers\Admin\Documents\RemoveDocumentFile')
@use('App\Http\Controllers\Admin\Documents\RetireDocument')
@php
    $address = static fn (string $fileId): string => route('admin.documents.file', ['documentId' => $document->id, 'fileId' => $fileId]);
    $mayChange = $document->yours->mayChange;
    $open = $document->retiredAt === null;
    $agreement = $document->signing !== null;
    $link = $document->linkAddress !== null;
@endphp
<x-layouts.admin :title="$document->title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.documents.head')
    <x-tab-panel>
        @include('admin.shared.done')
        @include('admin.shared.formRefusal', ['form' => RetireDocument::FORM])
        <x-split>
            <x-slot:side>
                <section id="documentAudience" data-mh-part class="card" aria-labelledby="documentAudienceTitle" data-testid="documentAudience">
                    <div class="card-header">
                        <h2 class="card-title" id="documentAudienceTitle">Who can read it</h2>
                        @if ($open)
                            <div class="card-actions">
                                <x-permitted-action :when="$mayChange && ! $agreement" label="Change" testid="changeAudience" small :words="$agreement ? \App\Http\Controllers\Admin\Documents\ShowDocument::READ_BY_EVERYONE : NoPermission::WORDS">
                                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.documents.audience', ['documentId' => $document->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::AUDIENCE }}" data-testid="changeAudience">Change</a>
                                </x-permitted-action>
                            </div>
                        @endif
                    </div>
                    <div class="card-body">
                        <p @class(['mb-0' => $document->audienceInUse !== false]) data-testid="audience">{{ $agreement ? 'Everyone.' : DocumentWords::audience($document->audience, $names) }}</p>
                        @if ($document->audienceInUse === false)
                            <span class="badge bg-warning-lt" data-testid="shownToNobody">Shown to nobody</span>
                            <div class="text-secondary small">The plan, role or certification it is for is gone. Change who can read it.</div>
                        @endif
                    </div>
                </section>
                <section id="documentMenu" data-mh-part class="card mt-3" aria-labelledby="documentMenuTitle" data-testid="documentMenu">
                    <div class="card-header">
                        <h2 class="card-title" id="documentMenuTitle">Where it is shown</h2>
                    </div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => ChangeDocumentMenu::FORM])
                        @if (! $open)
                            <p class="mb-0" data-testid="inMenu">A deleted document is listed nowhere.</p>
                        @else
                            <p data-testid="inMenu">{{ $document->inMenu ? 'In the menu, on Documents.' : 'Not in the menu.' }}</p>
                            @include('admin.documents.carriedBy')
                            <x-permitted-action :when="$mayChange && $managesIt" :label="$document->inMenu ? 'Remove from the menu' : 'Add to the menu'" testid="changeMenu" small>
                                <form method="post" action="{{ route('admin.documents.menu.change', ['documentId' => $document->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::MENU }}" data-testid="changeMenu">
                                    @csrf
                                    @method('PATCH')
                                    <x-record-tag :etag="RecordTags::forForm(request(), ChangeDocumentMenu::FORM, $document->etag)" />
                                    <input type="hidden" name="{{ ChangeDocumentMenu::FIELD }}" value="{{ $document->inMenu ? '0' : '1' }}">
                                    <button type="submit" class="btn btn-outline-primary btn-sm">{{ $document->inMenu ? 'Remove from the menu' : 'Add to the menu' }}</button>
                                </form>
                            </x-permitted-action>
                        @endif
                    </div>
                </section>
                @if (! $link)
                <section id="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::SIGNING_CARD }}" data-mh-part class="card mt-3" aria-labelledby="documentSigningTitle" data-testid="documentSigning">
                    <div class="card-header">
                        <h2 class="card-title" id="documentSigningTitle">Signing</h2>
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
                                <x-permitted-action :when="$mayManageSigning" :label="$agreement ? 'Change signing' : 'Require signing'" testid="changeSigning" small>
                                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.documents.signing', ['documentId' => $document->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::SIGNING }}" data-testid="changeSigning">{{ $agreement ? 'Change signing' : 'Require signing' }}</a>
                                </x-permitted-action>
                                @if ($agreement)
                                    <x-permitted-action :when="$mayManageSigning" label="Stop requiring signing" testid="clearSigning" small>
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
            <section id="documentText" data-mh-part class="card" aria-labelledby="documentTextTitle" data-testid="pageBody">
                <div class="card-header">
                    <h2 class="card-title" id="documentTextTitle">{{ $link ? 'Link' : 'Text' }}</h2>
                    @if ($open)
                        <div class="card-actions">
                            @php($edit = $agreement ? 'Publish version '.($document->version + 1) : 'Edit')
                            <x-permitted-action :when="$mayChange" :label="$edit" testid="editPage" small>
                                <a class="btn btn-primary btn-sm" href="{{ route('admin.documents.edit', ['documentId' => $document->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::TEXT }}" data-testid="editPage">{{ $edit }}</a>
                            </x-permitted-action>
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
            <x-card title="Files" id="documentFilesTitle" part="documentFiles" testid="pageFiles" flush class="mt-3">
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
                                    <x-permitted-action :when="$mayChange" label="Remove" testid="removeFile" small>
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
        </x-split>
    </x-tab-panel>
</x-layouts.admin>
