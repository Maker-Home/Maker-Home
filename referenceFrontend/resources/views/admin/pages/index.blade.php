{{--
    The Pages screen (App\Http\Controllers\Admin\Pages\ListPages, CNT-1, CNT-4): $list is a page of the
    API's list of every page, the first made first, and $cursor the page's cursor. Each row names the
    page, a link to it; who can see it, with the names of the plans and roles ($names, by id); the version
    it stands at; when that was saved; and its status: shown, shown to nobody because the plan or role
    it is for is gone, or deleted. Create page opens its form in a modal, and is drawn disabled where the
    person may not manage pages ($mayManage); it is marked a page (data-mh-page), since its save goes on
    to the new page. On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Pages\ListPages')
@use('App\Http\Controllers\Admin\Pages\PageWords')
<x-layouts.admin :title="ListPages::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListPages::TITLE">
        Pages of text and files for members or for everyone: how things work, and documents to keep. Every change is kept as a version.
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" label="Create page" testid="createPage">
                <a class="btn btn-primary" href="{{ route('admin.pages.create') }}" data-mh-modal data-mh-page data-testid="createPage">Create page</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Every page" id="pagesTitle" part="pagesList" flush testid="pages">
        @if ($list->items === [])
            <x-empty testid="noPages">
                No page yet.
                <x-slot:action>
                    <x-permitted-action :when="$mayManage" label="Create page" testid="createFirstPage">
                        <a class="btn btn-outline-primary" href="{{ route('admin.pages.create') }}" data-mh-modal data-mh-page data-testid="createFirstPage">Create page</a>
                    </x-permitted-action>
                </x-slot:action>
            </x-empty>
        @else
            <x-table label="Every page" :headings="['Title', 'Who can see it', 'Version', 'Last updated', 'Status']">
                @foreach ($list->items as $heading)
                    <tr data-testid="pageRow">
                        <td><a href="{{ route('admin.pages.show', ['pageId' => $heading->id]) }}">{{ $heading->title }}</a></td>
                        <td>{{ PageWords::audience($heading->audience, $names) }}</td>
                        <td>Version {{ $heading->version }}</td>
                        <td><x-moment :at="$heading->changedAt" /></td>
                        <td data-testid="pageStatus">
                            @if ($heading->retiredAt !== null)
                                <span class="badge bg-secondary-lt">Deleted</span>
                            @elseif (! $heading->audienceInUse)
                                <span class="badge bg-warning-lt">Shown to nobody</span>
                                <div class="text-secondary small">The plan or role it is for is gone. Edit it to choose who can see it.</div>
                            @else
                                <span class="badge bg-success-lt">Shown</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="pagesList" footer :first="$cursor !== null ? route('admin.pages.index') : null" :next="$list->nextCursor !== null ? route('admin.pages.index', ['cursor' => $list->nextCursor]) : null" label="Pages of the list of pages" />
    </x-card>
</x-layouts.admin>
