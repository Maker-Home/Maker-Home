<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Models\People\AffiliationType as AffiliationTypeRecord;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * An affiliation type for a lower price, as the API gives it (MEM-23): its name and whether it
 * is retired. A retired type is offered to no new affiliation or discount, and the affiliations and discounts that
 * name it go on showing its name.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Student', 'retiredAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class AffiliationType
{
    /**
     * @param  PublicId  $id  The type's id.
     * @param  string  $name  Its name, such as "Student".
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is offered.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a type.
     *
     * @param  AffiliationTypeRecord  $type  The type, saved.
     */
    public static function of(AffiliationTypeRecord $type): self
    {
        return new self($type->publicId(), $type->name, $type->retired_at, $type->created_at, $type->updated_at);
    }
}
