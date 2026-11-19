<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The types of piece a line of a document's text is drawn as (docs/design.md POR-15, SEC-19): plain text,
 * shown exactly as it was typed, markup included; emphasis; a link to an address; a file of the document; and
 * a picture of the document.
 */
enum DocumentPieceType: string
{
    /** Text, exactly as typed. */
    case Text = 'text';

    /** Text with emphasis, written between two *. */
    case Emphasis = 'emphasis';

    /** A link to an address that begins http:, https: or mailto:. */
    case Link = 'link';

    /** A link to one of the document's own files. */
    case File = 'file';

    /** One of the document's own pictures, drawn in the text. */
    case Picture = 'picture';
}
