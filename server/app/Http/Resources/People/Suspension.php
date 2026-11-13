<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Models\People\Suspension as SuspensionRecord;
use App\Support\PublicId;

/**
 * The suspension of a person that holds now, as the API gives it (docs/design.md MEM-10).
 */
final readonly class Suspension
{
    /**
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  \DateTimeInterface  $suspendedAt  When it took effect.
     * @param  PublicId  $suspendedByPersonId  Who suspended the person.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $suspendedAt,
        public PublicId $suspendedByPersonId,
    ) {}

    /**
     * The answer for a suspension, or null for none.
     *
     * @param  ?SuspensionRecord  $suspension  The suspension.
     * @param  ?PublicId  $by  Who made it.
     */
    public static function of(?SuspensionRecord $suspension, ?PublicId $by): ?self
    {
        return $suspension === null || $by === null ? null : new self($suspension->reason, $suspension->starts_at, $by);
    }
}
