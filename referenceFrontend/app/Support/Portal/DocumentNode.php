<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\DocumentNodeType;

/**
 * One node of a document's text of the format `markdown`, as a page draws it (docs/design.md CNT-7, SEC-19):
 * its type, the nodes it holds, and what its type needs besides. Every value a template writes from it is
 * written escaped. A link's address begins http:, https: or mailto:, and a file's or a picture's id is
 * one of the document's own, since the reader makes no other ({@see DocumentMarkdown}).
 */
final readonly class DocumentNode
{
    /**
     * @param  DocumentNodeType  $type  What it is.
     * @param  list<DocumentNode>  $children  The nodes it holds, in order; none for text, a rule, a line break or a picture.
     * @param  string  $text  Text's own text, or a picture's description; empty for any other node.
     * @param  ?string  $address  A link's address; null for any other node.
     * @param  ?string  $title  A link's or a picture's title, where the writer gave one; null otherwise.
     * @param  ?string  $fileId  A file's or a picture's id among the document's files; null for any other node.
     * @param  int  $level  A heading's level, 1 to 3; 0 for any other node.
     * @param  int  $start  A numbered list's first number; 1 for any other node.
     * @param  bool  $tight  Whether a list is tight, its items' paragraphs drawn without a paragraph's space; false for any other node.
     */
    public function __construct(
        public DocumentNodeType $type,
        public array $children = [],
        public string $text = '',
        public ?string $address = null,
        public ?string $title = null,
        public ?string $fileId = null,
        public int $level = 0,
        public int $start = 1,
        public bool $tight = false,
    ) {}
}
