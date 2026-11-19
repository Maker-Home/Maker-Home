<?php

declare(strict_types=1);

namespace App\Http\Resources\AccessCards;

use App\Http\Resources\Roles\PersonSummary;
use App\Models\AccessCards\AccessCard as AccessCardRecord;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * A person's access card, as the API gives it (docs/design.md ACC-6, ACC-18, MEM-22): whose it is, its
 * name, when it was assigned and by whom, and, once unassigned, when that was. Never its number, which no
 * answer shows.
 */
final readonly class AccessCard
{
    /**
     * @param  PublicId  $id  The card's id.
     * @param  PublicId  $personId  The person it is assigned to.
     * @param  string  $name  What it is listed by.
     * @param  \DateTimeInterface  $assignedAt  When it was assigned.
     * @param  ?\DateTimeInterface  $unassignedAt  When it stopped being the person's; null while it is.
     * @param  ?PersonSummary  $assignedBy  Who assigned it; null for a card assigned before who assigned one was kept, one assigned with no person calling, or where the caller may not see their name.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $personId,
        public string $name,
        public \DateTimeInterface $assignedAt,
        public ?\DateTimeInterface $unassignedAt,
        public ?PersonSummary $assignedBy,
    ) {}

    /**
     * The answer for a card as stored.
     *
     * @param  AccessCardRecord  $card  The card.
     * @param  PublicId  $personId  The person it is assigned to.
     * @param  ?Person  $assignedBy  Who assigned it; null where nobody is recorded.
     */
    public static function of(AccessCardRecord $card, PublicId $personId, ?Person $assignedBy): self
    {
        return new self($card->publicId(), $personId, $card->name, $card->created_at, $card->unassigned_at, $assignedBy === null ? null : PersonSummary::of($assignedBy));
    }
}
