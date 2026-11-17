<?php

declare(strict_types=1);

namespace App\Http\Resources\AccessCards;

use App\Models\AccessCards\AccessCard as AccessCardRecord;
use App\Support\PublicId;

/**
 * A person's access card, as the API gives it (docs/design.md ACC-6, ACC-18): whose it is, its name, when
 * it was assigned and, once unassigned, when that was. Never its number, which no answer shows.
 */
final readonly class AccessCard
{
    /**
     * @param  PublicId  $id  The card's id.
     * @param  PublicId  $personId  The person it is assigned to.
     * @param  string  $name  What it is listed by.
     * @param  \DateTimeInterface  $assignedAt  When it was assigned.
     * @param  ?\DateTimeInterface  $unassignedAt  When it stopped being the person's; null while it is.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $personId,
        public string $name,
        public \DateTimeInterface $assignedAt,
        public ?\DateTimeInterface $unassignedAt,
    ) {}

    /**
     * The answer for a card as stored.
     *
     * @param  AccessCardRecord  $card  The card.
     * @param  PublicId  $personId  The person it is assigned to.
     */
    public static function of(AccessCardRecord $card, PublicId $personId): self
    {
        return new self($card->publicId(), $personId, $card->name, $card->created_at, $card->unassigned_at);
    }
}
