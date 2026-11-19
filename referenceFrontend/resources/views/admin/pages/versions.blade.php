{{--
    Every version of a page (App\Http\Controllers\Admin\Pages\ListPageVersions, CNT-4), the Versions tab
    of the page, under its head (admin/pages/head.blade.php, which takes $page, $names and $mayManage): $page
    as it stands heads the list, and $versions is a page of the API's list, the first first, with $cursor the
    page's cursor. Each row is a link to the version, read only, with the title it gave the page, how many
    files the page held, who made it and when. On a phone the
    table is a stack of blocks.
--}}
<x-layouts.admin :title="'Versions of '.$page->title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.pages.head')
    <x-tab-panel>
        <p class="text-secondary">Every change to the page is a version, with who made it. The page stands at version {{ $page->version }}.</p>
        <x-card title="Versions" id="versionsTitle" part="versionsList" flush testid="pageVersions">
            @if ($versions->items === [])
                <x-empty testid="noVersions">No version on this page of the list.</x-empty>
            @else
                <x-table label="Versions" :headings="['Version', 'Title', 'Files', 'Made by', 'Saved']">
                    @foreach ($versions->items as $version)
                        <tr data-testid="versionRow">
                            <td><a href="{{ route('admin.pages.version', ['pageId' => $page->id, 'versionNumber' => $version->number]) }}">Version {{ $version->number }}</a></td>
                            <td>{{ $version->title }}</td>
                            <td>{{ count($version->files) }}</td>
                            <td>
                                @if ($version->madeByPersonId !== null)
                                    <a href="{{ route('admin.people.show', ['personId' => $version->madeByPersonId]) }}">Who made it</a>
                                @else
                                    An integration key
                                @endif
                            </td>
                            <td><x-moment :at="$version->createdAt" /></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="versionsList" footer :first="$cursor !== null ? route('admin.pages.versions', ['pageId' => $page->id]) : null" :next="$versions->nextCursor !== null ? route('admin.pages.versions', ['pageId' => $page->id, 'cursor' => $versions->nextCursor]) : null" label="Pages of the versions" />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
