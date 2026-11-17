{{--
    A page's text as members see it, on the admin's screens: $blocks drawn block by block from the
    server's marks (App\Support\Portal\PageMarks) into markup of the frontend's own, every piece written
    escaped (admin.pages.pieces), so whatever the writer typed, a script or a tag among it, shows as the
    text it is. $files are the files the text may name, by id, and $address a closure of a file's id that
    gives the address it is fetched from. A heading of the text is a level under the card's title. With
    no text it says so.
--}}
@use('App\Enums\PageBlockType')
@forelse ($blocks as $block)
    @if ($block->type === PageBlockType::Heading)
        <h{{ $block->level + 2 }} class="mt-3">@include('admin.pages.pieces', ['pieces' => $block->lines[0], 'files' => $files, 'address' => $address])</h{{ $block->level + 2 }}>
    @elseif ($block->type === PageBlockType::ItemList)
        <ul>
            @foreach ($block->lines as $item)
                <li>@include('admin.pages.pieces', ['pieces' => $item, 'files' => $files, 'address' => $address])</li>
            @endforeach
        </ul>
    @else
        <p>
            @foreach ($block->lines as $line)
                @include('admin.pages.pieces', ['pieces' => $line, 'files' => $files, 'address' => $address])@if (! $loop->last)<br>@endif
            @endforeach
        </p>
    @endif
@empty
    <p class="text-secondary mb-0" data-testid="pageEmpty">The page has no text, only its title and its files.</p>
@endforelse
