<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The types of block a document's text is drawn as (docs/design.md POR-15, SEC-19): a line that begins with
 * one to three # is a heading, the lines that begin with "- " are a list, and every other run of lines
 * is a paragraph.
 */
enum DocumentBlockType: string
{
    /** A heading, of the level its # marks give. */
    case Heading = 'heading';

    /** A list, one item a line. */
    case ItemList = 'list';

    /** A paragraph, its lines kept apart. */
    case Paragraph = 'paragraph';
}
