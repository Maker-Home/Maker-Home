{{--
    One document the person may read (App\Http\Controllers\Portal\Documents\ShowDocument): its title, its text drawn
    as its version is drawn ($text, <x-version-body>), into markup of the frontend's own, every value written
    escaped, so whatever the writer typed, a script or a tag among it, shows as the text it is; and its
    files, each a link that saves it. A picture or a file the text names is drawn from the frontend's own
    address for it ($address). A heading of the text is a level under the document's title.
--}}
@php
    $address = static fn (string $fileId): string => route('portal.documents.file', ['documentId' => $document->id, 'fileId' => $fileId]);
@endphp
<x-layouts.portal :title="$document->title" width="reading">
    <x-page-header :title="$document->title" :back="route('portal.documents')" back-label="Documents" />
    <x-card title="Text" id="pageBodyTitle" testid="pageBody">
        <x-version-body :body="$text" :files="$files" :address="$address" :level="1" empty="This document has no text, only its files." />
    </x-card>
    @if (($document->files ?? []) !== [])
        <x-card title="Files" id="pageFilesTitle" testid="pageFiles" flush>
            <div class="list-group list-group-flush">
                @foreach ($document->files ?? [] as $file)
                    <a class="list-group-item list-group-item-action" href="{{ route('portal.documents.file', ['documentId' => $document->id, 'fileId' => $file->id]) }}" download data-testid="pageFile">{{ $file->name }}</a>
                @endforeach
            </div>
        </x-card>
    @endif
</x-layouts.portal>
