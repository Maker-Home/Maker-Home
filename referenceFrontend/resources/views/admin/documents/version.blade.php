{{--
    One version of a document, read only (App\Http\Controllers\Admin\Documents\ShowDocumentVersion, CNT-4): the title
    it gave the document, who made it and when, its text as members
    saw it ($blocks, admin.documents.body), and every file the document held then, by name, type and size. A file
    whose bytes are still kept ($files, by id) is a link that saves it, and its picture is drawn; one whose
    bytes are not kept says so. A link leads to the version before.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@php
    $title = $version->title.', version '.$version->number;
    $address = static fn (string $fileId): string => route('admin.documents.file', ['documentId' => $version->documentId, 'fileId' => $fileId]);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-page-header :title="$title" :back="route('admin.documents.versions', ['documentId' => $version->documentId])" back-label="Versions">
        Saved <x-moment :at="$version->createdAt" />
        @if ($version->madeByPersonId !== null)
            by <a href="{{ route('admin.people.show', ['personId' => $version->madeByPersonId]) }}">the person who made it</a>.
        @else
            by an integration key.
        @endif
    </x-page-header>
    <x-card title="As members saw it" id="versionBodyTitle" testid="versionBody">
        @include('admin.documents.body', ['blocks' => $blocks, 'files' => $files, 'address' => $address])
    </x-card>
    <x-card title="Files" id="versionFilesTitle" testid="versionFiles" flush class="mt-3">
        @if ($version->files === [])
            <x-empty testid="noFiles">The document held no file at this version.</x-empty>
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
                        <td>{{ DocumentWords::type($file->type) }}</td>
                        <td>{{ DocumentWords::size($file->sizeBytes) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
    @if ($version->number > 1)
        <nav class="btn-list mt-3" aria-label="Other versions">
            <a class="btn btn-outline-primary" href="{{ route('admin.documents.version', ['documentId' => $version->documentId, 'versionNumber' => $version->number - 1]) }}" data-testid="earlierVersion">Version {{ $version->number - 1 }}</a>
        </nav>
    @endif
</x-layouts.admin>
