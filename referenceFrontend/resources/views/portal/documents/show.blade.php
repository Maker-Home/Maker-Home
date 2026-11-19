{{--
    One document the person may read (App\Http\Controllers\Portal\Documents\ShowDocument): its title, its text drawn
    block by block from the server's marks ($blocks, App\Support\Portal\DocumentMarks) into markup of the
    frontend's own, every piece written escaped, so whatever the writer typed, a script or a tag among it,
    shows as the text it is; and its files, each a link that saves it. A heading of the text is a level
    under the document's title.
--}}
@use('App\Enums\DocumentBlockType')
<x-layouts.portal :title="$document->title" width="reading">
    <x-page-header :title="$document->title" :back="route('portal.documents')" back-label="Documents" />
    <x-card title="Text" id="pageBodyTitle" testid="pageBody">
        @forelse ($blocks as $block)
            @if ($block->type === DocumentBlockType::Heading)
                <h{{ $block->level + 1 }} class="mt-3">@include('portal.documents.pieces', ['pieces' => $block->lines[0], 'documentId' => $document->id, 'files' => $files])</h{{ $block->level + 1 }}>
            @elseif ($block->type === DocumentBlockType::ItemList)
                <ul>
                    @foreach ($block->lines as $item)
                        <li>@include('portal.documents.pieces', ['pieces' => $item, 'documentId' => $document->id, 'files' => $files])</li>
                    @endforeach
                </ul>
            @else
                <p>
                    @foreach ($block->lines as $line)
                        @include('portal.documents.pieces', ['pieces' => $line, 'documentId' => $document->id, 'files' => $files])@if (! $loop->last)<br>@endif
                    @endforeach
                </p>
            @endif
        @empty
            <p class="text-secondary mb-0" data-testid="pageEmpty">This document has no text, only its files.</p>
        @endforelse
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
