{{--
    The body of one version of a document, drawn as that version is drawn (App\Support\Portal\VersionBody,
    AGR-1, CNT-7), on every page that shows a version's text: the admin's document and version pages, and
    every page that shows or signs an agreement. `body` is the VersionBody. One drawn as typed (`plain`) is
    one paragraph a line, each written escaped as it was typed, and nothing in it is read as a mark. One
    drawn with the marks is drawn block by block into markup of the frontend's own, every piece written
    escaped, so whatever the writer typed, a script or a tag among it, shows as the text it is (SEC-19): a
    heading is a level under `level`, the level of the heading the text stands under; `files` are the
    files the text may name, by id, and `address` a closure of a file's id that gives the address it is
    fetched from, both empty for an agreement, which holds no file. With no text it says `empty`, or
    nothing where that is null.
--}}
@props(['body', 'files' => [], 'address' => null, 'level' => 2, 'empty' => null])
@use('App\Enums\DocumentBlockType')
@use('App\Enums\DocumentPieceType')
@php
    $fetched = static fn (string $fileId): string => $address instanceof \Closure ? (string) $address($fileId) : '';
    $line = static function (array $pieces) use ($files, $fetched): string {
        $html = '';
        foreach ($pieces as $piece) {
            $html .= match ($piece->type) {
                DocumentPieceType::Emphasis => '<em>'.e($piece->text).'</em>',
                DocumentPieceType::Link => '<a href="'.e((string) $piece->address).'" rel="noopener noreferrer">'.e($piece->text).'</a>',
                DocumentPieceType::File => '<a href="'.e($fetched((string) $piece->fileId)).'" download>'.e($piece->text !== '' ? $piece->text : $files[$piece->fileId]->name).'</a>',
                DocumentPieceType::Picture => '<img class="img-fluid rounded" src="'.e($fetched((string) $piece->fileId)).'" alt="'.e($piece->text).'">',
                DocumentPieceType::Text => e($piece->text),
            };
        }

        return $html;
    };
@endphp
@if ($body->isEmpty())
    @if ($empty !== null)
        <p class="text-secondary mb-0" data-testid="pageEmpty">{{ $empty }}</p>
    @endif
@elseif ($body->plain())
    @foreach ($body->paragraphs as $paragraph)
        <p @class(['mb-0' => $loop->last])>{{ $paragraph }}</p>
    @endforeach
@else
    @foreach ($body->blocks as $block)
        @if ($block->type === DocumentBlockType::Heading)
            <h{{ $block->level + $level }} class="mt-3">{!! $line($block->lines[0]) !!}</h{{ $block->level + $level }}>
        @elseif ($block->type === DocumentBlockType::ItemList)
            <ul>
                @foreach ($block->lines as $item)
                    <li>{!! $line($item) !!}</li>
                @endforeach
            </ul>
        @else
            <p>
                @foreach ($block->lines as $one)
                    {!! $line($one) !!}@if (! $loop->last)<br>@endif
                @endforeach
            </p>
        @endif
    @endforeach
@endif
