<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A change to a document's properties (docs/design.md CNT-7): its description, who may read it and whether it
 * is listed in the menu, each sent and nothing else. What is not sent stays as the document stands. A change of properties
 * writes no version, since no version holds them.
 */
final readonly class DocumentChange
{
    /**
     * @param  bool  $setsAudience  Whether an audience was sent.
     * @param  ?PeopleSetChoice  $audience  The audience sent; null for everyone, or where none was sent.
     * @param  ?bool  $inMenu  Whether it is listed in the menu from now; null where it was not sent.
     * @param  ?string  $description  Its description from now, as kept, empty for none; null where it was not sent.
     */
    public function __construct(
        public bool $setsAudience = false,
        public ?PeopleSetChoice $audience = null,
        public ?bool $inMenu = null,
        public ?string $description = null,
    ) {}
}
