<?php

declare(strict_types=1);

namespace App\Support\Documents;

/**
 * How a document's title and body are kept (docs/design.md CNT-1, SEC-19; decision 50 of the plan). A body is
 * plain text with a few marks ({@see MARKS}), which only the frontend turns into markup of its own; the
 * server keeps it as the admin wrote it, markup included, and answers it as a JSON string and never as a
 * document. The one thing done to it is that every line ends in a line feed, whatever the admin's machine
 * sent: a carriage return and line feed, or a carriage return alone, becomes a line feed. A character a
 * title or a body does not take is refused by the form request before it gets here ({@see PlainDocumentText}).
 */
final class DocumentText
{
    /**
     * The marks of a document's body, defined here once and written as the body's description in the
     * contract: how each is written, and what a client must do with everything else.
     */
    public const string MARKS = 'The document\'s text: plain text with a fixed set of marks, which a client draws as markup of its own. A line that begins with one to three # and a space is a heading. A line that begins with "- " is an item of a list. *text* is emphasis. [text](address) is a link. [text](file:<pageFileId>) is a file of the document, and the same with ! before it, ![text](file:<pageFileId>), is a picture. A client shows everything else exactly as it was typed, markup included, and never as markup of its own; it makes a link only of an address that begins http:, https: or mailto:, and draws a file or a picture only for an id among the document\'s own files. No control character is taken but a tab and the end of a line, which is kept as a line feed; nor are the two line separators or the characters that override, embed or isolate the direction of text, though the two marks that set its direction are. A body may be empty, for a document that is a title and its files.';

    /** The most characters a title has. */
    public const int TITLE_MAX = 200;

    /** The most characters a body has. */
    public const int BODY_MAX = 200000;

    /**
     * A body with every line ended by a line feed.
     *
     * @param  string  $body  The body as sent.
     */
    public static function body(string $body): string
    {
        return str_replace(["\r\n", "\r"], "\n", $body);
    }
}
