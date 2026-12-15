{{--
    The Documents screen (App\Http\Controllers\Admin\Documents\ListDocuments, CNT-1, CNT-4, CNT-7): $list is
    a page of the API's list of every document, by title, and $cursor the page's cursor. Over it stands the
    list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Documents\DocumentsList): the filter Signing and Clear all, which redraw the
    list in place, and $kept, the filter the pager keeps. Each row names the document, a link to its page
    here, with the badge Link on a document that is a link, since here it is managed, and PDF, which downloads
    the file, on one given as a PDF (<x-download-link>); who
    can read it, with the name of the plan, role or certification its audience names; whether it is in
    the menu; whether it must be signed; the version it stands at; when that was saved; and its status:
    shown, shown to nobody because the plan, role or certification it is for is gone, or deleted. A row's
    link carries the list's address ($bar->from), so the document's page steps through the list and leads
    back to it as it was. New document opens the page of a new document, and is drawn disabled where the
    person may not create one (createDocument); it is marked a page (data-mh-page), since its save goes on
    to the new document. An
    agreement is made the same way, then made to be signed on its page. On a phone the table is a stack of
    blocks.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Http\Controllers\Admin\Documents\ListDocuments')
<x-layouts.admin :title="ListDocuments::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListDocuments::TITLE">
        Text and files for members or for everyone. Every change is kept as a version.
        <x-slot:actions>
            <x-permitted-action operation="createDocument" label="New document" testid="createPage" :words="$createWords">
                <x-button variant="primary" :href="route('admin.documents.create')" testid="createPage" data-mh-page>New document</x-button>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>

    <x-list-bar :bar="$bar" label="Documents" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Every document" id="pagesTitle" flush testid="pages">
            @if ($list->items === [] && \App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                <x-empty testid="noRetired">No deleted documents.</x-empty>
            @elseif ($list->items === [])
                <x-empty testid="noPages">
                    No document yet.
                    <x-slot:action>
                        <x-permitted-action operation="createDocument" label="New document" testid="createFirstPage" :words="$createWords">
                            <x-button :href="route('admin.documents.create')" testid="createFirstPage" data-mh-page>New document</x-button>
                        </x-permitted-action>
                    </x-slot:action>
                </x-empty>
            @else
                <x-table label="Every document" :headings="['Title', 'Who can read it', 'In the menu', 'Signing', 'Version', 'Last updated', 'Status']">
                    @foreach ($list->items as $heading)
                        <tr data-testid="pageRow">
                            <td><a href="{{ route('admin.documents.show', ['documentId' => $heading->id, ...$bar->from]) }}">{{ $heading->title }}</a>@if ($heading->linkUrl !== null) <span class="badge bg-secondary-lt" data-testid="pageIsLink">Link</span>@endif @if (\App\Support\Portal\VersionPdf::ofCurrent($heading) !== null)<x-download-link :href="\App\Support\Portal\VersionPdf::ofCurrent($heading)" testid="pageDownload">PDF<span class="visually-hidden"> of {{ $heading->title }}</span></x-download-link>@endif <x-feature::documents.description :description="$heading->description" testid="pageDescription" /></td>
                            <td>{{ DocumentWords::audience($heading->audience) }}</td>
                            <td data-testid="pageInMenu">{{ $heading->inMenu ? 'Yes' : 'No' }}</td>
                            <td data-testid="pageSigning">{{ $heading->signing !== null ? 'Must be signed' : '' }}</td>
                            <td>Version {{ $heading->version }}</td>
                            <td><x-moment :at="$heading->changedAt" /></td>
                            <td data-testid="pageStatus">
                                @if ($heading->retiredAt !== null)
                                    <x-status tone="neutral">Deleted</x-status>
                                @elseif ($heading->audienceInUse === false)
                                    <x-status tone="warning">Shown to nobody</x-status>
                                    <div class="text-secondary small">The plan, role or certification it is for is gone. Change who can read it.</div>
                                @else
                                    <x-status tone="success">Shown</x-status>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$list" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.documents.index', $kept) : null"
                           :previous="$list->previousCursor !== null ? route('admin.documents.index', [...$kept, 'cursor' => $list->previousCursor]) : null"
                           :next="$list->nextCursor !== null ? route('admin.documents.index', [...$kept, 'cursor' => $list->nextCursor]) : null" label="Pages of the list of documents" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
