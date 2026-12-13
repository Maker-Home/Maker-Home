<?php

declare(strict_types=1);

namespace App\Support\Documents;

/**
 * How a document's title and body are kept (docs/design.md CNT-1, CNT-7, SEC-19; decision 50 of the plan). A
 * body is written in Markdown ({@see MARKDOWN}), which only a client turns into markup of its own; the server
 * keeps it as the admin wrote it, markup included, never reads it, and answers it as a JSON string and never
 * as a document. The one thing done to it is that every line ends in a line feed, whatever the admin's machine
 * sent: a carriage return and line feed, or a carriage return alone, becomes a line feed. A character a
 * title or a body does not take is refused by the form request before it gets here ({@see PlainDocumentText}).
 */
final class DocumentText
{
    /**
     * What a document's body is, Markdown, defined here once and written as the body's description in the
     * contract: what a client draws, and what it must do with everything else.
     */
    public const string MARKDOWN = 'The document\'s text, written in Markdown: CommonMark 0.31.2, of which a client draws these as markup of its own. Paragraphs, with a line end inside one read as a space, and a line break where two spaces or a backslash end a line. Headings of levels 1 to 3: a line that begins with one to three # and a space, or a line underlined with = or -. Bullet lists, by -, * or +, and numbered lists, by 1. or 1), which keep their first number; lists nest. Emphasis, *text* or _text_, and strong emphasis, **text** or __text__. Block quotes, by >. Rules, by --- or ***. Links: [text](address "title"), a link by reference, whose definition is not drawn, and an address in angle brackets. A bare address that begins http:// or https:// is a link too. Backslash escapes and entities are read as the characters they stand for. [text](file:<pageFileId>) is a file of the document, and ![text](file:<pageFileId>) is a picture. A client shows everything else exactly as it was typed, headings of levels 4 to 6, code, tables and markup included, and never as markup of its own; it makes a link only of an address that begins http:, https: or mailto:, and draws a file or a picture only for an id among the document\'s own files. No control character is taken but a tab and the end of a line, which is kept as a line feed; nor are the two line separators or the characters that override, embed or isolate the direction of text, though the two marks that set its direction are. A body may be empty, for a document that is a title and its files.';

    /**
     * What a course's or a general event's description is, written as the description's words in the contract
     * (EVT-1): Markdown, as a document's body is, with no files.
     */
    public const string DESCRIPTION_MARKDOWN = 'Written in Markdown, the subset a document\'s text is written in (a document version\'s body says it whole), kept as typed with every line ended by a line feed: a client draws the subset as markup of its own and shows everything else exactly as typed, never as markup. A description has no files, so a file or a picture is shown as typed. descriptionText in an answer is the same as plain text.';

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
