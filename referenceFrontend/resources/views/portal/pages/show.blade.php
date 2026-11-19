{{--
    One page the person may read (App\Http\Controllers\Portal\Pages\ShowPage): its title, its text drawn
    block by block from the server's marks ($blocks, App\Support\Portal\PageMarks) into markup of the
    frontend's own, every piece written escaped, so whatever the writer typed, a script or a tag among it,
    shows as the text it is; and its files, each a link that saves it. A heading of the text is a level
    under the page's title.
--}}
@use('App\Enums\PageBlockType')
<x-layouts.portal :title="$page->title" width="reading">
    <x-page-header :title="$page->title" :back="route('portal.pages')" back-label="Pages" />
    <x-card title="The page" id="pageBodyTitle" testid="pageBody">
        @forelse ($blocks as $block)
            @if ($block->type === PageBlockType::Heading)
                <h{{ $block->level + 1 }} class="mt-3">@include('portal.pages.pieces', ['pieces' => $block->lines[0], 'pageId' => $page->id, 'files' => $files])</h{{ $block->level + 1 }}>
            @elseif ($block->type === PageBlockType::ItemList)
                <ul>
                    @foreach ($block->lines as $item)
                        <li>@include('portal.pages.pieces', ['pieces' => $item, 'pageId' => $page->id, 'files' => $files])</li>
                    @endforeach
                </ul>
            @else
                <p>
                    @foreach ($block->lines as $line)
                        @include('portal.pages.pieces', ['pieces' => $line, 'pageId' => $page->id, 'files' => $files])@if (! $loop->last)<br>@endif
                    @endforeach
                </p>
            @endif
        @empty
            <p class="text-secondary mb-0" data-testid="pageEmpty">This page has no text, only its files.</p>
        @endforelse
    </x-card>
    @if (($page->files ?? []) !== [])
        <x-card title="Files" id="pageFilesTitle" testid="pageFiles" flush>
            <div class="list-group list-group-flush">
                @foreach ($page->files ?? [] as $file)
                    <a class="list-group-item list-group-item-action" href="{{ route('portal.pages.file', ['pageId' => $page->id, 'pageFileId' => $file->id]) }}" download data-testid="pageFile">{{ $file->name }}</a>
                @endforeach
            </div>
        </x-card>
    @endif
</x-layouts.portal>
