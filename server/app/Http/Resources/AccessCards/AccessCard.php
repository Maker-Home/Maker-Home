<?php

declare(strict_types=1);

namespace App\Http\Resources\AccessCards;

use App\Http\Resources\Reference;
use App\Models\AccessCards\AccessCard as AccessCardRecord;
use App\Models\People\Person;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A person's access card, as the API gives it (ACC-6, ACC-18, MEM-22): whose it is, its
 * name, when it was assigned and by whom, and, once unassigned, when that was. Never its number, which no
 * answer shows.
 */
#[Example(['id' => 'Bs5kD8tL', 'personId' => 'Lt4wQ9zN', 'name' => 'Blue key fob', 'assignedAt' => '2030-01-15T14:05:00Z', 'unassignedAt' => null])]
final readonly class AccessCard
{
    /**
     * @param  PublicId  $id  The card's id.
     * @param  PublicId  $personId  The person it is assigned to.
     * @param  string  $name  What it is listed by.
     * @param  \DateTimeInterface  $assignedAt  When it was assigned.
     * @param  ?\DateTimeInterface  $unassignedAt  When it stopped being the person's; null while it is.
     * @param  ?Reference  $assignedBy  Who assigned it; null for a card assigned before who assigned one was kept, one assigned with no person calling, or where the caller is not signed in, and one an integration key assigned.
     * @param  ?Reference  $assignedByIntegrationKey  The integration key that assigned it, where a key did; null otherwise.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $personId,
        public string $name,
        public \DateTimeInterface $assignedAt,
        public ?\DateTimeInterface $unassignedAt,
        #[References('person')] public ?Reference $assignedBy,
        #[References('integrationKey')] public ?Reference $assignedByIntegrationKey = null,
    ) {}

    /**
     * The answer for a card as stored.
     *
     * @param  AccessCardRecord  $card  The card.
     * @param  PublicId  $personId  The person it is assigned to.
     * @param  ?Person  $assignedBy  Who assigned it; null where nobody is recorded.
     * @param  ?Reference  $assignedByKey  The integration key that assigned it; null where none did.
     */
    public static function of(AccessCardRecord $card, PublicId $personId, ?Person $assignedBy, ?Reference $assignedByKey = null): self
    {
        return new self($card->publicId(), $personId, $card->name, $card->created_at, $card->unassigned_at, $assignedBy === null ? null : Reference::of($assignedBy), $assignedByKey);
    }
}
