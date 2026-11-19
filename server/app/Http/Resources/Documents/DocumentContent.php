<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Support\PublicId;

/**
 * A document as it stands, as the API gives it (docs/design.md CNT-1, CNT-4, CNT-7): its title and its body at
 * the version it stands at, who may read it, whether it is listed, and its files. The body is plain text with marks, exactly as the
 * admin wrote it, markup included: a client draws the marks as markup of its own and shows everything
 * else as the text it is, never as markup (SEC-19; decision 50 of the plan).
 */
final readonly class DocumentContent
{
    /**
     * @param  PublicId  $id  The document's id.
     * @param  string  $title  Its title.
     * @param  string  $body  Its body: plain text with marks, every line ended by a line feed.
     * @param  ?DocumentAudience  $audience  Who may read the document: a set of people, or null for everyone. It
     *                                       belongs to the document, so changing it writes no version.
     * @param  bool  $inMenu  Whether the document is listed on the portal's Documents list, which the main menu
     *                        opens, for the people who may read it. A document not listed is still read at
     *                        its address. True for a document made without it.
     * @param  int  $version  The number of the version it stands at, from 1.
     * @param  \DateTimeInterface  $changedAt  When that version was made.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is shown.
     * @param  list<DocumentFile>  $files  Its files, in the order they were first put.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public string $body,
        public ?DocumentAudience $audience,
        public bool $inMenu,
        public int $version,
        public \DateTimeInterface $changedAt,
        public ?\DateTimeInterface $retiredAt,
        public array $files,
    ) {}
}
