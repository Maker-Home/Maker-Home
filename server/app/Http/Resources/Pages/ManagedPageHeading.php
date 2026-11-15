<?php

declare(strict_types=1);

namespace App\Http\Resources\Pages;

use App\Support\PublicId;

/**
 * A page in the list of every page, as the API gives it to the admins who manage pages (docs/design.md
 * CNT-1, CNT-4): what a page in a list carries, and whether its audience can still be chosen, so an admin
 * sees a page that nobody is shown since the role it is for was retired.
 */
final readonly class ManagedPageHeading
{
    /**
     * @param  PublicId  $id  The page's id.
     * @param  string  $title  Its title.
     * @param  ?PageAudience  $audience  Who it is shown to; null for everyone.
     * @param  bool  $audienceInUse  Whether its audience can still be chosen: false where it names a role
     *                               since retired or a plan no longer on record, so the page is shown to
     *                               nobody until its audience is changed.
     * @param  int  $version  The number of the version it stands at, from 1.
     * @param  \DateTimeInterface  $changedAt  When that version was made.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is shown.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public ?PageAudience $audience,
        public bool $audienceInUse,
        public int $version,
        public \DateTimeInterface $changedAt,
        public ?\DateTimeInterface $retiredAt,
    ) {}
}
