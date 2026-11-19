{{--
    The Documents screen (App\Http\Controllers\Admin\Documents\ListDocuments, CNT-1, CNT-4, CNT-7): $list is
    a page of the API's list of every document, by title, and $cursor the page's cursor. Each row names
    the document, a link to it; who can read it, with the names of the plans, roles and certifications
    ($names, by id); whether it is in the menu; the version it stands at; when that was saved; and its
    status: shown, shown to nobody because the plan, role or certification it is for is gone, or deleted.
    Create document opens its form in a modal, and is drawn disabled where the person may not manage
    documents ($mayManage); it is marked a page (data-mh-page), since its save goes on to the new document.
    On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Http\Controllers\Admin\Documents\ListDocuments')
<x-layouts.admin :title="ListDocuments::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListDocuments::TITLE">
        Text and files for members or for everyone. Every change is kept as a version.
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" label="Create document" testid="createPage">
                <a class="btn btn-primary" href="{{ route('admin.documents.create') }}" data-mh-modal data-mh-page data-testid="createPage">Create document</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Every document" id="pagesTitle" part="pagesList" flush testid="pages">
        @if ($list->items === [])
            <x-empty testid="noPages">
                No document yet.
                <x-slot:action>
                    <x-permitted-action :when="$mayManage" label="Create document" testid="createFirstPage">
                        <a class="btn btn-outline-primary" href="{{ route('admin.documents.create') }}" data-mh-modal data-mh-page data-testid="createFirstPage">Create document</a>
                    </x-permitted-action>
                </x-slot:action>
            </x-empty>
        @else
            <x-table label="Every document" :headings="['Title', 'Who can read it', 'In the menu', 'Version', 'Last updated', 'Status']">
                @foreach ($list->items as $heading)
                    <tr data-testid="pageRow">
                        <td><a href="{{ route('admin.documents.show', ['documentId' => $heading->id]) }}">{{ $heading->title }}</a></td>
                        <td>{{ DocumentWords::audience($heading->audience, $names) }}</td>
                        <td data-testid="pageInMenu">{{ $heading->inMenu ? 'Yes' : 'No' }}</td>
                        <td>Version {{ $heading->version }}</td>
                        <td><x-moment :at="$heading->changedAt" /></td>
                        <td data-testid="pageStatus">
                            @if ($heading->retiredAt !== null)
                                <span class="badge bg-secondary-lt">Deleted</span>
                            @elseif ($heading->audienceInUse === false)
                                <span class="badge bg-warning-lt">Shown to nobody</span>
                                <div class="text-secondary small">The plan, role or certification it is for is gone. Change who can read it.</div>
                            @else
                                <span class="badge bg-success-lt">Shown</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="pagesList" footer :first="$cursor !== null ? route('admin.documents.index') : null" :next="$list->nextCursor !== null ? route('admin.documents.index', ['cursor' => $list->nextCursor]) : null" label="Pages of the list of documents" />
    </x-card>
</x-layouts.admin>
