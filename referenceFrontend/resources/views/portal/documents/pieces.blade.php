{{--
    One line of a document's text in its pieces (App\Support\Portal\DocumentPiece): text as typed, emphasis, a
    link to an address, a link that saves one of the document's files ($files, by id), and one of the document's
    pictures, drawn from the frontend's own address for the file ($documentId). The pieces are written one
    against the next with no space between, so they are joined here, and every value is escaped with e(),
    as {{ }} escapes it: nothing the writer typed becomes markup.
--}}
@php
    $address = static fn (string $fileId): string => route('portal.documents.file', ['documentId' => $documentId, 'fileId' => $fileId]);
    foreach ($pieces as $piece) {
        echo match ($piece->type) {
            \App\Enums\DocumentPieceType::Emphasis => '<em>'.e($piece->text).'</em>',
            \App\Enums\DocumentPieceType::Link => '<a href="'.e((string) $piece->address).'" rel="noopener noreferrer">'.e($piece->text).'</a>',
            \App\Enums\DocumentPieceType::File => '<a href="'.e($address((string) $piece->fileId)).'" download>'.e($piece->text !== '' ? $piece->text : $files[$piece->fileId]->name).'</a>',
            \App\Enums\DocumentPieceType::Picture => '<img class="img-fluid rounded" src="'.e($address((string) $piece->fileId)).'" alt="'.e($piece->text).'">',
            \App\Enums\DocumentPieceType::Text => e($piece->text),
        };
    }
@endphp
