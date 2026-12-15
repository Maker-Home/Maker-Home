{{--
    One document the person may read (App\Http\Controllers\Portal\Documents\ShowDocument): its title, with its
    description under it where it has one (CNT-7), its text drawn
    as its version is drawn ($text, <x-feature::documents.version-body>), into markup of the frontend's own, every value written
    escaped, so whatever the writer typed, a script or a tag among it, shows as the text it is; and its
    files, each a link that saves it. A picture or a file the text names is drawn from the frontend's own
    address for it ($address). A heading of the text is a level under the document's title. A document that
    is a link draws, in place of its text and files, the card Link: its whole address as text, and Open link,
    which opens it in a new tab (<x-open-link>).
--}}
@php
    $address = static fn (string $fileId): string => route('portal.documents.file', ['documentId' => $document->id, 'fileId' => $fileId]);
@endphp
<x-layouts.portal :title="$document->title" width="reading">
    <x-page-header :title="$document->title" :back="route('portal.documents')" back-label="Documents and links">@if ($document->description !== '')<span data-testid="documentDescription">{{ $document->description }}</span>@endif</x-page-header>
    @if ($document->linkUrl !== null)
        <x-card title="Link" id="pageLinkTitle" testid="pageLink">
            <x-open-link :address="$document->linkUrl" />
        </x-card>
    @else
        <x-card title="Text" id="pageBodyTitle" testid="pageBody">
            <x-feature::documents.version-body :body="$text" :files="$files" :address="$address" :level="1" empty="This document has no text, only its files." />
        </x-card>
    @endif
    @if ($document->linkUrl === null && ($document->files ?? []) !== [])
        <x-card title="Files" id="pageFilesTitle" testid="pageFiles" flush>
            <div class="list-group list-group-flush">
                @foreach ($document->files ?? [] as $file)
                    <a class="list-group-item list-group-item-action" href="{{ route('portal.documents.file', ['documentId' => $document->id, 'fileId' => $file->id]) }}" download data-testid="pageFile">{{ $file->name }}</a>
                @endforeach
            </div>
        </x-card>
    @endif
</x-layouts.portal>
