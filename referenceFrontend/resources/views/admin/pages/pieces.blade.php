{{--
    One line of a page's text in its pieces (App\Support\Portal\PagePiece), on the admin's screens: text
    as typed, emphasis, a link to an address, a link that saves one of the page's files ($files, by id),
    and one of the page's pictures, each file drawn from the admin's own address for it ($address, a
    closure of a file's id). The pieces are written one against the next with no space between, so they
    are joined here, and every value is escaped with e(), as {{ }} escapes it: nothing the writer typed
    becomes markup.
--}}
@php
    foreach ($pieces as $piece) {
        echo match ($piece->type) {
            \App\Enums\PagePieceType::Emphasis => '<em>'.e($piece->text).'</em>',
            \App\Enums\PagePieceType::Link => '<a href="'.e((string) $piece->address).'" rel="noopener noreferrer">'.e($piece->text).'</a>',
            \App\Enums\PagePieceType::File => '<a href="'.e($address((string) $piece->fileId)).'" download>'.e($piece->text !== '' ? $piece->text : $files[$piece->fileId]->name).'</a>',
            \App\Enums\PagePieceType::Picture => '<img class="img-fluid rounded" src="'.e($address((string) $piece->fileId)).'" alt="'.e($piece->text).'">',
            \App\Enums\PagePieceType::Text => e($piece->text),
        };
    }
@endphp
