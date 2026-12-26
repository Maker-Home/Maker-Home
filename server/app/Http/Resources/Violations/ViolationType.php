<?php

declare(strict_types=1);

namespace App\Http\Resources\Violations;

use App\Models\Violations\ViolationType as ViolationTypeRecord;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A violation type, as the API gives it (VIO-1): its name and description, the points a
 * violation of it adds, how many days one counts, whether the person is told, what usually follows, and
 * whether it is retired. A change to a type changes nothing recorded.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Safety violation', 'description' => 'Using a tool in a way that puts someone at risk.', 'points' => 2, 'countsForDays' => 90, 'personIsTold' => true, 'usualConsequence' => 'A talk with the shop steward.', 'retiredAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class ViolationType
{
    /**
     * @param  PublicId  $id  The type's id.
     * @param  string  $name  Its name, such as "Safety violation".
     * @param  ?string  $description  What it covers; null for none.
     * @param  int  $points  What a counting violation of it adds to its person's points, 1 to 100.
     * @param  int  $countsForDays  How many days a violation of it counts from when it happened, 1 to 3650.
     * @param  bool  $personIsTold  Whether the person, and a guardian while they are under 18, is told of a violation of it.
     * @param  ?string  $usualConsequence  What usually follows, which a new violation of it starts with; null for none.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is offered.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?string $description,
        public int $points,
        public int $countsForDays,
        public bool $personIsTold,
        public ?string $usualConsequence,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a type.
     *
     * @param  ViolationTypeRecord  $type  The type, saved.
     */
    public static function of(ViolationTypeRecord $type): self
    {
        return new self($type->publicId(), $type->name, $type->description, $type->points, $type->counts_for_days, $type->person_is_told, $type->usual_consequence, $type->retired_at, $type->created_at, $type->updated_at);
    }
}
