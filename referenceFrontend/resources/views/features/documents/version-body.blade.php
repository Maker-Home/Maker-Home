{{--
    The body of one version of a document, drawn as that version is drawn (App\Support\Portal\VersionBody,
    AGR-1, CNT-7), on every page that shows a version's text: the admin's document and version pages, and
    every page that shows or signs an agreement. `body` is the VersionBody. One drawn as typed (`plain`) is
    one paragraph a line, each written escaped as it was typed, and nothing in it is read as a mark. One
    drawn with the marks is drawn block by block into markup of the frontend's own, every piece written
    escaped, so whatever the writer typed, a script or a tag among it, shows as the text it is (SEC-19): a
    heading is a level under `level`, the level of the heading the text stands under; `files` are the
    files the text may name, by id, and `address` a closure of a file's id that gives the address it is
    fetched from: a version's own, through the version, on every page that shows or signs one (CNT-4). With no text it says `empty`, or
    nothing where that is null. With `links` false, a link and a file are drawn as their text alone,
    so a page left at a door, a check-in tablet's signing page, has nothing a touch could follow.

    One written in Markdown (`body->nodes`, App\Support\Portal\DocumentMarkdown) is drawn node by node by
    one view that draws each node's own nodes (documents.nodes), under the same rules: every value written
    escaped, a heading a level under `level`, a file drawn from `address`, and with `links` false a link
    and a file drawn as their text alone. This component draws every format, on every page that shows a
    document's text: the admin's document and version pages and the form's Preview, the member's page of
    a document, and every page that shows or signs an agreement. It draws a course's or a general event's
    description too (VersionBody::description(), EVT-1), Markdown with no files, wherever one is shown.

    A version given as a PDF (`body->pdf`, App\Support\Portal\VersionPdf) is drawn before any other branch,
    in the place of the text, as one block: the version's title in bold, "PDF" and its size, and a plain
    link styled as a button, "Open the agreement (PDF)" or, for a document that is not an agreement, "Open
    the PDF", to the frontend's address that serves the file as an attachment. The link has no `target` and
    no `download`, so the file opens in the device's own viewer and the page stays where it is. The PDF is
    never drawn inside the page (AGR-1, AGR-2, SEC-17): no frame, no object and no script. It is drawn
    whatever `links` says, the tablet's page included, since it is the whole of what is signed.
--}}
@props(['body', 'files' => [], 'address' => null, 'level' => 2, 'empty' => null, 'links' => true])
@use('App\Enums\DocumentBlockType')
@use('App\Enums\DocumentPieceType')
@php
    $fetched = static fn (string $fileId): string => $address instanceof \Closure ? (string) $address($fileId) : '';
    $line = static function (array $pieces) use ($files, $fetched, $links): string {
        $html = '';
        foreach ($pieces as $piece) {
            if (! $links && in_array($piece->type, [DocumentPieceType::Link, DocumentPieceType::File], true)) {
                $html .= e($piece->type === DocumentPieceType::File && $piece->text === '' ? $files[$piece->fileId]->name : $piece->text);

                continue;
            }
            $html .= match ($piece->type) {
                DocumentPieceType::Emphasis => '<em>'.e($piece->text).'</em>',
                DocumentPieceType::Link => '<a href="'.e((string) $piece->url).'" rel="noopener noreferrer">'.e($piece->text).'</a>',
                DocumentPieceType::File => '<a href="'.e($fetched((string) $piece->fileId)).'" download>'.e($piece->text !== '' ? $piece->text : $files[$piece->fileId]->name).'</a>',
                DocumentPieceType::Picture => '<img class="img-fluid rounded" src="'.e($fetched((string) $piece->fileId)).'" alt="'.e($piece->text).'">',
                DocumentPieceType::Text => e($piece->text),
            };
        }

        return $html;
    };
@endphp
@if ($body->pdf !== null)
    <div class="mb-0" data-testid="versionPdf">
        <p class="fw-bold mb-1">{{ $body->pdf->title }}</p>
        <p class="text-secondary">PDF, {{ \App\Http\Controllers\Admin\Documents\DocumentWords::size($body->pdf->sizeBytes) }}</p>
        <x-button variant="primary" :href="$body->pdf->url" testid="openVersionPdf">{{ $body->pdf->agreement ? 'Open the agreement (PDF)' : 'Open the PDF' }}</x-button>
    </div>
@elseif ($body->isEmpty())
    @if ($empty !== null)
        <p class="text-secondary mb-0" data-testid="pageEmpty">{{ $empty }}</p>
    @endif
@elseif ($body->nodes !== null)
    @include('documents.nodes', ['nodes' => $body->nodes, 'tight' => false, 'files' => $files, 'fetched' => $fetched, 'level' => $level, 'links' => $links])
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
