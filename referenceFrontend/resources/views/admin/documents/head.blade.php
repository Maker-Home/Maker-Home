{{--
    The head of a document's two tabs (CNT-1, CNT-4, CNT-7): its title, that it is deleted where it is,
    and, while it is not deleted, Add file, which opens its form in a modal, and Delete, behind a box that
    asks first, each drawn disabled where the document says the person may not change it
    ($document->yours->mayChange), Delete also where the person's roles do not manage documents
    ($managesIt: managing agreements on an agreement, managing documents on any other), as for the steward of the certifications that carry it, and Add file drawn disabled for an agreement, which holds no file, with
    the words that say so, and not drawn for a document that is a link, which never holds one, as the part #documentHead; Delete's box carries the document's version tag as
    the page read it (App\Support\Admin\RecordTags); its back link ($back) leads to the list of every document, or, for a person
    who opened it as the document's writer and cannot open that list, to the certification that carries it; under it the strip of tabs, Overview
    (admin/documents/show.blade.php) and Versions (admin/documents/versions.blade.php), each at its own
    address. A tab switches in place (<x-tabs>): the head stays as it stands, and each tab's page marks what
    is under the strip with <x-tab-panel> and loads the same scripts. On the Versions tab the parts Add
    file redraws are not drawn, so its save goes to the Overview tab, as its answer sends it there.
--}}
@php
    $mayChange = $document->yours->mayChange;
@endphp
<div id="documentHead" data-mh-part>
    <x-page-header :title="$document->title" :back="$back['href']" :back-label="$back['label']">
        @if ($document->retiredAt !== null)
            <span class="badge bg-secondary-lt" data-testid="retired">Deleted</span> Nobody is shown it. It and its versions are kept.
        @endif
        <x-slot:actions>
            @if ($document->retiredAt === null)
                @if ($document->linkAddress === null)
                <x-permitted-action :when="$mayChange && $document->signing === null" label="Add file" testid="addFile" :words="$document->signing !== null ? \App\Http\Controllers\Admin\Documents\ShowDocument::NO_FILES : \App\Support\Kit\NoPermission::WORDS">
                    <a class="btn btn-outline-primary" href="{{ route('admin.documents.files.create', ['documentId' => $document->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Documents\ShowDocument::FILES }}" data-testid="addFile">Add file</a>
                </x-permitted-action>
                @endif
                <x-permitted-action :when="$mayChange && $managesIt" label="Delete" testid="retirePage">
                    <x-confirm-action id="retirePage" testid="retirePage" label="Delete" title="Delete this document?" confirm="Delete it" method="delete" page
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Documents\RetireDocument::FORM, $document->etag)"
                                      :action="route('admin.documents.retire', ['documentId' => $document->id])">
                        <p class="mb-0">Nobody is shown it from now on, and its files are removed. The document and every version of it are kept, and stay in the list of documents.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-page-header>
</div>
<x-tabs :label="'Pages of '.$document->title" class="mb-3" :tabs="['admin.documents.show' => 'Overview', 'admin.documents.versions' => 'Versions']" :parameters="['documentId' => $document->id]" />
