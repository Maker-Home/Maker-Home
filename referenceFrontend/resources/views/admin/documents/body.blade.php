{{--
    A document's text as members see it, on the admin's screens: $blocks drawn block by block from the
    server's marks (App\Support\Portal\DocumentMarks) into markup of the frontend's own, every piece written
    escaped (admin.documents.pieces), so whatever the writer typed, a script or a tag among it, shows as the
    text it is. $files are the files the text may name, by id, and $address a closure of a file's id that
    gives the address it is fetched from. A heading of the text is a level under the card's title. With
    no text it says so.
--}}
@use('App\Enums\DocumentBlockType')
@forelse ($blocks as $block)
    @if ($block->type === DocumentBlockType::Heading)
        <h{{ $block->level + 2 }} class="mt-3">@include('admin.documents.pieces', ['pieces' => $block->lines[0], 'files' => $files, 'address' => $address])</h{{ $block->level + 2 }}>
    @elseif ($block->type === DocumentBlockType::ItemList)
        <ul>
            @foreach ($block->lines as $item)
                <li>@include('admin.documents.pieces', ['pieces' => $item, 'files' => $files, 'address' => $address])</li>
            @endforeach
        </ul>
    @else
        <p>
            @foreach ($block->lines as $line)
                @include('admin.documents.pieces', ['pieces' => $line, 'files' => $files, 'address' => $address])@if (! $loop->last)<br>@endif
            @endforeach
        </p>
    @endif
@empty
    <p class="text-secondary mb-0" data-testid="pageEmpty">The document has no text, only its title and its files.</p>
@endforelse
