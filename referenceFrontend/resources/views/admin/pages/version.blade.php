{{--
    One version of a page, read only (App\Http\Controllers\Admin\Pages\ShowPageVersion, CNT-4): the title
    it gave the page, who it showed the page to ($names, by id), who made it and when, its text as members
    saw it ($blocks, admin.pages.body), and every file the page held then, by name, type and size. A file
    whose bytes are still kept ($files, by id) is a link that saves it, and its picture is drawn; one whose
    bytes are not kept says so. A link leads to the version before.
--}}
@use('App\Http\Controllers\Admin\Pages\PageWords')
@php
    $title = $version->title.', version '.$version->number;
    $address = static fn (string $fileId): string => route('admin.pages.file', ['pageId' => $version->documentId, 'pageFileId' => $fileId]);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-page-header :title="$title" :back="route('admin.pages.versions', ['pageId' => $version->documentId])" back-label="Versions">
        Saved <x-moment :at="$version->createdAt" />
        @if ($version->madeByPersonId !== null)
            by <a href="{{ route('admin.people.show', ['personId' => $version->madeByPersonId]) }}">the person who made it</a>.
        @else
            by an integration key.
        @endif
        Shown to: {{ PageWords::audience($version->audience, $names) }}.
    </x-page-header>
    <x-card title="As members saw it" id="versionBodyTitle" testid="versionBody">
        @include('admin.pages.body', ['blocks' => $blocks, 'files' => $files, 'address' => $address])
    </x-card>
    <x-card title="Files" id="versionFilesTitle" testid="versionFiles" flush class="mt-3">
        @if ($version->files === [])
            <x-empty testid="noFiles">The page held no file at this version.</x-empty>
        @else
            <x-table label="Files" :headings="['Name', 'Type', 'Size']">
                @foreach ($version->files as $file)
                    <tr data-testid="versionFile">
                        <td>
                            @if ($file->bytesKept)
                                <a href="{{ $address($file->id) }}" download>{{ $file->name }}</a>
                            @else
                                {{ $file->name }}
                                <div class="text-secondary small" data-testid="bytesNotKept">Not kept: it was replaced or removed since.</div>
                            @endif
                        </td>
                        <td>{{ PageWords::type($file->type) }}</td>
                        <td>{{ PageWords::size($file->sizeBytes) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
    @if ($version->number > 1)
        <nav class="btn-list mt-3" aria-label="Other versions">
            <a class="btn btn-outline-primary" href="{{ route('admin.pages.version', ['pageId' => $version->documentId, 'versionNumber' => $version->number - 1]) }}" data-testid="earlierVersion">Version {{ $version->number - 1 }}</a>
        </nav>
    @endif
</x-layouts.admin>
