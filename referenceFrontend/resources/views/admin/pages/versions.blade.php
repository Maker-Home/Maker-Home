{{--
    Every version of a page (App\Http\Controllers\Admin\Pages\ListPageVersions, CNT-4): $page as it
    stands heads the list, and $versions is a page of the API's list, the first first, with $cursor the
    page's cursor. Each row is a link to the version, read only, with the title it gave the page, who it
    showed the page to ($names, by id), how many files the page held, who made it and when. On a phone the
    table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Pages\PageWords')
@php
    $title = 'Versions of '.$page->title;
@endphp
<x-layouts.admin :title="$title">
    <x-page-header :title="$title" :back="route('admin.pages.show', ['pageId' => $page->id])" :back-label="$page->title">
        Every change to the page is a version, with who made it. The page stands at version {{ $page->version }}.
    </x-page-header>
    <x-card title="Versions" id="versionsTitle" flush testid="pageVersions">
        @if ($versions->items === [])
            <x-empty testid="noVersions">No version on this page of the list.</x-empty>
        @else
            <x-table label="Versions" :headings="['Version', 'Title', 'Who could see it', 'Files', 'Made by', 'Saved']">
                @foreach ($versions->items as $version)
                    <tr data-testid="versionRow">
                        <td><a href="{{ route('admin.pages.version', ['pageId' => $page->id, 'versionNumber' => $version->number]) }}">Version {{ $version->number }}</a></td>
                        <td>{{ $version->title }}</td>
                        <td>{{ PageWords::audience($version->audience, $names) }}</td>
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
        <x-admin.pager footer :first="$cursor !== null ? route('admin.pages.versions', ['pageId' => $page->id]) : null" :next="$versions->nextCursor !== null ? route('admin.pages.versions', ['pageId' => $page->id, 'cursor' => $versions->nextCursor]) : null" label="Pages of the versions" />
    </x-card>
</x-layouts.admin>
