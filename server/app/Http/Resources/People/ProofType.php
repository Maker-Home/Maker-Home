<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Models\People\ProofType as ProofTypeRecord;
use App\Support\PublicId;

/**
 * A type of proof for a lower price, as the API gives it (docs/design.md MEM-23): its name and whether it
 * is retired. A retired type is offered to no new proof or discount, and the proofs and discounts that
 * name it go on showing its name.
 */
final readonly class ProofType
{
    /**
     * @param  PublicId  $id  The type's id.
     * @param  string  $name  Its name, such as "Student ID".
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
     * @param  ProofTypeRecord  $type  The type, saved.
     */
    public static function of(ProofTypeRecord $type): self
    {
        return new self($type->publicId(), $type->name, $type->retired_at, $type->created_at, $type->updated_at);
    }
}
