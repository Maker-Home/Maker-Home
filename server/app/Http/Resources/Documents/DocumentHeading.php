<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Support\PublicId;

/**
 * A document in a list, as the API gives it (docs/design.md CNT-1, CNT-2): what a navigation needs to name it
 * and lead to it, without its body or its files.
 */
final readonly class DocumentHeading
{
    /**
     * @param  PublicId  $id  The document's id.
     * @param  string  $title  Its title.
     * @param  ?DocumentAudience  $audience  Who may read the document: a set of people, or null for everyone. It
     *                                       belongs to the document, so changing it writes no version.
     * @param  bool  $inMenu  Whether the document is listed on the portal's Documents list, which the main menu
     *                        opens, for the people who may read it. A document not listed is still read at
     *                        its address. True for a document made without it.
     * @param  int  $version  The number of the version it stands at, from 1.
     * @param  \DateTimeInterface  $changedAt  When that version was made.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is shown.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public ?DocumentAudience $audience,
        public bool $inMenu,
        public int $version,
        public \DateTimeInterface $changedAt,
        public ?\DateTimeInterface $retiredAt,
    ) {}
}
