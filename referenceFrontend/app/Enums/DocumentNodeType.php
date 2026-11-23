<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\Portal\DocumentMarkdown;

/**
 * The types of node a document's text of the format `markdown` is read into (docs/design.md CNT-7, SEC-19),
 * the frontend's own, which a template draws one by one: the blocks, then what a line holds. A construct of
 * Markdown that is not among them is drawn as the text it was typed as ({@see DocumentMarkdown}).
 */
enum DocumentNodeType: string
{
    /** A paragraph. */
    case Paragraph = 'paragraph';

    /** A heading, of level 1 to 3. */
    case Heading = 'heading';

    /** A bullet list, each child an item. */
    case BulletList = 'bulletList';

    /** A numbered list, each child an item, counted from its start. */
    case NumberedList = 'numberedList';

    /** An item of a list, holding blocks. */
    case Item = 'item';

    /** A block quote, holding blocks. */
    case BlockQuote = 'blockQuote';

    /** A horizontal rule. */
    case Rule = 'rule';

    /** Text, exactly as typed. */
    case Text = 'text';

    /** Emphasis, drawn in italics. */
    case Emphasis = 'emphasis';

    /** Strong emphasis, drawn in bold. */
    case Strong = 'strong';

    /** A link to an address that begins http:, https: or mailto:. */
    case Link = 'link';

    /** A link that saves one of the document's own files. */
    case File = 'file';

    /** One of the document's own pictures, drawn in the text. */
    case Picture = 'picture';

    /** A line break inside a paragraph. */
    case LineBreak = 'lineBreak';
}
